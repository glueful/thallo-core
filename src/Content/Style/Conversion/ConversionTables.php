<?php

declare(strict_types=1);

namespace Thallo\Core\Content\Style\Conversion;

use Thallo\Core\Content\Blocks\Sources\EntryDraftsSource;
use Thallo\Core\Content\Blocks\Sources\LayoutsSource;
use Thallo\Core\Content\Blocks\Sources\PublishedEntriesSource;
use Thallo\Core\Content\Blocks\Sources\RegionsSource;
use Thallo\Core\Content\Blocks\Sources\SavedSectionsSource;

/**
 * The shipped conversion table (visual builder spec §7.2): one stage per release that retires a
 * block type's presentation fields, each row an explicit translation, a keep (block semantics
 * that stay in data), unmappable with the domain a decision may pick from, or a block-level rule.
 */
final class ConversionTables
{
    public const OVERLAY_STAGE = 'overlay-content-fields';

    public static function shipped(): ConversionStages
    {
        return new ConversionStages(self::overlayContentFields());
    }

    /**
     * Overlay control spec, Part 3: a Container's Content-tab Overlay and its opacity move into its
     * own style where the block draws the same afterwards, and stay (reported) where it may not.
     * Live documents only: retained entry versions are history and are not rewritten. Pending is
     * content: a document is pending while some Container in it still carries either field.
     */
    public static function overlayContentFields(): ConversionStage
    {
        $move = static fn (mixed $value, array $data, BlockConversionContext $ctx): ConversionOutcome
            => OverlayFieldMove::decide($data, $ctx->ownStyle(), $ctx->classStyles, $ctx->templateShipped);
        return new ConversionStage(
            self::OVERLAY_STAGE,
            [
                ConversionRule::convertBlock('container', 'overlay', $move),
                ConversionRule::convertBlock('container', 'overlay_opacity', $move),
            ],
            ['container' => OverlayFieldMove::FIELDS],
            [
                EntryDraftsSource::ID,
                PublishedEntriesSource::ID,
                // Trashed entries too: a restore brings their blocks back as they were.
                EntryDraftsSource::TRASHED_ID,
                PublishedEntriesSource::TRASHED_ID,
                RegionsSource::ID,
                SavedSectionsSource::ID,
                LayoutsSource::ID,
            ],
            static fn (array $fields): bool => self::carriesOverlayFields($fields),
            ['container' => self::overlayLegacyDefinitions()],
        );
    }

    /**
     * The Container's Overlay field definitions as the previous release shipped them, verbatim: an
     * installed type still holding exactly these has them removed once nothing uses them.
     *
     * @return list<array<string,mixed>>
     */
    public static function overlayLegacyDefinitions(): array
    {
        return [
            ['name' => 'overlay', 'type' => 'enum', 'enum' => ['none', 'light', 'dark'], 'group' => 'Background'],
            ['name' => 'overlay_opacity', 'type' => 'enum', 'enum' => ['25', '50', '75'], 'group' => 'Background'],
        ];
    }

    /** Whether some Container anywhere in `$node` still carries `overlay` or `overlay_opacity`. */
    public static function carriesOverlayFields(mixed $node): bool
    {
        if (!is_array($node)) {
            return false;
        }
        if (($node['type'] ?? null) === 'container' && is_array($node['data'] ?? null)) {
            foreach (OverlayFieldMove::FIELDS as $field) {
                if (array_key_exists($field, $node['data'])) {
                    return true;
                }
            }
        }
        foreach ($node as $key => $child) {
            if ($key !== '_schema' && is_array($child) && self::carriesOverlayFields($child)) {
                return true;
            }
        }
        return false;
    }
}
