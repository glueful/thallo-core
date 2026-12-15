<?php

declare(strict_types=1);

namespace Thallo\Core\Setup\Doctor;

use Glueful\Database\Connection;
use Thallo\Contracts\ThemeBlocks\BlockRegistry;
use Thallo\Core\Content\Blocks\Theme\ThemeBlockRepository;
use Thallo\Contracts\Themes\UndrawnBlocks;
use Thallo\Contracts\Themes\WorkspaceOutOfReach;
use Thallo\Core\Content\Blocks\BlockTypeRepository;
use Thallo\Core\Content\Blocks\Loss\BlockPlaceSearch;
use Thallo\Core\Content\Blocks\Loss\LossWorkspaces;
use Thallo\Core\Content\Blocks\Loss\SearchState;

/**
 * Blocks that visitors should see and the theme has no template for: pages, scheduled drafts, layouts, the header and
 * the footer hold them, and visitors get nothing in their place. A choice of theme asks before it comes to that; a
 * template deleted in the Theme editor, an extension switched off and a RENDER_THEME that changed do not.
 *
 * A block type that was deleted can still be in the content. So the database is asked first which blocks there are,
 * and only where the theme cannot show one of them is the content searched.
 *
 * It is about content, so it never fails the command ({@see Check::warnOfContent()}).
 */
final class UndrawnBlocksCheck
{
    private const NAME = 'undrawn-blocks';

    public function __construct(
        private readonly Connection $db,
        private readonly UndrawnBlocks $undrawn,
        private readonly BlockPlaceSearch $places,
        private readonly BlockTypeRepository $blockTypes,
        private readonly LossWorkspaces $workspaces,
        private readonly ?BlockRegistry $registry = null,
    ) {
    }

    /** @param float $seconds for all the workspaces together; what is not done by then is said */
    public function run(float $seconds = 10.0): Check
    {
        $until = microtime(true) + $seconds;
        // During an upgrade the published-block check can run before migration 052.
        $checkClashes = $this->registry !== null && $this->db->getSchemaBuilder()->hasTable('theme_blocks');
        $clashes = [];
        $found = $maybe = $unread = $inactive = $late = [];
        $isAll = true;
        $hasLooked = false;
        foreach ($this->undrawn->workspaces() as ['uuid' => $uuid, 'name' => $name, 'active' => $isActive]) {
            if (!$isActive) {
                $inactive[] = $name; // its content cannot be read
                continue;
            }
            if ($hasLooked && microtime(true) >= $until) {
                $late[] = $name;
                continue;
            }
            try {
                [$looked, $taken] = $this->workspaces->in($uuid, function () use ($uuid, $until, $checkClashes): array {
                    $owned = $checkClashes ? (new ThemeBlockRepository($this->db))->introduced() : [];
                    $taken = $owned === [] ? [] : array_intersect($owned, $this->registry?->reservedSlugs() ?? []);
                    return [$this->look($uuid, $until), $taken];
                });
                if ($taken !== []) {
                    $clashes[] = ($uuid === '' ? '' : "{$name}: ") . implode(', ', $taken);
                }
            } catch (WorkspaceOutOfReach) {
                $inactive[] = $name;
                continue;
            }
            $hasLooked = true;
            if ($looked === null) {
                $unread[] = $uuid === '' ? 'this site' : $name;
                continue;
            }
            $of = $uuid === '' ? '' : "{$name}: ";
            $isAll = $isAll && $looked['isAll'];
            if ($looked['places'] !== '') {
                $found[] = $of . $looked['places'];
            }
            if ($looked['maybe'] !== []) {
                $maybe[] = $of . implode(', ', $looked['maybe']);
            }
        }

        $notes = [];
        if ($clashes !== []) {
            $notes[] = 'An extension declares these theme blocks too: ' . implode('; ', $clashes)
                . '. The site kept the theme definitions.';
        }
        if ($found !== []) {
            $notes[] = 'Published blocks the theme cannot show: ' . implode('; ', $found) . '.';
        }
        if ($maybe !== []) {
            $notes[] = 'Blocks the theme cannot show that may be in published content: ' . implode('; ', $maybe) . '.';
        }
        if ($unread !== []) {
            $notes[] = 'The doctor could not tell which blocks the theme shows, because the theme cannot be read: '
                . implode(', ', $unread) . '.';
        }
        $isWarning = $notes !== [];
        if (!$isWarning) {
            $notes[] = $isAll && $late === []
                ? 'The theme shows every published block.'
                : 'No published block was found that the theme cannot show.';
        }
        if (!$isAll || $late !== []) {
            $notes[] = sprintf('There may be more: not all content was looked at in %g seconds.', $seconds)
                . ($late === [] ? '' : ' Not reached: ' . implode(', ', $late) . '.');
        }
        if ($inactive !== []) {
            $notes[] = 'Not looked at, because suspended or in the trash: ' . implode(', ', $inactive) . '.';
        }
        if ($found !== [] || $maybe !== []) {
            $notes[] = 'Visitors see nothing in their place. Switch the extension that has them on again, put back a'
                . ' template deleted in the Theme editor, or choose a theme that shows them. In the editor each is a'
                . ' labelled box.';
        }
        if (!$isWarning) {
            return Check::ok(self::NAME, implode(' ', $notes));
        }
        $notes[] = 'This is about content and never fails the command, not even with --strict.';
        return Check::warnOfContent(self::NAME, implode(' ', $notes));
    }

    /**
     * @return ?array{places: string, maybe: list<string>, isAll: bool} how many places and the blocks in them, ''
     *         for none; the blocks that the database says are there, where the time ended before their place was
     *         found; and whether that is all. Null where it cannot be told what the theme shows
     */
    private function look(string $workspace, float $until): ?array
    {
        $labels = array_column($this->blockTypes->all(), 'label', 'slug');
        // Half of the time at most: what it does not tell by then can still be searched for, of the types there are.
        [$there, $isToldAll] = $this->typesThere(($until - microtime(true)) / 2);
        $undrawn = $this->undrawn->among($workspace, $isToldAll
            ? $there
            : array_values(array_unique([...$there, ...array_map('strval', array_keys($labels))])));
        if ($undrawn === null) {
            return null;
        }
        if ($undrawn === []) {
            return ['places' => '', 'maybe' => [], 'isAll' => $isToldAll];
        }
        $state = $this->places->goThroughSeen(SearchState::for($undrawn), max(0.0, $until - microtime(true)));
        $places = $state->places();
        $count = count($places);
        $blocks = array_values(array_unique(array_merge(...array_values(array_column($places, 'blocks')))));
        $scheduled = count(array_filter(array_column($places, 'scheduled_for')));
        return [
            'places' => $count === 0 ? '' : $count . ($count === 1 ? ' place (' : ' places (')
                . implode(', ', self::named($blocks, $labels)) . ')'
                . ($scheduled === 0 ? '' : ", {$scheduled} of them " . ($scheduled === 1
                    ? 'a scheduled draft'
                    : 'scheduled drafts')),
            'maybe' => $state->complete
                ? []
                : self::named(array_diff(array_intersect($undrawn, $there), $blocks), $labels),
            'isAll' => $isToldAll && $state->complete,
        ];
    }

    /**
     * @param array<string> $slugs
     * @param array<string,mixed> $labels of the block types there are
     * @return list<string> sorted, those whose type is gone at the end
     */
    private static function named(array $slugs, array $labels): array
    {
        $known = $gone = [];
        foreach ($slugs as $slug) {
            isset($labels[$slug]) ? $known[] = (string) $labels[$slug] : $gone[] = "{$slug} (deleted block type)";
        }
        sort($known);
        sort($gone);
        return [...$known, ...$gone];
    }

    /** @return array{list<string>, bool} the blocks in what visitors see, and whether the time was enough for all */
    private function typesThere(float $seconds): array
    {
        $until = microtime(true) + $seconds;
        $slugs = [];
        try {
            $this->db->transaction(function () use ($until, &$slugs): void {
                foreach (BlockPlaceSearch::SEEN as $source) {
                    $left = max(1, (int) (($until - microtime(true)) * 1000));
                    $this->db->getPDO()->exec("SET LOCAL statement_timeout = {$left}");
                    $slugs = [...$slugs, ...$this->places->typesSeenIn($source)];
                }
            });
            $isAll = true;
        } catch (\PDOException $e) {
            $isAll = ($e->errorInfo[0] ?? null) === '57014' ? false : throw $e;
        }
        return [array_values(array_unique($slugs)), $isAll];
    }
}
