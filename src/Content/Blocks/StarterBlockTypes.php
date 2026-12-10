<?php

declare(strict_types=1);

namespace Thallo\Core\Content\Blocks;

use Thallo\Contracts\Style\StyleTargets;
use Thallo\Render\Theme\ThemeColors;

/**
 * The starter block library (starter-library spec §1; expanded + hero/cta
 * reshaped by the block-library spec) — DATA ONLY, the one source of truth for
 * `thallo:blocks:seed`. Every schema passes BlockTypeRepository::create()'s
 * rules (the seeder goes through it, so the starters validate themselves). No
 * `reference` fields: reference_type targets site-specific content types.
 *
 * Conventions carried by the definitions themselves:
 * - `block_types` allowlists are picker-only (never validation).
 * - `Items` category = single-purpose child blocks for collection fields.
 * - `pattern` / `min` / `max` are schema-declared value constraints
 *   (block-library spec §5): container hex colors, shortcode names.
 * - `html` seeds DEACTIVATED (`active` => false): raw output is an explicit
 *   admin opt-in in Settings → Block types.
 */
final class StarterBlockTypes
{
    /**
     * Every starter's presentation is styled through settings (visual builder spec §7.2); `flags`
     * carries only rendering hints such as `renders_children_inline`.
     *
     * @return list<array{slug: string, label: string, icon: string, category: string,
     *   description: string, flags: array<string, bool>, schema: list<array<string,mixed>>,
     *   active?: bool}>
     */
    public static function definitions(): array
    {
        return array_map(self::withMotion(...), self::library());
    }

    /**
     * Blocks a visitor does not see ARRIVE, so an entrance means nothing on them: a tab's and an
     * accordion item's panels are hidden until opened, a spacer is nothing to see, and animated
     * text has an animation of its own.
     */
    public const NO_ENTRANCE = ['tab', 'accordion_item', 'spacer', 'animated_text'];

    /**
     * Where Ken Burns lands, per block that has a picture in a frame: the target whose DIRECT
     * child is the picture — the container's background image under its root, the hero's under
     * its media box. The Image block is not one: its figure also holds the gutters and the
     * caption, which a drifting picture would cover. A picture that should drift is a container's
     * background.
     */
    /** A text field block's style capabilities: a heading's (type layouts spec §4). */
    private const FIELD_TEXT = [
        'spacing', 'width', 'alignment.self', 'alignment.text', 'typography', 'colors.text',
        'visibility', 'layout.item',
    ];

    private const KEN_BURNS_FRAMES = ['container' => 'root', 'hero' => 'media'];

    /**
     * Motion is declared HERE, once, for the whole library rather than block by block: an
     * entrance (`motion`) on every block's outermost element, stagger (`motion.children`) on the
     * container's content area, where its children are, and Ken Burns (`motion.media`) on the
     * frames above.
     *
     * @param array<string,mixed> $definition
     * @return array<string,mixed>
     */
    private static function withMotion(array $definition): array
    {
        $slug = (string) $definition['slug'];
        $add = [];
        if (!in_array($slug, self::NO_ENTRANCE, true)) {
            $add['motion'] = 'root';
        }
        if ($slug === 'container') {
            $add['motion.children'] = 'inner';
        }
        if (isset(self::KEN_BURNS_FRAMES[$slug])) {
            $add['motion.media'] = self::KEN_BURNS_FRAMES[$slug];
        }
        foreach ($add as $capability => $target) {
            $definition['style_capabilities'][] = $capability;
            $definition['style_targets']['map'][$capability] = $target;
        }
        return $definition;
    }

    /**
     * @return list<array<string,mixed>>
     */
    private static function library(): array
    {
        return [
            // ---- Layout -----------------------------------------------------
            ['slug' => 'style', 'label' => 'Style', 'icon' => 'i-lucide-palette',
                'category' => 'Layout',
                'description' => 'Re-skin a group of blocks with a chosen accent/neutral.',
                // Spacing and shadow are settings; the custom-CSS class hook moved to the
                // Advanced tab's CSS classes (visual builder spec §7.2, group two).
                'flags' => [],
                'style_capabilities' => ['spacing', 'visibility', 'shadow', 'layout.item'],
                'style_targets' => StyleTargets::root('box', ['spacing', 'visibility', 'shadow', 'layout.item']),
                'schema' => [
                    ['name' => 'accent', 'type' => 'enum',
                        'enum' => array_merge(['inherit'], ThemeColors::ACCENTS)],
                    ['name' => 'neutral', 'type' => 'enum',
                        'enum' => array_merge(['inherit'], ThemeColors::NEUTRALS)],
                    ['name' => 'content', 'type' => 'blocks'],
                ]],
            ['slug' => 'container', 'label' => 'Container', 'icon' => 'i-lucide-square-dashed',
                'category' => 'Layout',
                'description' => 'Free-form wrapper: background image or video, overlay, and layout.',
                // Fields carry an editor `group` so the config folds into collapsible sections
                // in the block editor; `content` stays ungrouped so the nested region is always
                // visible. What a container *is* stays here; how it is laid out and styled lives
                // on its targets (container-layout spec §4): `root` is the band, `inner` the
                // content area that arranges the children.
                'flags' => [],
                'style_capabilities' => [
                    'spacing', 'width', 'alignment.self', 'visibility', 'colors', 'radius', 'border',
                    'shadow', 'backdrop', 'layout.min_height', 'layout.overflow', 'layout.item',
                    'layout.display', 'layout.direction', 'layout.wrap', 'alignment.content',
                    'layout.align_items', 'layout.columns', 'layout.gap.column', 'layout.gap.row',
                    'layout.content_width', 'layout.gutter', 'overlay',
                ],
                'style_targets' => StyleTargets::root('box', [
                    'spacing', 'width', 'alignment.self', 'visibility', 'colors', 'radius', 'border',
                    'shadow', 'backdrop', 'layout.min_height', 'layout.overflow', 'layout.item', 'overlay',
                ], [
                    'targets' => ['inner' => ['kind' => 'stack']],
                    'map' => [
                        'layout.display' => 'inner', 'layout.direction' => 'inner',
                        'layout.wrap' => 'inner', 'alignment.content' => 'inner',
                        'layout.align_items' => 'inner', 'layout.columns' => 'inner',
                        'layout.gap.column' => 'inner', 'layout.gap.row' => 'inner',
                        'layout.content_width' => 'inner', 'layout.gutter' => 'inner',
                    ],
                ]),
                'schema' => [
                    // The root's element: structure, not styling, so it is data and allowlisted.
                    ['name' => 'element', 'type' => 'enum',
                        'enum' => ['div', 'section', 'article', 'aside', 'header', 'footer']],
                    // ---- Background ----
                    // Rendered as a positioned <img> layer with srcset and the priority-image
                    // contract, never a background-image style.
                    ['name' => 'background_image', 'type' => 'asset', 'group' => 'Background'],
                    // A muted, looping video background (behind the overlay). Takes
                    // visual precedence over background_image when both are set.
                    ['name' => 'background_video', 'type' => 'asset', 'group' => 'Background'],
                    // Video background from a URL: a YouTube/Vimeo link (rendered as a
                    // muted cover iframe) or a direct video-file URL (native <video>).
                    // The uploaded blob above wins if both are set.
                    ['name' => 'background_video_url', 'type' => 'string', 'group' => 'Background'],
                    ['name' => 'bg_size', 'type' => 'enum', 'enum' => ['cover', 'contain', 'auto'],
                        'group' => 'Background'],
                    ['name' => 'bg_position', 'type' => 'enum',
                        'enum' => ['center', 'top', 'bottom', 'left', 'right'], 'group' => 'Background'],
                    // The Overlay and its opacity are style settings now (overlay control spec,
                    // Part 3): an upgrade moves each Container's into its style, and the template
                    // still draws a left-behind one for this release cycle.
                    // Width, height, alignment and the flex fields are gone: they are layout
                    // settings now (container-layout spec §4), responsive and resettable.
                    // ---- Link ----
                    // The whole Container as a link: a cover under its content, whose own links,
                    // buttons and fields stay above it. Named by link_label, or by the first
                    // heading or text block it holds.
                    ['name' => 'url', 'type' => 'string', 'label' => 'Link', 'group' => 'Link'],
                    ['name' => 'new_tab', 'type' => 'boolean', 'label' => 'Open the link in a new tab',
                        'group' => 'Link'],
                    ['name' => 'link_label', 'type' => 'string', 'label' => 'Link text', 'group' => 'Link'],
                    // Ungrouped → always-visible nested region.
                    ['name' => 'content', 'type' => 'blocks'],
                ]],
            ['slug' => 'navigation', 'label' => 'Navigation', 'icon' => 'i-lucide-menu',
                'category' => 'Layout',
                'description' => 'Links from a navigation menu (structured source — pick a menu, not links).',
                'flags' => [],
                'style_capabilities' => [
                    'spacing', 'alignment.content', 'visibility', 'layout.item', 'typography',
                    'layout.gap.column', 'layout.gap.row',
                ],
                // Typography on the block reaches every link; the gap spaces the menu's items, the
                // theme's until set. The parts style the top-level items (with their hover look),
                // the current page's item — the pill — the submenu's panel and items, and the menu
                // button: the hamburger a phone shows, its icon's colour and size (settings version 21),
                // and the room inside it.
                'style_targets' => StyleTargets::root('row', [
                    'spacing', 'alignment.content', 'visibility', 'layout.item', 'typography',
                ], [
                    'targets' => ['list' => ['kind' => 'stack', 'defaults' => [
                        'display' => 'flex', 'gap' => ['column' => 'sm', 'row' => 'sm'],
                    ]]],
                    'map' => ['layout.gap.column' => 'list', 'layout.gap.row' => 'list'],
                ]) + ['parts' => [
                    'item' => ['label' => 'Menu item', 'capabilities' => [
                        'colors', 'border', 'radius',
                        'spacing.padding.top', 'spacing.padding.right',
                        'spacing.padding.bottom', 'spacing.padding.left',
                        'opacity', 'hover',
                    ]],
                    'current' => ['label' => 'Current page', 'capabilities' => ['colors', 'border', 'radius']],
                    'submenu' => ['label' => 'Submenu', 'capabilities' => [
                        'colors.surface', 'colors.border', 'border', 'radius', 'shadow', 'typography',
                        'spacing.padding.top', 'spacing.padding.right',
                        'spacing.padding.bottom', 'spacing.padding.left',
                    ]],
                    'submenu_item' => ['label' => 'Submenu item', 'capabilities' => [
                        'colors', 'radius',
                        'spacing.padding.top', 'spacing.padding.right',
                        'spacing.padding.bottom', 'spacing.padding.left',
                        'opacity', 'hover',
                    ]],
                    'menu_button' => ['label' => 'Menu button', 'capabilities' => [
                        'colors', 'border', 'radius', 'menu_button',
                        'spacing.padding.top', 'spacing.padding.right',
                        'spacing.padding.bottom', 'spacing.padding.left',
                    ]],
                ]],
                'schema' => [
                    ['name' => 'menu', 'type' => 'string', 'required' => true,
                        'pattern' => '[a-z0-9]+(-[a-z0-9]+)*'],
                    ['name' => 'orientation', 'type' => 'enum', 'enum' => ['horizontal', 'vertical']],
                    // RTL-safe alignment (logical): end = right in LTR, left in RTL.
                    ['name' => 'align', 'type' => 'enum', 'enum' => ['start', 'center', 'end']],
                    ['name' => 'size', 'type' => 'enum', 'enum' => ['sm', 'md', 'lg']],
                    // Style model (navigationMenu-derived, translated to our tokens):
                    // variant picks the shape (filled pill vs plain link), color the
                    // accent (brand vs monochrome), highlight the active indicator.
                    // Replaces the old hover_style/active_style pair.
                    ['name' => 'variant', 'type' => 'enum', 'enum' => ['pill', 'link']],
                    ['name' => 'color', 'type' => 'enum', 'enum' => ['primary', 'neutral']],
                    ['name' => 'highlight', 'type' => 'enum', 'enum' => ['none', 'underline', 'bar']],
                    // Submenu presentation: dropdown = one flat panel (children +
                    // grandchildren flattened); columns = megamenu grid (each child
                    // menu item becomes a column of its own children).
                    ['name' => 'submenu_layout', 'type' => 'enum', 'enum' => ['dropdown', 'columns']],
                    ['name' => 'submenu_icon', 'type' => 'enum',
                        'enum' => ['chevron-down', 'chevron-right', 'plus', 'none']],
                    ['name' => 'submenu_trigger', 'type' => 'enum', 'enum' => ['hover', 'click']],
                    // Accessible landmark label (theme-runtime spec §7): names the
                    // <nav> for assistive tech; the template defaults to 'Navigation'.
                    ['name' => 'aria_label', 'type' => 'string', 'label' => 'Navigation label (assistive)'],
                ]],
            ['slug' => 'separator', 'label' => 'Separator', 'icon' => 'i-lucide-separator-horizontal',
                'category' => 'Layout',
                'description' => 'A horizontal rule, optionally with a centered label and icon.',
                'flags' => [],
                'style_capabilities' => ['spacing', 'visibility', 'colors.border', 'typography', 'layout.item'],
                // The colour is drawn by the lines, not the block (which has no border of its own),
                // and the label — with its icon — takes the text style.
                'style_targets' => StyleTargets::root('box', ['spacing', 'visibility', 'layout.item'], [
                    'targets' => ['line' => ['kind' => 'box'], 'label' => ['kind' => 'text', 'optional' => true]],
                    'map' => ['colors.border' => 'line', 'typography' => 'label'],
                ]),
                'schema' => [
                    ['name' => 'label', 'type' => 'string'],
                    ['name' => 'type', 'type' => 'enum', 'enum' => ['solid', 'dashed', 'dotted']],
                    ['name' => 'size', 'type' => 'enum', 'enum' => ['xs', 'sm', 'md', 'lg', 'xl']],
                    ['name' => 'icon', 'type' => 'string', 'pattern' => '[a-z0-9]+(-[a-z0-9]+)*', 'format' => 'icon'],
                    // The whole width, or a short or medium accent line, and where a shorter one sits.
                    ['name' => 'length', 'label' => 'Length', 'type' => 'enum', 'enum' => ['full', 'medium', 'short'],
                        'enum_labels' => ['full' => 'Full width', 'medium' => 'Medium', 'short' => 'Short']],
                    ['name' => 'align', 'label' => 'Align', 'type' => 'enum', 'enum' => ['start', 'center', 'end'],
                        'enum_labels' => ['start' => 'Start', 'center' => 'Centre', 'end' => 'End']],
                ]],
            // Nuxt UI Footer shape (refs.md `footer`): a <footer> bar with an optional
            // top band, then left (copyright) / center (links) / right (social) slots.
            // `copyright` is a block list so it can hold a shortcode (e.g. a dynamic
            // copyright/year), rich_text, or a logo — not just static text.
            ['slug' => 'footer', 'label' => 'Footer', 'icon' => 'i-lucide-panels-top-left',
                'category' => 'Layout',
                'description' => 'A footer bar: copyright, links and social, over an optional top band.',
                'flags' => [],
                'style_capabilities' => [
                    'spacing', 'visibility', 'colors.surface', 'colors.text', 'layout.item', 'footer',
                ],
                // The divider is the top section's bottom edge (`top`, optional: the section renders
                // only while it holds blocks, and on the stage).
                'style_targets' => StyleTargets::root('box', [
                    'spacing', 'visibility', 'colors.surface', 'colors.text',
                    'layout.item',
                ], [
                    'targets' => ['top' => ['kind' => 'box', 'optional' => true]],
                    'map' => ['footer' => 'top'],
                ]),
                'schema' => [
                    ['name' => 'top', 'type' => 'blocks'],
                    ['name' => 'copyright', 'type' => 'blocks'],
                    ['name' => 'links', 'type' => 'blocks', 'block_types' => ['links', 'navigation']],
                    ['name' => 'social', 'type' => 'blocks', 'block_types' => ['social_links']],
                ]],
            ['slug' => 'spacer', 'label' => 'Spacer', 'icon' => 'i-lucide-move-vertical',
                'category' => 'Layout', 'description' => 'Vertical breathing room.',
                'flags' => [],
                'style_capabilities' => ['spacing', 'visibility', 'layout.item'],
                'style_targets' => StyleTargets::root('box', ['spacing', 'visibility', 'layout.item']),
                'schema' => [
                    ['name' => 'size', 'type' => 'enum', 'enum' => ['small', 'medium', 'large']],
                ]],

            // ---- Content ----------------------------------------------------
            // PageHero shape (block-library spec §2b): eyebrow/title/description,
            // button links, media column, vertical (centered) | horizontal.
            ['slug' => 'hero', 'label' => 'Hero', 'icon' => 'i-lucide-sparkles',
                'category' => 'Content', 'description' => 'Big heading, supporting copy, buttons and media.',
                'flags' => [],
                'starter_content' => [
                    'headline' => 'Headline', 'description' => 'One sentence that says what this is.',
                ],
                'style_capabilities' => [
                    'spacing', 'width', 'visibility', 'colors.surface', 'colors.text', 'typography', 'radius', 'shadow',
                    'layout.item', 'aside',
                ],
                'style_targets' => StyleTargets::root('box', [
                    'spacing', 'width', 'visibility', 'colors.surface', 'colors.text',
                    'layout.item',
                ], [
                    'targets' => ['title' => ['kind' => 'text'], 'media' => ['kind' => 'box', 'optional' => true]],
                    'map' => ['typography' => 'title', 'radius' => 'media', 'shadow' => 'media', 'aside' => 'media'],
                ]),
                'schema' => [
                    ['name' => 'headline', 'type' => 'string'],
                    ['name' => 'title', 'type' => 'string', 'required' => true],
                    ['name' => 'description', 'type' => 'text'],
                    ['name' => 'links', 'type' => 'blocks', 'block_types' => ['button']],
                    ['name' => 'image', 'type' => 'asset'],
                    // Beside the copy (website plan phase 1b): any blocks take the media slot
                    // instead of the image — a code snippet, a card, a gallery.
                    ['name' => 'aside', 'type' => 'blocks'],
                    ['name' => 'orientation', 'type' => 'enum', 'enum' => ['vertical', 'horizontal']],
                    // The horizontal split: equal columns, or a wider copy or media column.
                    ['name' => 'split', 'type' => 'enum', 'enum' => ['equal', 'copy', 'media'],
                        'enum_labels' => ['equal' => 'Equal', 'copy' => 'Wider copy', 'media' => 'Wider media']],
                    ['name' => 'reverse', 'type' => 'boolean'],
                    // Background is a choice; gradient reproduces the original look.
                    ['name' => 'background', 'type' => 'enum', 'enum' => ['gradient', 'none', 'muted', 'inverted']],
                    // The gradient's own colour and strength. `accent` and `subtle` are the hero
                    // it always was — the site accent, faint; the families are the site accent's
                    // (ThemeColors), so a hero's emerald is the emerald a site would be, in both modes.
                    ['name' => 'gradient_color', 'type' => 'enum',
                        'enum' => array_merge(['accent'], ThemeColors::ACCENTS),
                        'enum_labels' => ['accent' => 'Theme accent']],
                    ['name' => 'gradient_strength', 'type' => 'enum', 'enum' => ['subtle', 'medium', 'strong']],
                    // Heading level (modern-blocks spec §4): lets a hero render as h1
                    // when it's the page's primary heading, or step down when it isn't.
                    ['name' => 'heading_level', 'type' => 'enum', 'enum' => ['h1', 'h2', 'h3']],
                ]],
            ['slug' => 'rich_text', 'label' => 'Rich text', 'icon' => 'i-lucide-text',
                'category' => 'Content', 'description' => 'Free-form formatted text.',
                'flags' => [],
                'starter_content' => ['body' => '<p>Start writing.</p>'],
                // Made a link, the block is what the pointer is over (its cover spans it), so its hover
                // look is the block's — drawn only while it is a link (the template's `hover:`).
                'style_capabilities' => [
                    'spacing', 'width', 'alignment.self', 'alignment.text', 'typography', 'colors.text', 'visibility',
                    'layout.item', 'hover',
                ],
                'style_targets' => StyleTargets::root('text', [
                    'spacing', 'width', 'alignment.self', 'alignment.text', 'typography', 'colors.text', 'visibility',
                    'layout.item', 'hover',
                ]),
                'schema' => [
                    ['name' => 'body', 'type' => 'text', 'format' => 'rich'],
                    // The whole block as a link: a cover over it, the body's own links above it.
                    ['name' => 'url', 'type' => 'string', 'label' => 'Link'],
                    ['name' => 'new_tab', 'type' => 'boolean', 'label' => 'Open the link in a new tab'],
                ]],
            // A single heading/label — the lightweight alternative to reaching for a
            // rich_text block just to place one line. Level defaults to h2 at render
            // (h1 is the page title); align is logical (start/center/end).
            ['slug' => 'heading', 'label' => 'Heading', 'icon' => 'i-lucide-heading',
                'category' => 'Content', 'description' => 'A single heading or label line.',
                'flags' => [],
                'starter_content' => ['text' => 'Heading'],
                'style_capabilities' => [
                    'spacing', 'width', 'alignment.self', 'alignment.text', 'typography', 'colors.text',
                    'visibility', 'layout.item',
                ],
                // Made a link, its text is the link: the Link part styles it, at rest and on hover.
                'style_targets' => StyleTargets::root('text', [
                    'spacing', 'width', 'alignment.self', 'alignment.text', 'typography', 'colors.text', 'visibility',
                    'layout.item',
                ]) + ['parts' => ['link' => ['label' => 'Link', 'capabilities' => [
                    'typography.weight', 'typography.decoration', 'colors.text', 'hover',
                ]]]],
                'schema' => [
                    ['name' => 'text', 'type' => 'string', 'required' => true],
                    ['name' => 'level', 'type' => 'enum', 'enum' => ['h1', 'h2', 'h3', 'h4', 'h5', 'h6']],
                    // The heading's text as a link.
                    ['name' => 'url', 'type' => 'string', 'label' => 'Link'],
                    ['name' => 'new_tab', 'type' => 'boolean', 'label' => 'Open the link in a new tab'],
                    // Alignment and colour are settings (visual builder spec §7.2, group one).
                ]],
            ['slug' => 'card', 'label' => 'Card', 'icon' => 'i-lucide-rectangle-horizontal',
                'category' => 'Content',
                'description' => 'A content card: icon, title, description and nested blocks.',
                'flags' => [],
                'starter_content' => ['title' => 'Card'],
                'style_capabilities' => [
                    'spacing', 'radius', 'shadow', 'colors', 'border', 'visibility', 'typography', 'layout.item',
                ],
                'style_targets' => StyleTargets::root('box', [
                    'spacing', 'radius', 'shadow', 'colors', 'border', 'visibility',
                    'layout.item',
                ], [
                    'targets' => ['title' => ['kind' => 'text', 'optional' => true]],
                    'map' => ['typography' => 'title'],
                ]),
                'schema' => [
                    ['name' => 'icon', 'type' => 'string', 'pattern' => '[a-z0-9]+(-[a-z0-9]+)*', 'format' => 'icon'],
                    ['name' => 'title', 'type' => 'string'],
                    ['name' => 'description', 'type' => 'text'],
                    ['name' => 'variant', 'type' => 'enum',
                        'enum' => ['outline', 'solid', 'soft', 'subtle', 'ghost', 'naked']],
                    ['name' => 'orientation', 'type' => 'enum', 'enum' => ['vertical', 'horizontal']],
                    ['name' => 'reverse', 'type' => 'boolean'],
                    ['name' => 'body', 'type' => 'blocks'],
                ]],
            ['slug' => 'accordion', 'label' => 'Accordion', 'icon' => 'i-lucide-list-collapse',
                'category' => 'Content', 'description' => 'A stack of expandable question/answer items.',
                'flags' => ['renders_children_inline' => true],
                'style_capabilities' => ['spacing', 'visibility', 'layout.item'],
                'style_targets' => StyleTargets::root('box', ['spacing', 'visibility', 'layout.item']),
                'schema' => [
                    ['name' => 'title', 'type' => 'string'],
                    ['name' => 'multiple', 'type' => 'boolean'],
                    ['name' => 'items', 'type' => 'blocks', 'block_types' => ['accordion_item']],
                ]],
            ['slug' => 'collapsible', 'label' => 'Collapsible', 'icon' => 'i-lucide-chevrons-up-down',
                'category' => 'Content',
                'description' => 'A single show/hide disclosure wrapping nested blocks.',
                'flags' => [],
                'style_capabilities' => ['spacing', 'visibility', 'radius', 'colors.surface', 'border', 'layout.item'],
                'style_targets' => StyleTargets::root('box', [
                    'spacing', 'visibility', 'radius', 'colors.surface', 'border',
                    'layout.item',
                ]),
                'schema' => [
                    ['name' => 'label', 'type' => 'string'],
                    ['name' => 'open', 'type' => 'boolean'],
                    ['name' => 'content', 'type' => 'blocks'],
                ]],
            ['slug' => 'links', 'label' => 'Links', 'icon' => 'i-lucide-list',
                'category' => 'Content',
                'description' => 'A vertical list of navigation links with an optional title.',
                'flags' => [],
                // The title — a footer column's heading — has a text style of its own, as a card's does,
                // and so do the links: the `link` part, each link's text and the room around it.
                'style_capabilities' => [
                    'spacing', 'visibility', 'layout.item', 'typography', 'colors.text', 'alignment.text',
                ],
                'style_targets' => StyleTargets::root('box', ['spacing', 'visibility', 'layout.item'], [
                    'targets' => ['title' => ['kind' => 'text', 'optional' => true]],
                    'map' => ['typography' => 'title', 'colors.text' => 'title', 'alignment.text' => 'title'],
                ]) + ['parts' => ['link' => ['label' => 'Link', 'capabilities' => [
                    'typography', 'colors.text', 'hover',
                    'spacing.padding.top', 'spacing.padding.right', 'spacing.padding.bottom', 'spacing.padding.left',
                ]]]],
                'schema' => [
                    ['name' => 'title', 'type' => 'string'],
                    // JSON underneath ({label, url, icon?, active?} per link); `link-list` has the
                    // admin edit it as rows of links rather than as JSON text.
                    ['name' => 'items', 'type' => 'json', 'format' => 'link-list'],
                ]],
            // PageCTA shape (block-library spec §2b): title/description, the five
            // band variants, orientation/reverse, button links.
            ['slug' => 'cta', 'label' => 'Call to action', 'icon' => 'i-lucide-megaphone',
                'category' => 'Content', 'description' => 'A call-to-action band with buttons.',
                'flags' => [],
                'starter_content' => ['title' => 'Ready to begin?'],
                'style_capabilities' => [
                    'spacing', 'width', 'radius', 'shadow', 'colors', 'border', 'visibility', 'typography',
                    'layout.item',
                ],
                // The inner box (`panel`) is where the variants paint background, border and shadow.
                'style_targets' => StyleTargets::root('box', ['spacing', 'width', 'visibility', 'layout.item'], [
                    'targets' => ['title' => ['kind' => 'text'], 'panel' => ['kind' => 'box']],
                    'map' => [
                        'typography' => 'title',
                        'radius' => 'panel', 'shadow' => 'panel', 'colors' => 'panel', 'border' => 'panel',
                    ],
                ]),
                'schema' => [
                    ['name' => 'title', 'type' => 'string', 'required' => true],
                    ['name' => 'description', 'type' => 'text'],
                    ['name' => 'variant', 'type' => 'enum',
                        'enum' => ['solid', 'outline', 'soft', 'subtle', 'naked']],
                    ['name' => 'orientation', 'type' => 'enum', 'enum' => ['vertical', 'horizontal']],
                    ['name' => 'reverse', 'type' => 'boolean'],
                    ['name' => 'links', 'type' => 'blocks', 'block_types' => ['button']],
                    // Where the buttons sit in their row; unset keeps the orientation's default
                    // (vertical centres, horizontal leads).
                    ['name' => 'links_align', 'type' => 'enum', 'enum' => ['start', 'center', 'end'],
                        'group' => 'Links'],
                ]],
            ['slug' => 'form', 'label' => 'Form', 'icon' => 'i-lucide-mail',
                'category' => 'Content',
                'description' => 'A contact form: stores submissions and emails a recipient.',
                'flags' => [],
                'style_capabilities' => [
                    'spacing', 'width', 'visibility', 'radius', 'colors.surface', 'border', 'shadow',
                    'layout.item',
                ],
                'style_targets' => StyleTargets::root('box', [
                    'spacing', 'width', 'visibility', 'radius', 'colors.surface', 'border', 'shadow',
                    'layout.item',
                ]),
                'schema' => [
                    ['name' => 'form_name', 'type' => 'string'],
                    ['name' => 'recipient', 'type' => 'string', 'group' => 'Delivery'],
                    // store_and_email keeps a triageable record; email_only skips storage
                    // and just notifies the recipient.
                    ['name' => 'delivery', 'type' => 'enum',
                        'enum' => ['store_and_email', 'email_only'], 'group' => 'Delivery'],
                    ['name' => 'success_message', 'type' => 'text', 'group' => 'Delivery'],
                    ['name' => 'redirect_url', 'type' => 'string', 'group' => 'Delivery'],
                    ['name' => 'submit_label', 'type' => 'string', 'group' => 'Form'],
                    ['name' => 'submit_variant', 'type' => 'enum',
                        'enum' => ['solid', 'outline', 'soft', 'subtle', 'ghost', 'link'], 'group' => 'Form'],
                    ['name' => 'submit_color', 'type' => 'enum',
                        'enum' => ['primary', 'neutral'], 'group' => 'Form'],
                    ['name' => 'heading', 'type' => 'string', 'group' => 'Form'],
                    ['name' => 'intro', 'type' => 'text', 'group' => 'Form'],
                    ['name' => 'name_label', 'type' => 'string', 'group' => 'Fields'],
                    ['name' => 'email_label', 'type' => 'string', 'group' => 'Fields'],
                    ['name' => 'message_label', 'type' => 'string', 'group' => 'Fields'],
                    ['name' => 'include_subject', 'type' => 'boolean', 'group' => 'Fields'],
                    ['name' => 'subject_label', 'type' => 'string', 'group' => 'Fields'],
                    ['name' => 'include_phone', 'type' => 'boolean', 'group' => 'Fields'],
                    ['name' => 'phone_label', 'type' => 'string', 'group' => 'Fields'],
                    ['name' => 'phone_required', 'type' => 'boolean', 'group' => 'Fields'],
                    ['name' => 'include_consent', 'type' => 'boolean', 'group' => 'Fields'],
                    ['name' => 'consent_text', 'type' => 'string', 'group' => 'Fields'],
                ]],
            ['slug' => 'stepper', 'label' => 'Stepper', 'icon' => 'i-lucide-list-ordered',
                'category' => 'Content', 'description' => 'A numbered sequence of steps, horizontal or vertical.',
                'flags' => ['renders_children_inline' => true],
                'style_capabilities' => ['spacing', 'visibility', 'layout.item'],
                'style_targets' => StyleTargets::root('box', ['spacing', 'visibility', 'layout.item']),
                'schema' => [
                    ['name' => 'title', 'type' => 'string'],
                    ['name' => 'orientation', 'type' => 'enum', 'enum' => ['vertical', 'horizontal']],
                    ['name' => 'color', 'type' => 'enum',
                        'enum' => ['primary', 'secondary', 'success', 'info', 'warning', 'error', 'neutral']],
                    ['name' => 'size', 'type' => 'enum', 'enum' => ['xs', 'sm', 'md', 'lg', 'xl']],
                    ['name' => 'items', 'type' => 'blocks', 'block_types' => ['stepper_item']],
                ]],
            ['slug' => 'tabs', 'label' => 'Tabs', 'icon' => 'i-lucide-panels-top-left',
                'category' => 'Content', 'description' => 'Tabbed panels of blocks.',
                'flags' => ['renders_children_inline' => true],
                // The Style tab's colours, radius, border and shadow land on the ONE panels area
                // (whichever tab is shown). The strip has corners of its own (`tabs.*`): the bar's on
                // the list, the tab's on every label — the active one is whichever radio is checked,
                // so the pill it shows is any label's. Optional: a tabs block with no tabs has no
                // label. The strip's variant and colours are the Block tab's fields below.
                'style_capabilities' => [
                    'spacing', 'visibility', 'colors', 'radius', 'border', 'shadow', 'layout.item', 'tabs',
                ],
                'style_targets' => StyleTargets::root('box', ['spacing', 'visibility', 'layout.item'], [
                    'targets' => [
                        'panels' => ['kind' => 'box'],
                        'bar' => ['kind' => 'box'],
                        'tab' => ['kind' => 'box', 'optional' => true],
                    ],
                    'map' => [
                        'colors' => 'panels', 'radius' => 'panels', 'border' => 'panels', 'shadow' => 'panels',
                        'tabs.bar_radius' => 'bar', 'tabs.tab_radius' => 'tab',
                    ],
                ]),
                'schema' => [
                    ['name' => 'items', 'type' => 'blocks', 'block_types' => ['tab']],
                    // The strip: pill (the default: a filled strip, the active tab lifted), underline
                    // (bare labels, the active one underlined), boxed (labels as boxes on the panel).
                    ['name' => 'variant', 'type' => 'enum', 'enum' => ['pill', 'underline', 'boxed'],
                        'group' => 'Tabs'],
                    ['name' => 'align', 'type' => 'enum', 'enum' => ['start', 'center', 'end', 'stretch'],
                        'group' => 'Tabs'],
                    // Colours from the theme's tokens (the Style tab's names); unset keeps the variant's.
                    ['name' => 'list_background', 'type' => 'enum', 'group' => 'Tabs',
                        'enum' => ['transparent', 'surface', 'surface-2', 'accent', 'text']],
                    ['name' => 'tab_color', 'type' => 'enum', 'group' => 'Tabs',
                        'enum' => ['accent', 'text', 'muted', 'accent-contrast', 'background']],
                    ['name' => 'active_background', 'type' => 'enum', 'group' => 'Tabs',
                        'enum' => ['transparent', 'surface', 'surface-2', 'accent', 'text', 'background']],
                    ['name' => 'active_color', 'type' => 'enum', 'group' => 'Tabs',
                        'enum' => ['accent', 'text', 'muted', 'accent-contrast', 'background']],
                    // Space inside the panels area, around whichever panel is shown.
                    ['name' => 'panel_padding', 'type' => 'enum', 'enum' => ['none', 'sm', 'md', 'lg'],
                        'group' => 'Panel'],
                ]],
            // Nuxt UI Button shape (refs.md `button`): variant + color (primary|neutral,
            // matching navigation) + size, optional leading/trailing icons, block
            // (full-width) and alignment.
            ['slug' => 'button', 'label' => 'Button', 'icon' => 'i-lucide-mouse-pointer-click',
                'category' => 'Content', 'description' => 'A standalone action button.',
                'flags' => [],
                'starter_content' => ['label' => 'Learn more', 'url' => '#'],
                'style_capabilities' => [
                    'spacing', 'alignment.content', 'visibility', 'radius', 'colors', 'typography', 'shadow',
                    'layout.item', 'opacity', 'hover',
                ],
                // The control is what the pointer is over: its opacity and its hover look are its own.
                'style_targets' => StyleTargets::root('row', [
                    'spacing', 'alignment.content', 'visibility', 'layout.item',
                ], [
                    'targets' => ['control' => ['kind' => 'box']],
                    'map' => ['radius' => 'control', 'colors' => 'control', 'typography' => 'control',
                        'shadow' => 'control', 'opacity' => 'control', 'hover' => 'control',
                        'advanced.accessibility.label' => 'control'],
                ]),
                'schema' => [
                    ['name' => 'label', 'type' => 'string', 'required' => true],
                    ['name' => 'url', 'type' => 'string', 'required' => true],
                    ['name' => 'variant', 'type' => 'enum',
                        'enum' => ['solid', 'outline', 'soft', 'subtle', 'ghost', 'link']],
                    ['name' => 'color', 'type' => 'enum', 'enum' => ['primary', 'neutral']],
                    ['name' => 'size', 'type' => 'enum', 'enum' => ['xs', 'sm', 'md', 'lg', 'xl']],
                    // Corners (radius on the control) and alignment are settings (spec §7.2).
                    ['name' => 'leading_icon', 'type' => 'string',
                        'pattern' => '[a-z0-9]+(-[a-z0-9]+)*', 'format' => 'icon'],
                    ['name' => 'trailing_icon', 'type' => 'string',
                        'pattern' => '[a-z0-9]+(-[a-z0-9]+)*', 'format' => 'icon'],
                    ['name' => 'block', 'type' => 'boolean'],
                ]],
            // Color-mode switch (color-mode spec §3.5): a 3-way light/system/dark
            // segmented control. Presentation only — no data fields.
            ['slug' => 'color_mode', 'label' => 'Color mode', 'icon' => 'i-lucide-sun-moon',
                'category' => 'Content',
                'description' => 'A light / system / dark color-mode switch for visitors.',
                'flags' => [],
                'style_capabilities' => ['spacing', 'alignment.content', 'visibility', 'layout.item'],
                'style_targets' => StyleTargets::root('row', [
                    'spacing', 'alignment.content', 'visibility', 'layout.item',
                ]),
                'schema' => []],
            ['slug' => 'carousel', 'label' => 'Carousel', 'icon' => 'i-lucide-gallery-horizontal',
                'category' => 'Content', 'description' => 'A swipeable slider — each child block is a slide.',
                'flags' => ['renders_children_inline' => true],
                'style_capabilities' => ['spacing', 'width', 'radius', 'shadow', 'visibility', 'layout.item'],
                'style_targets' => StyleTargets::root('box', [
                    'spacing', 'width', 'radius', 'shadow', 'visibility', 'layout.item',
                ]),
                'schema' => [
                    ['name' => 'slides', 'type' => 'blocks'],
                    ['name' => 'slides_per_view', 'type' => 'enum', 'enum' => ['1', '2', '3']],
                    ['name' => 'arrows', 'type' => 'boolean'],
                    ['name' => 'dots', 'type' => 'boolean'],
                    ['name' => 'autoplay', 'type' => 'boolean'],
                    // Style variant (modern-blocks spec §4): 'hero' renders a full-bleed,
                    // larger-scale slide treatment; 'default' keeps the current look.
                    ['name' => 'style', 'type' => 'enum', 'enum' => ['default', 'hero']],
                    // Transition set (slider-config ruling, 2026-08-02): slide is the
                    // scroll-snap default and the universal no-JS floor; fade cross-fades
                    // overlapped slides; zoom is the Ken Burns treatment — fade plus a
                    // restrained image-only scale. enum_labels is presentation metadata
                    // the admin select displays; stored values stay the bare enum.
                    ['name' => 'transition', 'type' => 'enum', 'enum' => ['slide', 'fade', 'zoom'],
                        'enum_labels' => ['slide' => 'Slide', 'fade' => 'Fade', 'zoom' => 'Zoom (Ken Burns)']],
                    // One pace for every mode (spec §7.2: a choice, never a number): the
                    // runtime drives the slide scroll from data-speed and fade/zoom read the
                    // theme's --carousel-duration per speed class. Blank = normal.
                    ['name' => 'speed', 'type' => 'enum', 'enum' => ['slow', 'normal', 'fast']],
                    // Hero height preset (same ruling): svh-based with pixel floors —
                    // compact 40svh / standard 60svh (fallback) / tall 80svh / full 100svh.
                    ['name' => 'height', 'type' => 'enum', 'enum' => ['compact', 'standard', 'tall', 'full']],
                ]],
            // Reveal heading with an optional rotating word/phrase list (modern-blocks
            // spec §3). rotate_words is newline-delimited (one alternative per line);
            // FieldValidator caps it at 5 alternatives at save time (Task 2).
            ['slug' => 'animated_text', 'label' => 'Animated text', 'icon' => 'i-lucide-type',
                'category' => 'Content',
                'description' => 'A heading with a reveal effect and an optional rotating word.',
                'flags' => [],
                'style_capabilities' => [
                    'spacing', 'alignment.text', 'typography', 'colors.text', 'visibility', 'layout.item',
                ],
                'style_targets' => StyleTargets::root('text', [
                    'spacing', 'alignment.text', 'typography', 'colors.text', 'visibility',
                    'layout.item',
                ]),
                'schema' => [
                    ['name' => 'prefix', 'type' => 'string'],
                    // One alternative per line (phrases allowed) — at most 5 (FieldValidator cap).
                    ['name' => 'rotate_words', 'type' => 'text'],
                    ['name' => 'suffix', 'type' => 'string'],
                    ['name' => 'effect', 'type' => 'enum', 'enum' => ['fade', 'slide-up', 'blur']],
                    // Loop (2026-08 follow-up): OFF keeps the finite settle-after-one-cycle
                    // default (motion calms down on its own); ON keeps rotating — still
                    // paused offscreen/on hidden tabs, paused while hovered (so the word
                    // can be read), and fully static under reduced motion.
                    ['name' => 'loop', 'type' => 'boolean'],
                    // Seconds each word stays before rotating (2026-08 polish: the old
                    // hardcoded 1s read as too fast). Blank = 2.5s.
                    ['name' => 'interval', 'type' => 'number', 'min' => 0.5, 'max' => 10],
                    ['name' => 'tag', 'type' => 'enum', 'enum' => ['h1', 'h2', 'h3', 'p']],
                    // Per-segment styling (2026-08 follow-up): prefix / rotating words /
                    // suffix each take independent color, relative size, and weight/style.
                    // Grouped: the form folds each trio into a collapsed section.
                    // Per-part colours are `token` fields of the colour vocabulary (spec §1.7): the
                    // template applies them through token_class(), never an inline style.
                    ['name' => 'prefix_color', 'type' => 'token', 'domain' => 'color', 'group' => 'Prefix style'],
                    ['name' => 'prefix_size', 'type' => 'enum', 'enum' => ['inherit', 'sm', 'lg', 'xl'],
                        'group' => 'Prefix style'],
                    ['name' => 'prefix_bold', 'type' => 'boolean', 'group' => 'Prefix style'],
                    ['name' => 'prefix_italic', 'type' => 'boolean', 'group' => 'Prefix style'],
                    ['name' => 'rotate_color', 'type' => 'token', 'domain' => 'color',
                        'group' => 'Rotating words style'],
                    ['name' => 'rotate_size', 'type' => 'enum', 'enum' => ['inherit', 'sm', 'lg', 'xl'],
                        'group' => 'Rotating words style'],
                    ['name' => 'rotate_bold', 'type' => 'boolean', 'group' => 'Rotating words style'],
                    ['name' => 'rotate_italic', 'type' => 'boolean', 'group' => 'Rotating words style'],
                    ['name' => 'suffix_color', 'type' => 'token', 'domain' => 'color', 'group' => 'Suffix style'],
                    ['name' => 'suffix_size', 'type' => 'enum', 'enum' => ['inherit', 'sm', 'lg', 'xl'],
                        'group' => 'Suffix style'],
                    ['name' => 'suffix_bold', 'type' => 'boolean', 'group' => 'Suffix style'],
                    ['name' => 'suffix_italic', 'type' => 'boolean', 'group' => 'Suffix style'],
                ]],

            // ---- Media ------------------------------------------------------
            ['slug' => 'image', 'label' => 'Image', 'icon' => 'i-lucide-image',
                'category' => 'Media', 'description' => 'A single image with caption.',
                'flags' => [],
                'style_capabilities' => [
                    'spacing', 'width', 'alignment.self', 'visibility', 'radius', 'shadow', 'layout.item',
                ],
                'style_targets' => StyleTargets::root('box', [
                    'spacing', 'width', 'alignment.self', 'visibility', 'layout.item',
                ], [
                    'targets' => ['picture' => ['kind' => 'box', 'optional' => true]],
                    'map' => ['radius' => 'picture', 'shadow' => 'picture'],
                ]),
                'schema' => [
                    ['name' => 'image', 'type' => 'asset', 'required' => true],
                    ['name' => 'alt', 'type' => 'string'],
                    ['name' => 'caption', 'type' => 'string'],
                    // Sizing is a `width` token and placement on the root (spec §7.2) — and, for an
                    // exact size, pixels: width alone or height alone keeps the picture's
                    // proportions, both make a box it fills. `fill` is the column's width.
                    ['name' => 'width', 'type' => 'number', 'min' => 1, 'max' => 4000],
                    ['name' => 'height', 'type' => 'number', 'min' => 1, 'max' => 4000],
                    ['name' => 'fill', 'type' => 'boolean'],
                    // The picture as a link; its caption stays outside it. A Gallery links each
                    // picture to its full size, so there an image's own link is not drawn.
                    ['name' => 'url', 'type' => 'string', 'label' => 'Link'],
                    ['name' => 'new_tab', 'type' => 'boolean', 'label' => 'Open the link in a new tab'],
                ]],
            // Responsive image grid (modern-blocks spec §2): items is hard-enforced
            // (enforce_block_types) to only accept `image` child blocks — unlike the
            // picker-only allowlists elsewhere, a gallery of non-images makes no sense.
            ['slug' => 'gallery', 'label' => 'Gallery', 'icon' => 'i-lucide-images',
                'category' => 'Media',
                'description' => 'A responsive image grid with an optional lightbox.',
                'flags' => ['renders_children_inline' => true],
                'style_capabilities' => ['spacing', 'visibility', 'layout.item'],
                'style_targets' => StyleTargets::root('box', ['spacing', 'visibility', 'layout.item']),
                'schema' => [
                    ['name' => 'items', 'type' => 'blocks',
                     'block_types' => ['image'], 'enforce_block_types' => true],
                    ['name' => 'columns', 'type' => 'enum', 'enum' => ['2', '3', '4']],
                    ['name' => 'aspect', 'type' => 'enum', 'enum' => ['natural', 'square', 'landscape']],
                    ['name' => 'lightbox', 'type' => 'boolean'],
                ]],
            ['slug' => 'logo', 'label' => 'Logo', 'icon' => 'i-lucide-badge-check',
                'category' => 'Media',
                'description' => 'The site logo (Site › Appearance); falls back to the site name.',
                'flags' => [],
                'style_capabilities' => ['spacing', 'visibility', 'layout.item'],
                'style_targets' => StyleTargets::root('box', ['spacing', 'visibility', 'layout.item']),
                'schema' => [
                    ['name' => 'size', 'type' => 'enum', 'enum' => ['small', 'medium', 'large']],
                    ['name' => 'link_home', 'type' => 'boolean'],
                ]],
            ['slug' => 'icon', 'label' => 'Icon', 'icon' => 'i-lucide-shapes',
                'category' => 'Media',
                'description' => 'A single decorative icon from the Lucide set, optionally linked.',
                'flags' => [],
                'style_capabilities' => ['spacing', 'visibility', 'colors.text', 'alignment.self', 'layout.item'],
                'style_targets' => StyleTargets::root('box', [
                    'spacing', 'visibility', 'colors.text', 'alignment.self',
                    'layout.item',
                ]),
                'schema' => [
                    ['name' => 'icon', 'type' => 'string', 'required' => true,
                        'pattern' => '[a-z0-9]+(-[a-z0-9]+)*', 'format' => 'icon'],
                    ['name' => 'size', 'type' => 'enum', 'enum' => ['small', 'medium', 'large']],
                    ['name' => 'align', 'type' => 'enum', 'enum' => ['start', 'center', 'end']],
                    ['name' => 'url', 'type' => 'string'],
                    ['name' => 'label', 'type' => 'string'],
                ]],
            ['slug' => 'social_links', 'label' => 'Social links', 'icon' => 'i-lucide-share-2',
                'category' => 'Content',
                'description' => 'A row of brand icons linking to social profiles.',
                'flags' => [],
                'style_capabilities' => ['spacing', 'alignment.content', 'visibility', 'layout.item'],
                // Every icon's look, in one place: each Social link reads its parent's `icon` part
                // (parent_style_classes()). Size scales the icon (it is 1em); padding gives a
                // background or border room around it.
                'style_targets' => StyleTargets::root('row', [
                    'spacing', 'alignment.content', 'visibility', 'layout.item',
                ]) + ['parts' => ['icon' => ['label' => 'Icon', 'children' => true, 'capabilities' => [
                    'colors', 'border', 'radius', 'typography.size', 'opacity', 'hover',
                    'spacing.padding.top', 'spacing.padding.right', 'spacing.padding.bottom', 'spacing.padding.left',
                ]]]],
                'schema' => [
                    ['name' => 'items', 'type' => 'blocks', 'block_types' => ['social_link']],
                ]],
            ['slug' => 'logos', 'label' => 'Logos', 'icon' => 'i-lucide-building-2',
                'category' => 'Media', 'description' => 'A “trusted by” strip of brand logos.',
                'flags' => [],
                'style_capabilities' => [
                    'spacing', 'visibility', 'layout.item', 'layout.gap.column', 'layout.gap.row', 'logos',
                ],
                // The row of logos is what the gaps space (a flex row, wrapping or scrolling), and
                // every logo — the scrolling run's copies too — takes the logo size.
                'style_targets' => StyleTargets::root('box', ['spacing', 'visibility', 'layout.item'], [
                    'targets' => [
                        // The theme's own logo gaps (blocks.css), so an unset gap names what it is.
                        'track' => ['kind' => 'stack', 'optional' => true, 'defaults' => [
                            'display' => 'flex', 'gap' => ['row' => 'lg', 'column' => '2xl'],
                        ]],
                        'image' => ['kind' => 'box', 'optional' => true],
                    ],
                    'map' => ['layout.gap.column' => 'track', 'layout.gap.row' => 'track', 'logos' => 'image'],
                ]),
                'schema' => [
                    ['name' => 'title', 'type' => 'string'],
                    ['name' => 'images', 'type' => 'asset', 'multiple' => true],
                    ['name' => 'grayscale', 'type' => 'boolean'],
                    ['name' => 'scroll', 'type' => 'boolean'],
                ]],
            ['slug' => 'video', 'label' => 'Video', 'icon' => 'i-lucide-video',
                'category' => 'Media',
                'description' => 'An uploaded video or a YouTube/Vimeo embed.',
                'flags' => [],
                'style_capabilities' => ['spacing', 'width', 'radius', 'shadow', 'visibility', 'layout.item'],
                // The frame (iframe or player) is where the theme paints corners and shadow.
                'style_targets' => StyleTargets::root('box', ['spacing', 'width', 'visibility', 'layout.item'], [
                    'targets' => ['frame' => ['kind' => 'box', 'optional' => true]],
                    'map' => ['radius' => 'frame', 'shadow' => 'frame'],
                ]),
                'schema' => [
                    ['name' => 'source', 'type' => 'enum', 'enum' => ['upload', 'embed']],
                    ['name' => 'video', 'type' => 'asset'],
                    ['name' => 'url', 'type' => 'string'],
                    ['name' => 'poster', 'type' => 'asset'],
                    ['name' => 'caption', 'type' => 'string'],
                    ['name' => 'width', 'type' => 'enum', 'enum' => ['normal', 'wide', 'full']],
                ]],
            // A Google map of a place, with no API key (Google's own embed): built from the place,
            // zoom and view, or taken from Google's "Embed a map" link once it proves to be one.
            ['slug' => 'map', 'label' => 'Map', 'icon' => 'i-lucide-map-pin',
                'category' => 'Media',
                'description' => 'A Google map of your address, with directions.',
                'flags' => [],
                'starter_content' => [
                    'place' => 'Accra Mall, Accra', 'zoom' => 15, 'view' => 'map', 'height' => 'medium',
                    'directions' => true,
                ],
                'style_capabilities' => ['spacing', 'width', 'radius', 'shadow', 'border', 'visibility', 'layout.item'],
                // The frame (the map, or the click-to-load placeholder) takes corners, border and shadow.
                'style_targets' => StyleTargets::root('box', ['spacing', 'width', 'visibility', 'layout.item'], [
                    'targets' => ['frame' => ['kind' => 'box', 'optional' => true]],
                    'map' => ['radius' => 'frame', 'shadow' => 'frame', 'border' => 'frame'],
                ]),
                'schema' => [
                    ['name' => 'place', 'type' => 'string', 'label' => 'Address or place'],
                    ['name' => 'embed_url', 'type' => 'string', 'label' => 'Google Maps embed link (optional)'],
                    ['name' => 'zoom', 'type' => 'number', 'min' => 1, 'max' => 21],
                    ['name' => 'view', 'type' => 'enum', 'enum' => ['map', 'satellite']],
                    ['name' => 'height', 'type' => 'enum', 'enum' => ['small', 'medium', 'large']],
                    ['name' => 'directions', 'type' => 'boolean', 'label' => 'Show a Get directions link'],
                    ['name' => 'click_to_load', 'type' => 'boolean', 'label' => 'Load the map only when clicked'],
                    ['name' => 'caption', 'type' => 'string'],
                ]],
            // ---- Fields (type layouts spec §4): layout-only blocks that show the current entry's
            // data and hold none of it. Refused anywhere but in a layout (FieldValidator).
            ['slug' => 'entry_title', 'label' => 'Entry title', 'icon' => 'i-lucide-heading-1',
                'category' => 'Fields', 'description' => 'The entry\'s title.',
                'flags' => ['layout_only' => true],
                'style_capabilities' => self::FIELD_TEXT,
                'style_targets' => StyleTargets::root('text', self::FIELD_TEXT),
                'schema' => [
                    ['name' => 'level', 'type' => 'enum', 'enum' => ['h1', 'h2', 'h3', 'h4']],
                    ['name' => 'link', 'type' => 'boolean', 'label' => 'Link to the entry'],
                ]],
            ['slug' => 'entry_date', 'label' => 'Entry date', 'icon' => 'i-lucide-calendar',
                'category' => 'Fields', 'description' => 'When the entry was published.',
                'flags' => ['layout_only' => true],
                'style_capabilities' => self::FIELD_TEXT,
                'style_targets' => StyleTargets::root('text', self::FIELD_TEXT),
                'schema' => [
                    ['name' => 'format', 'type' => 'enum', 'enum' => ['long', 'short', 'relative']],
                    ['name' => 'prefix', 'type' => 'string'],
                ]],
            ['slug' => 'entry_cover', 'label' => 'Entry cover', 'icon' => 'i-lucide-image',
                'category' => 'Fields', 'description' => 'An image field of the entry, such as its cover.',
                'flags' => ['layout_only' => true],
                'style_capabilities' => [
                    'spacing', 'width', 'alignment.self', 'visibility', 'radius', 'shadow', 'layout.item',
                ],
                'style_targets' => StyleTargets::root('box', [
                    'spacing', 'width', 'alignment.self', 'visibility', 'layout.item',
                ], [
                    'targets' => ['picture' => ['kind' => 'box', 'optional' => true]],
                    'map' => ['radius' => 'picture', 'shadow' => 'picture'],
                ]),
                'schema' => [
                    ['name' => 'field', 'type' => 'string', 'label' => 'Image field'],
                    ['name' => 'aspect', 'type' => 'enum', 'enum' => ['natural', '16:9', '4:3', '1:1']],
                    ['name' => 'link', 'type' => 'boolean', 'label' => 'Link to the entry'],
                ]],
            ['slug' => 'entry_excerpt', 'label' => 'Entry excerpt', 'icon' => 'i-lucide-text-quote',
                'category' => 'Fields', 'description' => 'A short text field of the entry, shown as its lead.',
                'flags' => ['layout_only' => true],
                'style_capabilities' => self::FIELD_TEXT,
                'style_targets' => StyleTargets::root('text', self::FIELD_TEXT),
                'schema' => [
                    ['name' => 'field', 'type' => 'string', 'label' => 'Text field'],
                    ['name' => 'clamp', 'type' => 'number', 'min' => 0, 'max' => 6, 'label' => 'Lines at most'],
                ]],
            ['slug' => 'entry_terms', 'label' => 'Entry terms', 'icon' => 'i-lucide-tags',
                'category' => 'Fields', 'description' => 'A reference field\'s terms, such as its categories.',
                'flags' => ['layout_only' => true],
                'style_capabilities' => self::FIELD_TEXT,
                'style_targets' => StyleTargets::root('text', self::FIELD_TEXT),
                'schema' => [
                    ['name' => 'field', 'type' => 'string', 'label' => 'Reference field'],
                    ['name' => 'style', 'type' => 'enum', 'enum' => ['text', 'badges']],
                    ['name' => 'link', 'type' => 'boolean', 'label' => 'Link to their archives'],
                ]],
            ['slug' => 'entry_field', 'label' => 'Entry field', 'icon' => 'i-lucide-text-cursor-input',
                'category' => 'Fields', 'description' => 'Any other field of the entry.',
                'flags' => ['layout_only' => true],
                'style_capabilities' => self::FIELD_TEXT,
                'style_targets' => StyleTargets::root('text', self::FIELD_TEXT),
                'schema' => [
                    ['name' => 'field', 'type' => 'string', 'label' => 'Field'],
                    ['name' => 'format', 'type' => 'enum', 'enum' => ['text', 'rich', 'number', 'date']],
                ]],
            ['slug' => 'entry_content', 'label' => 'Entry content', 'icon' => 'i-lucide-square-dashed-bottom-code',
                'category' => 'Fields', 'description' => 'Where each entry\'s own blocks go.',
                'flags' => ['layout_only' => true],
                'style_capabilities' => ['spacing', 'width', 'visibility', 'layout.item'],
                'style_targets' => StyleTargets::root('box', ['spacing', 'width', 'visibility', 'layout.item']),
                'schema' => [
                    ['name' => 'field', 'type' => 'string', 'label' => 'Blocks field'],
                ]],
            ['slug' => 'entry_neighbours', 'label' => 'Previous and next', 'icon' => 'i-lucide-arrow-left-right',
                'category' => 'Fields', 'description' => 'Links to the previous and next entry.',
                'flags' => ['layout_only' => true],
                'style_capabilities' => ['spacing', 'width', 'visibility', 'layout.item'],
                'style_targets' => StyleTargets::root('box', ['spacing', 'width', 'visibility', 'layout.item']),
                'schema' => [
                    ['name' => 'previous_label', 'type' => 'string'],
                    ['name' => 'next_label', 'type' => 'string'],
                ]],
            ['slug' => 'entry_related', 'label' => 'Related entries', 'icon' => 'i-lucide-list',
                'category' => 'Fields', 'description' => 'The newest other entries of the same type.',
                'flags' => ['layout_only' => true],
                'style_capabilities' => ['spacing', 'width', 'visibility', 'layout.item'],
                'style_targets' => StyleTargets::root('box', ['spacing', 'width', 'visibility', 'layout.item']),
                'schema' => [
                    ['name' => 'count', 'type' => 'number', 'min' => 1, 'max' => 6],
                    ['name' => 'style', 'type' => 'enum', 'enum' => ['list', 'cards']],
                ]],
            // ---- Listing and archive pages (type layouts plan B): the page's own blocks. Layout-only.
            // The Entry list's card is a template, repeated for each entry on the page; its own box is
            // the block's root, and `cards` arranges the repeated cards — rows, or a grid of cards.
            // No visibility on either: every listing page shows its entries, at every size.
            ['slug' => 'entry_loop', 'label' => 'Entry list', 'icon' => 'i-lucide-rows-3',
                'category' => 'Fields',
                'description' => 'Every entry on the page, each shown as the card you design once.',
                'flags' => ['layout_only' => true],
                'style_capabilities' => [
                    'spacing', 'width', 'layout.item', 'layout.display', 'layout.direction', 'layout.wrap',
                    'alignment.content', 'layout.align_items', 'layout.columns', 'layout.gap.column', 'layout.gap.row',
                ],
                // The cards stack as rows until someone arranges them: a flex column, the inspector's
                // default, declared so every loop states its own (type layouts plan C2).
                'style_targets' => StyleTargets::root('box', ['spacing', 'width', 'layout.item'], [
                    'targets' => ['cards' => ['kind' => 'stack', 'defaults' => ['display' => 'flex']]],
                    'map' => [
                        'layout.display' => 'cards', 'layout.direction' => 'cards', 'layout.wrap' => 'cards',
                        'alignment.content' => 'cards', 'layout.align_items' => 'cards',
                        'layout.columns' => 'cards', 'layout.gap.column' => 'cards', 'layout.gap.row' => 'cards',
                    ],
                ]),
                'schema' => [
                    ['name' => 'card', 'type' => 'blocks'],
                    ['name' => 'empty_text', 'type' => 'string', 'label' => 'When there are no entries'],
                ]],
            ['slug' => 'pagination', 'label' => 'Page navigation', 'icon' => 'i-lucide-arrow-left-right',
                'category' => 'Fields', 'description' => 'Links to the newer and older pages of the list.',
                'flags' => ['layout_only' => true],
                'style_capabilities' => self::FIELD_TEXT,
                'style_targets' => StyleTargets::root('text', self::FIELD_TEXT),
                'schema' => [
                    ['name' => 'previous_label', 'type' => 'string', 'label' => 'Newer label'],
                    ['name' => 'next_label', 'type' => 'string', 'label' => 'Older label'],
                    ['name' => 'count', 'type' => 'boolean', 'label' => 'Show "Page X of Y"'],
                ],
                // The count shows until switched off, and the switch says so from the start.
                'starter_content' => ['count' => true]],
            ['slug' => 'listing_title', 'label' => 'Listing title', 'icon' => 'i-lucide-heading-1',
                'category' => 'Fields',
                'description' => 'The list\'s title: the content type, or the term of an archive.',
                'flags' => ['layout_only' => true],
                'style_capabilities' => self::FIELD_TEXT,
                'style_targets' => StyleTargets::root('text', self::FIELD_TEXT),
                'schema' => [
                    ['name' => 'level', 'type' => 'enum', 'enum' => ['h1', 'h2', 'h3', 'h4']],
                ]],
            ['slug' => 'term_description', 'label' => 'Term description', 'icon' => 'i-lucide-text',
                'category' => 'Fields', 'description' => 'An archive term\'s description.',
                'flags' => ['layout_only' => true],
                'style_capabilities' => self::FIELD_TEXT,
                'style_targets' => StyleTargets::root('text', self::FIELD_TEXT),
                'schema' => []],
            ['slug' => 'audio', 'label' => 'Audio', 'icon' => 'i-lucide-audio-lines',
                'category' => 'Media', 'description' => 'An uploaded audio file with native controls.',
                'flags' => [],
                'style_capabilities' => ['spacing', 'width', 'visibility', 'layout.item'],
                'style_targets' => StyleTargets::root('box', ['spacing', 'width', 'visibility', 'layout.item']),
                'schema' => [
                    ['name' => 'audio', 'type' => 'asset', 'required' => true],
                    ['name' => 'title', 'type' => 'string'],
                ]],
            // A download link to any uploaded blob (not media-type-specific). `label`
            // is the link text (the resolver exposes no filename); falls back to
            // "Download". new_tab opens it in a new browser tab.
            ['slug' => 'file', 'label' => 'File', 'icon' => 'i-lucide-file',
                'category' => 'Media', 'description' => 'A download link to an uploaded file.',
                'flags' => [],
                'style_capabilities' => ['spacing', 'visibility', 'layout.item'],
                // The download link's own look, at rest and under the pointer (hover state spec §5).
                'style_targets' => StyleTargets::root('box', ['spacing', 'visibility', 'layout.item'])
                    + ['parts' => ['link' => ['label' => 'Link', 'capabilities' => [
                        'colors', 'radius', 'typography.size', 'opacity', 'hover',
                        'spacing.padding.top', 'spacing.padding.right', 'spacing.padding.bottom',
                        'spacing.padding.left',
                    ]]]],
                'schema' => [
                    ['name' => 'file', 'type' => 'asset', 'required' => true],
                    ['name' => 'label', 'type' => 'string'],
                    ['name' => 'new_tab', 'type' => 'boolean'],
                ]],

            // ---- Advanced ---------------------------------------------------
            ['slug' => 'code', 'label' => 'Code', 'icon' => 'i-lucide-code',
                'category' => 'Content',
                'description' => 'A code snippet with a language label and a copy button.',
                'flags' => [],
                'style_capabilities' => ['spacing', 'width', 'radius', 'shadow', 'visibility', 'layout.item'],
                // The framed figure (`panel`) is where the theme paints corners and shadow.
                'style_targets' => StyleTargets::root('box', ['spacing', 'width', 'visibility', 'layout.item'], [
                    'targets' => ['panel' => ['kind' => 'box']],
                    'map' => ['radius' => 'panel', 'shadow' => 'panel'],
                ]),
                'schema' => [
                    ['name' => 'code', 'type' => 'text', 'required' => true],
                    ['name' => 'language', 'type' => 'enum', 'enum' => [
                        'text', 'bash', 'php', 'json', 'yaml', 'html', 'css', 'javascript', 'typescript', 'twig', 'sql',
                    ]],
                    ['name' => 'label', 'type' => 'string'],
                    ['name' => 'copy', 'type' => 'boolean'],
                    // Dense snippets — an API response, a config excerpt — set smaller and closer.
                    ['name' => 'size', 'type' => 'enum', 'enum' => ['default', 'compact']],
                    // Short text on the caption's right ("200 OK", "~/my-site"), beside Copy.
                    ['name' => 'note', 'type' => 'string'],
                ]],
            ['slug' => 'html', 'label' => 'HTML', 'icon' => 'i-lucide-code',
                'category' => 'Advanced',
                'description' => 'Raw HTML, rendered verbatim. Trusted editors only — activate to opt in.',
                'active' => false,
                'flags' => [],
                'style_capabilities' => ['spacing', 'visibility', 'layout.item'],
                'style_targets' => StyleTargets::root('box', ['spacing', 'visibility', 'layout.item']),
                'schema' => [
                    ['name' => 'code', 'type' => 'text'],
                ]],
            ['slug' => 'shortcode', 'label' => 'Shortcode', 'icon' => 'i-lucide-braces',
                'category' => 'Advanced',
                'description' => 'Renders shortcodes/{name}.twig from the theme (or a DB template).',
                'flags' => [],
                // Two elements: the root is a layout-neutral wrapper held to the page measure, so
                // what gives the shortcode its LOOK — colours, border, radius, shadow — lands on
                // `content`, the element the included template renders. A background on the root
                // would paint a bar across the page. Optional: the block template hands the
                // target down, and a shortcode that ignores it is simply not styleable.
                'style_capabilities' => [
                    'spacing', 'visibility', 'layout.item', 'colors', 'border', 'radius', 'shadow',
                ],
                'style_targets' => StyleTargets::root('box', ['spacing', 'visibility', 'layout.item'], [
                    // No custom values: the included template takes classes only (see shortcode.twig).
                    'targets' => ['content' => ['kind' => 'box', 'optional' => true, 'custom' => false]],
                    'map' => [
                        'colors' => 'content', 'border' => 'content',
                        'radius' => 'content', 'shadow' => 'content',
                    ],
                ]),
                'schema' => [
                    ['name' => 'name', 'type' => 'string', 'required' => true,
                        'pattern' => '[a-z][a-z0-9_-]*'],
                    ['name' => 'params', 'type' => 'json'],
                ]],

            // ---- Items (children of collection blocks) ----------------------
            ['slug' => 'feature', 'label' => 'Feature', 'icon' => 'i-lucide-check',
                'category' => 'Items',
                'description' => 'One feature: icon or number, headline, title, description, link.',
                'flags' => [],
                // `radius` and `shadow` are the card's, on the root; the marker — the icon chip or
                // number badge — has its own corners and shadow (`marker.*`), on its own target.
                // Optional, like the title: a feature with no marker renders no element.
                'style_capabilities' => [
                    'spacing', 'radius', 'colors', 'border', 'shadow', 'visibility', 'typography', 'layout.item',
                    'marker', 'feature',
                ],
                // The marker's colour, background and size are `marker.*` too; `feature.gap` is the
                // space between the marker and the text, on the root. The description is a part with
                // its own typography, colour and the space above it (the title's typography is the
                // block's own Typography).
                'style_targets' => StyleTargets::root('box', [
                    'spacing', 'radius', 'colors', 'border', 'shadow', 'visibility',
                    'layout.item', 'feature',
                ], [
                    'targets' => [
                        'title' => ['kind' => 'text', 'optional' => true],
                        'marker' => ['kind' => 'box', 'optional' => true],
                    ],
                    'map' => ['typography' => 'title', 'marker' => 'marker'],
                ]) + ['parts' => [
                    // The short line above the title ("ONLINE STORE"): its lettering, its colour and
                    // the space between it and the title.
                    'headline' => ['label' => 'Headline', 'capabilities' => [
                        'typography', 'colors.text', 'spacing.margin.bottom',
                    ]],
                    'description' => ['label' => 'Description', 'capabilities' => [
                        'typography', 'colors.text', 'spacing.margin.top',
                    ]],
                    // A number badge's lettering, on the badge beside the marker target. Not its size:
                    // that is the marker's Size. Offered only while the marker is a number (`when`).
                    'number' => ['label' => 'Number', 'when' => ['field' => 'marker', 'equals' => 'number'],
                        'capabilities' => [
                            'typography.family', 'typography.style', 'typography.weight', 'typography.transform',
                        ]],
                ]],
                'schema' => [
                    ['name' => 'icon', 'type' => 'string', 'pattern' => '[a-z0-9]+(-[a-z0-9]+)*', 'format' => 'icon'],
                    // Optional: a short line above the title.
                    ['name' => 'headline', 'type' => 'string'],
                    ['name' => 'title', 'type' => 'string', 'required' => true],
                    ['name' => 'description', 'type' => 'text'],
                    ['name' => 'url', 'type' => 'string'],
                    // The marker before the title: the icon, a number badge ("01", "Step 3"), or none.
                    ['name' => 'marker', 'type' => 'enum', 'enum' => ['icon', 'number', 'none'], 'group' => 'Marker'],
                    ['name' => 'number', 'type' => 'string', 'group' => 'Marker'],
                    // The badge's colours, from the theme's colour tokens (the Style tab's names) so
                    // they follow dark mode and a theme change. Unset: surface-2 behind, accent on it.
                    ['name' => 'marker_background', 'type' => 'enum', 'group' => 'Marker',
                        'enum' => ['transparent', 'surface', 'surface-2', 'accent', 'text']],
                    ['name' => 'marker_color', 'type' => 'enum', 'group' => 'Marker',
                        'enum' => ['accent', 'text', 'muted', 'accent-contrast', 'background']],
                    // The marker's size — the icon's glyph and the badge's box and text alike.
                    ['name' => 'marker_size', 'type' => 'enum', 'enum' => ['sm', 'md', 'lg', 'xl'],
                        'group' => 'Marker'],
                    // plain: the inline leaf; outline/soft/subtle: a card (the card block's names).
                    ['name' => 'variant', 'type' => 'enum', 'enum' => ['plain', 'outline', 'soft', 'subtle'],
                        'group' => 'Layout'],
                    // horizontal: icon or number beside the text; vertical: above it.
                    ['name' => 'orientation', 'type' => 'enum', 'enum' => ['horizontal', 'vertical'],
                        'group' => 'Layout'],
                ]],
            ['slug' => 'accordion_item', 'label' => 'Accordion item', 'icon' => 'i-lucide-chevron-down',
                'category' => 'Items', 'description' => 'One question with a rich-text answer.',
                'flags' => [],
                'style_capabilities' => ['spacing', 'visibility', 'layout.item'],
                'style_targets' => StyleTargets::root('box', ['spacing', 'visibility', 'layout.item']),
                'schema' => [
                    ['name' => 'question', 'type' => 'string', 'required' => true],
                    ['name' => 'answer', 'type' => 'text', 'format' => 'rich'],
                ]],
            ['slug' => 'tab', 'label' => 'Tab', 'icon' => 'i-lucide-panel-top',
                'category' => 'Items', 'description' => 'One tab: label and panel blocks.',
                'flags' => [],
                'style_capabilities' => ['spacing', 'visibility', 'layout.item'],
                'style_targets' => StyleTargets::root('box', ['spacing', 'visibility', 'layout.item']),
                'schema' => [
                    ['name' => 'label', 'type' => 'string', 'required' => true],
                    ['name' => 'content', 'type' => 'blocks'],
                ]],
            ['slug' => 'stepper_item', 'label' => 'Stepper item', 'icon' => 'i-lucide-circle-dot',
                'category' => 'Items', 'description' => 'One numbered step: title and description.',
                'flags' => [],
                'style_capabilities' => ['spacing', 'visibility', 'layout.item'],
                'style_targets' => StyleTargets::root('box', ['spacing', 'visibility', 'layout.item']),
                'schema' => [
                    ['name' => 'title', 'type' => 'string', 'required' => true],
                    ['name' => 'description', 'type' => 'text'],
                ]],
            ['slug' => 'social_link', 'label' => 'Social link', 'icon' => 'i-lucide-link',
                'category' => 'Items', 'description' => 'One social profile: brand icon + URL.',
                'flags' => [],
                'style_capabilities' => ['spacing', 'visibility', 'colors.text', 'layout.item'],
                // The link's own Icon section, drawn on top of the Social links row's: where both
                // set something, this link's value wins (parent_style_classes('icon', 'icon')).
                'style_targets' => StyleTargets::root(
                    'box',
                    ['spacing', 'visibility', 'colors.text', 'layout.item'],
                ) + ['parts' => ['icon' => ['label' => 'Icon', 'capabilities' => [
                    'colors', 'border', 'radius', 'typography.size', 'opacity', 'hover',
                    'spacing.padding.top', 'spacing.padding.right', 'spacing.padding.bottom', 'spacing.padding.left',
                ]]]],
                'schema' => [
                    ['name' => 'icon', 'type' => 'string', 'required' => true,
                        'pattern' => 'brand:[a-z0-9]+(-[a-z0-9]+)*', 'format' => 'brand-icon'],
                    ['name' => 'url', 'type' => 'string', 'required' => true],
                    ['name' => 'label', 'type' => 'string'],
                ]],

            // ---- Pricing ----------------------------------------------------
            // Nuxt UI Pro pricing components (refs.md pricingPlan/pricingPlans/
            // pricingTable), translated to the theme's BEM convention. Flat CTA
            // fields + flat feature/section lists keep everything within
            // BlockDepth::MAX so they nest one wrapper deep.
            ['slug' => 'pricing_plan', 'label' => 'Pricing plan', 'icon' => 'i-lucide-badge-dollar-sign',
                'category' => 'Content',
                'description' => 'A single pricing plan card: price, features and a CTA.',
                'flags' => [],
                'style_capabilities' => [
                    'spacing', 'radius', 'shadow', 'colors', 'border', 'visibility', 'layout.item',
                ],
                'style_targets' => StyleTargets::root('box', [
                    'spacing', 'radius', 'shadow', 'colors', 'border', 'visibility',
                    'layout.item',
                ]),
                'schema' => [
                    ['name' => 'title', 'type' => 'string'],
                    ['name' => 'description', 'type' => 'text'],
                    ['name' => 'price', 'type' => 'string'],
                    ['name' => 'discount', 'type' => 'string'],
                    ['name' => 'billing_period', 'type' => 'string'],
                    ['name' => 'billing_cycle', 'type' => 'string'],
                    ['name' => 'badge', 'type' => 'string'],
                    ['name' => 'features', 'type' => 'text'],
                    ['name' => 'feature_icon', 'type' => 'string',
                        'pattern' => '[a-z0-9]+(-[a-z0-9]+)*', 'format' => 'icon'],
                    ['name' => 'tagline', 'type' => 'string'],
                    ['name' => 'terms', 'type' => 'text'],
                    ['name' => 'button_label', 'type' => 'string'],
                    ['name' => 'button_url', 'type' => 'string'],
                    // Pricing-bridge spec §5.4: optional deep-link key to the admin billing
                    // checkout page. Render re-validates the SAME pattern independently
                    // (defense in depth) before ever consulting the soft-bound resolver.
                    ['name' => 'plan_key', 'type' => 'string', 'pattern' => '[a-z0-9._-]{1,100}'],
                    ['name' => 'button_variant', 'type' => 'enum', 'enum' => ['solid', 'outline']],
                    ['name' => 'variant', 'type' => 'enum', 'enum' => ['outline', 'solid', 'soft', 'subtle']],
                    ['name' => 'highlight', 'type' => 'boolean'],
                    ['name' => 'orientation', 'type' => 'enum', 'enum' => ['vertical', 'horizontal']],
                ]],
            ['slug' => 'pricing_plans', 'label' => 'Pricing plans', 'icon' => 'i-lucide-wallet-cards',
                'category' => 'Content',
                'description' => 'A row or stack of pricing plans, with an optional featured plan.',
                'flags' => [],
                'style_capabilities' => ['spacing', 'width', 'visibility', 'layout.item'],
                'style_targets' => StyleTargets::root('box', ['spacing', 'width', 'visibility', 'layout.item']),
                'schema' => [
                    ['name' => 'plans', 'type' => 'blocks', 'block_types' => ['pricing_plan']],
                    ['name' => 'orientation', 'type' => 'enum', 'enum' => ['horizontal', 'vertical']],
                    ['name' => 'compact', 'type' => 'boolean'],
                    ['name' => 'scale', 'type' => 'boolean'],
                ]],
            ['slug' => 'pricing_table', 'label' => 'Pricing table', 'icon' => 'i-lucide-table',
                'category' => 'Content',
                'description' => 'A feature-comparison table across pricing tiers.',
                'flags' => ['renders_children_inline' => true],
                'style_capabilities' => ['spacing', 'width', 'visibility', 'layout.item'],
                'style_targets' => StyleTargets::root('box', ['spacing', 'width', 'visibility', 'layout.item']),
                'schema' => [
                    ['name' => 'tiers', 'type' => 'blocks', 'block_types' => ['pricing_tier']],
                    ['name' => 'features', 'type' => 'blocks', 'block_types' => ['pricing_feature']],
                    ['name' => 'highlight', 'type' => 'boolean'],
                ]],
            ['slug' => 'pricing_tier', 'label' => 'Pricing tier', 'icon' => 'i-lucide-columns-3',
                'category' => 'Items',
                'description' => 'One column of a pricing table: title, price and CTA.',
                'flags' => [],
                'style_capabilities' => ['spacing', 'visibility', 'layout.item'],
                'style_targets' => StyleTargets::root('box', ['spacing', 'visibility', 'layout.item']),
                'schema' => [
                    ['name' => 'title', 'type' => 'string'],
                    ['name' => 'description', 'type' => 'text'],
                    ['name' => 'price', 'type' => 'string'],
                    ['name' => 'discount', 'type' => 'string'],
                    ['name' => 'billing_period', 'type' => 'string'],
                    ['name' => 'billing_cycle', 'type' => 'string'],
                    ['name' => 'badge', 'type' => 'string'],
                    ['name' => 'button_label', 'type' => 'string'],
                    ['name' => 'button_url', 'type' => 'string'],
                    ['name' => 'button_variant', 'type' => 'enum', 'enum' => ['solid', 'outline']],
                    ['name' => 'highlight', 'type' => 'boolean'],
                ]],
            ['slug' => 'pricing_feature', 'label' => 'Pricing feature', 'icon' => 'i-lucide-list-checks',
                'category' => 'Items',
                'description' => 'One comparison row (or a section heading) with a value per tier.',
                'flags' => [],
                'style_capabilities' => ['spacing', 'visibility', 'layout.item'],
                'style_targets' => StyleTargets::root('box', ['spacing', 'visibility', 'layout.item']),
                'schema' => [
                    ['name' => 'is_section', 'type' => 'boolean'],
                    ['name' => 'title', 'type' => 'string'],
                    ['name' => 'value_1', 'type' => 'string'],
                    ['name' => 'value_2', 'type' => 'string'],
                    ['name' => 'value_3', 'type' => 'string'],
                    ['name' => 'value_4', 'type' => 'string'],
                ]],
            ['slug' => 'blog_posts', 'label' => 'Blog posts', 'icon' => 'i-lucide-newspaper',
                'category' => 'Content',
                'description' => 'Lists published posts as cards (dynamic).',
                'flags' => [],
                'style_capabilities' => ['spacing', 'width', 'visibility', 'layout.item'],
                'style_targets' => StyleTargets::root('box', ['spacing', 'width', 'visibility', 'layout.item']),
                'schema' => [
                    ['name' => 'type', 'type' => 'string', 'pattern' => '[a-z0-9]+(-[a-z0-9]+)*'],
                    ['name' => 'limit', 'type' => 'number', 'min' => 1, 'max' => 12],
                    ['name' => 'order', 'type' => 'enum', 'enum' => ['newest', 'oldest']],
                    ['name' => 'category', 'type' => 'string'],
                    ['name' => 'columns', 'type' => 'enum', 'enum' => ['1', '2', '3', '4']],
                    ['name' => 'variant', 'type' => 'enum',
                        'enum' => ['outline', 'soft', 'subtle', 'ghost', 'naked']],
                    ['name' => 'orientation', 'type' => 'enum', 'enum' => ['vertical', 'horizontal']],
                ]],
        ];
    }
}
