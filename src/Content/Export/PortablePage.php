<?php

declare(strict_types=1);

namespace Thallo\Core\Content\Export;

/**
 * A page made fit for another site: its blocks without ids or anything only this site has, what the author left
 * to fill in there, the pictures it takes along, and what became of each thing it depended on.
 */
final class PortablePage
{
    /**
     * @param list<array{type:string,data:array<string,mixed>,settings:array<string,mixed>}> $blocks
     * @param list<array{at:list<int|string>,kind:string,label:string}> $placeholders as a page file has them
     * @param array<string,array{uuid:string,size:int,sha256:string,bytes:\Closure():?string}> $images path in
     *     assets/ => the picture: its blob, its size and digest as reviewed, and its bytes, read again when asked
     * @param list<array{place:string,kind:string,what:string,becomes:string}> $notes
     * @param list<string> $needs capabilities the page's blocks come from
     * @param list<string> $custom the site's own block types the page uses, which go in the zip with it
     */
    public function __construct(
        public readonly array $blocks,
        public readonly array $placeholders,
        public readonly array $images,
        public readonly array $notes,
        public readonly array $needs,
        public readonly array $custom,
    ) {
    }
}
