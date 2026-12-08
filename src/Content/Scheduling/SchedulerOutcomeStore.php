<?php

declare(strict_types=1);

namespace Thallo\Core\Content\Scheduling;

use Glueful\Database\Connection;

/**
 * Serialized reads and writes of `thallo_scheduler_task_outcomes`, one row per scheduled task id.
 *
 * Every write is one transaction: insert the row if it is missing (ignoring the conflict), re-read
 * it locked (`FOR UPDATE` where the driver has it; SQLite serializes writers), apply the change,
 * and write it back. Two processes recording the same task therefore queue on the row (or, for a
 * first record, on the uncommitted key), and neither update is lost.
 *
 * The table is install-wide (never tenant-scoped). Not final: a test substitutes a store whose
 * record() throws, to prove the recorder swallows it.
 */
class SchedulerOutcomeStore
{
    public const TABLE = 'thallo_scheduler_task_outcomes';

    /** The columns a change may write back. */
    private const FIELDS = [
        'last_success_us', 'last_failure_us', 'last_error', 'last_exception_class',
        'last_failure_phase', 'last_release_error', 'failing',
    ];

    public function __construct(private readonly Connection $db)
    {
    }

    /**
     * Record one run's outcome, ordered by its finish time (SchedulerOutcomes::apply()).
     *
     * @param array{ok: bool, finished_us: int, error?: string, exception_class?: string,
     *     phase?: string, release_error?: ?string} $outcome
     */
    public function record(string $jobId, string $name, string $source, array $outcome): void
    {
        $this->inLockedRow(
            $jobId,
            $name,
            $source,
            static fn (array $row): array => SchedulerOutcomes::apply($row, $outcome),
        );
    }

    /**
     * Run `$change` on the task's row inside one transaction, the row created if missing and held
     * locked until the change is written back.
     *
     * @param \Closure(array<string, mixed>): array<string, mixed> $change
     */
    public function inLockedRow(string $jobId, string $name, string $source, \Closure $change): void
    {
        $this->db->transaction(function () use ($jobId, $name, $source, $change): void {
            $now = gmdate('Y-m-d H:i:s');

            // Insert-if-missing through the driver's own ignore-conflict insert (ON CONFLICT DO
            // NOTHING on PostgreSQL, INSERT IGNORE / INSERT OR IGNORE elsewhere): the builder's
            // upsert() targets an `id` column this table doesn't have. `failing` takes its default.
            $columns = ['job_id', 'name', 'source', 'updated_at'];
            $this->db->query()->executeModification(
                $this->db->getDriver()->insertIgnore(self::TABLE, $columns),
                [$jobId, $name, $source, $now],
            );

            $row = $this->db->table(self::TABLE)
                ->where('job_id', '=', $jobId)
                ->lockForUpdate()
                ->first();
            if ($row === null) {
                throw new \RuntimeException("Scheduler outcome row {$jobId} is missing after insert.");
            }

            $next = $change(self::normalize($row));

            $update = ['name' => $name, 'source' => $source, 'updated_at' => $now];
            foreach (self::FIELDS as $field) {
                if (array_key_exists($field, $next)) {
                    $update[$field] = $next[$field];
                }
            }
            $this->db->table(self::TABLE)->where('job_id', '=', $jobId)->update($update);
        });
    }

    /**
     * Every recorded task, keyed by job id. A read error throws: the caller must be able to tell
     * "nothing recorded" from "unreadable".
     *
     * @return array<string, array<string, mixed>>
     */
    public function all(): array
    {
        $rows = $this->db->table(self::TABLE)->orderBy('job_id')->get();

        $all = [];
        foreach ($rows as $row) {
            $row = self::normalize($row);
            $all[(string) $row['job_id']] = $row;
        }

        return $all;
    }

    /**
     * Driver-neutral types: integer times, a real boolean verdict.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function normalize(array $row): array
    {
        foreach (['last_success_us', 'last_failure_us'] as $time) {
            $row[$time] = isset($row[$time]) ? (int) $row[$time] : null;
        }
        $failing = $row['failing'] ?? false;
        $row['failing'] = is_string($failing)
            ? in_array(strtolower($failing), ['1', 't', 'true'], true)
            : (bool) $failing;

        return $row;
    }
}
