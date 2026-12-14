<?php

declare(strict_types=1);

namespace Thallo\Core\Http\DTOs\Responses;

use Glueful\Http\Contracts\ResponseData;
use Glueful\Validation\Attributes\ArrayOf;

/** Doc-only shape of {@see \Thallo\Contracts\Themes\ContentLoss::toArray()}. */
final class ContentLossData implements ResponseData
{
    /** @param list<ContentLossRowData> $rows */
    public function __construct(
        /** @var string The search: to go on with, or to confirm as `hide_blocks`. */
        public readonly string $search,
        public readonly bool $complete,
        /** @var int 0 to 100; 100 only when it is complete. */
        public readonly int $progress,
        /** @var bool Whether visitors see any of it, so that somebody has to confirm it. */
        public readonly bool $asks,
        /** @var object Every block type that would not be shown any more: slug => label. */
        public readonly object $blocks,
        public readonly ContentLossTotalsData $totals,
        #[ArrayOf(ContentLossRowData::class)]
        public readonly array $rows,
        /** @var int How many of all the places have no row here, because you may not view content there. */
        public readonly int $rows_hidden,
    ) {
    }
}
