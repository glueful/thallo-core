<?php

declare(strict_types=1);

namespace Thallo\Core\Content\Blocks\Theme;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Cache\CacheStore;
use Glueful\Database\Connection;
use Glueful\Extensions\Contracts\Tenancy\TenantContextRunner;
use Thallo\Contracts\ThemeBlocks\BlockConflict;
use Thallo\Contracts\ThemeBlocks\BlocksChangedMeanwhile;
use Thallo\Contracts\ThemeBlocks\RepairResult;
use Thallo\Contracts\ThemeBlocks\ThemeBlockRepairs;
use Thallo\Contracts\ThemeBlocks\ThemeBlocksOfChoice;
use Thallo\Contracts\ThemeBlocks\ThemeChoicePlan;
use Thallo\Contracts\Themes\ThemeActivationCheck;
use Thallo\Contracts\Themes\ThemeChangeBusy;
use Thallo\Contracts\Themes\ThemeChangeLock;
use Thallo\Contracts\Themes\ThemeChangeLockUnavailable;
use Thallo\Contracts\Themes\UndrawnBlocks;
use Thallo\Core\Content\Blocks\BlockTypeRepository;
use Thallo\Core\Content\Blocks\Migration\BlockMigrationRepository;
use Thallo\Core\Settings\SettingsStore;
use Thallo\Tenancy\Cache\TenantCacheSegment;

/**
 * Compares the live theme's block definitions with the records and adds what is missing, by the rules of a save
 * (spec "Repair, and themes that go live without a confirmation"). What it did last is kept in the workspace's
 * cache, as `theme, digest, applied_at, conflicts`; the tables stay the truth, and every run reads them again.
 */
final class ThemeBlockRepair implements ThemeBlockRepairs
{
    private const KEY = 'thallo:theme-block-repair';
    private const SURFACE = 'theme blocks';
    private const TTL = 7 * 86400;
    public const SOLVE = 'Change or delete this block in Settings › Block types, or choose another theme on the '
        . 'Appearance page.';

    public function __construct(
        private readonly ApplicationContext $context,
        private readonly SettingsStore $settings,
        private readonly ThemeActivationCheck $activation,
        private readonly ThemeBlocksOfChoice $choices,
        private readonly ThemeChangeLock $lock,
        private readonly Connection $db,
        private readonly BlockTypeRepository $types,
        private readonly BlockMigrationRepository $migrations,
        private readonly TenantCacheSegment $segments,
        private readonly CacheStore $cache,
        private readonly UndrawnBlocks $workspaces,
        private readonly ?TenantContextRunner $runner = null,
    ) {
    }

    public function run(bool $restoreDeleted = false, bool $dryRun = false): RepairResult
    {
        $theme = '';
        try {
            $theme = $this->activation->inEffect((string) ($this->settings->get('theme') ?? ''));
            return $this->repair($theme, $this->choices->digest($theme), $restoreDeleted, $dryRun);
        } catch (\Throwable $e) {
            return new RepairResult($theme, 'failed', error: $e->getMessage());
        }
    }

    public function ifChanged(bool $againAfterConflict = true): RepairResult
    {
        $theme = '';
        try {
            $theme = $this->activation->inEffect((string) ($this->settings->get('theme') ?? ''));
            $digest = $this->choices->digest($theme);
            $last = $this->cache->get($this->key());
            if (
                is_array($last) && ($last['theme'] ?? null) === $theme && ($last['digest'] ?? null) === $digest
                && (($last['conflicts'] ?? null) === [] || !$againAfterConflict)
            ) {
                return new RepairResult($theme, 'unchanged');
            }
            return $this->repair($theme, $digest, false, false);
        } catch (\Throwable $e) {
            return new RepairResult($theme, 'failed', error: $e->getMessage());
        }
    }

    public function forWorkspace(string $workspace): RepairResult
    {
        try {
            return $this->within($workspace, function (): RepairResult {
                $this->settings->clearCache();
                try {
                    return $this->run();
                } finally {
                    $this->settings->clearCache();
                }
            });
        } catch (\Throwable $e) {
            return new RepairResult('', 'failed', error: $e->getMessage());
        }
    }

    public function everywhere(?string $theme = null, bool $restoreDeleted = false, bool $dryRun = false): array
    {
        try {
            $workspaces = $this->workspaces->workspaces();
        } catch (\Throwable $e) {
            return ['' => new RepairResult('', 'failed', error: $e->getMessage())];
        }
        $results = [];
        foreach ($workspaces as $workspace) {
            if (!$workspace['active']) {
                continue; // it is repaired when it is active again
            }
            $uuid = $workspace['uuid'];
            try {
                $result = $this->within($uuid, function () use ($theme, $restoreDeleted, $dryRun): ?RepairResult {
                    $this->settings->clearCache();
                    try {
                        $current = $this->activation->inEffect((string) ($this->settings->get('theme') ?? ''));
                        if ($theme !== null && strtolower($current) !== strtolower($theme)) {
                            return null;
                        }
                        return $this->run($restoreDeleted, $dryRun);
                    } finally {
                        $this->settings->clearCache();
                    }
                });
            } catch (\Throwable $e) {
                $result = new RepairResult('', 'failed', error: $e->getMessage());
            }
            if ($result !== null) {
                $results[$uuid] = $result;
            }
        }
        return $results;
    }

    public function conflicts(): array
    {
        try {
            $last = $this->cache->get($this->key());
        } catch (\Throwable) {
            return [];
        }
        return is_array($last) && is_array($last['conflicts'] ?? null) ? $last['conflicts'] : [];
    }

    public function conflictsEverywhere(): array
    {
        $found = [];
        foreach ($this->workspaces->workspaces() as $workspace) {
            if (!$workspace['active']) {
                continue;
            }
            $uuid = $workspace['uuid'];
            $prefix = $uuid === '' ? '' : $this->segments->segmentFor($uuid, self::SURFACE);
            $last = $this->cache->get($prefix . self::KEY);
            if (is_array($last) && ($last['conflicts'] ?? []) !== []) {
                $found[$uuid === '' ? 'This site' : $workspace['name']] = $last['conflicts'];
            }
        }
        return $found;
    }

    private function key(): string
    {
        return $this->segments->segment($this->context, self::SURFACE) . self::KEY;
    }

    private function within(string $uuid, \Closure $work): mixed
    {
        if ($uuid === '') {
            return $work();
        }
        if ($this->runner === null) {
            throw new \RuntimeException("Workspace {$uuid} cannot be reached from here.");
        }
        return $this->runner->runAsTenant($uuid, $work);
    }

    private function repair(string $theme, string $digest, bool $restoreDeleted, bool $dryRun): RepairResult
    {
        try {
            return $this->lock->shared(function () use ($theme, $digest, $restoreDeleted, $dryRun): RepairResult {
                for ($try = 1;; $try++) {
                    try {
                        return $this->underLock($theme, $digest, $restoreDeleted, $dryRun);
                    } catch (BlocksChangedMeanwhile $e) {
                        if ($try >= 2) {
                            throw $e;
                        }
                    }
                }
            });
        } catch (ThemeChangeBusy | ThemeChangeLockUnavailable) {
            return new RepairResult($theme, 'busy'); // somebody is changing the themes: the next run sees it
        }
    }

    private function underLock(string $theme, string $digest, bool $restoreDeleted, bool $dryRun): RepairResult
    {
        $plan = $this->choices->concerns($theme)
            ? $this->choices->plan($theme, $restoreDeleted)
            : new ThemeChoicePlan($theme);
        if ($plan->result === null || $plan->parts === null) {
            if (!$dryRun) {
                $this->remember($theme, $digest, []);
            }
            return new RepairResult($theme);
        }
        foreach (array_keys($plan->parts->blocks) as $slug) {
            $row = $this->types->findBySlug((string) $slug);
            if ($row !== null && $this->migrations->activeForType((string) $row['uuid']) !== null) {
                return new RepairResult($theme, waiting: true);
            }
        }
        $conflicts = array_map(self::conflict(...), $plan->result['conflicts']);
        $added = $changed = [];
        foreach ($plan->result['plans'] as $block) {
            $slug = $block->stored->slug;
            if ($this->types->findBySlug($slug) === null) {
                $added[] = $slug;
            } elseif ($block->changes) {
                $changed[] = $slug;
            }
        }
        if ($conflicts !== []) {
            if (!$dryRun) {
                $this->remember($theme, $digest, $conflicts);
            }
            return new RepairResult($theme, conflicts: $conflicts);
        }
        if ($dryRun) {
            return new RepairResult($theme, added: $added, changed: $changed);
        }
        if ($plan->result['needsWrite']) {
            $this->db->transaction(fn () => $this->choices->write($plan));
            $this->types->resetSchemaMemo();
        }
        $this->remember($theme, $digest, []);
        return new RepairResult($theme, added: $added, changed: $changed);
    }

    /** @param list<array{block:string,with:string,why:string,solve:string}> $conflicts */
    private function remember(string $theme, string $digest, array $conflicts): void
    {
        $this->cache->set($this->key(), [
            'theme' => $theme,
            'digest' => $digest,
            'applied_at' => gmdate('Y-m-d H:i:s'),
            'conflicts' => $conflicts,
        ], self::TTL);
    }

    /** @return array{block:string,with:string,why:string,solve:string} */
    private static function conflict(BlockConflict $conflict): array
    {
        $with = $conflict->field === null
            ? "This site's {$conflict->block} block"
            : "The field {$conflict->field} of this site's {$conflict->block} block";
        return ['block' => $conflict->block, 'with' => $with, 'why' => $conflict->why, 'solve' => self::SOLVE];
    }
}
