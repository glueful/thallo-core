<?php

declare(strict_types=1);

namespace Thallo\Core\Content\Blocks\Sources;

use Glueful\Database\Connection;
use Thallo\Contracts\Content\LiveContentLock;
use Thallo\Core\Content\Live\LiveWrite;

/**
 * Entry drafts of every non-deleted entry whose type carries blocks; persisted by lock version.
 * With `$trashed`, the drafts of entries in the trash instead (a restore brings them back as they
 * are): only the settings conversion reads those, so a restored entry is never left unconverted.
 */
final class EntryDraftsSource implements BlockDocumentSource
{
    public const ID = 'entry_draft';
    public const TRASHED_ID = 'entry_draft_trashed';

    public function __construct(
        private readonly Connection $db,
        private readonly BlockContentTypes $types,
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
            $rows = $this->db->table('entry_drafts as d')
                ->join('entries as e', 'e.uuid', '=', 'd.entry_uuid')
                ->select(['d.entry_uuid', 'd.locale', 'd.fields', 'd.lock_version'])
                ->where('e.content_type_uuid', '=', $type['uuid'])
                ->where('e.status', $this->trashed ? '=' : '!=', 'deleted')
                ->get();
            foreach ($rows as $row) {
                $fn(new DocumentRef(
                    $this->id(),
                    (string) $row['entry_uuid'],
                    (string) $row['locale'],
                    (string) (int) $row['lock_version'],
                    $type['schema'],
                    BlockContentTypes::decode($row['fields']),
                    ['content_type' => $type['slug']],
                ));
            }
        }
    }

    public function persist(DocumentRef $ref, array $fields, ?string $actor = null): bool
    {
        $expected = (int) $ref->revision;
        $affected = LiveWrite::under($this->live, fn (): int => $this->db->table('entry_drafts')
            ->where('entry_uuid', '=', $ref->sourceId)
            ->where('locale', '=', (string) $ref->locale)
            ->where('lock_version', '=', $expected)
            ->update([
                'fields' => json_encode($fields, JSON_THROW_ON_ERROR),
                'lock_version' => $expected + 1,
                'updated_at' => gmdate('Y-m-d H:i:s'),
            ]));
        return $affected >= 1;
    }
}
