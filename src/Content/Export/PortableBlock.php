<?php

declare(strict_types=1);

namespace Thallo\Core\Content\Export;

/** A block type made fit for another site: its `blocks/{slug}.json`, and what became of what it held. */
final class PortableBlock
{
    /**
     * @param array<string,mixed> $definition the file, `format` first
     * @param list<array{place:string,kind:string,what:string,becomes:string}> $notes
     * @param list<string> $needs capabilities the blocks in its starter content come from
     * @param list<string> $custom the site's own block types its starter content uses, which go in the zip with it
     */
    public function __construct(
        public readonly array $definition,
        public readonly array $notes,
        public readonly array $needs = [],
        public readonly array $custom = [],
    ) {
    }
}
