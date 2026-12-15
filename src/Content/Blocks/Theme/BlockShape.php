<?php

declare(strict_types=1);

namespace Thallo\Core\Content\Blocks\Theme;

use Thallo\Contracts\ThemeBlocks\BlockDefinition;
use Thallo\Contracts\ThemeBlocks\BlockShape as RecordedShape;

final readonly class BlockShape extends RecordedShape
{
    /** A newly introduced block has no existing content to protect. */
    public static function introduced(BlockDefinition $block, string $theme): self
    {
        $owners = [];
        foreach ($block->toArray() as $key => $value) {
            if ($value !== null && $key !== 'slug' && $key !== 'fields') {
                $owners[$key] = $theme;
            }
        }
        foreach ($block->fields as $field) {
            $owners += self::fieldOwners($field, $theme);
        }
        return new self($block, $block, $owners);
    }

    /** @return array<string,string> */
    public static function fieldOwners(array $field, string $theme): array
    {
        $owners = [];
        foreach ($field + ['required' => false] as $key => $value) {
            $part = "field.{$field['name']}.{$key}";
            if ($key === 'enum_labels') {
                foreach (array_keys((array) $value) as $option) {
                    $owners["{$part}.{$option}"] = $theme;
                }
            } elseif (in_array($key, ['enum', 'block_types'], true)) {
                foreach ($value as $option) {
                    $owners["{$part}.{$option}"] = $theme;
                }
            } else {
                $owners[$part] = $theme;
            }
        }
        return $owners;
    }

    public static function fromRow(array $row, ?array $record): self
    {
        $row['fields'] = $row['schema'];
        $shape = $record['shape'] ?? [];
        return new self(
            self::definition($row),
            isset($shape['byThemes']) ? self::definition($shape['byThemes']) : null,
            $record['set_by'] ?? [],
            $shape['inactiveDefaults'] ?? [],
        );
    }

    /** Rebuild a definition from the saved comparison point or a hydrated block type. */
    public static function definition(array $parts): BlockDefinition
    {
        return new BlockDefinition(
            $parts['slug'],
            $parts['label'],
            array_values($parts['fields']),
            $parts['icon'],
            $parts['category'],
            $parts['description'],
            $parts['style_capabilities'],
            $parts['style_targets'],
            $parts['flags'],
            $parts['starter_content'],
        );
    }
}
