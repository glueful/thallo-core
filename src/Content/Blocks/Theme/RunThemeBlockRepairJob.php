<?php

declare(strict_types=1);

namespace Thallo\Core\Content\Blocks\Theme;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Queue\Job;
use Thallo\Contracts\ThemeBlocks\ThemeBlockRepairs;
use Thallo\Contracts\Themes\ThemeChangeLock;

/**
 * The recurring `theme_blocks` task ({@see ThemeBlocksScheduleStep}): settles a theme version that waits, then
 * repairs the theme blocks of every active workspace where something changed, and every hour regardless. It
 * never fails: what it could not do, the next run does.
 */
final class RunThemeBlockRepairJob extends Job
{
    private ?ThemeBlockRepairs $repairs = null;

    /** Tests only: the repairs to use instead of the container's. */
    public function useRepairs(ThemeBlockRepairs $repairs): self
    {
        $this->repairs = $repairs;
        return $this;
    }

    public function handle(): void
    {
        $context = $this->context;
        if (!$context instanceof ApplicationContext) {
            throw new \RuntimeException('RunThemeBlockRepairJob requires an ApplicationContext.');
        }
        $container = $context->getContainer();
        try {
            // Whoever holds the lock exclusively settles a waiting version first; nothing else is done under it.
            $container->get(ThemeChangeLock::class)->exclusive(static fn (): null => null);
        } catch (\Throwable) {
            // busy, unavailable, or not to be settled yet: the next run tries again
        }
        ($this->repairs ?? $container->get(ThemeBlockRepairs::class))->everywhereIfChanged();
    }
}
