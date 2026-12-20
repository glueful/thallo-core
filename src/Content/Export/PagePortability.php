<?php

declare(strict_types=1);

namespace Thallo\Core\Content\Export;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Database\Connection;
use Glueful\Storage\StorageManager;
use Glueful\Uploader\Contracts\BlobAccessContext;
use Glueful\Uploader\Contracts\BlobAccessPolicy;
use Glueful\Uploader\Contracts\BlobAction;
use Thallo\Contracts\Style\BlockStyleRegistry;
use Thallo\Contracts\Style\DetachTransformation;
use Thallo\Contracts\Style\Palette;
use Thallo\Contracts\Style\StyleCapabilities;
use Thallo\Contracts\Style\StyleClassProvider;
use Thallo\Contracts\ThemeBlocks\BlockRegistry;
use Thallo\Core\Content\Blocks\StarterBlockTypes;
use Thallo\Core\Content\Fonts\FontId;
use Thallo\Core\Content\Starter\Kinds\BlockTypeKind;

/**
 * What each thing a page or a block type depends on becomes in a theme's zip (theme blocks spec, Part 2). It goes
 * by each field's type, so it knows what is a reference, and searches what it does not know for this workspace's
 * ids. A style class is written into the block's own style, one class after the other in their order, so the
 * block looks the same without it. A picture of this workspace's media library goes along, named by its content;
 * anything else of this site is left empty, with a placeholder in a page and a notice in a block type.
 *
 * Only the first field of blocks of a content type is a page's: see ExportableContent. What it reads it only
 * reads: nothing is written.
 */
final class PagePortability
{
    /** The keys a field may have in a block file (BlockFile). */
    private const FIELD_KEYS = [
        'name', 'type', 'label', 'required', 'localized', 'filterable', 'filter_type', 'enum', 'enum_labels',
        'format', 'reference_type', 'reference_slug_field', 'multiple', 'max_items', 'block_types',
        'enforce_block_types', 'pattern', 'min', 'max', 'domain', 'default', 'options_source', 'group',
        'help', 'settings',
    ];

    /** The pictures a theme may hold (ThemePartsCheck), by what their bytes are => their name in assets/. */
    private const PICTURES = [
        IMAGETYPE_PNG => 'png', IMAGETYPE_JPEG => 'jpg', IMAGETYPE_GIF => 'gif', IMAGETYPE_WEBP => 'webp',
    ];

    /** Fields of text that name a link, by their name: `url`, `href`, `link`, or ending so. */
    private const LINK = '/(?:^|_)(?:url|href|link)$/';

    /** A list of options from the site, by where it comes from (as IdShapes knows it). */
    private const OPTIONS = '/(?:^|[._-])(products?|categor(?:y|ies)|menus?|forms?|tags?)$/';

    /** Fields that choose something of the site by name, as the theme check knows them (IdShapes). */
    private const CHOICES = [
        'product' => 'product', 'products' => 'product', 'product_slug' => 'product', 'product_id' => 'product',
        'product_uuid' => 'product', 'category' => 'category', 'categories' => 'category',
        'category_slug' => 'category', 'category_id' => 'category', 'category_uuid' => 'category',
        'menu' => 'reference', 'menu_id' => 'reference', 'menu_uuid' => 'reference', 'form' => 'reference',
        'form_id' => 'reference', 'form_uuid' => 'reference', 'tags' => 'reference',
    ];

    /** Picture, video and file fields of a block type the site no longer has, by their names (IdShapes). */
    private const MEDIA = [
        'image', 'images', 'video', 'audio', 'poster', 'file', 'background_image', 'background_video',
    ];

    /** Block types whose text goes as it was written, which nothing here can read: they are named in the review. */
    private const AS_WRITTEN = ['html' => 'code'];

    /** @var array<string,array{label:string,fields:array<string,array<string,mixed>>}>|null */
    private ?array $types = null;
    /** @var array<string,string>|null */
    private ?array $capabilities = null;
    /** @var array<string,true>|null */
    private ?array $everySites = null;

    /** @var list<array{at:list<int|string>,kind:string,label:string}> */
    private array $placeholders = [];
    /** @var array<string,array{uuid:string,size:int,sha256:string,bytes:\Closure():?string}> */
    private array $images = [];
    /** @var list<array{place:string,kind:string,what:string,becomes:string}> */
    private array $notes = [];
    /** @var array<string,true> */
    private array $needs = [];
    /** @var array<string,true> */
    private array $custom = [];
    /** @var list<string> */
    private array $hosts = [];
    /** @var array<string,true> */
    private array $without = [];
    /** @var array<string,array<string,mixed>|null> */
    private array $blobs = [];
    /** @var array<string,string|false> words looked up as ids in this export */
    private array $seen = [];

    /**
     * @param ?\Closure(array<string,mixed> $blob): ?string $bytes a picture's bytes, by its row in blobs; null
     *     where it cannot be read. Null: from its disk.
     * @param ?BlobAccessPolicy $media whether the workspace that asks may have a file of the media library; null:
     *     it may have every one (no workspaces)
     */
    public function __construct(
        private readonly Connection $db,
        private readonly BlockStyleRegistry $styles,
        private readonly StyleClassProvider $classes,
        private readonly BlockRegistry $registry,
        private readonly WorkspaceIds $ids,
        private readonly ?BlockTypeKind $starters = null,
        private readonly ?ApplicationContext $context = null,
        private readonly ?\Closure $bytes = null,
        private readonly ?BlobAccessPolicy $media = null,
    ) {
    }

    /**
     * @param list<mixed> $blocks a page's field of blocks, as stored
     * @param list<string> $hosts the names this site is reached by: a link to one of them is to this site
     * @param list<string> $withoutPictures pictures, by their blob, the author leaves out as placeholders
     */
    public function page(array $blocks, array $hosts, array $withoutPictures = []): PortablePage
    {
        $this->start($hosts, $withoutPictures);
        $out = $this->blocks($blocks, [], true);
        $page = new PortablePage(
            $out,
            $this->placeholders,
            $this->images,
            $this->notes,
            array_keys($this->needs),
            array_keys($this->custom),
        );
        $this->start([], []);
        return $page;
    }

    /**
     * @param array<string,mixed> $row the block type, as ExportableContent reads it
     * @param list<string> $hosts as for page()
     */
    public function block(array $row, array $hosts): PortableBlock
    {
        $this->start($hosts, []);
        $file = ['format' => 1, 'label' => (string) ($row['label'] ?? $row['slug'] ?? '')];
        foreach (['description', 'category', 'icon'] as $key) {
            if (is_string($row[$key] ?? null) && $row[$key] !== '') {
                $file[$key] = $row[$key];
            }
        }
        $fields = [];
        foreach (is_array($row['schema'] ?? null) ? $row['schema'] : [] as $i => $field) {
            if (is_array($field)) {
                $fields[] = $this->field($field, (int) $i);
            }
        }
        $file['fields'] = $fields;
        // The blocks a field of blocks lets editors put in it go too: the other site would not have them.
        foreach ($fields as $i => $field) {
            foreach (is_array($field['block_types'] ?? null) ? $field['block_types'] : [] as $slug) {
                if (is_string($slug) && $slug !== '') {
                    $this->kindOf($slug, $this->types()[$slug]['label'] ?? $slug, "fields.{$i}.block_types");
                }
            }
        }
        foreach (['style_capabilities', 'style_targets'] as $key) {
            if (is_array($row[$key] ?? null)) {
                $file[$key] = $this->scrub($row[$key], $key);
            }
        }
        $flags = [];
        foreach (is_array($row['flags'] ?? null) ? $row['flags'] : [] as $flag => $on) {
            if ($flag === 'renders_children_inline' && is_bool($on)) {
                $flags[$flag] = $on;
            } elseif ($on) {
                $this->note("flags.{$flag}", 'flag', "The setting {$flag}.", 'Left out: a theme cannot set it.');
            }
        }
        if ($flags !== []) {
            $file['flags'] = $flags;
        }
        $starter = is_array($row['starter_content'] ?? null) ? $row['starter_content'] : [];
        if ($starter !== []) {
            $type = ['label' => $file['label'], 'fields' => array_column($fields, null, 'name'), 'own' => true];
            $file['starter_content'] = $this->scrub(
                $this->data($starter, $type, [], 'starter_content', false),
                'starter_content',
            );
        }
        $block = new PortableBlock($file, $this->notes, array_keys($this->needs), array_keys($this->custom));
        $this->start([], []);
        return $block;
    }

    /**
     * A block's style without its classes: each class is written into it, one after the other in their order, so
     * every property resolves as it did at every breakpoint.
     *
     * @param list<array{id:string,style:array<string,mixed>}> $classes the block's classes, in their order
     * @param array<string,mixed> $style the block's own `settings.style`
     * @return array<string,mixed>
     */
    public static function withoutClasses(array $classes, array $style, StyleCapabilities $caps): array
    {
        foreach ($classes as $class) {
            $style = DetachTransformation::detach($classes, $style, (string) $class['id'], $caps);
            array_shift($classes);
        }
        return $style;
    }

    /**
     * @param list<string> $hosts
     * @param list<string> $without
     */
    private function start(array $hosts, array $without): void
    {
        $this->placeholders = $this->notes = $this->images = $this->needs = $this->custom = $this->blobs = [];
        $this->seen = [];
        $this->hosts = array_values(array_unique(array_map(
            static fn (string $host): string => strtolower(trim($host)),
            $hosts,
        )));
        $this->without = array_fill_keys($without, true);
        $this->types = $this->capabilities = $this->everySites = null;
    }

    /**
     * A field of a block type: what only this site has is taken out of its default and settings.
     *
     * @param array<string,mixed> $field
     * @return array<string,mixed>
     */
    private function field(array $field, int $i): array
    {
        $field = array_intersect_key($field, array_flip(self::FIELD_KEYS));
        $name = (string) ($field['name'] ?? $i);
        foreach (['reference_type' => 'content type', 'options_source' => 'list of options'] as $key => $what) {
            if (is_string($field[$key] ?? null) && $field[$key] !== '') {
                $this->note(
                    "fields.{$i}.{$key}",
                    'needs',
                    "The field {$name} uses the {$what} {$field[$key]}.",
                    'Its name stays. The other site must have it for the field to work.',
                );
            }
        }
        if (array_key_exists('default', $field)) {
            $source = is_string($field['options_source'] ?? null) ? $field['options_source'] : '';
            if (in_array($field['type'] ?? null, ['reference', 'asset'], true) || preg_match(self::OPTIONS, $source)) {
                // What it would choose by default is this site's: the check of a theme refuses it.
                unset($field['default']);
                $this->note(
                    "fields.{$i}.default",
                    'reference',
                    "The field {$name} chooses something of this site by default.",
                    'Left out, with a notice.',
                );
            } else {
                $field['default'] = $this->scrub($field['default'], "fields.{$i}.default");
            }
        }
        if (isset($field['settings'])) {
            $field['settings'] = $this->scrub($field['settings'], "fields.{$i}.settings");
        }
        return $field;
    }

    /**
     * @param list<mixed> $blocks
     * @param list<int|string> $at
     * @return list<array{type:string,data:array<string,mixed>,settings:array<string,mixed>}>
     */
    private function blocks(array $blocks, array $at, bool $page): array
    {
        $out = [];
        foreach (array_values($blocks) as $block) {
            if (!is_array($block) || !is_string($block['type'] ?? null)) {
                continue;
            }
            $here = [...$at, count($out)];
            $type = ($this->types()[$block['type']] ?? ['label' => $block['type'], 'fields' => []])
                + ['own' => $this->isOwn($block['type'])];
            $this->kindOf($block['type'], $type['label'], self::place($here));
            $settings = is_array($block['settings'] ?? null) ? $block['settings'] : [];
            $data = is_array($block['data'] ?? null) ? $block['data'] : [];
            $out[] = [
                'type' => $block['type'],
                'data' => $this->data($data, $type, $here, self::place($here), $page),
                'settings' => $this->settings($block['type'], $type['label'], $settings, [...$here, 'settings']),
            ];
        }
        return $out;
    }

    /** A block made on this site, which goes in the zip with its definition. */
    private function isOwn(string $slug): bool
    {
        return isset($this->types()[$slug]) && !isset($this->capabilities()[$slug])
            && !isset($this->everySites()[$slug]);
    }

    /** Thallo's blocks every site has; an extension's needs it on; the site's own go in the zip. */
    private function kindOf(string $slug, string $label, string $place): void
    {
        $capability = $this->capabilities()[$slug] ?? null;
        if ($capability !== null) {
            if (!isset($this->needs[$capability])) {
                $this->note(
                    $place,
                    'needs',
                    "The block {$label} comes from {$capability}.",
                    "The page needs {$capability}, and says so.",
                );
            }
            $this->needs[$capability] = true;
            return;
        }
        if (isset($this->everySites()[$slug])) {
            return;
        }
        if (!isset($this->types()[$slug])) {
            $this->note(
                $place,
                'unknown block',
                "The block type {$slug}, which this site does not have any more.",
                'It goes as it is, and the other site does not know it either.',
            );
            return;
        }
        if (!isset($this->custom[$slug])) {
            $this->custom[$slug] = true;
            $this->note(
                $place,
                'block',
                "The block {$label}, made on this site.",
                'Its definition and template go in the zip.',
            );
        }
    }

    /**
     * @param array<string,mixed> $data
     * @param array{label:string,fields:array<string,array<string,mixed>>,own:bool} $type the block's; `own`: made
     *        on this site, so that its definition goes with it and says what each field is. Thallo's and the
     *        packs' fields are known by their names, as the other site's check knows them (IdShapes).
     * @param list<int|string> $at the block
     * @return array<string,mixed>
     */
    private function data(array $data, array $type, array $at, string $place, bool $page): array
    {
        foreach ($data as $key => $value) {
            $key = (string) $key;
            $field = $type['fields'][$key] ?? [];
            $where = [...$at, 'data', $key];
            $here = "{$place}.data.{$key}";
            $kind = $field['type'] ?? null;
            $byName = $field === [] || !$type['own'];
            if ($kind === 'blocks' || ($byName && self::areBlocks($value))) {
                $data[$key] = is_array($value) ? $this->blocks($value, $where, $page) : $value;
                continue;
            }
            if ($value === null || $value === '' || $value === []) {
                continue;
            }
            // By its name only where no definition of the block goes with it: a field the site defined called
            // `category` holds what its definition says, as the other site's check reads it (IdShapes).
            $choice = $byName ? self::CHOICES[$key] ?? null : null;
            $source = is_string($field['options_source'] ?? null) ? $field['options_source'] : '';
            if ($source !== '' && preg_match(self::OPTIONS, $source, $m)) {
                $choice = str_starts_with($m[1], 'product') ? 'product'
                    : (str_starts_with($m[1], 'categor') ? 'category' : 'reference');
            }
            $label = "{$type['label']}: {$key}";
            if ($kind === 'asset' || ($byName && in_array($key, self::MEDIA, true))) {
                $data[$key] = $this->media($value, $where, $here, $type['label'], $page);
            } elseif ($kind === 'reference' || $choice !== null) {
                $data[$key] = self::emptied($field, $value);
                $this->leftOut($where, $here, $kind === 'reference' ? 'reference' : (string) $choice, $label, $page);
            } elseif ($kind === 'token' && is_array($value)) {
                $data[$key] = $this->color($value, $here);
            } elseif (is_string($value) && ($field['format'] ?? null) === 'rich') {
                $data[$key] = $this->richText($value, $where, $here, $page);
            } elseif (is_string($value) && filter_var(trim($value), FILTER_VALIDATE_EMAIL) !== false) {
                // An address of this site, such as where a form's answers are mailed: the other site has its own.
                $data[$key] = '';
                $this->leftOut($where, $here, 'reference', "{$label} (an email address)", $page);
            } elseif (
                is_string($value) && ($kind === 'string' || $field === [])
                && (preg_match(self::LINK, $key) || $this->isAddressHere($value))
                || is_string($value) && $kind === 'text' && $this->isAddressHere($value)
            ) {
                $data[$key] = $this->link($value, $where, $here, self::linkText($data, $value), $page);
            } elseif ($kind === 'json' && ($field['format'] ?? null) === 'link-list' && is_array($value)) {
                foreach ($value as $i => $item) {
                    if (is_array($item) && is_string($item['url'] ?? null)) {
                        $value[$i]['url'] = $this->link(
                            $item['url'],
                            [...$where, $i, 'url'],
                            "{$here}.{$i}.url",
                            is_string($item['label'] ?? null) ? $item['label'] : $item['url'],
                            $page,
                        );
                    }
                }
                $data[$key] = $value;
            } elseif ($kind === 'json' || $field === []) {
                $data[$key] = $this->unknown($value, $where, $here, $label, $page);
            } elseif (is_string($value) && (self::AS_WRITTEN[$type['slug'] ?? ''] ?? null) === $key) {
                $this->note(
                    $here,
                    'as written',
                    "{$label}, which nothing here can read.",
                    'It goes as it was written: check that it holds nothing of this site.',
                );
            } elseif (is_string($value) && $this->mentionsThisSite($value)) {
                // Words around an address: which part is the address is the author's to say, not this.
                $this->note(
                    $here,
                    'as written',
                    "{$label} names an address or a file of this site.",
                    'It goes as it was written: the other site does not have it.',
                );
            }
        }
        return $data;
    }

    /**
     * An empty value of the field's own kind, so a page with it still saves on the other site.
     *
     * @param array<string,mixed> $field
     */
    private static function emptied(array $field, mixed $value): mixed
    {
        if ($field['multiple'] ?? false) {
            return [];
        }
        $type = $field['type'] ?? null;
        if (in_array($type, ['string', 'text'], true) || ($type === null && is_string($value))) {
            return '';
        }
        return $type === null && is_array($value) ? [] : null;
    }

    /**
     * @param array<string,mixed> $settings
     * @param list<int|string> $at
     * @return array<string,mixed>
     */
    private function settings(string $slug, string $label, array $settings, array $at): array
    {
        $place = self::place($at);
        $ids = is_array($settings['classes'] ?? null) ? array_values(array_filter($settings['classes'], 'is_string'))
            : [];
        unset($settings['classes']);
        if ($ids !== []) {
            $refs = $this->classes->snapshot()->refsFor($ids);
            $style = self::withoutClasses(
                $refs,
                is_array($settings['style'] ?? null) ? $settings['style'] : [],
                $this->styles->capabilitiesFor($slug),
            );
            unset($settings['style']);
            if ($style !== []) {
                $settings['style'] = $style;
            }
            $this->note(
                "{$place}.classes",
                'style class',
                "{$label} has " . count($ids) . ' style ' . (count($ids) === 1 ? 'class' : 'classes') . '.',
                'Written into the block\'s own settings: it looks the same and needs no class.',
            );
        }
        foreach (['style' => false, 'parts' => true] as $key => $parts) {
            if (!is_array($settings[$key] ?? null)) {
                continue;
            }
            if ($parts) {
                foreach ($settings[$key] as $name => $part) {
                    if (is_array($part)) {
                        $settings[$key][$name] = $this->style($part, [...$at, $key, $name], $label);
                    }
                }
            } else {
                $settings[$key] = $this->style($settings[$key], [...$at, $key], $label);
            }
            if ($settings[$key] === []) {
                unset($settings[$key]);
            }
        }
        return $settings;
    }

    /**
     * Brand colours and uploaded typefaces of this site, in a style record at any depth.
     *
     * @param array<string,mixed> $style
     * @param list<int|string> $at
     * @return array<string,mixed>
     */
    private function style(array $style, array $at, string $label): array
    {
        foreach ($style as $key => $value) {
            if (!is_array($value)) {
                continue;
            }
            $where = [...$at, $key];
            if (($value['type'] ?? null) === 'token') {
                if ($this->color($value, self::place($where)) === null) {
                    unset($style[$key]); // the theme's default
                }
                continue;
            }
            if (($value['type'] ?? null) === 'font') {
                $font = (string) ($value['value'] ?? '');
                if ($font !== '' && !FontId::isReserved($font)) {
                    $style[$key] = ['type' => 'font', 'value' => 'theme'];
                    $this->placeholders[] = ['at' => $where, 'kind' => 'font', 'label' => "{$label}: typeface"];
                    $this->note(
                        self::place($where),
                        'font',
                        "{$label} uses a typeface uploaded to this site.",
                        'The theme\'s typeface, and a placeholder: fonts are often not licensed to be passed on.',
                    );
                }
                continue;
            }
            $style[$key] = $this->style($value, $where, $label);
            if ($style[$key] === [] && $value !== []) {
                unset($style[$key]);
            }
        }
        return $style;
    }

    /**
     * A colour token, or null where it is one of this site's brand colours, which no other site has.
     *
     * @param array<string,mixed> $value
     * @return ?array<string,mixed>
     */
    private function color(array $value, string $place): ?array
    {
        $token = is_string($value['value'] ?? null) ? $value['value'] : '';
        if (!str_starts_with($token, 'color.') || Palette::slotOf($token) === null) {
            return $value;
        }
        $this->note(
            $place,
            'brand colour',
            "The brand colour {$token} of this site.",
            'The theme\'s default: a setting of style takes no colour of its own, and it would no longer follow '
            . 'the brand or dark mode.',
        );
        return null;
    }

    /** @param list<int|string> $at */
    private function media(mixed $value, array $at, string $place, string $label, bool $page): mixed
    {
        if (is_array($value) && array_is_list($value)) {
            $out = [];
            foreach ($value as $item) {
                $kept = $this->picture($item, $place, $label, $page);
                if ($kept !== null) {
                    $out[] = $kept;
                }
            }
            if (count($out) < count($value)) {
                $this->leftOut($at, $place, 'image', "{$label}: pictures", $page, note: false);
            }
            return $out;
        }
        $kept = $this->picture($value, $place, $label, $page);
        if ($kept === null) {
            $this->leftOut(
                $at,
                $place,
                $this->isPicture($value) ? 'image' : 'file',
                "{$label}: " . (string) end($at),
                $page,
                note: false,
            );
        }
        return $kept;
    }

    /** @return ?array{theme_asset:string,alt:string} null: left out, and noted */
    private function picture(mixed $value, string $place, string $label, bool $page): ?array
    {
        $uuid = is_string($value) ? $value : (is_array($value) && is_string($value['uuid'] ?? null)
            ? $value['uuid'] : null);
        $blob = $uuid === null ? null : $this->blob($uuid);
        if ($blob === null) {
            // Not this workspace's, not public or not there: nothing of it is named.
            $this->note($place, 'image', "{$label}: a file that is not in the media library.", $page
                ? 'Empty, with a placeholder.' : 'Empty.');
            return null;
        }
        $name = (string) ($blob['name'] ?? $uuid);
        $mime = strtolower((string) ($blob['mime_type'] ?? ''));
        if (!$page || !str_starts_with($mime, 'image/')) {
            $kind = str_starts_with($mime, 'image/') ? 'image' : 'file';
            $this->note(
                $place,
                $kind,
                "{$label}: " . ($kind === 'image' ? 'the picture ' : 'the file ') . "{$name}.",
                $page ? 'A placeholder: a theme may not hold video, audio or other files.'
                    : 'Empty: a block type\'s starter content takes no picture.',
            );
            return null;
        }
        if (isset($this->without[(string) $uuid])) {
            $this->note($place, 'image', "{$label}: the picture {$name}.", 'Left out, as chosen: a placeholder.');
            return null;
        }
        $read = fn (): ?string => ($this->bytes ?? $this->read(...))($blob);
        $bytes = $read();
        // What the bytes are, not what the file was called: the other site's check looks at them the same way.
        $info = $bytes === null || $bytes === '' ? false : @getimagesizefromstring($bytes);
        $extension = $info === false ? null : (self::PICTURES[$info[2]] ?? null);
        if ($bytes === null || $bytes === '' || $extension === null) {
            $this->note($place, 'image', "{$label}: the picture {$name}.", $bytes === null || $bytes === ''
                ? 'A placeholder: the picture cannot be read.'
                : 'A placeholder: a theme may hold only PNG, JPEG, GIF and WebP pictures.');
            return null;
        }
        $sha = hash('sha256', $bytes);
        $path = 'img/' . substr($sha, 0, 16) . '.' . $extension;
        $this->images[$path] = ['uuid' => (string) $uuid, 'size' => strlen($bytes), 'sha256' => $sha, 'bytes' => $read];
        $this->note(
            $place,
            'image',
            "{$label}: the picture {$name}, " . self::size(strlen($bytes)) . '.',
            "A copy in assets/{$path}, with its alternative text.",
        );
        return ['theme_asset' => $path, 'alt' => (string) ($blob['alt'] ?? '')];
    }

    private function isPicture(mixed $value): bool
    {
        $blob = is_string($value) ? $this->blob($value) : null;
        return $blob === null || str_starts_with(strtolower((string) ($blob['mime_type'] ?? '')), 'image/');
    }

    /**
     * The file, with its alternative text as `alt`, while it is a public file of the media library that the
     * workspace that asks may have. Anything else is as if it were not there.
     *
     * @return ?array<string,mixed>
     */
    private function blob(string $uuid): ?array
    {
        if (!array_key_exists($uuid, $this->blobs)) {
            $disk = $this->context === null ? null : (string) config($this->context, 'thallo.media_disk', 'uploads');
            $query = $this->db->table('blobs')->where('uuid', '=', $uuid)->where('status', '=', 'active')
                ->where('visibility', '=', 'public');
            if ($disk !== null) {
                $query->where('storage_type', '=', $disk);
            }
            $row = $query->first();
            $context = new BlobAccessContext(BlobAction::VIEW, null, false);
            if ($row !== null && $this->media !== null && !$this->media->authorizeAccess($row, $context)) {
                $row = null;
            }
            if ($row !== null) {
                $meta = $this->db->table('media_meta')->where('blob_uuid', '=', $uuid)->first();
                $row['alt'] = is_string($meta['alt_text'] ?? null) ? $meta['alt_text'] : '';
            }
            $this->blobs[$uuid] = $row;
        }
        return $this->blobs[$uuid];
    }

    /** @param array<string,mixed> $blob */
    private function read(array $blob): ?string
    {
        if ($this->context === null) {
            return null;
        }
        try {
            $file = app($this->context, StorageManager::class)->disk((string) $blob['storage_type'])
                ->read((string) $blob['url']);
            return is_string($file) ? $file : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Rich text keeps its words. A picture in it is taken out, and a link to another page of this site goes to `#`,
     * each with a placeholder.
     *
     * @param list<int|string> $at
     */
    private function richText(string $html, array $at, string $place, bool $page): string
    {
        $pictures = 0;
        $html = (string) preg_replace_callback('/<img\b[^>]*>/i', static function () use (&$pictures): string {
            $pictures++;
            return '';
        }, $html);
        if ($pictures > 0) {
            $this->leftOut($at, $place, 'image', 'A picture in the text', $page, note: false);
            $this->note(
                $place,
                'image',
                "{$pictures} " . ($pictures === 1 ? 'picture' : 'pictures') . ' inside the text.',
                $page ? 'Taken out, with a placeholder.' : 'Taken out.',
            );
        }
        $html = $this->otherMediaOut($html, $place);
        return (string) preg_replace_callback(
            '/<a\b([^>]*?)\bhref\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+))([^>]*)>(.*?)<\/a>/is',
            function (array $m) use ($at, $place, $page): string {
                $href = html_entity_decode($m[2] !== '' ? $m[2] : ($m[3] !== '' ? $m[3] : ($m[4] ?? '')));
                $kind = $this->linkKind($href);
                if ($kind === 'keep') {
                    return $m[0];
                }
                $to = $kind === 'home' ? '/' : '#';
                if ($kind === 'page') {
                    $text = trim(html_entity_decode(strip_tags($m[6])));
                    $this->leftOut($at, $place, 'link', 'Link: ' . ($text !== '' ? $text : $href), $page, note: false);
                }
                $this->note($place, 'link', "A link in the text to {$href} on this site.", $kind === 'home'
                    ? 'A link to the homepage of the site that has the theme.'
                    : '# and a placeholder that keeps the link\'s text.');
                return "<a{$m[1]}href=\"{$to}\"{$m[5]}>{$m[6]}</a>";
            },
            $html,
        );
    }

    /**
     * Video, sound and what else a text shows from a file of this site: a theme may not hold them, and the other
     * site does not have them. Their addresses are taken out, and said.
     */
    private function otherMediaOut(string $html, string $place): string
    {
        $out = 0;
        // Where a video, a sound, a frame or a style's picture comes from, when that is this site: the address
        // goes, what holds it stays. Another site's stays as it is.
        $html = (string) preg_replace_callback(
            '/\s(src|srcset|poster|data)\s*=\s*(?:"([^"]*)"|\'([^\']*)\')/i',
            function (array $m) use (&$out): string {
                $value = html_entity_decode($m[2] !== '' ? $m[2] : ($m[3] ?? ''));
                $first = trim((string) preg_split('/[\s,]+/', trim($value))[0]);
                if ($first === '' || $this->linkKind($first) === 'keep') {
                    return $m[0];
                }
                $out++;
                return '';
            },
            $html,
        );
        $html = (string) preg_replace_callback(
            '/url\(\s*([\'"]?)([^\'")]*)\1\s*\)/i',
            function (array $m) use (&$out): string {
                if ($this->linkKind(html_entity_decode($m[2])) === 'keep') {
                    return $m[0];
                }
                $out++;
                return 'none';
            },
            $html,
        );
        if ($out > 0) {
            $this->note(
                $place,
                'file',
                "{$out} " . ($out === 1 ? 'video, sound or file' : 'videos, sounds or files')
                    . ' of this site in the text.',
                'Their addresses taken out: a theme may not hold them.',
            );
        }
        return $html;
    }

    /** @param list<int|string> $at */
    private function link(string $url, array $at, string $place, string $text, bool $page): string
    {
        $kind = $this->linkKind($url);
        if ($kind === 'keep') {
            return $url;
        }
        if ($kind === 'home') {
            $this->note($place, 'link', "A link to {$url}, this site's homepage.", 'A link to the homepage: /.');
            return '/';
        }
        $this->leftOut($at, $place, 'link', 'Link: ' . ($text !== '' ? $text : $url), $page, note: false);
        $this->note(
            $place,
            'link',
            "A link to {$url} on this site.",
            $page ? '# and a placeholder that keeps the link\'s text.' : 'Empty.',
        );
        return $page ? '#' : '';
    }

    /** A whole value that is an address on this site, such as `https://shop.example/checkout`. */
    /** An address on this site's hosts, or a file of its uploads, anywhere in a text. */
    private function mentionsThisSite(string $text): bool
    {
        if (preg_match('#(?<![\w.-])/uploads/#', $text) === 1) {
            return true;
        }
        preg_match_all('#(?:https?:)?//([a-z0-9.-]+)#i', $text, $found);
        return array_intersect(array_map('strtolower', $found[1]), $this->hosts) !== [];
    }

    private function isAddressHere(string $value): bool
    {
        $value = trim($value);
        if (!preg_match('#\A(?:https?:)?//#i', $value)) {
            return false;
        }
        $host = parse_url(str_starts_with($value, '//') ? "https:{$value}" : $value, PHP_URL_HOST);
        return !is_string($host) || in_array(strtolower($host), $this->hosts, true);
    }

    /**
     * `keep`: an anchor, another website, mail, a phone or another scheme, or `/`. `home`: this site's homepage by
     * its address.
     * `page`: another page of this site, or an address that cannot be read, which may be one.
     */
    private function linkKind(string $url): string
    {
        $url = trim($url);
        if ($url === '' || str_starts_with($url, '#')) {
            return 'keep';
        }
        if (str_starts_with($url, '//')) {
            $url = 'https:' . $url;
        } elseif (preg_match('/\A[a-z][a-z0-9+.-]*:/i', $url) && !preg_match('/\Ahttps?:/i', $url)) {
            return 'keep';
        }
        $parts = parse_url($url);
        if ($parts === false) {
            return 'page';
        }
        $host = isset($parts['host']) ? strtolower($parts['host']) : null;
        if ($host !== null && !in_array($host, $this->hosts, true)) {
            return 'keep';
        }
        $home = in_array($parts['path'] ?? '', ['', '/'], true) && !isset($parts['query']);
        if ($home) {
            return $host === null ? 'keep' : 'home';
        }
        return 'page';
    }

    /**
     * A value whose kind is not known, such as free JSON: whatever of it holds an id of this workspace is emptied.
     *
     * @param list<int|string> $at
     */
    private function unknown(mixed $value, array $at, string $place, string $label, bool $page): mixed
    {
        $found = $this->ids->among(self::texts($value), $this->seen);
        if ($found === []) {
            return $value;
        }
        $this->leftOut($at, $place, 'reference', $label, $page, note: false);
        $this->note(
            $place,
            'reference',
            $label . ' holds ' . implode(', ', array_unique($found)) . ' of this site.',
            $page ? 'Empty, with a placeholder.' : 'Empty.',
        );
        return is_array($value) ? [] : '';
    }

    /** In a block type: each value that holds an id of this workspace is emptied, with a notice. */
    private function scrub(mixed $value, string $place): mixed
    {
        $found = $this->ids->among(self::texts($value), $this->seen);
        if ($found === []) {
            return $value;
        }
        return $this->without($value, array_keys($found), $place);
    }

    /** @param list<string> $ids */
    private function without(mixed $value, array $ids, string $place): mixed
    {
        if (is_string($value)) {
            foreach ($ids as $id) {
                if (str_contains($value, $id)) {
                    $this->note($place, 'reference', 'Something of this site.', 'Empty, with a notice.');
                    return '';
                }
            }
            return $value;
        }
        if (!is_array($value)) {
            return $value;
        }
        $list = array_is_list($value);
        foreach ($value as $key => $item) {
            foreach ($ids as $id) {
                if (is_string($key) && str_contains($key, $id)) {
                    $this->note("{$place}.{$key}", 'reference', 'Something of this site.', 'Left out, with a notice.');
                    unset($value[$key]);
                    continue 2;
                }
            }
            $value[$key] = $this->without($item, $ids, "{$place}.{$key}");
        }
        return $list ? array_values($value) : $value;
    }

    /**
     * A page gets a placeholder where the author fills it in on the other site. A block type gets none.
     *
     * @param list<int|string> $at
     */
    private function leftOut(array $at, string $place, string $kind, string $label, bool $page, bool $note = true): void
    {
        if ($page) {
            $this->placeholders[] = ['at' => $at, 'kind' => $kind, 'label' => $label];
        }
        if ($note) {
            $this->note($place, $kind, "{$label} on this site.", $page ? 'Empty, with a placeholder.' : 'Empty.');
        }
    }

    private function note(string $place, string $kind, string $what, string $becomes): void
    {
        $this->notes[] = ['place' => $place, 'kind' => $kind, 'what' => $what, 'becomes' => $becomes];
    }

    /** @param array<string,mixed> $data */
    private static function linkText(array $data, string $url): string
    {
        foreach (['link_label', 'label', 'text', 'title', 'name'] as $key) {
            if (is_string($data[$key] ?? null) && trim($data[$key]) !== '') {
                return trim(strip_tags($data[$key]));
            }
        }
        return $url;
    }

    /** As the theme check and the starter page recognise blocks inside a field it has no definition of. */
    private static function areBlocks(mixed $value): bool
    {
        return is_array($value) && array_is_list($value) && isset($value[0]['type'], $value[0]['data']);
    }

    /** @return list<string> */
    private static function texts(mixed $value): array
    {
        if (is_string($value)) {
            return [$value];
        }
        if (!is_array($value)) {
            return [];
        }
        $out = [];
        foreach ($value as $key => $item) {
            if (is_string($key)) {
                $out[] = $key;
            }
            array_push($out, ...self::texts($item));
        }
        return $out;
    }

    /** @param list<int|string> $at */
    private static function place(array $at): string
    {
        return implode('.', $at);
    }

    private static function size(int $bytes): string
    {
        return $bytes >= 1048576 ? round($bytes / 1048576, 1) . ' MB'
            : ($bytes >= 1024 ? round($bytes / 1024) . ' KB' : "{$bytes} bytes");
    }

    /**
     * Every block type here, with its fields by name.
     *
     * @return array<string,array{slug:string,label:string,fields:array<string,array<string,mixed>>}>
     */
    private function types(): array
    {
        if ($this->types === null) {
            $this->types = [];
            foreach ($this->db->table('block_types')->select(['slug', 'label', 'schema'])->get() as $row) {
                $schema = is_string($row['schema']) ? json_decode($row['schema'], true) : $row['schema'];
                $fields = [];
                foreach (is_array($schema) ? $schema : [] as $field) {
                    if (is_array($field) && is_string($field['name'] ?? null)) {
                        $fields[$field['name']] = $field;
                    }
                }
                $slug = (string) $row['slug'];
                $this->types[$slug] = ['slug' => $slug, 'label' => (string) $row['label'], 'fields' => $fields];
            }
        }
        return $this->types;
    }

    /** @return array<string,true> the block types every site has: Thallo's, and those an extension always brings */
    private function everySites(): array
    {
        return $this->everySites ??= array_fill_keys([
            ...array_column(StarterBlockTypes::definitions(), 'slug'),
            ...$this->registry->reservedSlugs(),
        ], true);
    }

    /** @return array<string,string> an extension's block => the capability it comes with */
    private function capabilities(): array
    {
        if ($this->capabilities === null) {
            $this->capabilities = [];
            foreach ($this->starters?->gatedCapabilities() ?? [] as $capability) {
                foreach ($this->starters->contributionsFor($capability) as $definition) {
                    $this->capabilities[$definition->definitionKey] = $capability;
                }
            }
        }
        return $this->capabilities;
    }
}
