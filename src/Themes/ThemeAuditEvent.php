<?php

declare(strict_types=1);

namespace Thallo\Core\Themes;

use Glueful\Events\Contracts\BaseEvent;
use Glueful\Extensions\Audit\Contracts\AuditableEvent;
use Glueful\Extensions\Audit\Contracts\AuditableEventDefaults;
use Thallo\Contracts\Themes\ThemeFilesChanged;

/** The audit log's row for a change of the site's themes. The Audit extension records it by itself. */
final class ThemeAuditEvent extends BaseEvent implements AuditableEvent
{
    use AuditableEventDefaults;

    public function __construct(private readonly ThemeFilesChanged $change)
    {
        parent::__construct();
    }

    public function auditAction(): string
    {
        return 'theme.' . $this->change->action;
    }

    public function auditCategory(): string
    {
        return 'themes';
    }

    /** @return array{type:string,label:string} a theme has a name and no uuid */
    public function auditTarget(): array
    {
        return ['type' => 'theme', 'label' => $this->change->theme];
    }

    /** @return array{uuid?:string} */
    public function auditActor(): array
    {
        return $this->change->userUuid === null ? [] : ['uuid' => $this->change->userUuid];
    }

    /** @return array<string,mixed> */
    public function auditMetadata(): array
    {
        return array_filter([
            'copy_of' => $this->change->source,
            // Of a single site there is no uuid to name.
            'live_at_once' => $this->change->action === 'deleted' ? null : $this->change->liveOn !== [],
            'live_on' => array_values(array_filter($this->change->liveOn)),
            'from' => $this->change->userUuid === null ? 'cli' : null,
        ], static fn (mixed $value): bool => $value !== null && $value !== []);
    }
}
