<?php

declare(strict_types=1);

namespace Thallo\Core\Content\Export;

use Glueful\Database\Connection;
use Glueful\Database\QueryBuilder;
use Symfony\Component\HttpFoundation\Request;
use Thallo\Contracts\Authorization\PermissionRequirementAuthority;
use Thallo\Contracts\ThemeBlocks\BlockRegistry;
use Thallo\Contracts\ThemeBlocks\ContentExport;
use Thallo\Contracts\ThemeBlocks\ExportChoices;
use Thallo\Contracts\ThemeBlocks\ExportedContent;
use Thallo\Contracts\ThemeBlocks\ExportSelection;
use Thallo\Contracts\ThemeBlocks\NothingToExport;
use Thallo\Core\Content\Blocks\Sources\BlockContentTypes;

/**
 * The pages and blocks of the workspace that asks, for a theme's zip. Everything is asked of the request again for
 * each page and each block, and on every call: a list, a review and a zip are three requests, and a right can be
 * taken away between them. A page in the trash, of another workspace, or that may not be read, is not there.
 */
final class ExportableContent implements ContentExport
{
    /** The most pages in the list to choose from. */
    public const MOST_PAGES = 500;

    /** What a block's definition is, for the zip and for knowing that it changed. */
    private const DEFINITION = [
        'slug', 'label', 'icon', 'category', 'description', 'schema', 'style_capabilities', 'style_targets', 'flags',
        'starter_content',
    ];

    private const JSON = ['schema', 'style_capabilities', 'style_targets', 'flags', 'starter_content'];

    public function __construct(
        private readonly Connection $db,
        private readonly PermissionRequirementAuthority $rights,
        private readonly BlockRegistry $registry,
        private readonly BlockContentTypes $types,
    ) {
    }

    public function choices(Request $request, string $theme): ExportChoices
    {
        if (!$this->may($request)) {
            return ExportChoices::none();
        }
        [$pages, $all] = $this->pages(self::MOST_PAGES);
        $blocks = array_map(static fn (array $row): array => [
            'slug' => (string) $row['slug'],
            'label' => (string) $row['label'],
        ], $this->ownBlocks($theme));
        return new ExportChoices($pages, $blocks, max(0, $all - count($pages)));
    }

    public function read(Request $request, string $theme, ExportSelection $selection): ExportedContent
    {
        // Before anything is looked up, and again for each page and block.
        $this->may($request) ?: throw new NothingToExport();
        $fields = $selection->pages === [] ? [] : $this->blockFields();
        $pages = [];
        $sources = [];
        foreach ($selection->pages as $file) {
            $this->may($request) ?: throw new NothingToExport();
            [$page, $source, $sha] = $this->page($file, $fields) ?? throw new NothingToExport();
            $pages[] = $page;
            $sources[$source] = $sha;
        }
        $own = array_column($this->ownBlocks($theme, $selection->blocks), null, 'slug');
        $blocks = [];
        foreach ($selection->blocks as $slug) {
            $this->may($request) ?: throw new NothingToExport();
            $blocks[$slug] = self::definition($own[$slug] ?? throw new NothingToExport());
            $sources["block {$slug}"] = hash('sha256', self::encode($blocks[$slug]));
        }
        ksort($sources, SORT_STRING);
        return new ExportedContent($pages, $blocks, $sources);
    }

    /** Asked of the request on each call, never remembered here. */
    private function may(Request $request): bool
    {
        return $this->rights->allows($request, ['content.view']);
    }

    /** @return array<string,string> content type uuid => its first field of blocks, which a page file holds */
    private function blockFields(): array
    {
        $fields = [];
        foreach ($this->types->all() as $type) {
            foreach ($type['schema']->fields() as $field) {
                $fields[$type['uuid']] ??= $field->type === 'blocks' ? $field->name : null;
            }
        }
        return array_filter($fields, static fn (?string $field): bool => $field !== null);
    }

    /**
     * Pages built from blocks, in each language: as published, or as the draft where it never was. Newest first.
     *
     * @return array{0: list<array{uuid: string, title: ?string, locale: string, draft: bool}>, 1: int} the first of
     *         them, and how many there are
     */
    private function pages(int $most): array
    {
        $types = array_keys($this->blockFields());
        if ($types === []) {
            return [[], 0];
        }
        // Text only, by its quote: the column is json in one table and jsonb in the other.
        $title = static fn (string $fields): string
            => "CASE WHEN ({$fields}->'title')::text LIKE '\"%' THEN {$fields}->>'title' END AS title";
        $published = fn (): QueryBuilder => $this->db->table('entry_publications as p')
            ->join('entries as e', 'e.uuid', '=', 'p.entry_uuid')
            ->join('entry_versions as v', 'v.uuid', '=', 'p.version_uuid')
            ->whereIn('e.content_type_uuid', $types)->where('e.status', '!=', 'deleted');
        $drafts = fn (): QueryBuilder => $this->db->table('entry_drafts as d')
            ->join('entries as e', 'e.uuid', '=', 'd.entry_uuid')
            ->whereIn('e.content_type_uuid', $types)->where('e.status', '!=', 'deleted')
            ->whereRaw('NOT EXISTS (SELECT 1 FROM entry_publications q WHERE q.entry_uuid = d.entry_uuid'
                . ' AND q.locale = d.locale)');
        // The first of all of them are among the first of each.
        $rows = [
            ...$published()->selectRaw("e.id, p.entry_uuid, p.locale, {$title('v.fields')}, 0 AS draft")
                ->orderBy('e.id', 'DESC')->orderBy('p.locale', 'ASC')->limit($most)->get(),
            ...$drafts()->selectRaw("e.id, d.entry_uuid, d.locale, {$title('d.fields')}, 1 AS draft")
                ->orderBy('e.id', 'DESC')->orderBy('d.locale', 'ASC')->limit($most)->get(),
        ];
        usort($rows, static fn (array $a, array $b): int
            => [(int) $b['id'], (string) $a['locale']] <=> [(int) $a['id'], (string) $b['locale']]);
        $pages = array_map(static fn (array $row): array => [
            'uuid' => (string) $row['entry_uuid'],
            'title' => self::title($row['title'] ?? null),
            'locale' => (string) $row['locale'],
            'draft' => (bool) $row['draft'],
        ], array_slice($rows, 0, $most));
        return [$pages, $published()->count() + $drafts()->count()];
    }

    /**
     * @param array{uuid: string, locale: string, name: string, label: string} $file
     * @param array<string,string> $fields content type uuid => its field of blocks
     * @return array{0: array<string,mixed>, 1: string, 2: string}|null the page, what it was read from and its sha256
     */
    private function page(array $file, array $fields): ?array
    {
        ['uuid' => $uuid, 'locale' => $locale] = $file;
        $entry = $this->db->table('entries')->select(['uuid', 'content_type_uuid', 'status'])
            ->where('uuid', '=', $uuid)->first();
        $field = $fields[(string) ($entry['content_type_uuid'] ?? '')] ?? null;
        if ($entry === null || $entry['status'] === 'deleted' || $field === null) {
            return null; // not there, in the trash, or not built from blocks
        }
        $published = $this->db->table('entry_publications as p')
            ->join('entry_versions as v', 'v.uuid', '=', 'p.version_uuid')
            ->select(['v.uuid', 'v.fields'])
            ->where('p.entry_uuid', '=', $uuid)->where('p.locale', '=', $locale)->first();
        $draft = $published !== null ? null : $this->db->table('entry_drafts')->select(['fields'])
            ->where('entry_uuid', '=', $uuid)->where('locale', '=', $locale)->first();
        if ($published === null && $draft === null) {
            return null;
        }
        $content = BlockContentTypes::decode(($published ?? $draft)['fields']);
        $blocks = is_array($content[$field] ?? null) ? array_values($content[$field]) : [];
        $source = $published !== null ? "page {$uuid} {$locale}" : "draft {$uuid} {$locale}";
        return [
            $file + [
                'title' => self::title($content['title'] ?? null),
                'draft' => $published === null,
                'blocks' => $blocks,
            ],
            $source,
            hash('sha256', self::encode([$published['uuid'] ?? null, $content])),
        ];
    }

    /**
     * The block types this site made, or a theme brought: never Thallo's or an extension's.
     *
     * @param ?list<string> $slugs only these; null: all of them
     * @return list<array<string,mixed>>
     */
    private function ownBlocks(string $theme, ?array $slugs = null): array
    {
        if ($slugs === []) {
            return [];
        }
        $reserved = $this->registry->reservedSlugs($theme);
        $rows = $this->db->table('block_types')->select(self::DEFINITION);
        $rows = $slugs === null ? $rows : $rows->whereIn('slug', $slugs);
        return array_values(array_filter(
            $rows->orderBy('label', 'ASC')->orderBy('slug', 'ASC')->get(),
            static fn (array $row): bool => !in_array((string) $row['slug'], $reserved, true),
        ));
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private static function definition(array $row): array
    {
        foreach (self::JSON as $key) {
            $row[$key] = is_string($row[$key] ?? null) ? json_decode($row[$key], true) : ($row[$key] ?? null);
        }
        return $row;
    }

    private static function title(mixed $title): ?string
    {
        return is_string($title) && trim($title) !== '' ? $title : null;
    }

    private static function encode(mixed $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
