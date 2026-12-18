<?php

declare(strict_types=1);

namespace Thallo\Core\Content\Blocks\Theme;

use Thallo\Contracts\ThemeBlocks\RepairResult;
use Thallo\Contracts\ThemeBlocks\ThemeBlockRepairs;

/**
 * The repair where it cannot be had: no render pack, or a service it needs cannot be built here (a fresh install
 * without an encryption key). It does nothing, so the block list, a new workspace and provision go on.
 */
final class NoThemeBlockRepairs implements ThemeBlockRepairs
{
    public function __construct(private readonly string $why = '')
    {
    }

    public function run(bool $restoreDeleted = false, bool $dryRun = false): RepairResult
    {
        return new RepairResult('', 'failed', error: $this->why());
    }

    public function forWorkspace(string $workspace): RepairResult
    {
        return new RepairResult('', 'unchanged');
    }

    public function everywhere(?string $theme = null, bool $restoreDeleted = false, bool $dryRun = false): array
    {
        return [];
    }

    public function ifChanged(): RepairResult
    {
        return new RepairResult('', 'unchanged');
    }

    public function conflicts(): array
    {
        return [];
    }

    public function last(): ?RepairResult
    {
        return null;
    }

    public function statusEverywhere(): array
    {
        return [];
    }

    private function why(): string
    {
        return $this->why !== '' ? $this->why : "A theme's blocks cannot be repaired here.";
    }
}
