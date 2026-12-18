<?php

declare(strict_types=1);

namespace Thallo\Core\Content\Patterns;

/** A starter page cannot be given just now, and nothing of it was inserted. The message says why. */
final class StarterPageNotReady extends \RuntimeException
{
    /** @param int $status 503 when trying again can help, 422 when the page does not suit this site */
    public function __construct(string $message, public readonly int $status = 503, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
