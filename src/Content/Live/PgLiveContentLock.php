<?php

declare(strict_types=1);

namespace Thallo\Core\Content\Live;

use Glueful\Database\Connection;
use Glueful\Database\Exceptions\ExceptionClassifier;
use Glueful\Database\Exceptions\RetryableTransactionFailureInterface;
use Glueful\Database\Transaction\TransactionManager;
use Thallo\Contracts\Content\LiveContentBusy;
use Thallo\Contracts\Content\LiveContentLock;
use Thallo\Contracts\Content\LiveContentLost;

/**
 * The lock on live content: a PostgreSQL advisory lock of the transaction that writes, on the site's own
 * connection (docs/internal/palette-lock-order.md).
 *
 * Nothing here remembers whether it is held. A rollback to a savepoint lets go of what was taken after it,
 * and a new connection holds nothing, so the database is asked, or the lock simply taken again.
 */
final class PgLiveContentLock implements LiveContentLock
{
    private const POLL_MS = 100;

    /** What PostgreSQL says to another isolation level after the first query, or in a savepoint. */
    private const TOO_LATE = '25001';

    /** How long files may take to change while everybody who publishes waits. */
    private const IDLE = '2min';

    /** Each statement then sees what was committed before it, so the last look sees what was published in the wait. */
    private const READ_COMMITTED = 'SET TRANSACTION ISOLATION LEVEL READ COMMITTED';

    public function __construct(private readonly Connection $db, private readonly float $waitSeconds = 10.0)
    {
    }

    public function whileWriting(callable $write): mixed
    {
        return $this->inTransaction(function () use ($write): mixed {
            $this->ask('SELECT pg_advisory_xact_lock_shared(?)');
            return $write();
        });
    }

    public function whileNobodyWrites(callable $work): mixed
    {
        return $this->inTransaction(function () use ($work): mixed {
            $this->readCommitted();
            if (!$this->isHeld('ExclusiveLock')) {
                if ($this->isHeld('ShareLock')) {
                    // Two that each held it shared would wait for one another.
                    throw new \LogicException(
                        'This transaction holds the lock on live content as a writer; take it alone first.',
                    );
                }
                $this->waitForIt();
            }
            return $work();
        });
    }

    public function changeFilesWhileNobodyWrites(
        callable $check,
        callable $change,
        ?callable $wasLost = null,
    ): mixed {
        if ($this->db->hasActiveTransaction()) {
            throw new \LogicException('Files are changed outside any transaction: it would not take them back.');
        }
        // Not Connection::transaction(), which runs its work again after a deadlock or a lost connection.
        // This one is kept: after a reconnect the connection would hand out another.
        $transaction = $this->db->getTransactionManager();
        try {
            $transaction->begin();
        } catch (\PDOException $e) {
            Connection::rollBackAbandonedTransactions();
            throw new LiveContentLost($e);
        }
        try {
            $this->db->getPDO()->exec(self::READ_COMMITTED); // whatever the host's default is
            // It stands idle while the files are changed, for longer than the host may allow. Not for ever: if
            // this process hangs, nobody can publish. The second limit is new in PostgreSQL 17.
            $this->db->getPDO()->exec("SELECT set_config(name, CASE name WHEN 'transaction_timeout' THEN '0'"
                . " ELSE '" . self::IDLE . "' END, true) FROM pg_settings"
                . " WHERE name IN ('idle_in_transaction_session_timeout', 'transaction_timeout')");
            $this->waitForIt();
            $check();
            if (!$this->isStillHeld()) {
                throw new LiveContentLost();
            }
        } catch (\Throwable $e) {
            $isGone = !$this->abandon($transaction);
            throw $e instanceof \PDOException && ($isGone || $this->isTransient($e)) ? new LiveContentLost($e) : $e;
        }
        try {
            $answer = $change();
        } catch (\Throwable $e) {
            $this->abandon($transaction);
            throw $e;
        }
        $wasHeld = $this->isStillHeld();
        try {
            $transaction->commit(); // lets go of it
        } catch (\PDOException) {
            $wasHeld = false;
            Connection::rollBackAbandonedTransactions();
        }
        if (!$wasHeld && $wasLost !== null) {
            $wasLost();
        }
        return $answer;
    }

    private function inTransaction(callable $work): mixed
    {
        return $this->db->withinTransaction() ? $work() : $this->db->transaction($work);
    }

    /**
     * Whatever the host's default is. A transaction that keeps the snapshot of its first query would not see what is
     * published while it waits. Where it has made that query already, the level can no longer be changed. It is not
     * asked for the level first: the answer would count as a query.
     */
    private function readCommitted(): void
    {
        try {
            $this->db->getPDO()->exec(self::READ_COMMITTED); // changes nothing where it is that
        } catch (\PDOException $e) {
            throw $e->getCode() !== self::TOO_LATE ? $e : new \LogicException(
                'This transaction has read something already and keeps to that, so it would not see what is published '
                    . 'now. Begin it as READ COMMITTED.',
                previous: $e,
            );
        }
    }

    /** Asks again and again: one that stood in line for it would hold up every writer behind it. */
    private function waitForIt(): void
    {
        $deadline = hrtime(true) + (int) ($this->waitSeconds * 1e9); // whatever is done to the clock
        while ($this->ask('SELECT pg_try_advisory_xact_lock(?)') !== true) {
            $left = $deadline - hrtime(true);
            if ($left <= 0) {
                throw new LiveContentBusy();
            }
            usleep((int) min(self::POLL_MS * 1000, ceil($left / 1000)));
        }
    }

    /** @param 'ExclusiveLock'|'ShareLock' $mode */
    private function isHeld(string $mode): bool
    {
        return $this->ask(
            "SELECT EXISTS (SELECT 1 FROM pg_locks WHERE pid = pg_backend_pid() AND locktype = 'advisory'"
                . " AND granted AND classid = 0 AND objid = ? AND objsubid = 1 AND mode = '{$mode}')",
        ) === true;
    }

    /** No answer is a no: the connection is gone, or its transaction has failed and let go of it. */
    private function isStillHeld(): bool
    {
        try {
            return $this->isHeld('ExclusiveLock');
        } catch (\PDOException) {
            return false;
        }
    }

    /** A deadlock, say: the server let go of everything, and another try may go well. */
    private function isTransient(\PDOException $e): bool
    {
        return (new ExceptionClassifier())->classify($e, $this->db->getDriverName())
            instanceof RetryableTransactionFailureInterface;
    }

    /**
     * Rolls back, whatever state it is in: what went wrong before is what counts.
     *
     * @return bool false when the connection is gone. The framework then still takes the transaction for an
     *     open one, and would neither reconnect nor begin another: its own way out is what it does at the
     *     end of a request. No other is open: this one was the outermost, and the lock on theme changes has a
     *     connection the framework does not know of.
     */
    private function abandon(TransactionManager $transaction): bool
    {
        try {
            while ($transaction->isActive()) {
                $transaction->rollback();
            }
            return true;
        } catch (\PDOException) {
            Connection::rollBackAbandonedTransactions();
            return false;
        }
    }

    private function ask(string $sql): mixed
    {
        $statement = $this->db->getPDO()->prepare($sql);
        $statement->execute([crc32('thallo:live-content') & 0x7FFFFFFF]);
        return $statement->fetchColumn();
    }
}
