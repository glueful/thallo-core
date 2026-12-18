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
 * the other, and remembers of each document which row it read and whether that row has been written since
 * ({@see DocumentMarks}): its id, and PostgreSQL's `xmin`, which every write changes. A version's uuid or a
 * `lock_version` would not do: an import rewrites a published version under its uuid, and a draft that was
 * discarded and made again starts at the same lock version.
 *
 * It reads the documents itself, not through {@see \Thallo\Core\Content\Blocks\Sources\BlockDocumentSources}:
 * a mark has to come from the same statement as the content it stands for.
 *
 * It looks through the workspace it runs in. What comes or goes between two steps may be missed or be there
 * still; whoever relies on a finished search compares the {@see digests()} and has it {@see catchUp()}.
 */
final class BlockPlaceSearch
{
    /** How many documents are read from the database at once. */
    private const BATCH = 50;

    /** Where so many are large, fewer: so much JSON, and one document that is larger by itself. */
    private const BATCH_BYTES = 8_000_000;

    private const SOURCES = [PublishedEntriesSource::ID, EntryDraftsSource::ID, LayoutsSource::ID, RegionsSource::ID,
        SavedSectionsSource::ID];

    /** Where visitors see the content, or will see it: of the drafts only those that are scheduled. */
    public const SEEN = [PublishedEntriesSource::ID, LayoutsSource::ID, RegionsSource::ID, EntryDraftsSource::ID];

    /** The type of whatever looks like a block, at any depth. */
    private const TYPES = '$.** ? (exists(@.type) && exists(@.data)).type';

    private const PUBLISH = 'SELECT s.id, s.uuid, s.status, s.run_at FROM entry_schedules s'
        . " WHERE s.entry_uuid = d.entry_uuid AND s.locale = d.locale AND s.action = 'publish' AND s.status = ";

    /**
     * The schedules that will publish a draft. From the start of a publish to its end one is `processing`, and the
     * draft not published yet. Each of the two has an index of its own; asked for together, every draft would
     * go through all the schedules that wait.
     */
    private const PUBLISHES = ' FROM (' . self::PUBLISH . "'pending' UNION ALL " . self::PUBLISH . "'processing') s";

    /**
     * The content types with a field of blocks, as {@see BlockContentTypes} picks them. It is asked in the database, so
     * that one statement can be about many workspaces.
     */
    private const HAS_BLOCKS = "status <> 'deleted' AND schema::jsonb @> '[{\"type\": \"blocks\"}]'::jsonb";

    /**
     * For each source: the column it is ordered by, and the SQL of a place's name without the source, of what its
     * mark is made from, of its content, and of the rest that is read with it. The column's table is the one
     * that says which workspace a document belongs to.
     */
    private const COLUMNS = [
        PublishedEntriesSource::ID => [
            'p.id',
            "p.entry_uuid || ':' || p.locale",
            "concat_ws(' ', p.id, p.version_uuid, v.id, v.xmin::text, e.status)",
            'v.fields',
            'e.content_type_uuid AS type',
        ],
        EntryDraftsSource::ID => [
            'd.id',
            "d.entry_uuid || ':' || d.locale",
            "concat_ws(' ', d.id, d.xmin::text, e.status,"
                . " (SELECT string_agg(concat_ws(' ', s.uuid, s.status, s.run_at), ' ' ORDER BY s.id)"
                . self::PUBLISHES . '))',
            'd.fields',
            'e.content_type_uuid AS type, (SELECT min(s.run_at)' . self::PUBLISHES . ') AS scheduled_for',
        ],
        LayoutsSource::ID => [
            'l.id',
            "l.surface || ':' || l.target",
            "concat_ws(' ', l.id, l.xmin::text)",
            'l.blocks',
            'NULL AS type',
        ],
        RegionsSource::ID => [
            'r.slug',
            'r.slug',
            "concat_ws(' ', r.slug, r.xmin::text)",
            'r.blocks',
            'NULL AS type',
        ],
        SavedSectionsSource::ID => [
            'x.id',
            'x.id',
            "concat_ws(' ', x.id, x.xmin::text)",
            'x.block',
            'NULL AS type',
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
        if (!in_array($source, self::SEEN, true)) {
            throw new \InvalidArgumentException("Visitors see nothing of '{$source}'.");
        }
        $content = self::COLUMNS[$source][3];
        $rows = $this->from($source, true)
            ->selectRaw("jsonb_path_query({$content}::jsonb, ?::jsonpath) #>> '{}' AS slug", [self::TYPES])
            ->distinct()
            ->get();
        return array_map('strval', array_column($rows, 'slug'));
    }

    /**
     * Whether a document has changed, for many workspaces at once and without reading any content: one statement
     * for each source. {@see SearchState::changedSources()} compares them with what a search has read.
     *
     * @param list<string> $workspaces [''] on a site without any; else {@see LossWorkspaces::across()} has to
     *        let the query see all of them
     * @return array<string,array<string,string>> workspace => source => digest
     */
    public function digests(array $workspaces): array
    {
        $digests = array_fill_keys($workspaces, array_fill_keys(self::SOURCES, DocumentMarks::digest('')));
        foreach (self::SOURCES as $source) {
            [$key, $name, $mark] = self::COLUMNS[$source];
            $of = explode('.', $key)[0] . '.tenant_uuid';
            $rows = self::ofEach($this->from($source), $workspaces, $of, DocumentMarks::sqlDigest($name, $mark));
            foreach ($rows as $workspace => $digest) {
                $digests[$workspace][$source] = $digest;
            }
        }
        return $digests;
    }

    /**
     * Which fields the content is looked for in: a block type or a content type whose fields have changed gives
     * another answer about the same documents.
     *
     * @param list<string> $workspaces as for {@see digests()}
     * @return array<string,string> workspace => what it goes by
     */
    public function schemasNow(array $workspaces): array
    {
        $hash = static fn (string $key): string => "encode(sha256(convert_to(string_agg({$key} || ' ' || schema::text,"
            . " chr(10) ORDER BY {$key}), 'UTF8')), 'hex')";
        $blocks = self::ofEach($this->db->table('block_types'), $workspaces, 'tenant_uuid', $hash('slug'));
        $contents = self::ofEach(
            $this->db->table('content_types')->whereRaw(self::HAS_BLOCKS),
            $workspaces,
            'tenant_uuid',
            $hash('uuid'),
        );
        $schemas = [];
        foreach ($workspaces as $workspace) {
            $schemas[$workspace] = hash(
                'xxh128',
                ($blocks[$workspace] ?? '') . ' ' . ($contents[$workspace] ?? ''),
            );
        }
        return $schemas;
    }

    /**
     * @param list<string> $workspaces as for {@see digests()}
     * @param list<string> $slugs
     * @return array<string,array<string,string>> workspace => block type => its label
     */
    public function labels(array $workspaces, array $slugs): array
    {
        $isOne = $workspaces === [''];
        // `slug.field` is the blocks in that field: "Tile › extras", by the field's label where it has one.
        $fields = [];
        foreach ($slugs as $slug) {
            if (str_contains($slug, '.')) {
                [$of, $field] = explode('.', $slug, 2);
                $fields[$of][$field] = $slug;
            }
        }
        $types = $this->db->table('block_types')->whereIn('slug', array_values(array_unique([
            ...array_filter($slugs, static fn (string $slug): bool => !str_contains($slug, '.')),
            ...array_keys($fields),
        ])));
        $labels = [];
        $columns = $isOne ? ['slug', 'label'] : ['slug', 'label', 'tenant_uuid'];
        $rows = $slugs === [] ? [] : ($isOne ? $types : $types->whereIn('tenant_uuid', $workspaces))
            ->select($fields === [] ? $columns : [...$columns, 'schema'])->get();
        foreach ($rows as $row) {
            $workspace = (string) ($row['tenant_uuid'] ?? '');
            $slug = (string) $row['slug'];
            $labels[$workspace][$slug] = (string) $row['label'];
            if (isset($fields[$slug])) {
                $schema = is_string($row['schema']) ? json_decode($row['schema'], true) : $row['schema'];
                $named = array_column(is_array($schema) ? $schema : [], 'label', 'name');
                foreach ($fields[$slug] as $field => $key) {
                    $labels[$workspace][$key] = "{$row['label']} › " . ($named[$field] ?? $field);
                }
            }
        }
        return $labels;
    }

    /**
     * Reads what has changed since the search read it, and nothing else. A document that is gone is gone from the
     * state too; one that it did not have is added.
     *
     * @param list<string> $sources where something has ({@see SearchState::changedSources()})
     * @param int $limit how many documents may have
     * @return ?array{SearchState, int} with how many had; null = more than the limit, and nothing was read
     */
    public function catchUp(SearchState $state, array $sources, int $limit): ?array
    {
        $marks = $state->marks;
        $new = $gone = [];
        $changed = 0;
        foreach ($sources as $source) {
            $had = array_fill_keys(DocumentMarks::each($marks[$source] ?? ''), true);
            $has = array_fill_keys(DocumentMarks::each($this->marksNow($source)), true);
            $new[$source] = array_map('strval', array_keys(array_diff_key($has, $had)));
            $gone[$source] = array_map('strval', array_keys(array_diff_key($had, $has)));
            $changed += DocumentMarks::names([...$new[$source], ...$gone[$source]]);
            if ($changed > $limit) {
                return null;
            }
            $marks[$source] = implode('', array_map('strval', array_keys(array_intersect_key($had, $has))));
        }
        if ($changed === 0) {
            return [$state, 0];
        }
        $old = array_fill_keys(array_map(bin2hex(...), array_merge(...array_values($gone))), true);
        $found = array_filter($state->found, static fn (string $of): bool => !isset($old[FoundPlace::mark($of)]));
        return [$this->withTheBlockTypesHere(function () use ($state, $marks, $found, $new): SearchState {
            $schemas = $this->schemas();
            foreach ($new as $source => $of) {
                $sizes = $of === [] ? [] : $this->sizes($source, $this->from($source)->whereRaw(
                    "encode({$this->mark($source)}, 'hex') IN (" . implode(', ', array_fill(0, count($of), '?')) . ')',
                    array_map(bin2hex(...), $of),
                ));
                foreach (self::batches($sizes) as $positions) {
                    foreach ($this->documents($source, $positions) as $row) {
                        $this->take($state->slugs, $source, $row, $schemas, $marks, $found);
                    }
                }
            }
            return new SearchState(
                $state->slugs,
                array_filter($marks, static fn (string $of): bool => $of !== ''),
                $found,
                $state->at,
                $state->complete,
                $state->progress,
                $state->schemas,
            );
        }), $changed];
    }

    private function step(SearchState $state, int $until, bool $isSeenOnly = false): SearchState
    {
        $sources = $isSeenOnly ? self::SEEN : self::SOURCES;
        $schemas = $this->schemas();
        [$from, $after] = $state->at === '' ? [$sources[0], null] : explode(':', $state->at, 2);
        $marks = $state->marks;
        $found = $state->found;
        foreach (array_slice($sources, (int) array_search($from, $sources, true)) as $source) {
            do {
                $next = $this->from($source, $isSeenOnly)->limit(self::BATCH);
                $sizes = $this->sizes(
                    $source,
                    $after === null ? $next : $next->where(self::COLUMNS[$source][0], '>', $after),
                );
                foreach (self::batches($sizes) as $positions) {
                    foreach ($this->documents($source, $positions) as $row) {
                        $this->take($state->slugs, $source, $row, $schemas, $marks, $found);
                        if (hrtime(true) >= $until) {
                            return $this->stopped($state, $marks, $found, "{$source}:{$row['position']}", $isSeenOnly);
                        }
                    }
                    $after = end($positions);
                }
            } while (count($sizes) === self::BATCH);
            $after = null;
        }
        return new SearchState($state->slugs, $marks, $found, '', true, 100, $state->schemas);
    }

    /**
     * @param array<string,string> $marks
     * @param array<string,string> $found
     */
    private function stopped(
        SearchState $state,
        array $marks,
        array $found,
        string $at,
        bool $isSeenOnly,
    ): SearchState {
        $all = 0;
        foreach ($isSeenOnly ? self::SEEN : self::SOURCES as $source) {
            $all += $this->from($source, $isSeenOnly)->count();
        }
        $read = array_sum(array_map(DocumentMarks::count(...), $marks));
        $progress = min(99, intdiv(100 * $read, max(1, $all)));
        return new SearchState(
            $state->slugs,
            $marks,
            $found,
            $at,
            false,
            max($state->progress, $progress),
            $state->schemas,
        );
    }

    /**
     * Notes one document that was read.
     *
     * @param list<string> $slugs
     * @param array<string,mixed> $row
     * @param array<string,ContentTypeSchema> $schemas
     * @param array<string,string> $marks
     * @param array<string,string> $found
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
        $marks[$source] = ($marks[$source] ?? '') . hex2bin((string) $row['mark']);
        $content = BlockContentTypes::decode($row['content']);
        $fields = match ($source) {
            PublishedEntriesSource::ID, EntryDraftsSource::ID => $content,
            SavedSectionsSource::ID => ['blocks' => [$content]],
            default => ['blocks' => array_values($content)],
        };
        // A content type that came meanwhile has no fields yet that this search would know of.
        $schema = isset($row['type'])
            ? $schemas[(string) $row['type']] ?? ContentTypeSchema::fromArray([])
            : self::blocksOnly();
        $blocks = array_values(array_intersect($slugs, $this->walker->slugsIn($fields, $schema, true, true)));
        if ($blocks === []) {
            unset($found[$place]);
            return;
        }
        $scheduled = isset($row['scheduled_for']) ? (string) $row['scheduled_for'] : null;
        $found[$place] = FoundPlace::pack(
            (string) $row['mark'],
            match ($source) {
                EntryDraftsSource::ID => $scheduled !== null,
                SavedSectionsSource::ID => false,
                default => true,
            },
            $scheduled === null ? null
                : (new \DateTimeImmutable($scheduled, new \DateTimeZone('UTC')))->format('Y-m-d\TH:i:s\Z'),
            $blocks,
        );
    }

    /** The marks of all that is there now, without reading any content. */
    private function marksNow(string $source): string
    {
        $all = $this->from($source)
            ->selectRaw("encode(string_agg({$this->mark($source)}, ''::bytea), 'hex') AS marks")->first();
        return (string) hex2bin((string) ($all['marks'] ?? ''));
    }

    private function mark(string $source): string
    {
        return DocumentMarks::sql(self::COLUMNS[$source][1], self::COLUMNS[$source][2]);
    }

    /** @return array<string,int> position => bytes of JSON, in their order */
    private function sizes(string $source, QueryBuilder $documents): array
    {
        [$key, , , $content] = self::COLUMNS[$source];
        $sizes = [];
        $rows = $documents->selectRaw("{$key} AS position, octet_length({$content}::text) AS bytes")
            ->orderBy($key)->get();
        foreach ($rows as $row) {
            $sizes[(string) $row['position']] = (int) $row['bytes'];
        }
        return $sizes;
    }

    /**
     * @param array<string,int> $sizes
     * @return list<non-empty-list<string>> the positions that are read at once
     */
    private static function batches(array $sizes): array
    {
        $batches = [];
        $bytes = 0;
        foreach ($sizes as $position => $size) {
            $bytes += $size;
            if ($batches === [] || $bytes > self::BATCH_BYTES || count(end($batches)) === self::BATCH) {
                $batches[] = [];
                $bytes = $size;
            }
            $batches[array_key_last($batches)][] = (string) $position;
        }
        return $batches;
    }

    /**
     * @param non-empty-list<string> $positions
     * @return list<array<string,mixed>>
     */
    private function documents(string $source, array $positions): array
    {
        [$key, $name, , $content, $rest] = self::COLUMNS[$source];
        return $this->from($source)
            ->selectRaw("{$key} AS position, {$name} AS name, encode({$this->mark($source)}, 'hex') AS mark, {$rest},"
                . " {$content} AS content")
            ->whereIn($key, $positions)->orderBy($key)->get();
    }

    /**
     * What counts as a place. Through the query builder, which narrows it to the workspace; what is joined
     * belongs to the same entry.
     *
     * @param bool $isSeenOnly leaves out the drafts that are not scheduled
     */
    private function from(string $source, bool $isSeenOnly = false): QueryBuilder
    {
        $documents = match ($source) {
            LayoutsSource::ID => $this->db->table('layouts as l')->whereNotNull('l.blocks'),
            RegionsSource::ID => $this->db->table('regions as r'),
            SavedSectionsSource::ID => $this->db->table('saved_sections as x'),
            default => ($source === EntryDraftsSource::ID
                ? $this->db->table('entry_drafts as d')->join('entries as e', 'e.uuid', '=', 'd.entry_uuid')
                : $this->db->table('entry_publications as p')
                    ->join('entries as e', 'e.uuid', '=', 'p.entry_uuid')
                    ->join('entry_versions as v', 'v.uuid', '=', 'p.version_uuid'))
                ->whereRaw('e.content_type_uuid IN (SELECT uuid FROM content_types WHERE ' . self::HAS_BLOCKS . ')')
                ->where('e.status', '!=', 'deleted'),
        };
        return $isSeenOnly && $source === EntryDraftsSource::ID
            ? $documents->whereRaw('EXISTS (SELECT 1' . self::PUBLISHES . ')')
            : $documents;
    }

    /**
     * @param list<string> $workspaces
     * @param string $column which one a row belongs to; there is none on a site without workspaces
     * @param string $sql of one value, an aggregate
     * @return array<string,string> workspace => the value, where it has any row
     */
    private static function ofEach(QueryBuilder $rows, array $workspaces, string $column, string $sql): array
    {
        if ($workspaces === ['']) {
            return ['' => (string) ($rows->selectRaw("{$sql} AS value")->first()['value'] ?? '')];
        }
        return array_map('strval', array_column(
            $rows->whereIn($column, $workspaces)->selectRaw("{$column} AS workspace, {$sql} AS value")
                ->groupBy($column)->get(),
            'value',
            'workspace',
        ));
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
