<?php

declare(strict_types=1);

namespace Thallo\Core\Support;

use Glueful\Bootstrap\ApplicationContext;

/**
 * Route surfaces that the framework and its extensions turn on by default and Thallo turns off:
 * Thallo neither calls them nor puts them behind its capability, tenancy and escalation rules.
 * Each is a framework route switch, so a cached route table follows it, and each stays one .env
 * value away (the extension's own variable) for a site that does want it.
 *
 * - `rbac.routes.enabled` (AEGIS_ROUTES_ENABLED): aegis's /rbac checked a permission slug and
 *   nothing else; the admin changes roles through /v1/admin/rbac ({@see RbacChangePolicy}).
 * - `resource.routes.enabled` (RESOURCE_ROUTES_ENABLED): generic CRUD over any table, /v1/data.
 * - `meilisearch.routes.enabled` (MEILISEARCH_ROUTES_ENABLED): /api/search*. Thallo's search
 *   reaches Meilisearch through its services.
 * - `payvia.routes.billing` (PAYVIA_BILLING_ROUTES_ENABLED): /payvia/plans* and /payvia/invoices*.
 *   Payment confirmation and gateway webhooks stay on.
 * - `api.webhooks.routes.enabled` (WEBHOOKS_ROUTES_ENABLED): the framework's /v1/webhooks
 *   management API. The admin manages webhooks at /v1/admin/webhooks, which binds a subscription
 *   to a workspace only under its own checks ({@see \Thallo\Core\Http\Controllers\WebhookAdminController}).
 *   Dispatching webhooks is unaffected.
 *
 * Overrides, not defaults: these extensions register after Thallo's core provider, so a merged
 * default from Thallo would land under the extension's own (on).
 */
final class RouteSwitchDefaults
{
    /** config key => env variable */
    public const OFF_UNLESS_SET = [
        'rbac.routes.enabled' => 'AEGIS_ROUTES_ENABLED',
        'resource.routes.enabled' => 'RESOURCE_ROUTES_ENABLED',
        'meilisearch.routes.enabled' => 'MEILISEARCH_ROUTES_ENABLED',
        'payvia.routes.billing' => 'PAYVIA_BILLING_ROUTES_ENABLED',
        'api.webhooks.routes.enabled' => 'WEBHOOKS_ROUTES_ENABLED',
    ];

    public static function apply(ApplicationContext $context): void
    {
        foreach (self::OFF_UNLESS_SET as $key => $env) {
            try {
                $context->overrideConfig($key, filter_var(env($env, false), FILTER_VALIDATE_BOOL));
            } catch (\LogicException) {
                // Overrides are boot-only; route switches are fixed once the router exists anyway.
            }
        }
    }
}
