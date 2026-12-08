<?php

declare(strict_types=1);

namespace Thallo\Core\Content\Scheduling;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Scheduler\JobScheduler;
use Glueful\Scheduler\ResolvedJob;

/**
 * The Health page's `scheduled_tasks` check: which scheduled tasks are failing now.
 *
 * Reads today's task inventory and the recorded outcomes, and warns once per failing task (named,
 * with its error and when it last failed and succeeded) and once per group of tasks that share an
 * id, which the recorder cannot track. A record whose task no longer exists is ignored. If either
 * source can't be read the check is `unknown`, never a quiet ok.
 */
final class ScheduledTasksHealthCheck
{
    /** @var \Closure(): list<ResolvedJob> */
    private readonly \Closure $inventory;

    /**
     * @param \Closure(): list<ResolvedJob>|null $inventory The task inventory; the framework's by default
     */
    public function __construct(
        private readonly ApplicationContext $context,
        private readonly SchedulerOutcomeStore $store,
        ?\Closure $inventory = null,
    ) {
        $this->inventory = $inventory ?? fn (): array => JobScheduler::inventory($this->context);
    }

    /** @return array{status: string, message: string, issues?: list<string>} */
    public function check(): array
    {
        try {
            $jobs = ($this->inventory)();
            $outcomes = $this->store->all();
        } catch (\Throwable $e) {
            return [
                'status' => 'unknown',
                'message' => 'Scheduled task outcomes are unavailable.',
                'issues' => [$e->getMessage()],
            ];
        }

        $issues = [...$this->collisionIssues($jobs), ...$this->failureIssues($jobs, $outcomes)];
        if ($issues === []) {
            return ['status' => 'ok', 'message' => 'No recorded scheduled-task failures.'];
        }

        return [
            'status' => 'warning',
            'message' => count($issues) === 1
                ? '1 scheduled-task problem.'
                : count($issues) . ' scheduled-task problems.',
            'issues' => $issues,
        ];
    }

    /**
     * One issue per resolved id that more than one task claims, grouped by id (never by name: two
     * differently named tasks can both declare `id: nightly`).
     *
     * @param list<ResolvedJob> $jobs
     * @return list<string>
     */
    private function collisionIssues(array $jobs): array
    {
        $groups = [];
        foreach ($jobs as $job) {
            if ($job->ambiguous) {
                $groups[$job->id][] = $job->name;
            }
        }

        $issues = [];
        foreach ($groups as $id => $names) {
            $issues[] = sprintf(
                "%d scheduled tasks share the id %s (%s), so their failures can't be tracked. "
                . 'Give each a unique `id` in config/schedule.php.',
                count($names),
                $id,
                implode(', ', $names),
            );
        }

        return $issues;
    }

    /**
     * @param list<ResolvedJob> $jobs
     * @param array<string, array<string, mixed>> $outcomes
     * @return list<string>
     */
    private function failureIssues(array $jobs, array $outcomes): array
    {
        $failing = [];
        foreach ($jobs as $job) {
            $row = $outcomes[$job->id] ?? null;
            if (!$job->ambiguous && $row !== null && $row['failing'] === true) {
                $failing[] = [$job, $row];
            }
        }
        usort(
            $failing,
            static fn (array $a, array $b): int => ($b[1]['last_failure_us'] ?? 0) <=> ($a[1]['last_failure_us'] ?? 0),
        );

        $now = time();
        $issues = [];
        foreach ($failing as [$job, $row]) {
            $label = str_starts_with($job->id, 'db:') ? $job->name . ' (stored task)' : $job->name;
            $issue = sprintf(
                '%s failed %s: %s',
                $label,
                self::when($row['last_failure_us'] ?? null, $now),
                self::sentence((string) ($row['last_error'] ?? '')),
            );
            $issue .= isset($row['last_success_us'])
                ? sprintf(' Last succeeded %s.', self::when($row['last_success_us'], $now))
                : ' It has never succeeded.';
            $issue .= match ($row['last_failure_phase'] ?? null) {
                'release' => ' The task ran, but its lock could not be released.',
                'acquire' => ' The task did not run: its lock could not be acquired.',
                default => '',
            };
            $issues[] = $issue;
        }

        return $issues;
    }

    /**
     * The error as a sentence, so the fixed copy after it reads apart from it: a period added
     * unless it already ends in . ! or ?, and "(no error message)" for an empty one.
     */
    private static function sentence(string $error): string
    {
        $error = trim($error);
        if ($error === '') {
            return '(no error message).';
        }

        return preg_match('/[.!?]$/u', $error) === 1 ? $error : $error . '.';
    }

    /** The heartbeat's relative wording ("5 min ago"), for a microsecond timestamp. */
    private static function when(mixed $us, int $now): string
    {
        if ($us === null) {
            return 'at an unknown time';
        }
        $age = max(0, $now - intdiv((int) $us, 1_000_000));

        return $age < 60 ? 'just now' : SchedulerHeartbeat::age($age) . ' ago';
    }
}
