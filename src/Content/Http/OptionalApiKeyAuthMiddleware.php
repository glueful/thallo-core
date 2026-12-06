<?php

declare(strict_types=1);

namespace Thallo\Core\Content\Http;

use Glueful\Auth\ApiKeyAuthenticationProvider;
use Glueful\Bindings\BindingRegistry;
use Glueful\Bootstrap\ApplicationContext;
use Glueful\Http\Response;
use Glueful\Routing\RouteMiddleware;
use Symfony\Component\HttpFoundation\Request;
use Thallo\Tenancy\ApiKeyBinding\PendingApiKeyBindings;

/**
 * Authenticates an API key when one is present, but lets anonymous requests continue.
 *
 * Delivery access is decided by DeliveryAccessMiddleware: authenticated keys must satisfy
 * a content scope, while anonymous requests are allowed only for content types that
 * explicitly opt into public delivery. An invalid supplied key is still a hard 401 and
 * never falls through to the public path.
 *
 * The key is authenticated by the framework's API-key provider, as on every `auth` route: its
 * expiry, IP list and scopes, and its workspace binding. A key bound to a workspace only works in
 * it: the request runs pinned to that workspace, and a host or `X-Tenant-Id` naming another one is
 * a 403 (the provider's BindingConflictException, left to the exception handler, never turned into
 * a 401 here). A key bound to an inactive workspace, or whose owner is no longer a member of it
 * (unless they hold tenancy bypass), is a 401 like an unknown key.
 *
 * A key whose binding was recorded by Thallo but not yet copied to it (an upgraded site before
 * `thallo:provision`) is refused while workspaces are enforced, rather than treated as unbound.
 */
final class OptionalApiKeyAuthMiddleware implements RouteMiddleware
{
    public function __construct(
        private readonly ApplicationContext $context,
        private readonly ?PendingApiKeyBindings $pending = null,
    ) {
    }

    public function handle(Request $request, callable $next, mixed ...$params): mixed
    {
        if ($this->extractApiKey($request) === null) {
            return $next($request);
        }

        $provider = new ApiKeyAuthenticationProvider($this->context);
        // BindingConflictException (a 403) propagates; every other failure is reported as null.
        $userData = $provider->authenticate($request);
        if ($userData === null) {
            return Response::unauthorized('Invalid API key');
        }

        $keyUuid = (string) $request->attributes->get('api_key_uuid', '');
        if (
            !$request->attributes->has('api_key_binding')
            && $this->workspacesEnforced()
            && $this->pending?->isPending($keyUuid) === true
        ) {
            return Response::unauthorized('Invalid API key');
        }

        // The post-auth `'user'` array attribute is the framework convention (AuthMiddleware
        // sets it too). Rate limiting keyed `by: 'user'` reads exactly this attribute —
        // without it, per-user limits silently degrade to per-IP.
        $request->attributes->set('user', $userData);

        return $next($request);
    }

    private function workspacesEnforced(): bool
    {
        try {
            return BindingRegistry::fromContext($this->context)->enforcing($this->context, 'tenant');
        } catch (\Throwable) {
            return false;
        }
    }

    private function extractApiKey(Request $request): ?string
    {
        $apiKey = $request->headers->get('X-API-Key');
        if (is_string($apiKey) && $apiKey !== '') {
            return $apiKey;
        }

        $header = $request->headers->get('Authorization');
        if (is_string($header) && str_starts_with($header, 'ApiKey ')) {
            return substr($header, 7);
        }

        return null;
    }
}
