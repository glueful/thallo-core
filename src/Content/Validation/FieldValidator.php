<?php

declare(strict_types=1);

namespace Thallo\Core\Content\Validation;

use Thallo\Core\Content\Blocks\BlockDepth;
use Thallo\Core\Content\Blocks\BlockTypeRepository;
use Thallo\Core\Content\Sanitization\TipTapHtmlSanitizer;
use Thallo\Contracts\Content\RichHtmlSanitizer;
use Thallo\Core\Content\Schema\ContentTypeSchema;
use Thallo\Core\Content\Schema\FieldDefinition;
use Glueful\Bootstrap\ApplicationContext;
use Glueful\Database\Connection;
use Glueful\Helpers\Utils;
use Thallo\Contracts\Content\Block;
use Thallo\Contracts\Style\BlockStyleRegistry;
use Thallo\Contracts\Style\PageStyleCapabilities;
use Thallo\Contracts\Style\StyleCapabilities;
use Thallo\Contracts\Style\Vocabulary;
use Thallo\Core\Content\Style\EngineBlockStyleRegistry;
use Thallo\Contracts\Style\StyleClassProvider;
use Thallo\Core\Content\Style\SettingsValidator;

final class FieldValidator
{
    /** True for the validator `forLayouts()` makes: field blocks are accepted. */
    private bool $forLayouts = false;

    /** @var ?\Closure(string):bool Only a starter page can depend on a pack that is missing here. */
    private ?\Closure $deferUnknown = null;

    /**
     * Data keys a block type no longer defines that stay accepted for a deprecation cycle
     * (overlay control spec, Part 3): the Container's Content-tab Overlay retired into its style
     * settings, and the default template still draws these, so an import or an API write keeps
     * them. The editor no longer offers them. Removed with the template's fallback.
     */
    private const DEPRECATED_DATA = [
        'container' => [
            'overlay' => ['none', 'light', 'dark'],
            'overlay_opacity' => ['25', '50', '75'],
        ],
    ];

    /** @var list<string>|null field block slugs, read once per validate() call */
    private ?array $layoutOnly = null;

    public function __construct(
        private readonly ?Connection $db = null,
        private readonly ?ApplicationContext $context = null,
        private ?BlockTypeRepository $blockTypes = null,
        private ?RichHtmlSanitizer $sanitizer = null,
        private ?BlockStyleRegistry $styleRegistry = null,
        private readonly SettingsValidator $settingsValidator = new SettingsValidator(),
        /** The site's style classes; null = references are not checked for ownership (minimal wiring). */
        private readonly ?StyleClassProvider $styleClasses = null,
    ) {
    }

    private function styleRegistry(): ?BlockStyleRegistry
    {
        if ($this->styleRegistry === null && $this->blockTypes() !== null) {
            $this->styleRegistry = new EngineBlockStyleRegistry($this->blockTypes());
        }
        return $this->styleRegistry;
    }

    private function blockTypes(): ?BlockTypeRepository
    {
        if ($this->blockTypes === null && $this->db !== null) {
            $this->blockTypes = new BlockTypeRepository($this->db);
        }
        return $this->blockTypes;
    }

    private function sanitizer(): RichHtmlSanitizer
    {
        return $this->sanitizer ??= new TipTapHtmlSanitizer();
    }

    /** Check only. No caller may save a partly checked page as cleaned data. */
    public function checkStarterPage(ContentTypeSchema $schema, array $payload, \Closure $deferUnknown): void
    {
        $check = clone $this;
        $check->deferUnknown = $deferUnknown;
        $check->validate($schema, $payload);
    }

    /** A validator for a layout's blocks: the one place field blocks are accepted (type layouts spec §5.6). */
    public function forLayouts(): self
    {
        $copy = clone $this;
        $copy->forLayouts = true;
        return $copy;
    }

    /** @return list<string> the field block slugs; none known without a block-type repository */
    private function layoutOnlySlugs(): array
    {
        return $this->layoutOnly ??= $this->blockTypes()?->layoutOnlySlugs() ?? [];
    }

    /**
     * Validate a fields payload against a content type schema.
     * Returns the cleaned payload (known fields only, in schema order).
     *
     * `$strict` is the publish-time gate: it additionally rejects present-but-empty required fields
     * ('' / []) and dangling `reference` values (targets that don't exist). Draft saves call with
     * `$strict = false` so incomplete work-in-progress can still be saved; publish calls with `true`
     * so invalid content can't go live.
     *
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     * @throws ValidationException
     */
    public function validate(ContentTypeSchema $schema, array $payload, bool $strict = false): array
    {
        $this->layoutOnly = null; // block types can change between two saves: read them per save
        // Reserved system key (modern-default-theme spec §5a): _presentation is
        // draft/version PRESENTATION state — validated against a fixed
        // vocabulary regardless of the content type's schema, re-attached to
        // the cleaned payload (so it versions/publishes/previews with the
        // draft), and stripped from public payloads by the delivery shaper's
        // schema allowlist. Schema field names can never collide: leading
        // underscores are rejected by FieldDefinition's name pattern.
        $presentation = null;
        if (array_key_exists('_presentation', $payload)) {
            $presentation = $this->validatePresentation($payload['_presentation']);
            unset($payload['_presentation']);
        }
        // Reserved schema stamp (visual builder spec §7.3): `_schema` records the settings
        // schema version and the completed conversion stages; it rides with the document.
        $stamp = null;
        if (array_key_exists('_schema', $payload)) {
            $stamp = $this->validateSchemaStamp($payload['_schema']);
            unset($payload['_schema']);
        }

        // Entry-wide block-id set (visual-canvas spec §5): the canvas bridge keys
        // rendered blocks by BARE id, so uniqueness spans every blocks field AND
        // nesting level of one validated entry — not just each list.
        $seenBlockIds = [];
        $clean = $this->validateAt($schema, $payload, $strict, 0, $seenBlockIds);
        if ($presentation !== null) {
            $clean['_presentation'] = $presentation;
        }
        if ($stamp !== null) {
            $clean['_schema'] = $stamp;
        }
        return $clean;
    }

    /**
     * The `_schema` stamp: `settings` (the settings schema version, an int) and `conversions`
     * (the completed stage names). Anything else fails loudly.
     *
     * @return array{settings: int, conversions: list<string>}|null null = an empty stamp, dropped
     */
    private function validateSchemaStamp(mixed $value): ?array
    {
        if (!is_array($value)) {
            throw new ValidationException(['_schema' => 'must be an object']);
        }
        if ($value === []) {
            return null;
        }
        foreach (array_keys($value) as $key) {
            if (!in_array($key, ['settings', 'conversions'], true)) {
                throw new ValidationException(["_schema.{$key}" => 'unknown schema stamp key']);
            }
        }
        $settings = $value['settings'] ?? null;
        if (!is_int($settings) || $settings < 1) {
            throw new ValidationException(['_schema.settings' => 'must be a positive integer']);
        }
        $conversions = $value['conversions'] ?? [];
        if (!is_array($conversions) || !array_is_list($conversions)) {
            throw new ValidationException(['_schema.conversions' => 'must be a list of stage names']);
        }
        foreach ($conversions as $i => $stage) {
            if (!is_string($stage) || preg_match('/\A[a-z][a-z0-9-]*\z/', $stage) !== 1) {
                throw new ValidationException(["_schema.conversions.{$i}" => 'must be a stage name']);
            }
        }
        return ['settings' => $settings, 'conversions' => array_values($conversions)];
    }

    /**
     * The fixed _presentation vocabulary: show_title (bool), use_layout (bool — type layouts), layout
     * ('full'|'centered'), header/footer ('default'|'hidden' — global-regions
     * spec §7; 'variant:{slug}' is future vocabulary, rejected today), and style —
     * the page's own style frame (padding, margin, background), validated exactly
     * like a block's settings.style against the page's capabilities.
     * Anything else fails loudly — presentation is a system contract, not a
     * free-form bag. An empty array is allowed and normalized away (treated
     * as "no override").
     *
     * @return array<string,mixed>|null
     * @throws ValidationException
     */
    private function validatePresentation(mixed $value): ?array
    {
        if (!is_array($value)) {
            throw new ValidationException(['_presentation' => 'must be an object']);
        }
        $clean = [];
        foreach ($value as $key => $subValue) {
            if ($key === 'show_title') {
                if (!is_bool($subValue)) {
                    throw new ValidationException(['_presentation.show_title' => 'must be a boolean']);
                }
                $clean['show_title'] = $subValue;
            } elseif ($key === 'layout') {
                if (!in_array($subValue, ['full', 'centered'], true)) {
                    throw new ValidationException(['_presentation.layout' => "must be 'full' or 'centered'"]);
                }
                $clean['layout'] = $subValue;
            } elseif ($key === 'use_layout') {
                // Type layouts spec §6.5: false renders the theme's template, as if the type had none.
                if (!is_bool($subValue)) {
                    throw new ValidationException(['_presentation.use_layout' => 'must be a boolean']);
                }
                $clean['use_layout'] = $subValue;
            } elseif ($key === 'header' || $key === 'footer') {
                if (!in_array($subValue, ['default', 'hidden'], true)) {
                    throw new ValidationException(["_presentation.{$key}" => "must be 'default' or 'hidden'"]);
                }
                $clean[$key] = $subValue;
            } elseif ($key === 'style') {
                [$settings, $styleErrors] = $this->settingsValidator->validate(
                    ['style' => $subValue],
                    PageStyleCapabilities::capabilities(),
                );
                if ($styleErrors !== []) {
                    $prefixed = [];
                    foreach ($styleErrors as $stylePath => $message) {
                        $prefixed["_presentation.{$stylePath}"] = $message;
                    }
                    throw new ValidationException($prefixed);
                }
                if (isset($settings['style']) && $settings['style'] !== []) {
                    $clean['style'] = $settings['style'];
                }
            } else {
                throw new ValidationException(['_presentation' => "unknown setting '{$key}'"]);
            }
        }
        return $clean === [] ? null : $clean;
    }

    /**
     * The depth-carrying internal (nesting amendment §A3): public validate() enters at
     * depth 0; a blocks field's items sit at $depth + 1; beyond BlockDepth::MAX the
     * FIELD errors at its dot path and nothing deeper validates. Recursion for nested
     * block data goes through HERE — never blindly through public validate().
     *
     * @param array<string,mixed> $payload
     * @param array<string,bool> $seenBlockIds the ENTRY-WIDE block-id set
     * @return array<string,mixed>
     * @throws ValidationException
     */
    private function validateAt(
        ContentTypeSchema $schema,
        array $payload,
        bool $strict,
        int $depth,
        array &$seenBlockIds,
    ): array {
        $errors = [];
        $clean = [];

        foreach ($schema->fields() as $field) {
            $present = array_key_exists($field->name, $payload);
            $value = $present ? $payload[$field->name] : null;

            // A default satisfies the field without becoming an authored value.
            if ($field->default !== null && in_array($value, [null, '', []], true)) {
                continue;
            }
            if (!$present || $value === null) {
                // Required on the entry's OWN fields (depth 0) is enforced even in draft
                // (the entry form always sends its keys). A nested BLOCK field (depth ≥ 1)
                // is a publish-time gate instead: a freshly-added block starts as {} and
                // is filled incrementally, so an absent required field must NOT 422 the
                // draft-save/preview — that made image/accordion_item blocks impossible to
                // add (and paused the live preview). Publish (strict) still rejects it.
                if ($field->required && ($strict || $depth === 0)) {
                    $errors[$field->name] = 'is required';
                }
                continue;
            }

            // Publish-time only: a present-but-empty value ('' or []) does not satisfy `required`.
            // (Permissive mode keeps the historical behaviour where empties passed, so drafts save.)
            if ($strict && $field->required && ($value === '' || $value === [])) {
                $errors[$field->name] = 'is required';
                continue;
            }

            // Blocks (block-builder spec §4): per-block validation against the block
            // type's schema, dot-path errors `field.index[.blockField]`. The field's
            // block_types allowlist is picker-only by default; enforce_block_types opts
            // into hard rejection of anything outside it (see validateBlocks()).
            if ($field->type === 'blocks') {
                [$cleanBlocks, $blockErrors] = $this->validateBlocks(
                    $field,
                    $value,
                    $strict,
                    $depth,
                    $seenBlockIds,
                );
                foreach ($blockErrors as $path => $message) {
                    $errors[$path] = $message;
                }
                if ($blockErrors === []) {
                    $clean[$field->name] = $cleanBlocks;
                }
                continue;
            }

            // A multi-valued option-source string (product grid spec §5.3): a list of strings,
            // deduplicated in order, at most max_items, each item meeting what a single value of
            // this field must. Whether each is still an option is the admin's concern (a removed
            // category stays stored and shows unavailable).
            if ($field->type === 'string' && $field->multiple) {
                if (!is_array($value) || !array_is_list($value)) {
                    $errors[$field->name] = 'must be a list of strings';
                    continue;
                }
                $items = [];
                foreach ($value as $item) {
                    // An empty item is never a choice (and would skip the field's pattern).
                    $itemError = is_string($item) && $item !== ''
                        ? ($this->checkType($field, $item) ?? $this->checkConstraints($field, $item))
                        : 'must be a list of non-empty strings';
                    if ($itemError !== null) {
                        $errors[$field->name] = $itemError;
                        continue 2;
                    }
                    if (!in_array($item, $items, true)) {
                        $items[] = $item;
                    }
                }
                if ($field->maxItems !== null && count($items) > $field->maxItems) {
                    $errors[$field->name] = 'must have at most ' . $field->maxItems . ' items';
                    continue;
                }
                $clean[$field->name] = $items;
                continue;
            }

            // Multi-valued reference/asset: strict ordered uuid array, deduped, capped.
            if (($field->type === 'reference' || $field->type === 'asset') && $field->multiple) {
                $normalized = $this->normalizeMultiValue($field, $value);
                if (is_string($normalized)) { // error message
                    $errors[$field->name] = $normalized;
                    continue;
                }
                if ($field->type === 'asset') {
                    foreach ($normalized as $uuid) {
                        if (!$this->assetExistsOnMediaDisk($uuid)) {
                            $errors[$field->name] = 'must reference active blobs on the configured media disk';
                            continue 2;
                        }
                    }
                }
                if ($strict && $field->type === 'reference') {
                    foreach ($normalized as $uuid) {
                        if (!$this->referenceExists($uuid)) {
                            $errors[$field->name] = 'must reference existing entries';
                            continue 2;
                        }
                    }
                }
                $clean[$field->name] = $normalized;
                continue;
            }

            $error = $this->checkType($field, $value) ?? $this->checkConstraints($field, $value);
            if ($error !== null) {
                $errors[$field->name] = $error;
                continue;
            }
            if ($field->type === 'asset' && is_string($value) && !$this->assetExistsOnMediaDisk($value)) {
                $errors[$field->name] = 'must reference an active blob on the configured media disk';
                continue;
            }
            // Publish-time only: a single reference must point at an entry that actually exists, so a
            // dangling/typo'd uuid can't go live (a slug-display label never reaches here; the stored
            // value is the target entry uuid).
            if ($strict && $field->type === 'reference' && is_string($value) && !$this->referenceExists($value)) {
                $errors[$field->name] = 'must reference an existing entry';
                continue;
            }
            // Rich HTML sanitizes at SAVE into the cleaned payload (sanitizer spec
            // §3): stored data is clean by construction. Blocks recursion routes
            // nested rich fields through this same line — zero special-casing.
            // Plain text fields stay untouched (escaping is the renderer's job).
            if ($field->type === 'text' && $field->format === 'rich' && is_string($value)) {
                $value = $this->sanitizer()->sanitize($value);
            }
            // Normalize datetime values to canonical ISO-8601 UTC so stored values are
            // lexicographically comparable as TEXT (the only IMMUTABLE index expression
            // for datetime — see FilterIndexPlanner / FilterCompiler).
            if ($field->type === 'datetime' && is_string($value)) {
                $value = self::normalizeDatetime($value);
            }
            // Strip a box down to its four numeric sides so stored data is canonical.
            if ($field->type === 'box' && is_array($value)) {
                $value = $this->normalizeBox($value);
            }
            $clean[$field->name] = $value;
        }

        if ($errors !== []) {
            throw new ValidationException($errors);
        }
        return $clean;
    }

    /**
     * Canonicalize a datetime string to ISO-8601 UTC (`YYYY-MM-DDTHH:MM:SSZ`).
     *
     * Returned form is lexicographically sortable and identical regardless of the input's
     * timezone/offset, so stored values and filter bindings compare correctly as text.
     *
     * A timezone-LESS input is interpreted as UTC rather than the server's local zone: previously
     * `strtotime()` read a bare "2020-01-13 09:00:00" in the server timezone and silently shifted the
     * stored value by the server's UTC offset. Inputs carrying an explicit offset/Z are honoured.
     * (Relative inputs like "tomorrow" are still accepted here; tightening to strict ISO-only is a
     * separate, later change.)
     */
    public static function normalizeDatetime(string $value): string
    {
        $hasTimezone = preg_match('/(?:Z|[+-]\d{2}:?\d{2})$/', trim($value)) === 1;
        try {
            $dt = new \DateTimeImmutable($value, $hasTimezone ? null : new \DateTimeZone('UTC'));
        } catch (\Exception) {
            return $value; // unparseable; checkType() reports the error separately
        }
        return $dt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }

    /**
     * THE rotate_words interpretation contract (modern-blocks spec §3): CRLF/CR → LF,
     * split on LF, trim, drop blanks. The validator (cap) and the template (render)
     * MUST both consume this exact semantics — a parity test pins it.
     *
     * @return list<string>
     */
    public static function normalizeRotateWords(string $raw): array
    {
        $lines = explode("\n", str_replace(["\r\n", "\r"], "\n", $raw));
        $out = [];
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line !== '') {
                $out[] = $line;
            }
        }
        return $out;
    }

    /**
     * Schema-declared value constraints (block-library spec §5): `pattern`
     * fully matches string/text values; `min`/`max` bound numbers. Runs only
     * after checkType() passed, so the value shape is already right.
     */
    private function checkConstraints(FieldDefinition $field, mixed $value): ?string
    {
        if ($field->pattern !== null && is_string($value) && $value !== '') {
            $regex = '/\\A(?:' . str_replace('/', '\\/', $field->pattern) . ')\\z/u';
            if (preg_match($regex, $value) !== 1) {
                return 'does not match the required format';
            }
        }
        if ($field->type === 'number' && (is_int($value) || is_float($value))) {
            if ($field->min !== null && $value < $field->min) {
                return "must be at least {$field->min}";
            }
            if ($field->max !== null && $value > $field->max) {
                return "must be at most {$field->max}";
            }
        }
        return null;
    }

    /** Only plain scalar fields reach this check. Use the same rules as a submitted value. */
    public static function defaultError(FieldDefinition $field): ?string
    {
        $validator = new self();
        return $validator->checkType($field, $field->default)
            ?? $validator->checkConstraints($field, $field->default);
    }

    private function checkType(FieldDefinition $field, mixed $value): ?string
    {
        return match ($field->type) {
            'string', 'text' => is_string($value) ? null : 'must be a string',
            'number' => (is_int($value) || is_float($value)) ? null : 'must be a number',
            'boolean' => is_bool($value) ? null : 'must be a boolean',
            'datetime' => (is_string($value) && strtotime($value) !== false) ? null : 'must be an ISO datetime',
            'enum' => in_array($value, $field->enumValues, true) ? null
                : 'must be one of: ' . implode(', ', $field->enumValues),
            'reference', 'asset' => (is_string($value) && $value !== '') ? null : 'must be a uuid',
            'json' => (is_array($value)) ? null : 'must be an object/array',
            'box' => $this->checkBox($value),
            'token' => $this->checkToken($field, $value),
            'blocks' => 'must be an ordered list of blocks', // handled by validateBlocks(); guard only
            default => 'unknown field type',
        };
    }

    /** A token value is `{type: "token", value: "<domain>.<name>"}` of the field's domain (spec §1.7). */
    private function checkToken(FieldDefinition $field, mixed $value): ?string
    {
        $domain = (string) $field->domain;
        if (!is_array($value) || ($value['type'] ?? null) !== 'token' || !is_string($value['value'] ?? null)) {
            return 'must be a token of the ' . $domain . ' vocabulary';
        }
        if (array_keys($value) !== ['type', 'value'] && array_keys($value) !== ['value', 'type']) {
            return 'must be a token of the ' . $domain . ' vocabulary';
        }
        $prefix = $domain . '.';
        $name = str_starts_with($value['value'], $prefix) ? substr($value['value'], strlen($prefix)) : null;
        if ($name === null || !Vocabulary::isBaseline($value['value'])) {
            return 'must be one of: ' . implode(', ', array_map(
                static fn (string $n): string => $prefix . $n,
                Vocabulary::names($domain),
            ));
        }
        return null;
    }

    /** A box is an object with optional non-negative numeric top/right/bottom/left (px). */
    private function checkBox(mixed $value): ?string
    {
        if (!is_array($value)) {
            return 'must be an object';
        }
        foreach (['top', 'right', 'bottom', 'left'] as $side) {
            if (!array_key_exists($side, $value) || $value[$side] === null) {
                continue;
            }
            if (!is_int($value[$side]) && !is_float($value[$side])) {
                return "{$side} must be a number";
            }
            if ($value[$side] < 0) {
                return "{$side} must be at least 0";
            }
        }
        return null;
    }

    /**
     * Cleaned box: only the four numeric sides survive (unknown keys and null/absent
     * sides dropped), so stored data is `{}` .. `{top,right,bottom,left}` by construction.
     *
     * @param array<string,mixed> $value
     * @return array<string,int|float>
     */
    private function normalizeBox(array $value): array
    {
        $out = [];
        foreach (['top', 'right', 'bottom', 'left'] as $side) {
            if (isset($value[$side]) && (is_int($value[$side]) || is_float($value[$side])) && $value[$side] >= 0) {
                $out[$side] = $value[$side];
            }
        }
        return $out;
    }

    /**
     * Per-block validation (block-builder spec §4): each block validates as
     * {id, type, data} — `type` a KNOWN block-type slug (active OR inactive; unknown
     * rejects), `id` unique ACROSS THE WHOLE ENTRY (visual-canvas spec §5 — the
     * shared set spans every blocks field and nesting level; server-generated when
     * missing), `data` structurally an OBJECT validated against the block type's
     * schema via recursion (the SAME cleaned-payload semantics as top-level fields:
     * known keys only, in schema order; `$strict` threads the publish gate —
     * dangling references inside block data reject at publish). Errors carry dot
     * paths: `field.index[.blockField]`.
     *
     * When `$field->enforceBlockTypes` is true and `$field->blockTypes` is non-empty, a
     * registered-but-disallowed type is rejected before recursion — the opt-in hard
     * enforcement of the field's allowlist (default stays picker-only).
     *
     * @param array<string,bool> $seenBlockIds the ENTRY-WIDE block-id set
     * @return array{0: list<array{id: string, type: string, data: array<string,mixed>}>,
     *   1: array<string,string>}
     */
    private function validateBlocks(
        FieldDefinition $field,
        mixed $value,
        bool $strict,
        int $depth,
        array &$seenBlockIds,
    ): array {
        $fieldName = $field->name;
        if (!is_array($value) || !array_is_list($value)) {
            return [[], [$fieldName => 'must be an ordered list of blocks']];
        }
        // Depth cap (nesting amendment §A2/§A3): this list's items sit at $depth + 1.
        if ($depth + 1 > BlockDepth::MAX) {
            return [[], [$fieldName => sprintf(
                'exceeds maximum block nesting depth (%d)',
                BlockDepth::MAX,
            )]];
        }
        $registry = $this->blockTypes();
        if ($registry === null) {
            return [[], [$fieldName => 'block types are unavailable']];
        }
        $schemas = $registry->schemasBySlug();
        $errors = [];
        $clean = [];
        foreach ($value as $i => $block) {
            $path = "{$fieldName}.{$i}";
            if (!is_array($block)) {
                $errors[$path] = 'must be a block object {id, type, data}';
                continue;
            }
            $type = $block['type'] ?? null;
            if (!is_string($type) || !isset($schemas[$type])) {
                if (is_string($type) && $this->deferUnknown !== null && ($this->deferUnknown)($type)) {
                    continue;
                }
                $errors[$path] = 'unknown block type' . (is_string($type) ? " '{$type}'" : '');
                continue;
            }
            // Field blocks belong to layouts (type layouts spec §5.6): refused in entries, regions
            // and saved sections — the server's rule, not only the palette's.
            if (!$this->forLayouts && in_array($type, $this->layoutOnlySlugs(), true)) {
                $errors[$path] = "'{$type}' belongs to layouts";
                continue;
            }
            // Opt-in hard enforcement (default stays picker-only): reject a registered type
            // that is not in this field's allowlist before it ever recurses into that block's
            // own schema — so a disallowed child never gets a chance to validate as "clean".
            if ($field->enforceBlockTypes && $field->blockTypes !== [] && !in_array($type, $field->blockTypes, true)) {
                $errors[$path] = "block type '{$type}' is not allowed here";
                continue;
            }
            // Tabs authoring cap (theme-runtime spec §4): the no-JS floor's enumerated
            // CSS pairs at most 12 items, and content over the cap cannot exist —
            // pre-launch decision, zero tabs blocks in any install when this landed —
            // so the check is unconditional, no grandfather path.
            if ($type === 'tabs') {
                $items = $block['data']['items'] ?? null;
                if (is_array($items) && array_is_list($items) && count($items) > 12) {
                    $errors["{$path}.items"] = 'tabs supports at most 12 items';
                    continue;
                }
            }
            // Animated-text authoring cap (modern-blocks spec §3): one finite rotation
            // cycle must complete within 5s at 1000ms per step, so at most 5 normalized
            // alternatives may exist. Rejected, never truncated — the template renders
            // the complete accepted list.
            if ($type === 'animated_text') {
                $raw = $block['data']['rotate_words'] ?? null;
                if (is_string($raw) && count(self::normalizeRotateWords($raw)) > 5) {
                    $errors["{$path}.rotate_words"] = 'animated text supports at most 5 alternatives';
                    continue;
                }
            }
            $id = isset($block['id']) && is_string($block['id']) && $block['id'] !== ''
                ? $block['id']
                : Utils::generateNanoID();
            if (isset($seenBlockIds[$id])) {
                $errors[$path] = "duplicate block id '{$id}'";
                continue;
            }
            $seenBlockIds[$id] = true;
            // `data` is structurally an OBJECT (spec §1): missing, scalar, or a
            // non-empty list is a shape error — never silently coerced to [] (that
            // would let {data:"oops"} pass whenever the schema has no required
            // fields). PHP can't distinguish decoded '{}' from '[]'; empty is allowed.
            $data = $block['data'] ?? null;
            if (!is_array($data) || ($data !== [] && array_is_list($data))) {
                $errors["{$path}.data"] = 'must be an object';
                continue;
            }
            try {
                $cleanData = $this->validateAt($schemas[$type], $data, $strict, $depth + 1, $seenBlockIds);
            } catch (ValidationException $e) {
                foreach ($e->errors() as $blockField => $message) {
                    $errors["{$path}.{$blockField}"] = $message;
                }
                continue;
            }
            $deprecated = self::deprecatedData($type, $schemas[$type], $data);
            if ($deprecated['errors'] !== []) {
                foreach ($deprecated['errors'] as $key => $message) {
                    $errors["{$path}.{$key}"] = $message;
                }
                continue;
            }
            $cleanData += $deprecated['data'];
            // Settings (visual builder spec §1): validated against the style contract and the
            // block type's capabilities; normalised so every stored block carries the key.
            $registry = $this->styleRegistry();
            [$cleanSettings, $settingsErrors] = $this->settingsValidator->validate(
                $block['settings'] ?? null,
                $registry?->capabilitiesFor($type) ?? StyleCapabilities::none(),
                $this->styleClasses?->snapshot(),
                $registry?->targetsFor($type),
                literals: true,
            );
            if ($settingsErrors !== []) {
                foreach ($settingsErrors as $settingsPath => $message) {
                    $errors["{$path}.{$settingsPath}"] = $message;
                }
                continue;
            }
            $clean[] = Block::fromArray([
                'id' => $id,
                'type' => $type,
                'data' => $cleanData,
                'settings' => $cleanSettings,
            ])->toArray();
        }
        return [$clean, $errors];
    }

    /**
     * The deprecated keys `$data` carries that the type's schema no longer defines: kept when the
     * value is one the template still draws, refused otherwise. A key the schema still defines was
     * validated as a field already.
     *
     * @param array<string,mixed> $data
     * @return array{data: array<string,string>, errors: array<string,string>}
     */
    private static function deprecatedData(string $type, ContentTypeSchema $schema, array $data): array
    {
        $out = ['data' => [], 'errors' => []];
        $defined = array_map(static fn (FieldDefinition $f): string => $f->name, $schema->fields());
        foreach (self::DEPRECATED_DATA[$type] ?? [] as $key => $allowed) {
            if (in_array($key, $defined, true) || !array_key_exists($key, $data) || $data[$key] === null) {
                continue;
            }
            $value = $data[$key];
            if (!is_scalar($value) || !in_array((string) $value, $allowed, true)) {
                $out['errors'][$key] = 'must be one of: ' . implode(', ', $allowed);
                continue;
            }
            $out['data'][$key] = (string) $value;
        }
        return $out;
    }

    /**
     * Normalize a multiple reference/asset value to an ordered, deduped uuid array.
     * Returns the array on success, or a string error message on failure.
     *
     * @return list<string>|string
     */
    private function normalizeMultiValue(FieldDefinition $field, mixed $value): array|string
    {
        if (!is_array($value) || !array_is_list($value)) { // reject objects/maps; [] is a valid empty list
            return 'must be an array of uuids';
        }
        $out = [];
        foreach ($value as $item) {
            if (!is_string($item) || $item === '') {
                return 'each item must be a non-empty uuid';
            }
            if (!in_array($item, $out, true)) { // dedupe, first occurrence kept
                $out[] = $item;
            }
        }
        if ($field->maxItems !== null && count($out) > $field->maxItems) {
            return "must have at most {$field->maxItems} items";
        }
        return $out;
    }

    /**
     * Whether a reference target entry exists and is not soft-deleted. Fail-open when no DB is wired
     * (unit context) — same posture as the asset existence check — so validation without a container
     * behaves as before.
     */
    private function referenceExists(string $uuid): bool
    {
        if ($this->db === null) {
            return true;
        }
        try {
            return $this->db->table('entries')
                ->where('uuid', '=', $uuid)
                ->where('status', '!=', 'deleted')
                ->first() !== null;
        } catch (\Throwable) {
            return false;
        }
    }

    private function assetExistsOnMediaDisk(string $uuid): bool
    {
        if ($this->db === null || $this->context === null) {
            return true;
        }

        $disk = (string) config($this->context, 'thallo.media_disk', 'local');
        try {
            return $this->db->table('blobs')
                ->where('uuid', '=', $uuid)
                ->where('storage_type', '=', $disk)
                ->where('status', '=', 'active')
                ->first() !== null;
        } catch (\Throwable) {
            return false;
        }
    }
}
