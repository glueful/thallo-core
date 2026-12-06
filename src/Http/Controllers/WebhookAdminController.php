<?php

declare(strict_types=1);

namespace Thallo\Core\Http\Controllers;

use Glueful\Api\Webhooks\DTOs\Responses\WebhookSubscriptionCreatedData;
use Glueful\Api\Webhooks\Http\Controllers\WebhookController;
use Glueful\Api\Webhooks\WebhookSubscription;
use Glueful\Bindings\BindingRegistry;
use Glueful\Database\Connection;
use Glueful\Http\Response;
use Glueful\Permissions\PermissionManager;
use Glueful\Routing\Attributes\ApiOperation;
use Glueful\Routing\Attributes\ApiRequestBody;
use Glueful\Routing\Attributes\ApiResponse;
use Glueful\Routing\Attributes\QueryParam;
use Symfony\Component\HttpFoundation\Request;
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
 */
final class WebhookAdminController extends WebhookController
{
    private const BINDING_TYPE = 'tenant';
    private const UNBOUND = 'none';

    #[ApiOperation(
        summary: 'List webhook subscriptions',
        description: 'Paginated. Optional `active=true`; `workspace`: empty for every subscription, '
            . '`none` for unbound ones (all workspaces), or a workspace uuid for the subscriptions '
            . 'bound to it. Rows bound to a workspace carry `workspace` {uuid, name, status}.',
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

        $page = max(1, (int) $request->query->get('page', 1));
        $perPage = max(1, min((int) $request->query->get('per_page', 25), 100));

        $query = WebhookSubscription::query($this->getContext());
        if ($request->query->get('active') === 'true') {
            $query->where('is_active', true);
        }
        $workspace = trim((string) $request->query->get('workspace', ''));
        if ($workspace === self::UNBOUND) {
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

        $subscription = WebhookSubscription::query($this->getContext())->where('uuid', $id)->first();
        if (!$subscription instanceof WebhookSubscription) {
            return Response::error('Subscription not found', 404);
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
            . 'never be changed. A raw `binding` is refused. The signing `secret` is returned once.',
        tags: ['Webhooks'],
    )]
    #[ApiRequestBody(schema: CreateWebhookSubscriptionData::class)]
    #[ApiResponse(
        201,
        schema: WebhookSubscriptionCreatedData::class,
        description: 'Created subscription + signing secret.',
    )]
    #[ApiResponse(400, description: 'Invalid URL or events.')]
    #[ApiResponse(403, description: 'Binding to a workspace needs tenancy.manage.')]
    #[ApiResponse(422, description: 'A raw binding, or an unknown or inactive workspace, or workspaces are off.')]
    #[\Override]
    public function createSubscription(Request $request): \Symfony\Component\HttpFoundation\Response
    {
        $data = json_decode((string) $request->getContent(), true);
        $data = is_array($data) ? $data : [];

        if (array_key_exists('binding', $data)) {
            return Response::validation(['binding' => 'Choose a workspace with workspace_uuid instead.']);
        }
        $workspaceUuid = trim((string) ($data['workspace_uuid'] ?? ''));
        unset($data['workspace_uuid']);
        if ($workspaceUuid === '') {
            return parent::createSubscription($this->withBody($request, $data));
        }

        $actor = ActorHelper::uuidFromRequest($request) ?? '';
        if (!$this->holdsTenancyManage($actor)) {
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
