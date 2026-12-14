<?php

declare(strict_types=1);

namespace Thallo\Core\Content\Blocks\Sources;

use Glueful\Database\Connection;
use Thallo\Contracts\Content\LiveContentLock;
use Thallo\Core\Content\Live\LiveWrite;
use Thallo\Core\Content\Repositories\ReferenceProjectionRepository;
use Thallo\Core\Content\Repositories\VersionRepository;

/**
 * The published version of every non-deleted entry whose type carries blocks, persisted by
 * append-and-repoint: a rewrite becomes a NEW version the publication points at, the previous
 * version stays what it was (the restore projection replays migrations per era). A rewrite is not
 * a new publication: the entry keeps its publication date and publisher. Block-type migrations,
 * style class jobs and the settings conversion write published content through it. With
 * `$trashed`, the publications of entries in the trash instead (a restore brings them back as
 * they are), which only the settings conversion reads; their references stay cleared.
 */
final class PublishedEntriesSource implements BlockDocumentSource
{
    public const ID = 'entry_published';
    public const TRASHED_ID = 'entry_published_trashed';

    public function __construct(
        private readonly Connection $db,
        private readonly BlockContentTypes $types,
        private readonly VersionRepository $versions,
        private readonly ReferenceProjectionRepository $references,
        private readonly bool $trashed = false,
        /** The lock on live content; null = not taken (tests, minimal wiring). */
        private readonly ?LiveContentLock $live = null,
    ) {
    }

    public function id(): string
    {
        return $this->trashed ? self::TRASHED_ID : self::ID;
    }

    public function each(callable $fn): void
    {
        foreach ($this->types->all() as $type) {
            $rows = $this->db->table('entry_publications as p')
                ->join('entries as e', 'e.uuid', '=', 'p.entry_uuid')
                ->select(['p.entry_uuid', 'p.locale', 'p.version_uuid'])
                ->where('e.content_type_uuid', '=', $type['uuid'])
                ->where('e.status', $this->trashed ? '=' : '!=', 'deleted')
                // Publication order, never storage order: a job that stops part-way has done the
                // same documents on every run and every database.
                ->orderBy('p.id')
                ->get();
            foreach ($rows as $row) {
                $version = $this->versions->findVersionByUuid((string) $row['version_uuid']);
                if ($version === null) {
                    continue;
                }
                $fn(new DocumentRef(
                    $this->id(),
                    (string) $row['entry_uuid'],
                    (string) $row['locale'],
                    (string) $row['version_uuid'],
                    $type['schema'],
                    (array) $version['fields'],
                    [
                        'content_type' => $type['slug'],
                        'entry_uuid' => (string) $row['entry_uuid'],
                        'schema_version' => $type['schema_version'],
                    ],
                ));
            }
        }
    }

    public function persist(DocumentRef $ref, array $fields, ?string $actor = null): bool
    {
        $written = false;
        $rewrite = function () use ($ref, $fields, $actor, &$written): void {
            $entry = $ref->sourceId;
            $locale = (string) $ref->locale;
            $number = $this->versions->reserveNextVersionNumber($entry, $locale);
            $current = $this->versions->findPublication($entry, $locale);
            if ($current === null || (string) $current['version_uuid'] !== $ref->revision) {
                return; // moved on: another publication landed since the read
            }
            $newUuid = $this->versions->appendVersion(
                $entry,
                $locale,
                $number,
                $fields,
                (int) ($ref->meta['schema_version'] ?? 1),
                $actor,
            );
            // The read's publication row is held by the version lock above; only its pointer moves.
            $this->versions->repoint($entry, $locale, $newUuid);
            if (!$this->trashed) {
                // Trash cleared the entry's references; a restore rebuilds them.
                $this->references->rebuildForEntry($entry, $ref->schema, $fields, $locale);
            }
            $written = true;
        };
        $this->db->transaction(fn () => LiveWrite::under($this->live, $rewrite));
        return $written;
    }
}
