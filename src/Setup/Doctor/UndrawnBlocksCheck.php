<?php

declare(strict_types=1);

namespace Thallo\Core\Setup\Doctor;

use Glueful\Database\Connection;
use Glueful\Database\QueryBuilder;
use Thallo\Contracts\Themes\UndrawnBlocks;
use Thallo\Contracts\Themes\WorkspaceOutOfReach;
use Thallo\Core\Content\Blocks\BlockTypeRepository;
use Thallo\Core\Content\Blocks\Loss\BlockPlaceSearch;
use Thallo\Core\Content\Blocks\Loss\LossWorkspaces;
use Thallo\Core\Content\Blocks\Loss\SearchState;
use Thallo\Core\Content\Blocks\Sources\LayoutsSource;
use Thallo\Core\Content\Blocks\Sources\PublishedEntriesSource;
use Thallo\Core\Content\Blocks\Sources\RegionsSource;

/**
 * Published blocks that the theme has no template for: pages, layouts, the header and the footer hold them, and
 * visitors get nothing in their place. A choice of theme asks before it comes to that; a template deleted in the
 * Theme editor, an extension switched off and a RENDER_THEME that changed do not.
 *
 * A block type that was deleted can still be in the content. So the database is asked first which blocks there are,
 * and only where the theme cannot show one of them is the content searched.
 */
final class UndrawnBlocksCheck
{
    private const NAME = 'undrawn-blocks';

    private const PUBLISHED = [PublishedEntriesSource::ID, LayoutsSource::ID, RegionsSource::ID];

    /** The type of whatever looks like a block, at any depth. */
    private const TYPES = '$.** ? (exists(@.type) && exists(@.data)).type';

    public function __construct(
        private readonly Connection $db,
        private readonly UndrawnBlocks $undrawn,
        private readonly BlockPlaceSearch $places,
        private readonly BlockTypeRepository $blockTypes,
        private readonly LossWorkspaces $workspaces,
    ) {
    }

    /** @param float $seconds for all the workspaces together; what is not done by then is said */
    public function run(float $seconds = 10.0): Check
    {
        $until = microtime(true) + $seconds;
        $found = $skipped = [];
        $isAll = true;
        $total = 0;
        $hasLooked = false;
        foreach ($this->undrawn->workspaces() as ['uuid' => $uuid, 'name' => $name, 'active' => $isActive]) {
            if (!$isActive) {
                $skipped[] = $name; // its content cannot be read
                continue;
            }
            if ($hasLooked && microtime(true) >= $until) {
                $isAll = false;
                continue;
            }
            try {
                $looked = $this->workspaces->in($uuid, fn (): array => $this->look($uuid, $until));
            } catch (WorkspaceOutOfReach) {
                $skipped[] = $name;
                continue;
            }
            [$places, $labels, $isComplete] = $looked;
            $hasLooked = true;
            $isAll = $isAll && $isComplete;
            $total += $places;
            if ($places > 0) {
                $found[] = ($uuid === '' ? '' : "{$name}: ") . $places . ($places === 1 ? ' place (' : ' places (')
                    . implode(', ', $labels) . ')';
            }
        }
        $notes = ($isAll ? '' : sprintf(' There may be more: not all content was looked at in %g seconds.', $seconds))
            . ($skipped === [] ? '' : ' Not looked at, because suspended or in the trash: '
                . implode(', ', $skipped) . '.');
        if ($total === 0) {
            return Check::ok(self::NAME, $isAll
                ? 'The theme shows every published block.' . $notes
                : 'No published block was found that the theme cannot show.' . $notes);
        }
        return Check::warn(self::NAME, 'Published blocks the theme cannot show: ' . implode('; ', $found) . '.'
            . $notes . ' Visitors see nothing in their place. Switch the extension that has them on again, put back a'
            . ' template deleted in the Theme editor, or choose a theme that shows them. In the editor each is a'
            . ' labelled box, to change or delete it by.');
    }

    /** @return array{int, list<string>, bool} how many places, the labels of the blocks, and whether that is all */
    private function look(string $workspace, float $until): array
    {
        $labels = array_column($this->blockTypes->all(), 'label', 'slug');
        // Half of the time at most: without an answer the block types there are can still be searched for.
        $there = $this->published(($until - microtime(true)) / 2);
        $slugs = $this->undrawn->among($workspace, $there ?? array_map('strval', array_keys($labels)));
        if ($slugs === []) {
            return [0, [], $there !== null];
        }
        $state = $this->places->go(SearchState::for($slugs), max(0.0, $until - microtime(true)));
        $places = array_filter(
            $state->places,
            static fn (array $place): bool => in_array($place['source'], self::PUBLISHED, true),
        );
        $known = $gone = [];
        foreach (array_unique(array_merge(...array_values(array_column($places, 'blocks')))) as $slug) {
            isset($labels[$slug]) ? $known[] = (string) $labels[$slug] : $gone[] = "{$slug} (deleted block type)";
        }
        sort($known);
        sort($gone);
        return [count($places), [...$known, ...$gone], $there !== null && $state->complete];
    }

    /** @return list<string>|null the blocks in published content, and maybe what only looks like one; null = too slow */
    private function published(float $seconds): ?array
    {
        $until = microtime(true) + $seconds;
        try {
            return $this->db->transaction(function () use ($until): array {
                $slugs = [];
                foreach ($this->documents() as [$query, $column]) {
                    $left = max(1, (int) (($until - microtime(true)) * 1000));
                    $this->db->getPDO()->exec("SET LOCAL statement_timeout = {$left}");
                    $slugs = [...$slugs, ...self::types($query, $column)];
                }
                return array_values(array_unique($slugs));
            });
        } catch (\PDOException $e) {
            return ($e->errorInfo[0] ?? null) === '57014' ? null : throw $e;
        }
    }

    /** @return list<array{QueryBuilder, string}> with the column the blocks are in */
    private function documents(): array
    {
        return [
            [$this->db->table('entry_publications as p')
                ->join('entries as e', 'e.uuid', '=', 'p.entry_uuid')
                ->join('entry_versions as v', 'v.uuid', '=', 'p.version_uuid')
                ->where('e.status', '!=', 'deleted'), 'v.fields'],
            [$this->db->table('layouts as l')->whereNotNull('l.blocks'), 'l.blocks'],
            [$this->db->table('regions as r'), 'r.blocks'],
        ];
    }

    /** @return list<string> */
    private static function types(QueryBuilder $documents, string $column): array
    {
        $rows = $documents
            ->selectRaw("jsonb_path_query({$column}::jsonb, ?::jsonpath) #>> '{}' AS slug", [self::TYPES])
            ->distinct()
            ->get();
        return array_map('strval', array_column($rows, 'slug'));
    }
}
