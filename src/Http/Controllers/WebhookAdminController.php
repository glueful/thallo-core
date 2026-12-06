<?php

declare(strict_types=1);

namespace Thallo\Core\Http\Controllers;

use Glueful\Api\Webhooks\DTOs\Responses\WebhookDeliveryDetailData;
use Glueful\Api\Webhooks\DTOs\Responses\WebhookDeliveryListData;
use Glueful\Api\Webhooks\DTOs\Responses\WebhookStatsData;
use Glueful\Api\Webhooks\DTOs\Responses\WebhookSubscriptionCreatedData;
use Glueful\Api\Webhooks\DTOs\Responses\WebhookSubscriptionData;
use Glueful\Api\Webhooks\DTOs\WebhookSubscriptionUpdateData;
use Glueful\Api\Webhooks\Http\Controllers\WebhookController;
use Glueful\Api\Webhooks\WebhookDelivery;
use Glueful\Api\Webhooks\WebhookSubscription;
use Glueful\Bindings\BindingRegistry;
use Glueful\Database\Connection;
use Glueful\Extensions\Contracts\Tenancy\CurrentTenantResolver;
use Glueful\Http\Response;
use Glueful\Permissions\PermissionManager;
use Glueful\Routing\Attributes\ApiOperation;
use Glueful\Routing\Attributes\ApiRequestBody;
use Glueful\Routing\Attributes\ApiResponse;
use Glueful\Routing\Attributes\QueryParam;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response as HttpResponse;
use Thallo\Core\Http\DTOs\CreateWebhookSubscriptionData;
use Thallo\Core\Http\DTOs\Responses\WebhookSubscriptionWorkspaceData;
use Thallo\Core\Http\DTOs\Responses\WebhookSubscriptionWorkspaceListData;
use Thallo\Core\Support\ActorHelper;

/**
 * The admin's webhook subscriptions, with workspaces. A subscription is either unbound ("All
 * workspaces": it receives matching events from every workspace) or bound to one workspace (the
 * framework binding `tenant:<uuid>`, which glueful/tenancy enforces): it then receives only events
 * raised in that workspace. A binding is set at creation and never changes, so queued and retried
 * deliveries can never reach another workspace's URL; the framework's PATCH refuses `binding`.
 *
 * Create takes `workspace_uuid`, never a raw `binding`: binding to a workspace needs
 * `tenancy.manage`, an active workspace and tenancy enforcing. Both paths then go through the
 * framework controller, so the URL, HTTPS and events checks, its permission check and the one-time
 * signing secret are the same whether or not a workspace is chosen.
 *
 * List and get add `workspace` ({uuid, name, status: active|inactive|deleted}) for tenant-bound
 * subscriptions; list filters by `workspace` (empty: all, `none`: unbound only, a uuid: bound to it).
 *
 * Permissions: the routes require `webhooks.view` to read and `webhooks.manage` to change anything
 * (workspace capabilities: a workspace owner or admin with workspaces on, the global role with
 * them off), in place of the framework's `system.config.*`, which also opens its extension
 * manager. Only routes reach this controller (core/routes/admin.php).
 *
 * Workspace scope: with workspaces on, a caller without `tenancy.manage` works in one workspace,
 * the one this request is bound to (the admin's selected workspace). They see, change, test and
 * retry only webhooks bound to it, and their deliveries; one they create is bound to it. Another
 * workspace's webhook, or an "All workspaces" one, is a 404 to them.
 */
final class WebhookAdminController extends WebhookController
{
    private const BINDING_TYPE = 'tenant';
    private const UNBOUND = 'none';

    /**
     * The framework's own checks (`system.config.view` / `.edit`) would ask the global role for a
     * permission that also opens the extension manager. Here the route decides, with
     * `content_permission:webhooks.view|manage`, which asks the workspace role inside a workspace
     * and the global role outside one; this keeps only the signed-in requirement.
     */
    #[\Override]
    protected function requirePermission(
        string $permission,
        string $resource = 'system',
        array $context = [],
    ): void {
        if (in_array($permission, ['system.config.view', 'system.config.edit'], true)) {
            $this->requireCachedAuthentication();

            return;
        }
        parent::requirePermission($permission, $resource, $context);
    }

    #[ApiOperation(
        summary: 'List webhook subscriptions',
        description: 'Paginated. Optional `active=true`; `workspace`: empty for every subscription, '
            . '`none` for unbound ones (all workspaces), or a workspace uuid for the subscriptions '
            . 'bound to it. Rows bound to a workspace carry `workspace` {uuid, name, status}. With '
            . 'workspaces on, a caller without `tenancy.manage` sees only the webhooks of the workspace '
            . 'they are working in. Needs `webhooks.view`.',
        tags: ['Webhooks'],
    )]
    #[QueryParam('active', type: 'boolean', description: 'When true, return only active subscriptions.')]
    #[QueryParam('workspace', type: 'string', description: '`none`, or a workspace uuid.')]
    #[QueryParam('page', type: 'integer', description: 'Page number (default 1).')]
    #[QueryParam('per_page', type: 'integer', description: 'Items per page (default 25, max 100).')]
    #[ApiResponse(200, schema: WebhookSubscriptionWorkspaceListData::class, description: 'Subscriptions page.')]
    #[\Override]
    public function listSubscriptions(Request $request): \Symfony\Component\HttpFoundation\Response
    {
        $this->requirePermission('system.config.view');
        $scope = $this->scope();
        if ($scope === '') {
            return $this->noWorkspace();
        }

        $page = max(1, (int) $request->query->get('page', 1));
        $perPage = max(1, min((int) $request->query->get('per_page', 25), 100));

        $query = WebhookSubscription::query($this->getContext());
        if ($request->query->get('active') === 'true') {
            $query->where('is_active', true);
        }
        $workspace = trim((string) $request->query->get('workspace', ''));
        if ($scope !== null) {
            // Only the bound workspace's webhooks, whatever the filter asks for.
            $query->where('binding_type', self::BINDING_TYPE)->where('binding_id', $scope);
        } elseif ($workspace === self::UNBOUND) {
            $query->whereNull('binding_type');
        } elseif ($workspace !== '') {
            $query->where('binding_type', self::BINDING_TYPE)->where('binding_id', $workspace);
        }

        $total = $query->count();
        $results = $query->orderBy('id', 'asc')->limit($perPage)->offset(($page - 1) * $perPage)->get();

        $subscriptions = [];
        foreach ($results as $subscription) {
            if ($subscription instanceof WebhookSubscription) {
                $subscriptions[] = $subscription;
            }
        }
        $workspaces = $this->workspacesFor($subscriptions);

        return Response::success([
            'subscriptions' => array_map(
                fn (WebhookSubscription $s): array => $this->present($s, $workspaces),
                $subscriptions,
            ),
            'pagination' => [
                'current_page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'total_pages' => $total > 0 ? (int) ceil($total / $perPage) : 1,
            ],
        ], 'Subscriptions retrieved successfully');
    }

    #[ApiOperation(summary: 'Get a webhook subscription', tags: ['Webhooks'])]
    #[ApiResponse(
        200,
        schema: WebhookSubscriptionWorkspaceData::class,
        description: 'Subscription, with `workspace` when bound to one.',
    )]
    #[ApiResponse(404, description: 'No such subscription.')]
    #[\Override]
    public function getSubscription(string $id): \Symfony\Component\HttpFoundation\Response
    {
        $this->requirePermission('system.config.view');

        $subscription = $this->subscriptionInScope($id);
        if (!$subscription instanceof WebhookSubscription) {
            return $subscription;
        }

        return Response::success(
            $this->present($subscription, $this->workspacesFor([$subscription])),
            'Subscription retrieved successfully'
        );
    }

    #[ApiOperation(
        summary: 'Create a webhook subscription',
        description: 'Body: `url`, `events` (non-empty), optional `metadata`, optional `workspace_uuid`. '
            . 'Without a workspace the subscription receives matching events from every workspace; '
            . 'with one, only events raised in it, and needs `tenancy.manage`. The workspace can '
            . 'never be changed. A raw `binding` is refused. The signing `secret` is returned once. '
            . 'With workspaces on, a caller without `tenancy.manage` always creates the webhook for the '
            . 'workspace they are working in. Needs `webhooks.manage`.',
        tags: ['Webhooks'],
    )]
    #[ApiRequestBody(schema: CreateWebhookSubscriptionData::class)]
    #[ApiResponse(
        201,
        schema: WebhookSubscriptionCreatedData::class,
        description: 'Created subscription + signing secret.',
    )]
    #[ApiResponse(400, description: 'Invalid URL or events.')]
    #[ApiResponse(403, description: 'Binding to a workspace needs tenancy.manage, or another workspace was named.')]
    #[ApiResponse(422, description: 'A raw binding, or an unknown or inactive workspace, or workspaces are off.')]
    #[\Override]
    public function createSubscription(Request $request): \Symfony\Component\HttpFoundation\Response
    {
        $this->requirePermission('system.config.edit');
        $data = json_decode((string) $request->getContent(), true);
        $data = is_array($data) ? $data : [];

        if (array_key_exists('binding', $data)) {
            return Response::validation(['binding' => 'Choose a workspace with workspace_uuid instead.']);
        }
        $workspaceUuid = trim((string) ($data['workspace_uuid'] ?? ''));
        unset($data['workspace_uuid']);

        $scope = $this->scope();
        if ($scope === '') {
            return $this->noWorkspace();
        }
        if ($scope !== null) {
            // Limited to one workspace: the webhook is that workspace's, never "All workspaces".
            if ($workspaceUuid !== '' && $workspaceUuid !== $scope) {
                return Response::error(
                    'You can only add webhooks to the workspace you are working in.',
                    Response::HTTP_FORBIDDEN,
                    ['code' => 'FORBIDDEN'],
                );
            }
            $workspaceUuid = $scope;
        }
        if ($workspaceUuid === '') {
            return parent::createSubscription($this->withBody($request, $data));
        }

        $actor = ActorHelper::uuidFromRequest($request) ?? '';
        if ($scope === null && !$this->holdsTenancyManage($actor)) {
            return Response::error(
                'Binding a subscription to a workspace needs the tenancy.manage permission.',
                Response::HTTP_FORBIDDEN,
                ['code' => 'FORBIDDEN'],
            );
        }
        if (!$this->workspacesEnforced()) {
            return Response::validation(['workspace_uuid' => 'Workspaces are not on.']);
        }
        if ($this->workspaceStatus($workspaceUuid) !== 'active') {
            return Response::validation(['workspace_uuid' => 'Workspace not found or not active.']);
        }

        $data['binding'] = ['type' => self::BINDING_TYPE, 'id' => $workspaceUuid];
        $response = parent::createSubscription($this->withBody($request, $data));
        if ($response->getStatusCode() === 422) {
            // The framework refused the binding (BindingRegistry::accepts()): enforcement stopped,
            // or the workspace stopped being active, between the checks above and the insert.
            return Response::validation(['workspace_uuid' => $this->workspacesEnforced()
                ? 'Workspace not found or not active.'
                : 'Workspaces are not on.']);
        }

        return $response;
    }

    #[ApiOperation(
        summary: 'Update a webhook subscription',
        description: 'Partial update. Body may include `url`, `events` (non-empty array), `is_active`, '
            . '`metadata`; only supplied fields change. `binding` is immutable: a body that includes '
            . 'it is refused (create a new subscription for a new owner). Needs `webhooks.manage`.',
        tags: ['Webhooks'],
    )]
    #[ApiRequestBody(schema: WebhookSubscriptionUpdateData::class)]
    #[ApiResponse(200, schema: WebhookSubscriptionData::class, description: 'Updated subscription.')]
    #[ApiResponse(400, description: 'Invalid URL or events.')]
    #[ApiResponse(404, description: 'No such subscription.')]
    #[ApiResponse(422, description: 'The body tries to change the binding.')]
    #[\Override]
    public function updateSubscription(Request $request, string $id): HttpResponse
    {
        $this->requirePermission('system.config.edit');
        $subscription = $this->subscriptionInScope($id);

        return $subscription instanceof WebhookSubscription
            ? parent::updateSubscription($request, $id)
            : $subscription;
    }

    #[ApiOperation(
        summary: 'Delete a webhook subscription',
        description: 'Needs `webhooks.manage`.',
        tags: ['Webhooks'],
    )]
    #[ApiResponse(200, description: 'Deleted.')]
    #[ApiResponse(404, description: 'No such subscription.')]
    #[\Override]
    public function deleteSubscription(string $id): HttpResponse
    {
        $this->requirePermission('system.config.edit');
        $subscription = $this->subscriptionInScope($id);

        return $subscription instanceof WebhookSubscription ? parent::deleteSubscription($id) : $subscription;
    }

    #[ApiOperation(
        summary: 'Rotate a subscription secret',
        description: 'Generates a new signing secret and returns it once. Existing signatures using '
            . 'the old secret stop verifying. Needs `webhooks.manage`.',
        tags: ['Webhooks'],
    )]
    #[ApiResponse(200, description: 'New signing secret.')]
    #[ApiResponse(404, description: 'No such subscription.')]
    #[\Override]
    public function rotateSecret(string $id): HttpResponse
    {
        $this->requirePermission('system.config.edit');
        $subscription = $this->subscriptionInScope($id);

        return $subscription instanceof WebhookSubscription ? parent::rotateSecret($id) : $subscription;
    }

    #[ApiOperation(
        summary: 'Send a test webhook',
        description: 'Delivers a signed `webhook.test` event to the subscription URL synchronously and '
            . 'returns the endpoint response. Needs `webhooks.manage`.',
        tags: ['Webhooks'],
    )]
    #[ApiResponse(200, description: 'Endpoint accepted the test.')]
    #[ApiResponse(404, description: 'No such subscription.')]
    #[ApiResponse(502, description: 'Endpoint rejected or failed the test.')]
    #[\Override]
    public function testSubscription(string $id): HttpResponse
    {
        $this->requirePermission('system.config.edit');
        $subscription = $this->subscriptionInScope($id);

        return $subscription instanceof WebhookSubscription ? parent::testSubscription($id) : $subscription;
    }

    #[ApiOperation(
        summary: 'Get subscription delivery stats',
        description: 'Delivery counts and success rate over a window. Optional `days` query (default '
            . '30). Needs `webhooks.view`.',
        tags: ['Webhooks'],
    )]
    #[QueryParam('days', type: 'integer', description: 'Window in days (default 30).')]
    #[ApiResponse(200, schema: WebhookStatsData::class, description: 'Delivery statistics.')]
    #[ApiResponse(404, description: 'No such subscription.')]
    #[\Override]
    public function getSubscriptionStats(Request $request, string $id): HttpResponse
    {
        $this->requirePermission('system.config.view');
        $subscription = $this->subscriptionInScope($id);

        return $subscription instanceof WebhookSubscription
            ? parent::getSubscriptionStats($request, $id)
            : $subscription;
    }

    #[ApiOperation(
        summary: 'List webhook deliveries',
        description: 'Paginated delivery log. Optional `status` (pending|delivered|failed|retrying), '
            . '`subscription` (UUID) filters, plus `page` and `per_page` (max 100). With workspaces '
            . 'on, a caller without `tenancy.manage` sees only deliveries of the webhooks of the '
            . 'workspace they are working in. Needs `webhooks.view`.',
        tags: ['Webhooks'],
    )]
    #[QueryParam('status', type: 'string', description: 'Filter by status (pending|delivered|failed|retrying).')]
    #[QueryParam('subscription', type: 'string', description: 'Filter by subscription UUID.')]
    #[QueryParam('page', type: 'integer', description: 'Page number (default 1).')]
    #[QueryParam('per_page', type: 'integer', description: 'Items per page (default 25, max 100).')]
    #[ApiResponse(200, schema: WebhookDeliveryListData::class, description: 'Deliveries page.')]
    #[\Override]
    public function listDeliveries(Request $request): HttpResponse
    {
        $this->requirePermission('system.config.view');
        $scope = $this->scope();
        if ($scope === null) {
            return parent::listDeliveries($request);
        }
        if ($scope === '') {
            return $this->noWorkspace();
        }

        $page = max(1, (int) $request->query->get('page', 1));
        $perPage = max(1, min((int) $request->query->get('per_page', 25), 100));
        $subscriptions = WebhookSubscription::query($this->getContext())
            ->where('binding_type', self::BINDING_TYPE)
            ->where('binding_id', $scope);
        $filter = trim((string) $request->query->get('subscription', ''));
        if ($filter !== '') {
            $subscriptions->where('uuid', $filter);
        }
        $ids = [];
        foreach ($subscriptions->get() as $subscription) {
            if ($subscription instanceof WebhookSubscription) {
                $ids[] = (int) $subscription->id;
            }
        }

        $deliveries = [];
        $total = 0;
        if ($ids !== []) {
            $query = WebhookDelivery::query($this->getContext())->whereIn('subscription_id', $ids);
            $status = (string) $request->query->get('status', '');
            if ($status !== '') {
                $query->where('status', $status);
            }
            $total = $query->count();
            $rows = $query->orderBy('created_at', 'desc')->limit($perPage)->offset(($page - 1) * $perPage)->get();
            foreach ($rows as $delivery) {
                if ($delivery instanceof WebhookDelivery) {
                    $deliveries[] = $this->presentDelivery($delivery);
                }
            }
        }

        return Response::success([
            'deliveries' => $deliveries,
            'pagination' => [
                'current_page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'total_pages' => $total > 0 ? (int) ceil($total / $perPage) : 1,
            ],
        ], 'Deliveries retrieved successfully');
    }

    #[ApiOperation(
        summary: 'Get a webhook delivery',
        description: 'A single delivery including its request payload and the endpoint response body. '
            . 'Needs `webhooks.view`.',
        tags: ['Webhooks'],
    )]
    #[ApiResponse(200, schema: WebhookDeliveryDetailData::class, description: 'Delivery with payload + response.')]
    #[ApiResponse(404, description: 'No such delivery.')]
    #[\Override]
    public function getDelivery(string $id): HttpResponse
    {
        $this->requirePermission('system.config.view');
        $refused = $this->deliveryOutOfScope($id);

        return $refused ?? parent::getDelivery($id);
    }

    #[ApiOperation(
        summary: 'Retry a webhook delivery',
        description: 'Re-queues a failed or retrying delivery for another attempt. Needs `webhooks.manage`.',
        tags: ['Webhooks'],
    )]
    #[ApiResponse(200, description: 'Delivery re-queued.')]
    #[ApiResponse(400, description: 'Delivery is not in a retryable state.')]
    #[ApiResponse(404, description: 'No such delivery.')]
    #[\Override]
    public function retryDelivery(string $id): HttpResponse
    {
        $this->requirePermission('system.config.edit');
        $refused = $this->deliveryOutOfScope($id);

        return $refused ?? parent::retryDelivery($id);
    }

    /**
     * The workspace this caller is limited to: null when unlimited (workspaces off, or the caller
     * holds tenancy.manage), '' when limited but the request is bound to no workspace.
     */
    private function scope(): ?string
    {
        if (!$this->workspacesEnforced() || $this->holdsTenancyManage($this->getCachedUserUuid() ?? '')) {
            return null;
        }
        $context = $this->getContext();
        try {
            $container = $context->getContainer();

            return $container->has(CurrentTenantResolver::class)
                ? $container->get(CurrentTenantResolver::class)->tenantUuid($context)
                : '';
        } catch (\Throwable) {
            return '';
        }
    }

    private function noWorkspace(): HttpResponse
    {
        return Response::error('Select a workspace to manage its webhooks.', Response::HTTP_FORBIDDEN, [
            'code' => 'FORBIDDEN',
        ]);
    }

    /** The subscription, or the response refusing it: missing, or outside this caller's workspace (404). */
    private function subscriptionInScope(string $uuid): WebhookSubscription|HttpResponse
    {
        $scope = $this->scope();
        if ($scope === '') {
            return $this->noWorkspace();
        }
        $subscription = WebhookSubscription::query($this->getContext())->where('uuid', $uuid)->first();
        if (!$subscription instanceof WebhookSubscription || !$this->inScope($subscription, $scope)) {
            return Response::error('Subscription not found', 404);
        }

        return $subscription;
    }

    /** Null when the delivery may be shown; otherwise the refusal (404 outside this caller's workspace). */
    private function deliveryOutOfScope(string $uuid): ?HttpResponse
    {
        $scope = $this->scope();
        if ($scope === null) {
            return null;
        }
        if ($scope === '') {
            return $this->noWorkspace();
        }
        $delivery = WebhookDelivery::query($this->getContext())->where('uuid', $uuid)->first();
        $subscription = $delivery instanceof WebhookDelivery
            ? WebhookSubscription::query($this->getContext())->where('id', (int) $delivery->subscription_id)->first()
            : null;

        return $subscription instanceof WebhookSubscription && $this->inScope($subscription, $scope)
            ? null
            : Response::error('Delivery not found', 404);
    }

    private function inScope(WebhookSubscription $subscription, ?string $scope): bool
    {
        return $scope === null
            || ($subscription->binding_type === self::BINDING_TYPE && (string) $subscription->binding_id === $scope);
    }

    /** @return array<string, mixed> the framework's delivery list shape */
    private function presentDelivery(WebhookDelivery $delivery): array
    {
        return [
            'uuid' => $delivery->uuid,
            'event' => $delivery->event,
            'status' => $delivery->status,
            'attempts' => $delivery->attempts,
            'response_code' => $delivery->response_code,
            'delivered_at' => $delivery->delivered_at,
            'next_retry_at' => $delivery->next_retry_at,
            'created_at' => $delivery->created_at,
        ];
    }

    /** @param array<string, mixed> $data */
    private function withBody(Request $request, array $data): Request
    {
        $copy = $request->duplicate();
        $copy->initialize(
            $request->query->all(),
            $request->request->all(),
            $request->attributes->all(),
            $request->cookies->all(),
            [],
            $request->server->all(),
            (string) json_encode($data),
        );

        return $copy;
    }

    private function holdsTenancyManage(string $actor): bool
    {
        if ($actor === '') {
            return false;
        }
        try {
            return PermissionManager::getInstance(null, $this->getContext())->can($actor, 'tenancy.manage', 'thallo');
        } catch (\Throwable) {
            return false;
        }
    }

    private function workspacesEnforced(): bool
    {
        try {
            $context = $this->getContext();

            return BindingRegistry::fromContext($context)->enforcing($context, self::BINDING_TYPE);
        } catch (\Throwable) {
            return false;
        }
    }

    /** `active`, `inactive`, or `deleted` (no such row, or soft-deleted). */
    private function workspaceStatus(string $uuid): string
    {
        return $this->workspacesFor([], [$uuid])[$uuid]['status'] ?? 'deleted';
    }

    /**
     * Workspace summaries for the tenant-bound subscriptions in `$subscriptions` (and any extra
     * uuids), keyed by uuid. Deleted workspaces are reported as such, never dropped.
     *
     * @param list<WebhookSubscription> $subscriptions
     * @param list<string> $extra
     * @return array<string, array{uuid: string, name: ?string, status: string}>
     */
    private function workspacesFor(array $subscriptions, array $extra = []): array
    {
        $uuids = $extra;
        foreach ($subscriptions as $subscription) {
            if ($subscription->binding_type === self::BINDING_TYPE && (string) $subscription->binding_id !== '') {
                $uuids[] = (string) $subscription->binding_id;
            }
        }
        $uuids = array_values(array_unique($uuids));
        if ($uuids === []) {
            return [];
        }

        $found = [];
        try {
            $rows = $this->connection()->table('tenants')->whereIn('uuid', $uuids)->get();
            foreach ($rows as $row) {
                $row = (array) $row;
                $found[(string) $row['uuid']] = $row;
            }
        } catch (\Throwable) {
            // No tenants table (workspaces never installed): every bound id reads as deleted.
        }

        $out = [];
        foreach ($uuids as $uuid) {
            $row = $found[$uuid] ?? null;
            $status = 'deleted';
            if ($row !== null && ($row['deleted_at'] ?? null) === null) {
                $status = ($row['status'] ?? '') === 'active' ? 'active' : 'inactive';
            }
            $out[$uuid] = [
                'uuid' => $uuid,
                'name' => $row !== null && isset($row['name']) ? (string) $row['name'] : null,
                'status' => $status,
            ];
        }

        return $out;
    }

    /**
     * The framework's subscription shape plus `workspace`.
     *
     * @param array<string, array{uuid: string, name: ?string, status: string}> $workspaces
     * @return array<string, mixed>
     */
    private function present(WebhookSubscription $subscription, array $workspaces): array
    {
        $binding = $subscription->getBinding()?->toArray();

        return [
            'uuid' => $subscription->uuid,
            'url' => $subscription->url,
            'events' => $subscription->events,
            'is_active' => $subscription->is_active,
            'metadata' => $subscription->metadata,
            'binding' => $binding,
            'workspace' => is_array($binding) && $binding['type'] === self::BINDING_TYPE
                ? ($workspaces[(string) $binding['id']] ?? null)
                : null,
            'created_at' => $subscription->created_at,
            'updated_at' => $subscription->updated_at,
        ];
    }

    private function connection(): Connection
    {
        return app($this->getContext(), Connection::class);
    }
}
