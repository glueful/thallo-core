<?php

declare(strict_types=1);

namespace Thallo\Core\Content\Blocks\Loss;

/**
 * What a search remembers of the documents it read: sixteen bytes for each, one after the other. The first
 * half stands for the document's name, the second for its name and what was read there. As text it took ten
 * times as much, and a workspace can have tens of thousands.
 *
 * PostgreSQL makes both halves ({@see sql()}), and from the second the digest of many documents
 * ({@see sqlDigest()}), which this class makes from what is remembered. So whether anything has changed takes one
 * row from the database, however many documents there are.
 */
final class DocumentMarks
{
    private const BYTES = 16;

    /** How much of a half goes into a digest: what can be added up in PHP without a float. */
    private const DIGEST_BYTES = 7;

    /**
     * @param string $name SQL of the document's name, unique within its source and workspace
     * @param string $mark SQL of what was read there
     * @return string SQL of its sixteen bytes
     */
    public static function sql(string $name, string $mark): string
    {
        return self::half($name) . ' || ' . self::half(self::both($name, $mark));
    }

    /** @return string SQL of {@see digest()}, over all the rows of a group */
    public static function sqlDigest(string $name, string $mark): string
    {
        $bits = 8 * self::DIGEST_BYTES;
        $number = "('x' || encode(substr(" . self::half(self::both($name, $mark)) . ', 1, ' . self::DIGEST_BYTES
            . "), 'hex'))::bit({$bits})::bigint";
        return "count(*) || ':' || coalesce(mod(sum({$number}), " . (1 << $bits) . '), 0)';
    }

    /** The same for the same documents, in whatever order they were read. */
    public static function digest(string $marks): string
    {
        $sum = 0;
        foreach (self::each($marks) as $mark) {
            $number = unpack('J', "\0" . substr($mark, self::BYTES / 2, self::DIGEST_BYTES))[1];
            $sum = ($sum + $number) % (1 << 8 * self::DIGEST_BYTES);
        }
        return self::count($marks) . ":{$sum}";
    }

    public static function count(string $marks): int
    {
        return intdiv(strlen($marks), self::BYTES);
    }

    /** @return list<string> */
    public static function each(string $marks): array
    {
        return $marks === '' ? [] : str_split($marks, self::BYTES);
    }

    /**
     * @param list<string> $marks
     * @return int how many documents they are of; one that has changed has two marks, and one name
     */
    public static function names(array $marks): int
    {
        return count(array_unique(array_map(
            static fn (string $mark): string => substr($mark, 0, self::BYTES / 2),
            $marks,
        )));
    }

    private static function both(string $name, string $mark): string
    {
        return "{$name} || ' ' || {$mark}";
    }

    private static function half(string $sql): string
    {
        return "substr(sha256(convert_to({$sql}, 'UTF8')), 1, " . self::BYTES / 2 . ')';
    }
}
