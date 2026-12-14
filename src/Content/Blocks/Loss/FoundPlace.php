<?php

declare(strict_types=1);

namespace Thallo\Core\Content\Blocks\Loss;

use Thallo\Core\Content\Blocks\Sources\EntryDraftsSource;
use Thallo\Core\Content\Blocks\Sources\PublishedEntriesSource;

/**
 * One place where a block that is looked for was found, as a line of text. A large site can have tens of thousands,
 * and an array for each would end PHP. Its name is kept apart: the source, the document, and the language where the
 * document has one.
 *
 * @phpstan-type Place array{source: string, id: string, locale: ?string, mark: string, blocks: list<string>,
 *     seen: bool, scheduled_for: ?string}
 */
final class FoundPlace
{
    private const MARK = 32;

    /**
     * @param string $mark of the document that was read, in hexadecimal ({@see DocumentMarks})
     * @param bool $isSeen whether visitors see it, or will once it is published as scheduled
     * @param list<string> $blocks
     */
    public static function pack(string $mark, bool $isSeen, ?string $scheduledFor, array $blocks): string
    {
        return $mark . ($isSeen ? '1' : '0') . implode(' ', [(string) $scheduledFor, ...$blocks]);
    }

    public static function mark(string $packed): string
    {
        return substr($packed, 0, self::MARK);
    }

    public static function isSeen(string $packed): bool
    {
        return $packed[self::MARK] === '1';
    }

    public static function source(string $name): string
    {
        return substr($name, 0, (int) strpos($name, ':'));
    }

    /** @return Place */
    public static function read(string $name, string $packed): array
    {
        [$source, $id] = explode(':', $name, 2);
        $locale = null;
        if (in_array($source, [PublishedEntriesSource::ID, EntryDraftsSource::ID], true)) {
            [$id, $locale] = explode(':', $id, 2);
        }
        $blocks = explode(' ', substr($packed, self::MARK + 1));
        $scheduledFor = array_shift($blocks);
        return [
            'source' => $source,
            'id' => $id,
            'locale' => $locale,
            'mark' => self::mark($packed),
            'blocks' => $blocks,
            'seen' => self::isSeen($packed),
            'scheduled_for' => $scheduledFor === '' ? null : $scheduledFor,
        ];
    }
}
