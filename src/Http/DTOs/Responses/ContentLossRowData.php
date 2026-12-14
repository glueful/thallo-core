<?php

declare(strict_types=1);

namespace Thallo\Core\Http\DTOs\Responses;

use Glueful\Http\Contracts\ResponseData;
use Glueful\Validation\Attributes\ArrayOf;

/** Doc-only: one place, in {@see ContentLossData}. */
final class ContentLossRowData implements ResponseData
{
    /** @param list<string> $blocks */
    public function __construct(
        /** @var ?string The name of the workspace it is in; null where that is the one of this request. */
        public readonly ?string $workspace,
        /** @var string One of entry_published, entry_draft, layout, region, saved_section. */
        public readonly string $source,
        /** @var string An entry's uuid, `surface:target` of a layout, a region's slug, or a section's id. */
        public readonly string $id,
        /** @var ?string Null where the place is the same for every language. */
        public readonly ?string $locale,
        /** @var array The labels of the blocks that it would lose. */
        #[ArrayOf('string')]
        public readonly array $blocks,
        public readonly bool $seen,
        /** @var ?string When a schedule publishes this draft, in UTC; else null. */
        public readonly ?string $scheduled_for,
        /** @var ?string Null for a saved section that is gone by now. */
        public readonly ?string $title,
        /** @var ?string Its path in the admin; null for a saved section, an entry that is gone, another workspace. */
        public readonly ?string $link,
    ) {
    }
}
