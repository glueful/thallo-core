<?php

declare(strict_types=1);

use Glueful\Database\Migrations\MigrationInterface;
use Glueful\Database\Schema\Interfaces\SchemaBuilderInterface;

/**
 * Each scheduled task's latest outcome (scheduler failures design, "Recording"): one row per task
 * id, written by SchedulerOutcomeRecorder from the framework's ScheduledJobSucceeded and
 * ScheduledJobFailed events. Install-wide, never tenant-scoped: one scheduler serves the install.
 * Finish times are integer microseconds since the epoch, so ordering works on any database.
 */
final class CreateSchedulerTaskOutcomesTable implements MigrationInterface
{
    public function up(SchemaBuilderInterface $schema): void
    {
        if ($schema->hasTable('thallo_scheduler_task_outcomes')) {
            return;
        }
        $schema->createTable('thallo_scheduler_task_outcomes', function ($table): void {
            $table->string('job_id', 191)->primary();           // db:{name} or mem:{key}
            $table->string('name', 191);
            $table->string('source', 16);                      // config | database
            $table->bigInteger('last_success_us')->nullable();
            $table->bigInteger('last_failure_us')->nullable();
            $table->text('last_error')->nullable();
            $table->string('last_exception_class', 255)->nullable();
            $table->string('last_failure_phase', 16)->nullable(); // acquire | run | release
            $table->text('last_release_error')->nullable();
            $table->boolean('failing')->default(false);
            $table->timestamp('updated_at');
        });
    }

    public function down(SchemaBuilderInterface $schema): void
    {
        $schema->dropTableIfExists('thallo_scheduler_task_outcomes');
    }

    public function getDescription(): string
    {
        return 'Create thallo_scheduler_task_outcomes (each scheduled task\'s latest success and failure).';
    }
}
