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
    private const RETRY = 60;
    /** The schedule trusts a settled record this long; then it looks at the tables again. */
    private const RECHECK = 3600;
    public const SOLVE = 'Change or delete this block in Settings › Block types, or choose another theme on the '
        . 'Appearance page.';
    public const SOLVE_THEME = "Ask the theme's maker for a version that fixes this, or choose another theme on the "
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
        return $this->attempt(null, $restoreDeleted, $dryRun);
    }

    public function ifChanged(): RepairResult
    {
        return $this->changedSince(null);
    }

    /** @param ?int $maxAge seconds a settled record is trusted; null = until something changes */
    private function changedSince(?int $maxAge): RepairResult
    {
        $theme = '';
        try {
            $theme = $this->inEffect();
            $last = $this->cache->get($this->key());
            if (
                is_array($last) && ($last['theme'] ?? null) === $theme
                && ($last['digest'] ?? null) === $this->choices->digest($theme)
                && self::settled($last)
                && ($maxAge === null || time() - (int) ($last['looked_at'] ?? 0) < $maxAge)
            ) {
                return new RepairResult($theme, 'unchanged');
            }
        } catch (\Throwable $e) {
            return new RepairResult($theme, 'failed', error: $e->getMessage());
        }
        return $this->attempt(null, false, false);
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

    public function everywhereIfChanged(): array
    {
        return $this->eachActive(fn (): RepairResult => $this->changedSince(self::RECHECK));
    }

    public function everywhere(?string $theme = null, bool $restoreDeleted = false, bool $dryRun = false): array
    {
        return $this->eachActive(
            fn (): ?RepairResult => $theme !== null && strtolower($this->inEffect()) !== strtolower($theme)
                ? null
                : $this->attempt($theme, $restoreDeleted, $dryRun),
        );
    }

    /**
     * @param \Closure(): ?RepairResult $work in each active workspace, with its settings read afresh
     * @return array<string,RepairResult>
     */
    private function eachActive(\Closure $work): array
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
                $result = $this->within($uuid, function () use ($work): ?RepairResult {
                    $this->settings->clearCache();
                    try {
                        return $work();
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
        if (!is_array($last) || !is_array($last['conflicts'] ?? null) || $last['conflicts'] === []) {
            return [];
        }
        try {
            // Another theme chosen since solves it: no repair needed to say so.
            $theme = strtolower((string) ($last['theme'] ?? ''));
            return $theme === strtolower($this->inEffect()) ? $last['conflicts'] : [];
        } catch (\Throwable) {
            return $last['conflicts'];
        }
    }

    public function last(): ?RepairResult
    {
        try {
            $last = $this->cache->get($this->key());
        } catch (\Throwable) {
            return null;
        }
        return is_array($last) ? self::fromRecord($last) : null;
    }

    public function statusEverywhere(): array
    {
        try {
            $workspaces = $this->workspaces->workspaces();
        } catch (\Throwable $e) {
            return ['This site' => new RepairResult('', 'failed', error: $e->getMessage())];
        }
        $found = [];
        foreach ($workspaces as $workspace) {
            if (!$workspace['active']) {
                continue;
            }
            $uuid = $workspace['uuid'];
            $label = $uuid === '' ? 'This site' : (string) $workspace['name'];
            if (isset($found[$label])) {
                $label .= $uuid === '' ? ' (' . (count($found) + 1) . ')' : " ({$uuid})";
            }
            try {
                $found[$label] = $this->within($uuid, function (): RepairResult {
                    $this->settings->clearCache();
                    try {
                        $last = $this->cache->get($this->key());
                        // Nothing remembered (a flushed cache, a long quiet): ask what a repair would do now.
                        return is_array($last) ? self::fromRecord($last) : $this->attempt(null, false, true);
                    } finally {
                        $this->settings->clearCache();
                    }
                });
            } catch (\Throwable $e) {
                $found[$label] = new RepairResult('', 'failed', error: $e->getMessage());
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

    private function inEffect(): string
    {
        return $this->activation->inEffect((string) ($this->settings->get('theme') ?? ''));
    }

    /** @param ?string $only the theme the caller asked about; another in effect by the time it has the lock: none */
    private function attempt(?string $only, bool $restoreDeleted, bool $dryRun): RepairResult
    {
        $theme = '';
        $digest = '';
        try {
            // As it stands now, for what is remembered if the lock is not had; read again under it.
            $theme = $this->inEffect();
            $digest = $this->choices->digest($theme);
            return $this->lock->shared(
                function () use ($only, $restoreDeleted, $dryRun, &$theme, &$digest): RepairResult {
                    // What was read before the wait may have changed: a save may have finished meanwhile.
                    $this->settings->clearCache();
                    $theme = $this->inEffect();
                    if ($only !== null && strtolower($theme) !== strtolower($only)) {
                        return new RepairResult($theme, 'unchanged');
                    }
                    $digest = $this->choices->digest($theme);
                    for ($try = 1;; $try++) {
                        try {
                            return $this->underLock($theme, $digest, $restoreDeleted, $dryRun);
                        } catch (BlocksChangedMeanwhile $e) {
                            if ($try >= 2) {
                                throw $e;
                            }
                        }
                    }
                },
            );
        } catch (ThemeChangeBusy) {
            // Somebody is changing the themes: the next run sees it.
            return $this->remembered(new RepairResult($theme, 'busy'), $digest, $dryRun);
        } catch (ThemeChangeLockUnavailable $e) {
            // Not somebody else's change: on a host that never gives a second connection it never repairs.
            return $this->remembered(new RepairResult($theme, 'failed', error: $e->getMessage()), $digest, $dryRun);
        } catch (\Throwable $e) {
            return $this->remembered(new RepairResult($theme, 'failed', error: $e->getMessage()), $digest, $dryRun);
        }
    }

    private function underLock(string $theme, string $digest, bool $restoreDeleted, bool $dryRun): RepairResult
    {
        $plan = $this->choices->concerns($theme)
            ? $this->choices->plan($theme, $restoreDeleted)
            : new ThemeChoicePlan($theme);
        if ($plan->result === null || $plan->parts === null) {
            return $this->remembered(new RepairResult($theme), $digest, $dryRun);
        }
        foreach (array_keys($plan->parts->blocks) as $slug) {
            $row = $this->types->findBySlug((string) $slug);
            if ($row !== null && $this->migrations->activeForType((string) $row['uuid']) !== null) {
                return $this->remembered(new RepairResult($theme, waiting: true), $digest, $dryRun);
            }
        }
        $conflicts = array_map(self::describe(...), $plan->result['conflicts']);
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
            return $this->remembered(new RepairResult($theme, conflicts: $conflicts), $digest, $dryRun);
        }
        if ($dryRun) {
            return new RepairResult($theme, added: $added, changed: $changed);
        }
        if ($plan->result['needsWrite']) {
            $this->db->transaction(fn () => $this->choices->write($plan));
            $this->types->resetSchemaMemo();
        }
        return $this->remembered(new RepairResult($theme, added: $added, changed: $changed), $digest, false);
    }

    /**
     * Kept for the cheap path, the warning and the doctor; a dry run keeps nothing. What could not finish (busy,
     * failed, waiting) is tried again after RETRY, so a page does not pay for it every time.
     */
    private function remembered(RepairResult $result, string $digest, bool $dryRun): RepairResult
    {
        if ($dryRun) {
            return $result;
        }
        try {
            $conflicts = $result->conflicts;
            if ($result->skipped !== null) {
                // A look that could not finish learned nothing: what the last one found for this theme stays.
                $last = $this->cache->get($this->key());
                if (is_array($last) && ($last['theme'] ?? null) === $result->theme) {
                    $conflicts = is_array($last['conflicts'] ?? null) ? $last['conflicts'] : [];
                }
            }
            $this->cache->set($this->key(), [
                'theme' => $result->theme,
                'digest' => $digest,
                'applied_at' => gmdate('Y-m-d H:i:s'),
                'looked_at' => time(),
                'retry_at' => $result->skipped !== null || $result->waiting ? time() + self::RETRY : null,
                'skipped' => $result->skipped,
                'waiting' => $result->waiting,
                'error' => $result->error,
                'conflicts' => $conflicts,
            ], self::TTL);
        } catch (\Throwable) {
            // The cache is a convenience: the next run plans again.
        }
        return $result;
    }

    /** @param array<string,mixed> $last */
    private static function settled(array $last): bool
    {
        $retryAt = $last['retry_at'] ?? null;
        if ($retryAt !== null) {
            return time() < (int) $retryAt;
        }
        return ($last['conflicts'] ?? []) === []; // with a conflict, the block list looks again, where it is solved
    }

    /** @param array<string,mixed> $last */
    private static function fromRecord(array $last): RepairResult
    {
        $skipped = $last['skipped'] ?? null;
        return new RepairResult(
            (string) ($last['theme'] ?? ''),
            is_string($skipped) ? $skipped : null,
            conflicts: is_array($last['conflicts'] ?? null) ? $last['conflicts'] : [],
            waiting: (bool) ($last['waiting'] ?? false),
            error: is_string($last['error'] ?? null) ? $last['error'] : null,
        );
    }

    /** @return array{block: string, with: string, why: string, solve: string, site: bool} as the banner shows it */
    public static function describe(BlockConflict $conflict): array
    {
        if (!$conflict->siteBlock) {
            // A block's slug, or the theme's file that could not be read.
            $with = preg_match('/\A[a-z][a-z0-9_-]*\z/', $conflict->block) === 1
                ? "The theme's {$conflict->block} block"
                : "The theme's {$conflict->block}";
            return [
                'block' => $conflict->block,
                'with' => $with,
                'why' => $conflict->why,
                'solve' => self::SOLVE_THEME,
                'site' => false,
            ];
        }
        $with = $conflict->field === null
            ? "This site's {$conflict->block} block"
            : "The field {$conflict->field} of this site's {$conflict->block} block";
        return [
            'block' => $conflict->block,
            'with' => $with,
            'why' => $conflict->why,
            'solve' => self::SOLVE,
            'site' => true,
        ];
    }
}
