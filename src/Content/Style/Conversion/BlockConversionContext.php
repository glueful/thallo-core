<?php

declare(strict_types=1);

namespace Thallo\Core\Content\Style\Conversion;

/**
 * What a block-level conversion rule weighs besides the block's data (overlay control spec,
 * Part 3): the block's own settings, the style of each class it carries, and whether the block
 * renders with the template this release ships.
 */
final readonly class BlockConversionContext
{
    /**
     * @param array<string,mixed> $settings the block's settings (`style`, `classes`, `advanced`)
     * @param list<array<string,mixed>> $classStyles the style of each class the block carries
     */
    public function __construct(
        public array $settings,
        public array $classStyles,
        public bool $templateShipped,
    ) {
    }

    /** @return array<string,mixed> the block's own `settings.style` */
    public function ownStyle(): array
    {
        return is_array($this->settings['style'] ?? null) ? $this->settings['style'] : [];
    }
}
