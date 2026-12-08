<?php

declare(strict_types=1);

namespace Thallo\Core\Content\Scheduling;

use Glueful\Events\Scheduler\ScheduledJobFailed;
use Glueful\Events\Scheduler\ScheduledJobSucceeded;
use Psr\Log\LoggerInterface;

/**
 * Listens to the framework's scheduled-task outcome events and keeps each task's latest outcome
 * (scheduler failures design, "Recording").
 *
 * An event marked `ambiguous` (another in-memory task shares its id) is not recorded: its outcomes
 * can't be told apart. A recording that fails is logged and swallowed, so it never changes the run.
 */
final class SchedulerOutcomeRecorder
{
    public function __construct(
        private readonly SchedulerOutcomeStore $store,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    public function __invoke(ScheduledJobSucceeded|ScheduledJobFailed $event): void
    {
        if ($event->ambiguous) {
            return;
        }

        $source = str_starts_with($event->id, 'db:') ? 'database' : 'config';
        $finishedUs = (int) $event->finishedAt->format('Uu');
        $outcome = $event instanceof ScheduledJobFailed
            ? [
                'ok' => false,
                'finished_us' => $finishedUs,
                'error' => $event->error,
                'exception_class' => $event->exceptionClass,
                'phase' => $event->phase,
                'release_error' => $event->releaseError,
            ]
            : ['ok' => true, 'finished_us' => $finishedUs];

        try {
            $this->store->record($event->id, $event->name, $source, $outcome);
        } catch (\Throwable $e) {
            $this->logger?->error('Scheduler outcome not recorded', [
                'job_id' => $event->id,
                'job' => $event->name,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
