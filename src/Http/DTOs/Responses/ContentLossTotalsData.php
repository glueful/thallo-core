<?php

declare(strict_types=1);

namespace Thallo\Core\Http\DTOs\Responses;

use Glueful\Http\Contracts\ResponseData;

/** Doc-only: how many places there are, in {@see ContentLossData}. */
final class ContentLossTotalsData implements ResponseData
{
    public function __construct(
        /** @var int Those that visitors see, or will when a schedule publishes them. */
        public readonly int $seen,
        /** @var int Drafts that no schedule publishes. */
        public readonly int $drafts,
        public readonly int $saved_sections,
    ) {
    }
}
