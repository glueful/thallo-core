<?php

declare(strict_types=1);

namespace Thallo\Core\Content\Starter;

use Glueful\Database\Connection;
use Thallo\Contracts\Content\LiveContentLock;
use Thallo\Core\Content\Live\LiveWrite;

final class StarterTransaction
{
    public function __construct(
        private readonly Connection $connection,
        /** The lock on live content; null = not taken (tests, minimal wiring). */
        private readonly ?LiveContentLock $live = null,
    ) {
    }

    public function run(callable $fn): mixed
    {
        $baseline = $this->connection->transactionLevel();
        try {
            // First, since the kinds write block types and content alike (docs/internal/palette-lock-order.md).
            return $this->connection->transaction(fn (): mixed => LiveWrite::under($this->live, $fn));
        } catch (\Throwable $e) {
            while ($this->connection->transactionLevel() > $baseline) {
                $this->connection->getTransactionManager()->rollback();
            }
            throw $e;
        }
    }

    public function afterCommit(callable $effect): void
    {
        $this->connection->afterCommit($effect);
    }
}
