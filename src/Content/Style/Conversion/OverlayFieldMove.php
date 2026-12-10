<?php

declare(strict_types=1);

namespace Thallo\Core\Content\Style\Conversion;

/**
 * Where a Container's Content-tab Overlay and its opacity go (overlay control spec, Part 3): into
 * the block's own style at base, as `overlay.tone` and `overlay.opacity`, only where the block
 * draws the same at every width afterwards. Pixel identity beats completeness: a block whose
 * template is not the shipped one, whose classes set the overlay, or whose own style holds a
 * reset (a reset falls back to the theme layer, where the Content field's modifiers live) keeps
 * its fields.
 */
final class OverlayFieldMove
{
    public const FIELDS = ['overlay', 'overlay_opacity'];

    private const PATHS = ['overlay.tone', 'overlay.opacity'];

    /**
     * @param array<string,mixed> $data the block's data
     * @param array<string,mixed> $ownStyle the block's own `settings.style`
     * @param list<array<string,mixed>> $classStyles the style of each class the block carries
     */
    public static function decide(
        array $data,
        array $ownStyle,
        array $classStyles,
        bool $templateShipped,
    ): ConversionOutcome {
        if (!$templateShipped) {
            return ConversionOutcome::retained('template');
        }
        $tone = $data['overlay'] ?? null;
        if (!in_array($tone, ['light', 'dark'], true)) {
            // The template draws nothing from data: the opacity alone was never read.
            return ConversionOutcome::moved([], self::FIELDS);
        }
        foreach (self::PATHS as $path) {
            foreach ($classStyles as $style) {
                if (self::widths($style, $path) !== []) {
                    // The class beats the Content field today; the block's own base would beat the class.
                    return ConversionOutcome::retained('class');
                }
            }
            foreach (self::widths($ownStyle, $path) as $value) {
                if (is_array($value) && ($value['type'] ?? null) === 'reset') {
                    return ConversionOutcome::retained('reset');
                }
            }
        }
        $opacity = (string) ($data['overlay_opacity'] ?? '50');
        $values = [
            'overlay.tone' => $tone,
            // What the template draws: 25, 50 or 75, anything else as 50.
            'overlay.opacity' => in_array($opacity, ['25', '50', '75'], true) ? $opacity : '50',
        ];
        $writes = [];
        foreach (self::PATHS as $path) {
            if (array_key_exists('base', self::widths($ownStyle, $path))) {
                continue; // an explicit value of the block's own at base wins at every width it reaches
            }
            $writes[$path] = ['base' => ['type' => 'choice', 'value' => $values[$path]]];
        }
        return ConversionOutcome::moved($writes, self::FIELDS);
    }

    /**
     * @param array<string,mixed> $style
     * @return array<string,mixed> breakpoint => stored value
     */
    private static function widths(array $style, string $path): array
    {
        $node = $style;
        foreach (explode('.', $path) as $segment) {
            if (!is_array($node) || !array_key_exists($segment, $node)) {
                return [];
            }
            $node = $node[$segment];
        }
        return is_array($node) ? $node : [];
    }
}
