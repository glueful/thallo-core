<?php

declare(strict_types=1);

namespace Thallo\Core\Content\Blocks\Loss;

use Glueful\Database\Connection;
use Glueful\Database\QueryBuilder;
use Thallo\Core\Content\Blocks\BlockTypeRepository;
use Thallo\Core\Content\Blocks\Migration\BlockInstanceWalker;
use Thallo\Core\Content\Blocks\Sources\BlockContentTypes;
use Thallo\Core\Content\Blocks\Sources\EntryDraftsSource;
use Thallo\Core\Content\Blocks\Sources\LayoutsSource;
use Thallo\Core\Content\Blocks\Sources\PublishedEntriesSource;
use Thallo\Core\Content\Blocks\Sources\RegionsSource;
use Thallo\Core\Content\Blocks\Sources\SavedSectionsSource;
use Thallo\Core\Content\Schema\ContentTypeSchema;

/**
 * Finds every place that given block types are used in: published pages, drafts, layouts, the header and
 * footer, and saved sections, at every depth and in every language. It goes in steps, one document after
 * the other, and remembers of each place which row it read and whether that row has been written since:
 * its id, and PostgreSQL's `xmin`, which every write changes. A version's uuid or a `lock_version` would
 * not do: an import rewrites a published version under its uuid, and a draft that was discarded and made
 * again starts at the same lock version.
 *
 * It reads the documents itself, not through {@see \Thallo\Core\Content\Blocks\Sources\BlockDocumentSources}:
 * a mark has to come from the same statement as the content it stands for.
 *
 * It looks through the workspace it runs in. What comes or goes between two steps may be missed or be there
 * still; whoever relies on a finished search compares {@see marks()} and has the differences {@see reread()}.
 */
final class BlockPlaceSearch
{
    /** How many documents are read from the database at once. */
    private const BATCH = 50;

    private const SOURCES = [PublishedEntriesSource::ID, EntryDraftsSource::ID, LayoutsSource::ID, RegionsSource::ID,
        SavedSectionsSource::ID];

    /** Where visitors see the content, or will see it: of the drafts only those that are scheduled. */
    public const SEEN = [PublishedEntriesSource::ID, LayoutsSource::ID, RegionsSource::ID, EntryDraftsSource::ID];

    /** The type of whatever looks like a block, at any depth. */
    private const TYPES = '$.** ? (exists(@.type) && exists(@.data)).type';

    /** From the start of a publish to its end a schedule is `processing`, and the draft not published yet. */
    private const PUBLISHES = " FROM entry_schedules s WHERE s.entry_uuid = d.entry_uuid AND s.locale = d.locale"
        . " AND s.action = 'publish' AND s.status IN ('pending', 'processing')";

    /**
     * For each source: the column it is ordered by, and the SQL of a place's name without the source, of its
     * mark, and of the rest that is read with it.
     */
    private const COLUMNS = [
        PublishedEntriesSource::ID => [
            'p.id',
            "p.entry_uuid || ':' || p.locale",
            "concat_ws(' ', p.id, p.version_uuid, v.id, v.xmin::text, e.status)",
            'p.entry_uuid AS document, p.locale, p.version_uuid AS version, e.content_type_uuid AS type,'
                . ' v.fields AS content',
        ],
        EntryDraftsSource::ID => [
            'd.id',
            "d.entry_uuid || ':' || d.locale",
            "concat_ws(' ', d.id, d.xmin::text, e.status,"
                . " (SELECT string_agg(concat_ws(' ', s.uuid, s.status, s.run_at), ' ' ORDER BY s.id)"
                . self::PUBLISHES . '))',
            'd.entry_uuid AS document, d.locale, d.lock_version AS version, e.content_type_uuid AS type,'
                . ' d.fields AS content, (SELECT min(s.run_at)' . self::PUBLISHES . ') AS scheduled_for',
        ],
        LayoutsSource::ID => [
            'l.id',
            "l.surface || ':' || l.target",
            "concat_ws(' ', l.id, l.xmin::text)",
            "l.surface || ':' || l.target AS document, l.lock_version AS version, l.blocks AS content",
        ],
        RegionsSource::ID => [
            'r.slug',
            'r.slug',
            "concat_ws(' ', r.slug, r.xmin::text)",
            'r.slug AS document, r.lock_version AS version, r.blocks AS content',
        ],
        SavedSectionsSource::ID => [
            'x.id',
            'x.id',
            "concat_ws(' ', x.id, x.xmin::text)",
            'x.id AS document, x.lock_version AS version, x.block AS content',
        ],
    ];

    public function __construct(
        private readonly Connection $db,
        private readonly BlockContentTypes $types,
        private readonly BlockInstanceWalker $walker,
        private readonly BlockTypeRepository $blockTypes,
    ) {
    }

    /** Goes on for that long, and by one document at least. */
    public function go(SearchState $state, float $seconds): SearchState
    {
        return $state->complete ? $state : $this->withTheBlockTypesHere(fn (): SearchState => $this->step(
            $state,
            hrtime(true) + (int) ($seconds * 1e9),
        ));
    }

    /** The same through {@see SEEN} alone. What it finds belongs in no other search's state. */
    public function goThroughSeen(SearchState $state, float $seconds): SearchState
    {
        return $state->complete ? $state : $this->withTheBlockTypesHere(fn (): SearchState => $this->step(
            $state,
            hrtime(true) + (int) ($seconds * 1e9),
            true,
        ));
    }

    /**
     * The types of all that looks like a block in one of the {@see SEEN} sources, asked of the database at once.
     * One that was deleted is among them, and maybe something that only looks like a block.
     *
     * @return list<string>
     */
    public function typesSeenIn(string $source): array
    {
        $content = match ($source) {
            PublishedEntriesSource::ID => 'v.fields',
            EntryDraftsSource::ID => 'd.fields',
            LayoutsSource::ID => 'l.blocks',
            RegionsSource::ID => 'r.blocks',
        };
        $rows = $this->from($source, $this->schemas(), true)
            ?->selectRaw("jsonb_path_query({$content}::jsonb, ?::jsonpath) #>> '{}' AS slug", [self::TYPES])
            ->distinct()
            ->get() ?? [];
        return array_map('strval', array_column($rows, 'slug'));
    }

    /**
     * What is there now, without reading any content.
     *
     * @return array<string,string> place => mark
     */
    public function marks(): array
    {
        $schemas = $this->schemas();
        $marks = [];
        foreach (self::SOURCES as $source) {
            [$key, $name, $mark] = self::COLUMNS[$source];
            $rows = $this->from($source, $schemas)?->selectRaw("{$name} AS name, {$mark} AS mark")
                ->orderBy($key)->get() ?? [];
            foreach ($rows as $row) {
                $marks["{$source}:{$row['name']}"] = (string) $row['mark'];
            }
        }
        return $marks;
    }

    /**
     * Which fields the content is looked for in: a block type or a content type whose fields have changed gives
     * another answer about the same documents.
     */
    public function schemasNow(): string
    {
        $blocks = array_column($this->blockTypes->all(), 'schema', 'slug');
        $contents = array_map(static fn (ContentTypeSchema $type): array => $type->toArray(), $this->schemas());
        ksort($blocks);
        ksort($contents);
        return hash('xxh128', json_encode([$blocks, $contents], JSON_THROW_ON_ERROR));
    }

    /**
     * Reads these places again and replaces what the state has of them. One that is gone is gone from the
     * state too; one that it did not have is added.
     *
     * @param list<string> $places as {@see marks()} names them
     */
    public function reread(SearchState $state, array $places): SearchState
    {
        return $places === [] ? $state : $this->withTheBlockTypesHere(function () use ($state, $places): SearchState {
            $schemas = $this->schemas();
            $marks = $state->marks;
            $found = $state->places;
            $left = array_fill_keys($places, true);
            foreach (self::SOURCES as $source) {
                $names = [];
                foreach ($places as $place) {
                    if (str_starts_with($place, "{$source}:")) {
                        $names[] = substr($place, strlen($source) + 1);
                    }
                }
                foreach (array_chunk($names, self::BATCH) as $chunk) {
                    foreach ($this->named($source, $schemas, $chunk) as $row) {
                        $this->take($state->slugs, $source, $row, $schemas, $marks, $found);
                        unset($left["{$source}:{$row['name']}"]);
                    }
                }
            }
            return new SearchState(
                $state->slugs,
                array_diff_key($marks, $left),
                array_diff_key($found, $left),
                $state->at,
                $state->complete,
                $state->progress,
                $state->schemas,
            );
        });
    }

    private function step(SearchState $state, int $until, bool $isSeenOnly = false): SearchState
    {
        $sources = $isSeenOnly ? self::SEEN : self::SOURCES;
        $schemas = $this->schemas();
        [$from, $after] = $state->at === '' ? [$sources[0], null] : explode(':', $state->at, 2);
        $marks = $state->marks;
        $found = $state->places;
        foreach (array_slice($sources, (int) array_search($from, $sources, true)) as $source) {
            do {
                $rows = $this->after($source, $schemas, $after, $isSeenOnly);
                foreach ($rows as $row) {
                    $this->take($state->slugs, $source, $row, $schemas, $marks, $found);
                    $after = (string) $row['position'];
                    if (hrtime(true) >= $until) {
                        $progress = max($state->progress, $this->progress(count($marks), $schemas, $isSeenOnly));
                        return new SearchState(
                            $state->slugs,
                            $marks,
                            $found,
                            "{$source}:{$after}",
                            false,
                            $progress,
                            $state->schemas,
                        );
                    }
                }
            } while (count($rows) === self::BATCH);
            $after = null;
        }
        return new SearchState($state->slugs, $marks, $found, '', true, 100, $state->schemas);
    }

    /** @param array<string,ContentTypeSchema> $schemas */
    private function progress(int $read, array $schemas, bool $isSeenOnly): int
    {
        $all = 0;
        foreach ($isSeenOnly ? self::SEEN : self::SOURCES as $source) {
            $all += $this->from($source, $schemas, $isSeenOnly)?->count() ?? 0;
        }
        return min(99, intdiv(100 * $read, max(1, $all)));
    }

    /**
     * Notes one document that was read.
     *
     * @param list<string> $slugs
     * @param array<string,mixed> $row
     * @param array<string,ContentTypeSchema> $schemas
     * @param array<string,string> $marks
     * @param array<string,array<string,mixed>> $found
     */
    private function take(
        array $slugs,
        string $source,
        array $row,
        array $schemas,
        array &$marks,
        array &$found,
    ): void {
        $place = "{$source}:{$row['name']}";
        $marks[$place] = (string) $row['mark'];
        $content = BlockContentTypes::decode($row['content']);
        $fields = match ($source) {
            PublishedEntriesSource::ID, EntryDraftsSource::ID => $content,
            SavedSectionsSource::ID => ['blocks' => [$content]],
            default => ['blocks' => array_values($content)],
        };
        $schema = isset($row['type']) ? $schemas[(string) $row['type']] : self::blocksOnly();
        $blocks = array_values(array_intersect($slugs, $this->walker->slugsIn($fields, $schema)));
        if ($blocks === []) {
            unset($found[$place]);
            return;
        }
        $scheduled = isset($row['scheduled_for']) ? (string) $row['scheduled_for'] : null;
        $found[$place] = [
            'source' => $source,
            'id' => (string) $row['document'],
            'locale' => isset($row['locale']) ? (string) $row['locale'] : null,
            'version' => (string) $row['version'],
            'blocks' => $blocks,
            'seen' => match ($source) {
                EntryDraftsSource::ID => $scheduled !== null,
                SavedSectionsSource::ID => false,
                default => true,
            },
            'scheduled_for' => $scheduled === null ? null
                : (new \DateTimeImmutable($scheduled, new \DateTimeZone('UTC')))->format('Y-m-d\TH:i:s\Z'),
        ];
    }

    /**
     * @param array<string,ContentTypeSchema> $schemas
     * @param ?string $after the last one's position; null = from the first
     * @return list<array<string,mixed>>
     */
    private function after(string $source, array $schemas, ?string $after, bool $isSeenOnly): array
    {
        $key = self::COLUMNS[$source][0];
        $documents = $this->documents($source, $schemas, $isSeenOnly);
        if ($after !== null) {
            $documents?->where($key, '>', $after);
        }
        return $documents?->orderBy($key)->limit(self::BATCH)->get() ?? [];
    }

    /**
     * @param array<string,ContentTypeSchema> $schemas
     * @param list<string> $names
     * @return list<array<string,mixed>>
     */
    private function named(string $source, array $schemas, array $names): array
    {
        $documents = $this->documents($source, $schemas);
        $entry = match ($source) {
            PublishedEntriesSource::ID => 'p.entry_uuid',
            EntryDraftsSource::ID => 'd.entry_uuid',
            default => null,
        };
        if ($entry !== null) {
            // The name is put together from two columns and has no index; this one has.
            $documents?->whereIn($entry, array_map(static fn (string $n): string => explode(':', $n)[0], $names));
        }
        $marks = implode(', ', array_fill(0, count($names), '?'));
        return $documents?->whereRaw(self::COLUMNS[$source][1] . " IN ({$marks})", $names)->get() ?? [];
    }

    /** @param array<string,ContentTypeSchema> $schemas */
    private function documents(string $source, array $schemas, bool $isSeenOnly = false): ?QueryBuilder
    {
        [$key, $name, $mark, $rest] = self::COLUMNS[$source];
        return $this->from($source, $schemas, $isSeenOnly)
            ?->selectRaw("{$key} AS position, {$name} AS name, {$mark} AS mark, {$rest}");
    }

    /**
     * What counts as a place. Through the query builder, which narrows it to the workspace; what is joined
     * belongs to the same entry.
     *
     * @param array<string,ContentTypeSchema> $schemas
     * @param bool $isSeenOnly leaves out the drafts that are not scheduled
     * @return ?QueryBuilder null where no content type has blocks
     */
    private function from(string $source, array $schemas, bool $isSeenOnly = false): ?QueryBuilder
    {
        $documents = match ($source) {
            LayoutsSource::ID => $this->db->table('layouts as l')->whereNotNull('l.blocks'),
            RegionsSource::ID => $this->db->table('regions as r'),
            SavedSectionsSource::ID => $this->db->table('saved_sections as x'),
            default => $schemas === [] ? null : ($source === EntryDraftsSource::ID
                ? $this->db->table('entry_drafts as d')->join('entries as e', 'e.uuid', '=', 'd.entry_uuid')
                : $this->db->table('entry_publications as p')
                    ->join('entries as e', 'e.uuid', '=', 'p.entry_uuid')
                    ->join('entry_versions as v', 'v.uuid', '=', 'p.version_uuid'))
                ->whereIn('e.content_type_uuid', array_map('strval', array_keys($schemas)))
                ->where('e.status', '!=', 'deleted'),
        };
        return $isSeenOnly && $source === EntryDraftsSource::ID
            ? $documents?->whereRaw('EXISTS (SELECT 1' . self::PUBLISHES . ')')
            : $documents;
    }

    /** @return array<string,ContentTypeSchema> content type uuid => schema, of those with blocks */
    private function schemas(): array
    {
        return array_column($this->types->all(), 'schema', 'uuid');
    }

    private static function blocksOnly(): ContentTypeSchema
    {
        return ContentTypeSchema::fromArray([['name' => 'blocks', 'type' => 'blocks']]);
    }

    /**
     * The block types are remembered for a request, and each workspace has its own: one request may search
     * several.
     *
     * @param \Closure(): SearchState $read
     */
    private function withTheBlockTypesHere(\Closure $read): SearchState
    {
        $this->blockTypes->resetSchemaMemo();
        try {
            return $read();
        } finally {
            $this->blockTypes->resetSchemaMemo();
        }
    }
}
