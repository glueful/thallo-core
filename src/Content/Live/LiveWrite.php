<?php

declare(strict_types=1);

namespace Thallo\Core\Content\Live;

use Thallo\Contracts\Content\LiveContentLock;

/** How every writer of live content takes the lock on it. */
final class LiveWrite
{
    /**
     * @template T
     * @param ?LiveContentLock $live null where a test builds the writer by hand: then without the lock
     * @param callable():T $write
     * @return T
     */
    public static function under(?LiveContentLock $live, callable $write): mixed
    {
        return $live === null ? $write() : $live->whileWriting($write);
    }
}
