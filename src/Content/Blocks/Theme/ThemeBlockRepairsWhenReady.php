<?php

declare(strict_types=1);

namespace Thallo\Core\Content\Blocks\Theme;

use Thallo\Contracts\ThemeBlocks\RepairResult;
use Thallo\Contracts\ThemeBlocks\ThemeBlockRepairs;

/**
 * The repair, built when it is first asked for and tried again until it can be. The console commands hold one from
 * their start, and on a fresh install provision writes the encryption key it needs only after that.
 */
final class ThemeBlockRepairsWhenReady implements ThemeBlockRepairs
{
    private ?ThemeBlockRepairs $built = null;

    /** @param \Closure(): ThemeBlockRepairs $build */
    public function __construct(private readonly \Closure $build)
    {
    }

    public function run(bool $restoreDeleted = false, bool $dryRun = false): RepairResult
    {
        return $this->repairs()->run($restoreDeleted, $dryRun);
    }

    public function forWorkspace(string $workspace): RepairResult
    {
        return $this->repairs()->forWorkspace($workspace);
    }

    public function everywhere(?string $theme = null, bool $restoreDeleted = false, bool $dryRun = false): array
    {
        return $this->repairs()->everywhere($theme, $restoreDeleted, $dryRun);
    }

    public function everywhereIfChanged(): array
    {
        return $this->repairs()->everywhereIfChanged();
    }

    public function ifChanged(): RepairResult
    {
        return $this->repairs()->ifChanged();
    }

    public function conflicts(): array
    {
        return $this->repairs()->conflicts();
    }

    public function last(): ?RepairResult
    {
        return $this->repairs()->last();
    }

    public function statusEverywhere(): array
    {
        return $this->repairs()->statusEverywhere();
    }

    private function repairs(): ThemeBlockRepairs
    {
        if ($this->built !== null) {
            return $this->built;
        }
        try {
            return $this->built = ($this->build)();
        } catch (\Throwable $e) {
            return new NoThemeBlockRepairs("A theme's blocks cannot be repaired here: " . $e->getMessage());
        }
    }
}
