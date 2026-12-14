<?php

declare(strict_types=1);

namespace Thallo\Core\Content\Blocks\Loss;

use Glueful\Database\Connection;
use Glueful\Database\QueryBuilder;
use Symfony\Component\HttpFoundation\Request;
use Thallo\Contracts\Authorization\PermissionRequirementAuthority;
use Thallo\Contracts\Layouts\LayoutSurfaceRegistry;
use Thallo\Contracts\Themes\ContentLoss;
use Thallo\Contracts\Themes\ContentLossTitles;
use Thallo\Contracts\Themes\WorkspaceOutOfReach;
use Thallo\Core\Content\Blocks\Sources\EntryDraftsSource;
use Thallo\Core\Content\Blocks\Sources\LayoutsSource;
use Thallo\Core\Content\Blocks\Sources\PublishedEntriesSource;
use Thallo\Core\Content\Blocks\Sources\RegionsSource;
use Thallo\Core\Content\Blocks\Sources\SavedSectionsSource;

/**
 * Asks for the right in each workspace, as that workspace gives it, before anything is read there.
 *
 * @phpstan-import-type Row from ContentLoss
 */
final class DbContentLossTitles implements ContentLossTitles
{
    public function __construct(
        private readonly Connection $db,
        private readonly PermissionRequirementAuthority $rights,
        private readonly LayoutSurfaceRegistry $surfaces,
        private readonly LossWorkspaces $workspaces,
    ) {
    }

    public function for(ContentLoss $loss, Request $request): ContentLoss
    {
        return $this->readable($loss, fn (): bool => $this->rights->allows($request, ['content.view']));
    }

    public function forTerminal(ContentLoss $loss): ContentLoss
    {
        return $this->readable($loss, static fn (): bool => true);
    }

    /** @param \Closure(): bool $isAllowed asked in each workspace */
    private function readable(ContentLoss $loss, \Closure $isAllowed): ContentLoss
    {
        $rows = [];
        $hidden = 0;
        foreach ($loss->places as $workspace => $places) {
            $workspace = (string) $workspace;
            $there = array_filter($loss->rows, static fn (array $row): bool => $row['workspace'] === $workspace);
            try {
                $isHere = $this->workspaces->isHere($workspace);
                $titled = $this->workspaces->in($workspace, fn (): ?array => match (true) {
                    !$isAllowed() => null,
                    $isHere => $this->titled($there),
                    default => $this->elsewhere($workspace, $this->titled($there)),
                });
            } catch (WorkspaceOutOfReach) {
                $titled = null;
            }
            $hidden += $titled === null ? $places : 0;
            $rows += $titled ?? [];
        }
        ksort($rows); // the order they had
        return $loss->withRows(array_values($rows), $hidden);
    }

    /**
     * @param array<int,Row> $rows
     * @return array<int,Row>
     */
    private function elsewhere(string $workspace, array $rows): array
    {
        $name = $rows === [] ? null : $this->db->table('tenants')->select(['name'])
            ->where('uuid', '=', $workspace)->first()['name'] ?? null;
        return array_map(static fn (array $row): array => ['workspace_name' => $name, 'link' => null] + $row, $rows);
    }

    /**
     * @param array<int,Row> $rows of one workspace
     * @return array<int,Row>
     */
    private function titled(array $rows): array
    {
        $ids = static fn (string ...$sources): array => array_values(array_unique(array_column(
            array_filter($rows, static fn (array $row): bool => in_array($row['source'], $sources, true)),
            'id',
        )));
        $entries = $ids(PublishedEntriesSource::ID, EntryDraftsSource::ID);
        $types = $entries === [] ? [] : array_column($this->db->table('entries as e')
            ->join('content_types as t', 't.uuid', '=', 'e.content_type_uuid')
            ->selectRaw('e.uuid, t.slug')->whereIn('e.uuid', $entries)->get(), 'slug', 'uuid');
        $titles = [
            PublishedEntriesSource::ID => $this->titlesOf(
                $this->db->table('entry_publications as p')
                    ->join('entry_versions as v', 'v.uuid', '=', 'p.version_uuid'),
                'p',
                'v.fields',
                $ids(PublishedEntriesSource::ID),
            ),
            EntryDraftsSource::ID => $this->titlesOf(
                $this->db->table('entry_drafts as d'),
                'd',
                'd.fields',
                $ids(EntryDraftsSource::ID),
            ),
        ];
        $paths = $this->pathsOf($entries);
        $sections = $ids(SavedSectionsSource::ID);
        $names = $sections === [] ? [] : array_column(
            $this->db->table('saved_sections')->select(['id', 'name'])->whereIn('id', $sections)->get(),
            'name',
            'id',
        );
        return array_map(function (array $row) use ($types, $titles, $paths, $names): array {
            [$source, $id, $locale] = [$row['source'], $row['id'], (string) $row['locale']];
            [$row['title'], $row['link']] = match ($source) {
                LayoutsSource::ID => $this->layout($id),
                RegionsSource::ID => [ucfirst($id), '/regions'],
                SavedSectionsSource::ID => [$names[$id] ?? null, null], // it has no page of its own
                default => [
                    $titles[$source]["{$id}:{$locale}"] ?? $paths["{$id}:{$locale}"] ?? $paths[$id] ?? $id,
                    isset($types[$id]) ? '/content/' . rawurlencode((string) $types[$id]) . '/' . rawurlencode($id)
                        . '?locale=' . rawurlencode($locale) : null,
                ],
            };
            return $row;
        }, $rows);
    }

    /**
     * The titles these documents have themselves: a draft may have another one than the published page.
     *
     * @param list<string> $entries
     * @return array<string,string> entry and language => title, where it has one
     */
    private function titlesOf(
        QueryBuilder $documents,
        string $table,
        string $fields,
        array $entries,
    ): array {
        $titles = [];
        $rows = $entries === [] ? [] : $documents->whereIn("{$table}.entry_uuid", $entries)
            ->selectRaw("{$table}.entry_uuid, {$table}.locale,"
                // Text only, by its quote: the column is json in one table and jsonb in the other.
                . " CASE WHEN ({$fields}->'title')::text LIKE '\"%' THEN {$fields}->>'title' END AS title")
            ->get();
        foreach ($rows as $row) {
            if (trim((string) $row['title']) !== '') {
                $titles["{$row['entry_uuid']}:{$row['locale']}"] = (string) $row['title'];
            }
        }
        return $titles;
    }

    /**
     * @param list<string> $entries
     * @return array<string,string> entry and language, and entry alone => its slug
     */
    private function pathsOf(array $entries): array
    {
        $paths = [];
        $rows = $entries === [] ? [] : $this->db->table('entry_routes')->select(['entry_uuid', 'locale', 'slug'])
            ->whereIn('entry_uuid', $entries)->orderBy('locale', 'ASC')->get();
        foreach ($rows as $row) {
            if ((string) $row['slug'] !== '') {
                $paths["{$row['entry_uuid']}:{$row['locale']}"] = (string) $row['slug'];
                $paths[(string) $row['entry_uuid']] ??= (string) $row['slug'];
            }
        }
        return $paths;
    }

    /** @return array{string, string} */
    private function layout(string $id): array
    {
        [$surface, $target] = explode(':', $id, 2);
        return [
            $this->surfaces->get($surface)?->label($target) ?? $target,
            '/layouts/' . rawurlencode($surface) . '/' . rawurlencode($target),
        ];
    }
}
