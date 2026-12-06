<?php

declare(strict_types=1);

namespace Thallo\Core\Http\DTOs\Responses;

/**
 * Documentation-only: the workspace a webhook subscription is bound to. Never constructed.
 */
final class WebhookWorkspaceData
{
    /** Workspace uuid (the binding id). */
    public string $uuid = '';

    /** Workspace name, or null when the workspace no longer exists. */
    public ?string $name = null;

    /** `active`, `inactive`, or `deleted`. */
    public string $status = 'active';
}
