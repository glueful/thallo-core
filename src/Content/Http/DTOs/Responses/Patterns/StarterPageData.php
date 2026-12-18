<?php

declare(strict_types=1);

namespace Thallo\Core\Content\Http\DTOs\Responses\Patterns;

use Glueful\Http\Contracts\ResponseData;

/**
 * Doc-only schema holder: the success-envelope `data` payload of `POST /patterns/{slug}/insert`.
 * NEVER constructed at runtime.
 */
final class StarterPageData implements ResponseData
{
    public function __construct(
        /** @var list<array<string,mixed>> Block trees with no ids, each picture a media id: the editor mints ids. */
        public readonly array $blocks,
        /** @var list<array{at:list<string|int>,kind:string,label:string}> What is left for the site to fill in. */
        public readonly array $placeholders,
        /** True when the user may not upload, so the page came without its pictures. */
        public readonly bool $without_pictures,
    ) {
    }
}
