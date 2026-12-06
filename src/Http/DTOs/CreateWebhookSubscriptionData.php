<?php

declare(strict_types=1);

namespace Thallo\Core\Http\DTOs;

/**
 * Documentation-only request body for
 * {@see \Thallo\Core\Http\Controllers\WebhookAdminController::createSubscription()}, which reads
 * the request itself: never hydrated, only reflected for the OpenAPI document.
 */
final class CreateWebhookSubscriptionData
{
    /** Endpoint URL to deliver events to (HTTPS required when api.webhooks.require_https is on). */
    public string $url = '';

    /**
     * Events to subscribe to. Supports exact names, `*` (all), and `prefix.*` wildcards.
     *
     * @var list<string>
     */
    public array $events = [];

    /**
     * Optional arbitrary metadata stored with the subscription.
     *
     * @var array<string,mixed>|null
     */
    public ?array $metadata = null;

    /**
     * Optional workspace: the subscription then receives only events raised in it. Needs
     * `tenancy.manage` and an active workspace; can never be changed. Omit for all workspaces.
     */
    public ?string $workspace_uuid = null;
}
