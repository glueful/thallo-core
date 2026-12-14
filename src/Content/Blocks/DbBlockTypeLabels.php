<?php

declare(strict_types=1);

namespace Thallo\Core\Content\Blocks;

use Thallo\Contracts\Content\BlockTypeLabels;

final class DbBlockTypeLabels implements BlockTypeLabels
{
    public function __construct(private readonly BlockTypeRepository $blockTypes)
    {
    }

    public function labelOf(string $slug): ?string
    {
        $type = $this->blockTypes->findBySlug($slug);
        return $type === null ? null : (string) $type['label'];
    }
}
