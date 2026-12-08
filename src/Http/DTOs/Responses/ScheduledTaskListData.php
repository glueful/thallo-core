<?php

declare(strict_types=1);

namespace Thallo\Core\Http\DTOs\Responses;

use Glueful\Http\Contracts\ResponseData;
use Glueful\Validation\Attributes\ArrayOf;

/** Doc-only list envelope ({@see \Thallo\Core\Http\Controllers\ScheduledTasksController::index()}). */
final class ScheduledTaskListData implements ResponseData
{
    /**
     * @param list<ScheduledTaskData> $tasks
     * @param bool $outcomes_unavailable True when the recorded outcomes couldn't be read: the tasks are
     *        listed without them
     */
    public function __construct(
        #[ArrayOf(ScheduledTaskData::class)]
        public readonly array $tasks,
        public readonly bool $outcomes_unavailable,
    ) {
    }
}
