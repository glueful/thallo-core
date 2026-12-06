<?php

declare(strict_types=1);

namespace Thallo\Core\Http\DTOs\Responses;

use Glueful\Api\Webhooks\DTOs\Responses\PaginationData;

/**
 * Documentation-only list envelope for
 * {@see \Thallo\Core\Http\Controllers\WebhookAdminController::listSubscriptions()}. Never
 * constructed.
 */
final class WebhookSubscriptionWorkspaceListData
{
    /** @var list<WebhookSubscriptionWorkspaceData> */
    public array $subscriptions = [];

    public ?PaginationData $pagination = null;
}
