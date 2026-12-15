<?php

declare(strict_types=1);

namespace Thallo\Core\Content\Blocks\Theme;

use Thallo\Contracts\ThemeBlocks\BlockRegistry;
use Thallo\Core\Content\Blocks\BlockTypeRepository;

final class EngineBlockRegistry implements BlockRegistry
{
    public function __construct(private readonly BlockTypeRepository $types)
    {
    }

    public function assertFields(array $fields): array
    {
        return $this->types->assertBlockSchema($fields);
    }
}
