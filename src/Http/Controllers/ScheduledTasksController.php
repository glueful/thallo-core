<?php

declare(strict_types=1);

namespace Thallo\Core\Http\Controllers;

use Thallo\Core\Content\Scheduling\SchedulerOutcomeStore;
use Thallo\Core\Http\DTOs\ErrorResponse;
use Thallo\Core\Http\DTOs\Responses\RunTaskResultData;
use Thallo\Core\Http\DTOs\Responses\ScheduledTaskListData;
use Cron\CronExpression;
use Glueful\Bootstrap\ApplicationContext;
use Glueful\Http\Response;
use Glueful\Queue\QueueManager;
use Glueful\Routing\Attributes\ApiOperation;
use Glueful\Routing\Attributes\ApiResponse;
use Glueful\Scheduler\JobScheduler;
use Glueful\Scheduler\ResolvedJob;

/**
 * Admin Utilities › Scheduled tasks — list the application's recurring jobs and run one on demand.
 *
 * The jobs are DEFINED IN CODE (config/schedule.php) — the framework scheduler is config/CLI-driven,
 * so this page reads that declaration (the source of truth) rather than the DB. `enabled` is the
 * configured state (read-only) and `next_run` is computed from the cron expression. "Run now"
 * ENQUEUES the job onto its queue (async) instead of running it synchronously, so heavy jobs (backup,
 * cleanup) don't block the request. Each row also carries the task's latest recorded outcome (scheduler
 * failures design, "Scheduled Tasks page"): its stable id from the scheduler's inventory, last success
 * and failure, the error while it is failing, and the shell command that re-runs it (the only run that
 * updates the outcome; a queued "Run now" doesn't). Enable/disable is intentionally out of scope (it
 * needs a DB-backed scheduler). Gated by `system.access`.
 */
final class ScheduledTasksController
{
    /** @var \Closure(): list<ResolvedJob> */
    private readonly \Closure $inventory;

    /** @var \Closure(): mixed */
    private readonly \Closure $entries;

    /**
     * @param \Closure(): list<ResolvedJob>|null $inventory The task inventory; the framework's by default
     * @param \Closure(): mixed|null $entries The `schedule.jobs` entries; the app config's by default
     */
    public function __construct(
        private readonly ApplicationContext $context,
        private readonly SchedulerOutcomeStore $outcomes,
        ?\Closure $inventory = null,
        ?\Closure $entries = null,
    ) {
        $this->inventory = $inventory ?? fn (): array => JobScheduler::inventory($this->context);
        $this->entries = $entries ?? fn (): mixed => config($this->context, 'schedule.jobs', []);
    }

    /** GET /v1/admin/scheduled-tasks */
    #[ApiOperation(
        summary: 'List scheduled tasks',
        description: 'The recurring jobs from config/schedule.php — name, cron schedule, computed '
            . 'next run, configured enabled state, handler, and queue — with each task\'s stable id, latest '
            . 'recorded success and failure, the error while it is failing, and the shell command that '
            . 're-runs it. `id` and `rerun_command` are null for a task the scheduler does not run or that '
            . 'shares its id with another. When the outcomes can\'t be read the tasks are still listed, '
            . 'without them, and `outcomes_unavailable` is true. Requires `system.access`.',
        tags: ['Utilities'],
    )]
    #[ApiResponse(200, schema: ScheduledTaskListData::class, description: 'Scheduled tasks.')]
    public function index(): Response
    {
        // The ids come from the scheduler's own inventory, matched to each config entry by its
        // position. Unreadable inventory or outcomes leave the list up, without the outcome fields.
        $unavailable = false;
        try {
            $byIndex = [];
            foreach (($this->inventory)() as $resolved) {
                if ($resolved->configIndex !== null) {
                    $byIndex[$resolved->configIndex] = $resolved;
                }
            }
            $outcomes = $this->outcomes->all();
        } catch (\Throwable) {
            $byIndex = [];
            $outcomes = [];
            $unavailable = true;
        }

        $tasks = [];
        foreach ($this->jobs() as $index => $job) {
            if (isset($job['name'], $job['schedule'])) {
                $tasks[] = $this->present($job, self::idFor($byIndex[$index] ?? null, $job), $outcomes);
            }
        }

        return Response::success(
            ['tasks' => $tasks, 'outcomes_unavailable' => $unavailable],
            'Scheduled tasks retrieved.',
        );
    }

    /** POST /v1/admin/scheduled-tasks/{name}/run */
    #[ApiOperation(
        summary: 'Run a scheduled task now',
        description: 'Queues the task\'s handler onto its queue to run asynchronously (it does not run '
            . 'inline). Requires `system.access`.',
        tags: ['Utilities'],
    )]
    #[ApiResponse(200, schema: RunTaskResultData::class, description: 'Task queued.')]
    #[ApiResponse(404, schema: ErrorResponse::class, envelope: false, description: 'No such task.')]
    #[ApiResponse(422, schema: ErrorResponse::class, envelope: false, description: 'Task has no runnable handler.')]
    public function run(string $name): Response
    {
        $job = $this->find($name);
        if ($job === null) {
            return Response::notFound('No such scheduled task.');
        }

        $handler = isset($job['handler_class']) ? (string) $job['handler_class'] : '';
        if ($handler === '' || !class_exists($handler)) {
            return Response::error('This task has no runnable handler.', 422);
        }

        $params = isset($job['parameters']) && is_array($job['parameters']) ? $job['parameters'] : [];
        $queue = isset($job['queue']) && is_string($job['queue']) ? $job['queue'] : null;

        // Enqueue (async) rather than run inline, on the framework's default connection (`database`
        // unless QUEUE_CONNECTION says otherwise), so the job runs when a worker picks it up.
        try {
            QueueManager::setContext($this->context);
            $jobId = QueueManager::createDefault()->push($handler, $params, $queue);
        } catch (\Throwable $e) {
            return Response::error('Could not queue the task: ' . $e->getMessage(), 500);
        }

        return Response::success(['name' => $name, 'job_id' => (string) $jobId], "Queued “{$name}” to run.");
    }

    /**
     * The `schedule.jobs` entries, keyed by their position in the list (the inventory's configIndex).
     *
     * @return array<int,array<string,mixed>>
     */
    private function jobs(): array
    {
        $jobs = ($this->entries)();
        if (!is_array($jobs)) {
            return [];
        }

        return array_filter($jobs, 'is_array');
    }

    /**
     * The task's stable id, or null when the scheduler doesn't run this entry (disabled, incomplete,
     * no handler) or another task shares its id, so its outcomes can't be told apart.
     *
     * @param array<string,mixed> $job
     */
    private static function idFor(?ResolvedJob $resolved, array $job): ?string
    {
        if ($resolved === null || $resolved->ambiguous || $resolved->name !== (string) ($job['name'] ?? '')) {
            return null;
        }

        return $resolved->id;
    }

    /** @return array<string,mixed>|null */
    private function find(string $name): ?array
    {
        foreach ($this->jobs() as $job) {
            if ((string) ($job['name'] ?? '') === $name) {
                return $job;
            }
        }

        return null;
    }

    /**
     * @param array<string,mixed> $job
     * @param array<string, array<string, mixed>> $outcomes Recorded outcomes keyed by task id
     * @return array<string,mixed>
     */
    private function present(array $job, ?string $id, array $outcomes): array
    {
        $schedule = (string) ($job['schedule'] ?? '');
        $outcome = $id !== null ? ($outcomes[$id] ?? null) : null;
        $failing = $outcome !== null && $outcome['failing'] === true;
        $error = $failing ? trim((string) ($outcome['last_error'] ?? '')) : '';

        return [
            'name' => (string) ($job['name'] ?? ''),
            'description' => (string) ($job['description'] ?? ''),
            'schedule' => $schedule,
            'next_run' => $this->nextRun($schedule),
            'enabled' => (bool) ($job['enabled'] ?? true),
            'handler_class' => (string) ($job['handler_class'] ?? ''),
            'queue' => (string) ($job['queue'] ?? ''),
            'id' => $id,
            'last_success_at' => self::isoFromMicros($outcome['last_success_us'] ?? null),
            'last_failure_at' => self::isoFromMicros($outcome['last_failure_us'] ?? null),
            'failing' => $failing,
            'last_error' => $error !== '' ? $error : null,
            'rerun_command' => $id !== null ? 'php glueful queue:scheduler run --job=' . escapeshellarg($id) : null,
        ];
    }

    /** ISO 8601 (UTC) for a microsecond timestamp. */
    private static function isoFromMicros(mixed $us): ?string
    {
        if ($us === null) {
            return null;
        }

        return gmdate(DATE_ATOM, intdiv((int) $us, 1_000_000));
    }

    private function nextRun(string $schedule): ?string
    {
        if ($schedule === '') {
            return null;
        }
        try {
            return (new CronExpression($schedule))->getNextRunDate()->format('c');
        } catch (\Throwable) {
            return null;
        }
    }
}
