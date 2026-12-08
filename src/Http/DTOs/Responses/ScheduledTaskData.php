<?php

declare(strict_types=1);

namespace Thallo\Core\Http\DTOs\Responses;

use Glueful\Http\Contracts\ResponseData;

/**
 * Doc-only shape of one scheduled task ({@see \Thallo\Core\Http\Controllers\ScheduledTasksController}).
 * Sourced from config/schedule.php; `enabled` is the configured state (read-only) and `next_run`
 * is computed from the cron expression. `id` is the scheduler's stable task id (null when the
 * scheduler doesn't run the entry or another task shares the id); the outcome fields are the task's
 * latest recorded success and failure (ISO 8601), with `last_error` set only while `failing`.
 * `rerun_command` re-runs the task from the shell, its id quoted; null when `id` is.
 */
final class ScheduledTaskData implements ResponseData
{
    public function __construct(
        public readonly string $name,
        public readonly string $description,
        public readonly string $schedule,
        public readonly ?string $next_run,
        public readonly bool $enabled,
        public readonly string $handler_class,
        public readonly string $queue,
        public readonly ?string $id,
        public readonly ?string $last_success_at,
        public readonly ?string $last_failure_at,
        public readonly bool $failing,
        public readonly ?string $last_error,
        public readonly ?string $rerun_command,
    ) {
    }
}
