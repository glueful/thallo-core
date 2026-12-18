<?php

declare(strict_types=1);

namespace Thallo\Core\Content\Blocks\Theme;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Database\Connection;
use Glueful\Scheduler\JobScheduler;

/**
 * Provision's step registering the `theme_blocks` task in the scheduler's table, as {@see
 * \Thallo\Core\Content\DocsSync\DocsSyncScheduleStep} does: a site that keeps its own config/schedule.php gets it
 * too. Registering is idempotent and keeps a task an operator switched off as it is. The task is in neither
 * config/schedule.php nor the skeleton, so it cannot run twice.
 */
final class ThemeBlocksScheduleStep
{
    public const NAME = 'theme_blocks';
    public const SCHEDULE = '*/5 * * * *';

    public const SKIPPED = "A theme's blocks are repaired only by provision, the admin's block list and "
        . "`render:theme:blocks`: the scheduler's database store is off (SCHEDULE_DATABASE_STORE).";

    public function __construct(
        private readonly ApplicationContext $context,
        private readonly ?bool $schedulerStore = null,
    ) {
    }

    /** @return array{registered: list<string>, skipped: ?string} */
    public function run(): array
    {
        $store = $this->schedulerStore ?? (bool) config($this->context, 'capabilities.scheduler', true);
        if (!$store || !Connection::fromContext($this->context)->getSchemaBuilder()->hasTable('scheduled_jobs')) {
            return ['registered' => [], 'skipped' => self::SKIPPED];
        }
        (new JobScheduler(null, $this->context))->registerInDatabase(
            self::NAME,
            self::SCHEDULE,
            RunThemeBlockRepairJob::class,
        );
        return ['registered' => [self::NAME], 'skipped' => null];
    }
}
