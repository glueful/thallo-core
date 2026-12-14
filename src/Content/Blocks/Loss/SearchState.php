<?php

declare(strict_types=1);

namespace Thallo\Core\Content\Blocks\Loss;

/**
 * How far a search through one workspace's content has come ({@see BlockPlaceSearch}): what it looks for,
 * what it read, and what it found. It holds no title and nothing of the content, so it can be stored.
 *
 * @phpstan-type Place array{source: string, id: string, locale: ?string, version: string, blocks: list<string>,
 *     seen: bool, scheduled_for: ?string}
 */
final readonly class SearchState
{
    /**
     * @param list<string> $slugs the block types it looks for, from the first step to the last
     * @param array<string,string> $marks place => what was read there, for every place read
     * @param array<string,Place> $places place => what was found, only where one of the blocks is
     * @param string $at the last document read, as the search names it; '' = none yet
     * @param int $progress 0–100; 100 only when it is complete
     * @param string $schemas which block and content types it goes by ({@see BlockPlaceSearch::schemasNow()}):
     *        with others it would look into other fields, at content that is as it was
     */
    public function __construct(
        public array $slugs,
        public array $marks = [],
        public array $places = [],
        public string $at = '',
        public bool $complete = false,
        public int $progress = 0,
        public string $schemas = '',
    ) {
    }

    /** @param list<string> $slugs */
    public static function for(array $slugs, string $schemas = ''): self
    {
        $slugs = array_values(array_unique($slugs));
        sort($slugs);
        return new self($slugs, schemas: $schemas);
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return [
            'slugs' => $this->slugs,
            'marks' => $this->marks,
            // A list: the database does not keep the order of an object's keys.
            'places' => array_values($this->places),
            'at' => $this->at,
            'complete' => $this->complete,
            'progress' => $this->progress,
            'schemas' => $this->schemas,
        ];
    }

    /** @param array<string,mixed> $stored what {@see toArray()} gave */
    public static function fromArray(array $stored): self
    {
        $places = [];
        foreach ($stored['places'] as $place) {
            $places[self::place($place['source'], $place['id'], $place['locale'])] = [
                'source' => $place['source'],
                'id' => $place['id'],
                'locale' => $place['locale'],
                'version' => $place['version'],
                'blocks' => $place['blocks'],
                'seen' => $place['seen'],
                'scheduled_for' => $place['scheduled_for'],
            ];
        }
        return new self(
            $stored['slugs'],
            $stored['marks'],
            $places,
            $stored['at'],
            $stored['complete'],
            $stored['progress'],
            $stored['schemas'],
        );
    }

    /** The one name of a place, in the marks and in what was found. */
    public static function place(string $source, string $id, ?string $locale): string
    {
        return "{$source}:{$id}" . ($locale === null ? '' : ":{$locale}");
    }
}
