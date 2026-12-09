<?php

declare(strict_types=1);

namespace Thallo\Core\Content\Style;

use Thallo\Contracts\Style\LiteralValue;
use Thallo\Contracts\Style\PropertyDefinition;
use Thallo\Contracts\Style\StyleCapabilities;
use Thallo\Contracts\Style\StyleClassSnapshot;
use Thallo\Contracts\Style\StyleSchema;
use Thallo\Contracts\Style\StyleTargets;
use Thallo\Contracts\Style\ValueKind;
use Thallo\Contracts\Style\Vocabulary;
use Thallo\Core\Content\Fonts\FontId;

/**
 * Validates one block's `settings` (visual builder spec §1.1–1.5) against the style contract and
 * the block's capabilities. Returns the normalised settings and errors keyed by a path relative
 * to the block (`settings.style.spacing.padding.top`); `advanced` and `classes` need no capability.
 * `classes` is validated for ownership, not mere existence (§4.1): with a snapshot, every id must be
 * one the site holds — archived included, so old revisions restore — and none may repeat.
 */
final class SettingsValidator
{
    private const SLUG = '/\A[a-z][a-z0-9-]{0,63}\z/';
    private const CLASS_NAME = '/\A-?[_a-zA-Z][_a-zA-Z0-9-]{0,127}\z/';
    private const DATA_ATTR = '/\Adata-[a-z][a-z0-9-]{0,63}\z/';
    private const RESERVED_ATTR_PREFIX = 'data-thallo-';

    /** Whether the record being validated is a block's, the only place a custom length lands. */
    private bool $literals = false;

    /**
     * @param bool $literals true for a block's style record (its style, parts and style classes): a
     *        custom length (custom style values spec §4.1) is admitted there only. Page styles, region
     *        frames and layout frames leave it false and refuse one.
     * @return array{0: array<string,mixed>, 1: array<string,string>}
     */
    public function validate(
        mixed $settings,
        StyleCapabilities $caps,
        ?StyleClassSnapshot $classes = null,
        ?StyleTargets $targets = null,
        bool $literals = false,
    ): array {
        $previous = $this->literals;
        $this->literals = $literals;
        try {
            return $this->validateSettings($settings, $caps, $classes, $targets);
        } finally {
            $this->literals = $previous;
        }
    }

    /**
     * @return array{0: array<string,mixed>, 1: array<string,string>}
     */
    private function validateSettings(
        mixed $settings,
        StyleCapabilities $caps,
        ?StyleClassSnapshot $classes,
        ?StyleTargets $targets,
    ): array {
        if ($settings === null || $settings === []) {
            return [[], []];
        }
        if (!is_array($settings) || array_is_list($settings)) {
            return [[], ['settings' => 'must be an object']];
        }
        $clean = [];
        $errors = [];
        foreach ($settings as $key => $value) {
            switch ($key) {
                case 'style':
                    if ($value === null || $value === []) {
                        break;
                    }
                    [$style, $styleErrors] = $this->validateStyle($value, $caps);
                    $errors += $styleErrors;
                    if ($style !== []) {
                        $clean['style'] = $style;
                    }
                    break;
                case 'classes':
                    [$ids, $classErrors] = $this->validateClasses($value, $classes);
                    $errors += $classErrors;
                    if ($ids !== []) {
                        $clean['classes'] = $ids;
                    }
                    break;
                case 'parts':
                    [$parts, $partErrors] = $this->validateParts($value, $targets);
                    $errors += $partErrors;
                    if ($parts !== []) {
                        $clean['parts'] = $parts;
                    }
                    break;
                case 'advanced':
                    [$advanced, $advancedErrors] = $this->validateAdvanced($value);
                    $errors += $advancedErrors;
                    if ($advanced !== []) {
                        $clean['advanced'] = $advanced;
                    }
                    break;
                default:
                    $errors["settings.{$key}"] = 'unknown settings key';
            }
        }
        return [$clean, $errors];
    }

    /**
     * @return array{0: array<string,mixed>, 1: array<string,string>}
     */
    private function validateStyle(
        mixed $style,
        StyleCapabilities $caps,
        string $at = 'settings.style',
        string $refusal = 'not styleable on this block',
    ): array {
        if (!is_array($style) || array_is_list($style)) {
            return [[], [$at => 'must be an object']];
        }
        $clean = [];
        $errors = [];
        foreach ($this->flatten($style) as $path => $value) {
            $def = StyleSchema::property($path);
            if ($def === null && in_array($path, StyleSchema::RETIRED, true)) {
                continue;
            }
            if ($def === null) {
                $errors["{$at}.{$path}"] = 'unknown style property';
                continue;
            }
            if (!$caps->allows($path)) {
                $errors["{$at}.{$path}"] = $refusal;
                continue;
            }
            // Gradient backgrounds spec: the whole group is a block's — a page style or a frame
            // refuses Fade to and the direction presets as it refuses a typed value.
            if (!$this->literals && in_array($path, StyleSchema::GRADIENT_PATHS, true)) {
                $errors["{$at}.{$path}"] = 'custom values are for blocks';
                continue;
            }
            [$cleanValue, $error, $breakpoint] = $def->responsive
                ? $this->validateResponsive($def, $value)
                : [...$this->validateSingle($def, $value), null];
            if ($error !== null) {
                $errors["{$at}." . $path . ($breakpoint === null ? '' : ".{$breakpoint}")] = $error;
                continue;
            }
            if ($cleanValue !== null) {
                $this->set($clean, $path, $cleanValue);
            }
        }
        // A blend's end before its start, both set in this one record, is refused. A pair that
        // only crosses once layers combine (a class's start, a block's end) is allowed and drawn
        // as a hard edge at the start: no one record can see the other.
        $start = $clean['gradient']['from_stop'] ?? null;
        $end = $clean['gradient']['to_stop'] ?? null;
        if (
            is_array($start) && is_array($end)
            && ($start['type'] ?? null) === 'literal' && ($end['type'] ?? null) === 'literal'
            && $end['number'] < $start['number']
        ) {
            $errors["{$at}.gradient.to_stop"] = 'must not be before the blend start';
            unset($clean['gradient']['to_stop']);
        }
        return [$clean, $errors];
    }

    /**
     * A block's parts (a links block's links): each a style record of the part's own, validated
     * against the part's capabilities (StyleTargets). An emptied part is dropped.
     *
     * @return array{0: array<string,mixed>, 1: array<string,string>}
     */
    private function validateParts(mixed $value, ?StyleTargets $targets): array
    {
        if ($value === null || $value === []) {
            return [[], []];
        }
        if (!is_array($value) || array_is_list($value)) {
            return [[], ['settings.parts' => 'must be an object']];
        }
        $clean = [];
        $errors = [];
        foreach ($value as $name => $record) {
            if (!is_string($name) || $targets === null || !$targets->isPart($name)) {
                $errors["settings.parts.{$name}"] = 'unknown part';
                continue;
            }
            if ($record === null || $record === []) {
                continue;
            }
            [$style, $styleErrors] = $this->validateStyle(
                $record,
                $targets->partCapabilities($name),
                "settings.parts.{$name}",
                'not styleable on this part',
            );
            $errors += $styleErrors;
            if ($style !== []) {
                $clean[$name] = $style;
            }
        }
        return [$clean, $errors];
    }

    /**
     * Walk nested groups down to property paths; a known property path, a scalar or a list
     * stops the walk (values are examined by the property validators).
     *
     * @param array<string,mixed> $node
     * @return array<string, mixed>
     */
    private function flatten(array $node, string $prefix = ''): array
    {
        $out = [];
        foreach ($node as $key => $value) {
            $path = $prefix === '' ? (string) $key : "{$prefix}.{$key}";
            $isLeaf = StyleSchema::property($path) !== null
                || !is_array($value)
                || array_is_list($value)
                || isset($value['type'])
                || array_intersect(array_keys($value), StyleSchema::BREAKPOINTS) !== [];
            if ($isLeaf) {
                $out[$path] = $value;
                continue;
            }
            $out += $this->flatten($value, $path);
        }
        return $out;
    }

    /**
     * A sparse breakpoint map; an error names the breakpoint it sits at (null for the map itself).
     *
     * @return array{0: mixed, 1: ?string, 2: ?string}
     */
    private function validateResponsive(PropertyDefinition $def, mixed $value): array
    {
        if (!is_array($value) || array_is_list($value) || isset($value['type'])) {
            return [null, 'must be a breakpoint map {base, md, lg}', null];
        }
        $clean = [];
        foreach ($value as $bp => $v) {
            if (!in_array($bp, StyleSchema::BREAKPOINTS, true)) {
                return [null, sprintf('unknown breakpoint "%s"', (string) $bp), null];
            }
            [$cleanValue, $error] = $this->validateSingle($def, $v);
            if ($error !== null) {
                return [null, $error, (string) $bp];
            }
            if ($cleanValue !== null) {
                $clean[$bp] = $cleanValue;
            }
        }
        $ordered = [];
        foreach (StyleSchema::BREAKPOINTS as $bp) {
            if (isset($clean[$bp])) {
                $ordered[$bp] = $clean[$bp];
            }
        }
        return [$ordered === [] ? null : $ordered, null, null];
    }

    /** @return array{0: ?array<string,mixed>, 1: ?string} */
    private function validateSingle(PropertyDefinition $def, mixed $value): array
    {
        if ($value === null) {
            return [null, null];
        }
        if (!is_array($value) || !isset($value['type']) || !is_string($value['type'])) {
            if (is_array($value) && !array_is_list($value) && !$def->responsive) {
                return [null, 'is not responsive'];
            }
            return [null, 'must be a typed value {type, value}'];
        }
        $kind = ValueKind::tryFrom($value['type']);
        if ($kind === null) {
            return [null, sprintf('unknown value kind "%s"', $value['type'])];
        }
        if (!$def->accepts($kind)) {
            return [null, sprintf('expects a %s', self::expected($def))];
        }
        if ($kind === ValueKind::Literal) {
            // One rule set with the renderer's read (custom style values spec §4).
            return $this->literals ? LiteralValue::check($def->path, $value) : [null, 'custom values are for blocks'];
        }
        if ($kind === ValueKind::Reset) {
            return [['type' => 'reset'], null];
        }
        $raw = $value['value'] ?? null;
        if (!is_string($raw) || $raw === '') {
            return [null, 'needs a value'];
        }
        if ($kind === ValueKind::Font) {
            return FontId::isValid($raw) ? [['type' => 'font', 'value' => $raw], null] : [null, 'is not a typeface ID'];
        }
        if ($kind === ValueKind::Token) {
            if (!Vocabulary::isBaseline($raw)) {
                return [null, sprintf('unknown token "%s"', $raw)];
            }
            if (Vocabulary::domain($raw) !== $def->tokenDomain) {
                return [null, sprintf('expects a %s token', (string) $def->tokenDomain)];
            }
            return [['type' => 'token', 'value' => $raw], null];
        }
        if (!in_array($raw, $def->choices ?? [], true)) {
            return [null, 'must be one of ' . implode(', ', $def->choices ?? [])];
        }
        return [['type' => 'choice', 'value' => $raw], null];
    }

    private static function expected(PropertyDefinition $def): string
    {
        if ($def->accepts(ValueKind::Font)) {
            return 'font';
        }
        return $def->tokenDomain !== null ? 'token' : 'choice';
    }

    /** @return array{0: list<string>, 1: array<string,string>} */
    private function validateClasses(mixed $value, ?StyleClassSnapshot $snapshot): array
    {
        if ($value === null) {
            return [[], []];
        }
        if (!is_array($value) || !array_is_list($value)) {
            return [[], ['settings.classes' => 'must be a list of style class ids']];
        }
        $clean = [];
        $errors = [];
        foreach ($value as $i => $id) {
            if (!is_string($id) || $id === '') {
                $errors["settings.classes.{$i}"] = 'must be a style class id';
                continue;
            }
            if (in_array($id, $clean, true)) {
                $errors["settings.classes.{$i}"] = 'listed twice';
                continue;
            }
            if ($snapshot !== null && !$snapshot->has($id)) {
                $errors["settings.classes.{$i}"] = 'unknown style class';
                continue;
            }
            $clean[] = $id;
        }
        return [$clean, $errors];
    }

    /** @return array{0: array<string,mixed>, 1: array<string,string>} */
    private function validateAdvanced(mixed $value): array
    {
        if ($value === null || $value === []) {
            return [[], []];
        }
        if (!is_array($value) || array_is_list($value)) {
            return [[], ['settings.advanced' => 'must be an object']];
        }
        $clean = [];
        $errors = [];
        foreach ($value as $key => $v) {
            switch ($key) {
                case 'anchor':
                    if ($v === null || $v === '') {
                        break;
                    }
                    if (!is_string($v) || preg_match(self::SLUG, $v) !== 1) {
                        $errors['settings.advanced.anchor'] = 'must be a slug ([a-z][a-z0-9-]*)';
                        break;
                    }
                    $clean['anchor'] = $v;
                    break;
                case 'css_classes':
                    if (!is_array($v) || !array_is_list($v)) {
                        $errors['settings.advanced.css_classes'] = 'must be a list of class names';
                        break;
                    }
                    $names = [];
                    foreach ($v as $i => $name) {
                        if (!is_string($name) || preg_match(self::CLASS_NAME, $name) !== 1) {
                            $errors["settings.advanced.css_classes.{$i}"] = 'must be a class name';
                            continue;
                        }
                        $names[] = $name;
                    }
                    if ($names !== []) {
                        $clean['css_classes'] = $names;
                    }
                    break;
                case 'attributes':
                    if (!is_array($v) || array_is_list($v)) {
                        $errors['settings.advanced.attributes'] = 'must be an object of data-* attributes';
                        break;
                    }
                    $attrs = [];
                    foreach ($v as $name => $attrValue) {
                        $name = (string) $name;
                        if (str_starts_with($name, self::RESERVED_ATTR_PREFIX)) {
                            $errors["settings.advanced.attributes.{$name}"] = 'reserved prefix data-thallo-';
                            continue;
                        }
                        if (preg_match(self::DATA_ATTR, $name) !== 1) {
                            $errors["settings.advanced.attributes.{$name}"] = 'must be a data-* name';
                            continue;
                        }
                        if (!is_string($attrValue) || strlen($attrValue) > 255) {
                            $errors["settings.advanced.attributes.{$name}"] =
                                'must be a string of at most 255 characters';
                            continue;
                        }
                        $attrs[$name] = $attrValue;
                    }
                    if ($attrs !== []) {
                        $clean['attributes'] = $attrs;
                    }
                    break;
                case 'accessibility':
                    if (!is_array($v) || array_is_list($v)) {
                        $errors['settings.advanced.accessibility'] = 'must be an object';
                        break;
                    }
                    foreach ($v as $aKey => $aValue) {
                        if ($aKey !== 'label') {
                            $errors["settings.advanced.accessibility.{$aKey}"] = 'unknown accessibility key';
                            continue;
                        }
                        if ($aValue === null || $aValue === '') {
                            continue;
                        }
                        if (!is_string($aValue) || strlen($aValue) > 255) {
                            $errors['settings.advanced.accessibility.label'] =
                                'must be a string of at most 255 characters';
                            continue;
                        }
                        $clean['accessibility'] = ['label' => $aValue];
                    }
                    break;
                default:
                    $errors["settings.advanced.{$key}"] = 'unknown advanced key';
            }
        }
        return [$clean, $errors];
    }

    /** @param array<string,mixed> $tree */
    private function set(array &$tree, string $path, mixed $value): void
    {
        $parts = explode('.', $path);
        $node = &$tree;
        foreach ($parts as $i => $part) {
            if ($i === count($parts) - 1) {
                $node[$part] = $value;
                return;
            }
            if (!isset($node[$part]) || !is_array($node[$part])) {
                $node[$part] = [];
            }
            $node = &$node[$part];
        }
    }
}
