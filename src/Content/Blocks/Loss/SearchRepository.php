<?php

declare(strict_types=1);

namespace Thallo\Core\Content\Blocks\Loss;

use Glueful\Database\Connection;
use Glueful\Helpers\Utils;
use Thallo\Contracts\Themes\ContentLossUnavailable;

/**
 * The stored searches for blocks that a change would hide. One belongs to the user who started it and lives
 * an hour, however often it goes on. The table is the installation's: one change can reach several
 * workspaces, and a search has a state for each. It has ids only, never a title or any content.
 */
final class SearchRepository
{
    public const SECONDS = 3600;

    private const TABLE = 'block_searches';

    /** PostgreSQL's code for a table that is not there. */
    private const NO_TABLE = '42P01';

    public function __construct(private readonly Connection $db)
    {
    }

    /**
     * @param string $about which change it is for
     * @param array<string,SearchState> $states by workspace; '' = the one it was started in
     * @return string its uuid
     */
    public function create(string $user, string $about, array $states): string
    {
        $this->expire();
        $uuid = Utils::generateNanoID();
        self::inTable(fn () => $this->db->table(self::TABLE)->insert([
            'uuid' => $uuid,
            'user_uuid' => $user,
            'about' => $about,
            'state' => self::encode($states),
            'created_at' => gmdate('Y-m-d H:i:s'),
        ]));
        return $uuid;
    }

    /**
     * @return array{uuid: string, about: string, states: array<string,SearchState>, revision: string}|null null
     *     for one that is not there, too old or another user's. Every save gives it another revision
     */
    public function find(string $uuid, string $user): ?array
    {
        $row = self::inTable(fn (): ?array => $this->db->table(self::TABLE)
            ->selectRaw('uuid, about, state, xmin::text AS revision')
            ->where('uuid', '=', $uuid)
            ->where('user_uuid', '=', $user)
            ->where('created_at', '>=', self::oldest())
            ->first());
        return $row === null ? null : [
            'uuid' => (string) $row['uuid'],
            'about' => (string) $row['about'],
            'states' => array_map(
                SearchState::fromArray(...),
                json_decode((string) $row['state'], true, 512, JSON_THROW_ON_ERROR),
            ),
            'revision' => (string) $row['revision'],
        ];
    }

    /**
     * @param array<string,SearchState> $states
     * @param ?string $revision the one these states go on from; null = whatever is there
     * @return bool false where {@see find()} would find nothing, or another revision: then nothing is stored
     */
    public function save(string $uuid, string $user, array $states, ?string $revision = null): bool
    {
        $search = $this->db->table(self::TABLE)
            ->where('uuid', '=', $uuid)
            ->where('user_uuid', '=', $user)
            ->where('created_at', '>=', self::oldest());
        if ($revision !== null) {
            $search->where('xmin', '=', $revision);
        }
        return $search->update(['state' => self::encode($states)]) > 0;
    }

    /**
     * Deletes those that are too old. Every new one does it, and so does a daily job, for whoever never starts
     * another ({@see \Thallo\Core\Content\Console\PrunePaletteHistoryCommand}).
     */
    public function expire(): int
    {
        return self::inTable(
            fn (): int => (int) $this->db->table(self::TABLE)->where('created_at', '<', self::oldest())->delete(),
        );
    }

    /**
     * @template T
     * @param \Closure(): T $query
     * @return T
     * @throws ContentLossUnavailable where the table is not there yet: the new code runs before its migrations have
     */
    private static function inTable(\Closure $query): mixed
    {
        try {
            return $query();
        } catch (\Throwable $e) {
            for ($why = $e; $why !== null; $why = $why->getPrevious()) {
                if ($why instanceof \PDOException && ($why->errorInfo[0] ?? null) === self::NO_TABLE) {
                    throw ContentLossUnavailable::beforeMigrations($e);
                }
            }
            throw $e;
        }
    }

    /** @param array<string,SearchState> $states */
    private static function encode(array $states): string
    {
        return json_encode(
            array_map(static fn (SearchState $state): array => $state->toArray(), $states),
            JSON_THROW_ON_ERROR,
        );
    }

    private static function oldest(): string
    {
        return gmdate('Y-m-d H:i:s', time() - self::SECONDS);
    }
}
