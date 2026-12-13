<?php

declare(strict_types=1);

namespace Thallo\Core\Themes;

use Glueful\Events\EventService;
use Thallo\Contracts\Themes\ThemeFilesChanged;

/**
 * Bridges a change of the site's themes to the audit log: the render pack knows nothing of
 * `glueful/audit` ({@see \Thallo\Core\Collections\Audit\CollectionAuditListener} does it for collections).
 */
final class ThemeAuditListener
{
    public function __construct(private readonly EventService $events)
    {
    }

    public function __invoke(ThemeFilesChanged $event): void
    {
        $this->events->dispatch(new ThemeAuditEvent($event));
    }
}
