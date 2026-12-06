<?php

declare(strict_types=1);

namespace Thallo\Core\Http\DTOs\Responses;

use Glueful\Api\Webhooks\DTOs\Responses\WebhookBindingData;

/**
 * Documentation-only: a webhook subscription as the admin lists it, with its workspace. Never
 * constructed.
 */
final class WebhookSubscriptionWorkspaceData
{
    public string $uuid = '';

    public string $url = '';

    /** @var list<string> */
    public array $events = [];

    public bool $is_active = true;

    /** @var array<string,mixed>|null */
    public ?array $metadata = null;

    /** The framework binding, or null for a subscription that receives every workspace's events. */
    public ?WebhookBindingData $binding = null;

    /** The bound workspace, for `tenant` bindings; null otherwise. */
    public ?WebhookWorkspaceData $workspace = null;

    public ?string $created_at = null;

    public ?string $updated_at = null;
}
