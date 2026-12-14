<?php

declare(strict_types=1);

namespace Thallo\Core\Content\Blocks\Loss;

/**
 * How far a search through one workspace's content has come ({@see BlockPlaceSearch}): what it looks for,
 * what it read, and what it found. It holds no title and nothing of the content, so it can be stored.
 *
 * @phpstan-import-type Place from FoundPlace
 */
final readonly class SearchState
{
    /**
     * @param list<string> $slugs the block types it looks for, from the first step to the last
     * @param array<string,string> $marks source => the {@see DocumentMarks} of every document read there
     * @param array<string,string> $found the name of a place => the {@see FoundPlace}, only where one of the
     *        blocks is
     * @param string $at the last document read, as the search names it; '' = none yet
     * @param int $progress 0–100; 100 only when it is complete
     * @param string $schemas which block and content types it goes by ({@see BlockPlaceSearch::schemasNow()}):
     *        with others it would look into other fields, at content that is as it was
     */
    public function __construct(
        public array $slugs,
        public array $marks = [],
        public array $found = [],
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

    /** How many documents it has read. */
    public function read(): int
    {
        return array_sum(array_map(DocumentMarks::count(...), $this->marks));
    }

    /** @return array<string,Place> name => what was found there */
    public function places(): array
    {
        $places = [];
        foreach ($this->found as $name => $packed) {
            $places[$name] = FoundPlace::read($name, $packed);
        }
        return $places;
    }

    /**
     * @param array<string,string> $digests of each source now ({@see BlockPlaceSearch::digests()})
     * @return list<string> the sources in which a document has changed, has come or is gone since it was read
     */
    public function changedSources(array $digests): array
    {
        return array_keys(array_filter(
            $digests,
            fn (string $now, string $source): bool => DocumentMarks::digest($this->marks[$source] ?? '') !== $now,
            ARRAY_FILTER_USE_BOTH,
        ));
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return [
            'slugs' => $this->slugs,
            'marks' => array_map(base64_encode(...), $this->marks),
            // A list: the database need not keep the order of an object's keys.
            'found' => array_map(
                static fn (string $name, string $packed): string => "{$name} {$packed}",
                array_keys($this->found),
                $this->found,
            ),
            'at' => $this->at,
            'complete' => $this->complete,
            'progress' => $this->progress,
            'schemas' => $this->schemas,
        ];
    }

    /** @param array<string,mixed> $stored what {@see toArray()} gave */
    public static function fromArray(array $stored): self
    {
        $found = [];
        foreach ($stored['found'] as $one) {
            // A layout's name may have a space; what comes after the name starts with the mark.
            preg_match('/\A(.+) ([0-9a-f]{32}[01].*)\z/sU', $one, $parts);
            $found[$parts[1]] = $parts[2];
        }
        return new self(
            $stored['slugs'],
            array_map(base64_decode(...), $stored['marks']),
            $found,
            $stored['at'],
            $stored['complete'],
            $stored['progress'],
            $stored['schemas'],
        );
    }
}
