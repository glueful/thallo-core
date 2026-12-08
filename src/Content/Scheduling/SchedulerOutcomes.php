<?php

declare(strict_types=1);

namespace Thallo\Core\Content\Scheduling;

/**
 * The ordering of scheduled-task outcomes (scheduler failures design, "Recording"): outcomes are
 * ordered by their finish time, never by the order they arrive in, so the stored row is the same
 * whichever completion lands first.
 *
 * - A success replaces `last_success_us` only if it is later.
 * - A failure replaces `last_failure_us` and its details only if it is later; an equal time keeps
 *   whatever is stored (the verdict doesn't depend on the order, the details deliberately do).
 * - `failing` is then recomputed from the two times: a failure exists and finished at or after the
 *   latest success. Only a strictly later success clears it.
 */
final class SchedulerOutcomes
{
    public const MAX_ERROR_LENGTH = 500;

    /**
     * @param array<string, mixed> $row The stored row (columns of thallo_scheduler_task_outcomes)
     * @param array{ok: bool, finished_us: int, error?: string, exception_class?: string,
     *     phase?: string, release_error?: ?string} $outcome
     * @return array<string, mixed> The new row
     */
    public static function apply(array $row, array $outcome): array
    {
        $t = (int) $outcome['finished_us'];
        $success = self::intOrNull($row['last_success_us'] ?? null);
        $failure = self::intOrNull($row['last_failure_us'] ?? null);

        if ($outcome['ok']) {
            $success = $success === null ? $t : max($success, $t);
        } elseif ($failure === null || $t > $failure) {
            $failure = $t;
            $row['last_error'] = self::normalizeError((string) ($outcome['error'] ?? ''));
            $row['last_exception_class'] = self::stringOrNull($outcome['exception_class'] ?? null);
            $row['last_failure_phase'] = self::stringOrNull($outcome['phase'] ?? null);
            $release = $outcome['release_error'] ?? null;
            $row['last_release_error'] = $release === null ? null : self::normalizeError((string) $release);
        }

        $row['last_success_us'] = $success;
        $row['last_failure_us'] = $failure;
        $row['failing'] = $failure !== null && ($success === null || $failure >= $success);

        return $row;
    }

    /**
     * Whitespace collapsed to single spaces, trimmed, and cut to 500 characters. Invalid UTF-8 is
     * scrubbed first, so the text always fits a text column.
     */
    public static function normalizeError(string $raw): string
    {
        $collapsed = trim((string) preg_replace('/\s+/u', ' ', mb_scrub($raw, 'UTF-8')));

        return mb_substr($collapsed, 0, self::MAX_ERROR_LENGTH);
    }

    /** NULL for a missing or empty detail, so the nullable column says "not known". */
    private static function stringOrNull(mixed $value): ?string
    {
        return $value === null || (string) $value === '' ? null : (string) $value;
    }

    private static function intOrNull(mixed $value): ?int
    {
        return $value === null ? null : (int) $value;
    }
}
