<?php

declare(strict_types=1);

namespace Thallo\Core\Content\Blocks\Theme;

use Thallo\Contracts\ThemeBlocks\BlockConflict;
use Thallo\Contracts\ThemeBlocks\BlockDefinition;
use Thallo\Contracts\ThemeBlocks\BlockPlan;
use Thallo\Core\Content\Schema\FieldDefinition;
use Thallo\Core\Content\Schema\SchemaParseException;

final class BlockUpdateRules
{
    /**
     * For an update, $lastApplied is this theme's previous definition, or null on first meeting.
     * For Restore, pass the restored definition as both $wanted and $lastApplied. Keep the live
     * shape in $now and include fields migrated away since that version in $migratedAway.
     * This treats the older file as a return, so later additions are safe to keep.
     *
     * @param list<string> $migratedAway
     */
    public static function apply(
        BlockShape $now,
        BlockDefinition $wanted,
        ?BlockDefinition $lastApplied,
        string $theme,
        array $migratedAway,
    ): BlockPlan|BlockConflict {
        $rules = new self($now, $theme);
        return $rules->plan($wanted, $lastApplied, $migratedAway);
    }

    private array $notices = [];
    /** @var list<string> */
    private array $leftOut = [];
    private array $owners;
    private array $inactiveDefaults;

    private function __construct(private readonly BlockShape $now, private readonly string $theme)
    {
        $this->owners = $now->setBy;
        $this->inactiveDefaults = $now->inactiveDefaults;
    }

    private function plan(BlockDefinition $wanted, ?BlockDefinition $last, array $away): BlockPlan|BlockConflict
    {
        $stored = $this->now->stored->toArray();
        $base = $this->now->byThemes?->toArray();
        $next = $wanted->toArray();
        if ($base === null && $last === null) {
            $difference = $this->firstDifference($stored, $next);
            return $difference ?? new BlockPlan($this->now->stored, $this->now, [], false);
        }

        // Only write a part into the comparison point when a theme actually sets it.
        // Copying the whole row would make the owner's edits look like theme choices next time.
        if ($base !== null) {
            $this->presentation($stored, $base, $next);
        }
        $fields = array_column($this->now->stored->fields, null, 'name');
        $themed = array_column($this->now->byThemes?->fields ?? [], null, 'name');
        $previous = array_column($last?->toArray()['fields'] ?? [], null, 'name');
        $requested = array_column($next['fields'], null, 'name');

        foreach ($fields as $name => &$field) {
            $old = $previous[$name] ?? null;
            if (!isset($requested[$name])) {
                if ($old !== null || isset($themed[$name])) {
                    $this->notices[] = "The template no longer shows {$name}. The field and its contents stay.";
                }
                if (isset($themed[$name]) && ($field['required'] ?? false) && ($themed[$name]['required'] ?? false)) {
                    $this->optional($field, $themed[$name]);
                }
                continue;
            }
            $conflict = $this->updateField($field, $themed[$name], $requested[$name], $old);
            if ($conflict !== null) {
                return $conflict;
            }
        }
        unset($field);

        foreach ($requested as $name => $new) {
            if (isset($fields[$name])) {
                continue;
            }
            $old = $previous[$name] ?? null;
            if (in_array($name, $away, true) && ($old === null || $new === $old)) {
                $this->notices[] = "The site migrated {$name} away. This theme cannot show it.";
                $this->leftOut[] = $name;
                continue;
            }
            if (($new['required'] ?? false) && !isset($new['default'])) {
                return $this->conflict($name, 'A new required field needs a default.', false);
            }
            try {
                FieldDefinition::fromArray($new, block: true);
            } catch (SchemaParseException $e) {
                return $this->conflict($name, $e->getMessage(), false);
            }
            // A replacement after a migration must not inherit the previous field's history.
            unset($this->inactiveDefaults[$name]);
            if (isset($themed[$name])) {
                foreach (array_keys($this->owners) as $part) {
                    if (str_starts_with($part, "field.{$name}.")) {
                        unset($this->owners[$part]);
                    }
                }
            }
            $fields[$name] = $new;
            if ($base !== null) {
                $themed[$name] = $fields[$name];
            }
            $this->owners = array_replace($this->owners, BlockShape::fieldOwners($new, $this->theme));
        }

        $stored['fields'] = $fields;
        $definition = BlockShape::definition($stored);
        if ($base !== null) {
            $base['fields'] = array_filter($themed);
        }
        $shape = new BlockShape(
            $definition,
            $base === null ? null : BlockShape::definition($base),
            $this->owners,
            $this->inactiveDefaults,
        );
        return new BlockPlan(
            $definition,
            $shape,
            $this->notices,
            $definition->toArray() !== $this->now->stored->toArray(),
            migratedAway: $this->leftOut,
        );
    }

    /** A theme may share an editor-made block only as the site defined it. */
    private function firstDifference(array $stored, array $next): ?BlockConflict
    {
        foreach ($stored['fields'] as $i => $field) {
            if ($field !== ($next['fields'][$i] ?? null)) {
                return $this->conflict($field['name'], 'This site already has a different field here.', false);
            }
        }
        $extra = $next['fields'][count($stored['fields'])] ?? null;
        if ($extra !== null) {
            return $this->conflict($extra['name'], 'This field is missing from the site’s block.', false);
        }
        foreach (['style_capabilities', 'style_targets'] as $key) {
            if (self::settingsOf($stored[$key]) !== self::settingsOf($next[$key])) {
                return $this->conflict(null, "The site's {$key} differ from the theme's.", false);
            }
        }
        return null;
    }

    /** Style settings compared as a set: their order, and none against an empty list, make no difference. */
    private static function settingsOf(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value ?? [];
        }
        $value = array_map(self::settingsOf(...), $value);
        array_is_list($value) ? sort($value) : ksort($value);
        return $value;
    }

    private function presentation(array &$stored, array &$base, array $next): void
    {
        foreach (['label', 'icon', 'category', 'description', 'flags', 'starter_content'] as $key) {
            if ($stored[$key] === $base[$key] && $stored[$key] !== $next[$key]) {
                $stored[$key] = $base[$key] = $next[$key];
                $this->owners[$key] = $this->theme;
            }
        }

        if (
            !isset($stored['style_targets']) && !isset($base['style_targets']) && !isset($next['style_targets'])
            && ($stored['style_capabilities'] ?? []) !== ($base['style_capabilities'] ?? [])
        ) {
            $this->mergeSettings($stored, $base, $next['style_capabilities'] ?? []);
            return;
        }

        // The mapping and the paths must still agree after the change.
        if (
            $stored['style_capabilities'] !== $base['style_capabilities']
            || $stored['style_targets'] !== $base['style_targets']
        ) {
            foreach (array_diff($stored['style_capabilities'] ?? [], $next['style_capabilities'] ?? []) as $path) {
                $this->notices[] = "The site keeps the {$path} setting. This template does not use it.";
            }
            return;
        }
        foreach (['style_capabilities', 'style_targets'] as $key) {
            if ($stored[$key] !== $next[$key]) {
                $stored[$key] = $base[$key] = $next[$key];
                $this->owners[$key] = $this->theme;
            }
        }
    }

    /**
     * Keep the opposite side of each local edit in the baseline, even while another theme is active. Only rows
     * without targets reach this: a block file with style settings, and the admin, always write them.
     */
    private function mergeSettings(array &$stored, array &$base, array $wanted): void
    {
        $current = $stored['style_capabilities'] ?? [];
        $prior = $base['style_capabilities'] ?? [];
        $added = array_diff($current, $prior);
        $removed = array_diff($prior, $current);
        foreach (array_diff($added, $wanted) as $path) {
            $this->notices[] = "The site keeps the {$path} setting. This template does not use it.";
        }
        $shared = array_diff($wanted, $added, $removed);
        $merged = [...$shared, ...$added];
        if ($current !== $merged) {
            $stored['style_capabilities'] = $merged;
            $base['style_capabilities'] = [...$shared, ...$removed];
            $this->owners['style_capabilities'] = $this->theme;
        }
    }

    private function updateField(array &$field, ?array &$base, array $new, ?array $old): ?BlockConflict
    {
        $name = $field['name'];
        $from = $old ?? $field;
        // A new theme has no earlier file. Options added here do not count as removals from it.
        if ($old === null && $base !== null) {
            foreach (['enum', 'block_types'] as $key) {
                $from[$key] = $base[$key] ?? [];
            }
        }
        $reason = self::incompatible($field, $from, $new);
        if ($reason !== null) {
            return $this->conflict($name, $reason, true);
        }
        if (
            ($new['required'] ?? false) && !($from['required'] ?? false)
            && !($field['required'] ?? false) && !isset($new['default'])
        ) {
            return $this->conflict($name, 'Making an optional field required needs a default.', false);
        }

        foreach (['enum', 'block_types'] as $key) {
            $values = $field[$key] ?? [];
            if ($key === 'block_types') {
                if ($values === []) {
                    continue; // Unrestricted already.
                }
                if ($this->now->byThemes === null) {
                    // Only append new choices. The site may have removed one from the earlier file.
                    $values = [...$values, ...($old[$key] ?? [])];
                }
            }
            foreach (array_diff($new[$key] ?? [], $values) as $value) {
                if (in_array($value, $base[$key] ?? [], true)) {
                    continue; // Removed here by the site.
                }
                $field[$key][] = $value;
                if ($base === null && $key === 'enum' && isset($new['enum_labels'][$value])) {
                    $field['enum_labels'][$value] = $new['enum_labels'][$value];
                    $this->owners["field.{$name}.enum_labels.{$value}"] = $this->theme;
                }
                if ($base !== null) {
                    $base[$key][] = $value;
                }
                $this->owners["field.{$name}.{$key}.{$value}"] = $this->theme;
            }
        }
        if ($base === null) {
            return null; // The site owns this field. Only the extra choices above are shared.
        }

        $this->optionLabels($field, $base, $new);
        if (empty($new['block_types']) && !empty($field['block_types'])) {
            $this->change($field, $base, 'block_types', null);
        }
        foreach (['min', 'max', 'max_items'] as $key) {
            if (!self::tighter($key, $field, $new)) {
                $this->change($field, $base, $key, $new[$key] ?? null);
            }
        }
        foreach (['pattern', 'enforce_block_types'] as $key) {
            if (empty($new[$key])) {
                $this->change($field, $base, $key, $new[$key] ?? null);
            }
        }
        foreach (['label', 'help', 'group', 'settings', 'options_source', 'reference_slug_field'] as $key) {
            $this->change($field, $base, $key, $new[$key] ?? null);
        }
        if (!($new['required'] ?? false)) {
            if (($field['required'] ?? false) && ($base['required'] ?? false)) {
                $this->optional($field, $base);
            }
        } else {
            $this->change($field, $base, 'required', true);
            if (($field['required'] ?? false) && isset($this->inactiveDefaults[$name])) {
                $defaults = $this->inactiveDefaults[$name];
                if (isset($defaults['stored'])) {
                    $field['default'] = $defaults['stored'];
                }
                if (isset($defaults['byThemes'])) {
                    $base['default'] = $defaults['byThemes'];
                }
                unset($this->inactiveDefaults[$name]);
            }
            if (($field['required'] ?? false) && isset($new['default'])) {
                if ($this->change($field, $base, 'default', $new['default'])) {
                    $this->notices[] = "Blocks without their own value for {$name} will show the new default.";
                }
            }
        }
        try {
            FieldDefinition::fromArray($field, block: true);
        } catch (SchemaParseException $e) {
            return $this->conflict($name, $e->getMessage(), true);
        }
        return null;
    }

    private function optionLabels(array &$field, array &$base, array $new): void
    {
        foreach ($new['enum'] ?? [] as $option) {
            $current = $field['enum_labels'][$option] ?? null;
            $label = $new['enum_labels'][$option] ?? null;
            if (
                $current === $label || $current !== ($base['enum_labels'][$option] ?? null)
                || !in_array($option, $base['enum'] ?? [], true)
                || !in_array($option, $field['enum'] ?? [], true)
            ) {
                continue;
            }
            if ($label === null) {
                unset($field['enum_labels'][$option], $base['enum_labels'][$option]);
            } else {
                $field['enum_labels'][$option] = $base['enum_labels'][$option] = $label;
            }
            $this->owners["field.{$field['name']}.enum_labels.{$option}"] = $this->theme;
        }
    }

    /** A default is valid only while the field is required. */
    private function optional(array &$field, array &$base): void
    {
        if (isset($field['default']) || isset($base['default'])) {
            $this->inactiveDefaults[$field['name']] = [
                'stored' => $field['default'] ?? null,
                'byThemes' => $base['default'] ?? null,
            ];
            unset($field['default'], $base['default']);
        }
        $this->change($field, $base, 'required', null);
    }

    private function change(array &$field, array &$base, string $key, mixed $value): bool
    {
        $current = $field[$key] ?? null;
        if ($current !== ($base[$key] ?? null) || $current === $value) {
            return false;
        }
        if ($value === null) {
            unset($field[$key], $base[$key]);
        } else {
            $field[$key] = $base[$key] = $value;
        }
        $this->owners["field.{$field['name']}.{$key}"] = $this->theme;
        return true;
    }

    /** Only a restriction new to this file and stricter than the live row can strand content. */
    private static function incompatible(array $field, array $from, array $new): ?string
    {
        foreach (['type', 'reference_type', 'domain', 'format', 'multiple'] as $key) {
            $default = match ($key) {
                'multiple' => false,
                'format' => $new['type'] === 'text' ? 'plain' : null,
                default => null,
            };
            $want = $new[$key] ?? $default;
            if ($want !== ($from[$key] ?? $default) && $want !== ($field[$key] ?? $default)) {
                return "Changing {$key} could leave saved values that do not fit.";
            }
        }
        foreach (['min', 'max', 'max_items'] as $key) {
            if (self::tighter($key, $from, $new) && self::tighter($key, $field, $new)) {
                return "The new {$key} limit is narrower.";
            }
        }
        if (
            !empty($new['pattern']) && $new['pattern'] !== ($from['pattern'] ?? null)
            && $new['pattern'] !== ($field['pattern'] ?? null)
        ) {
            return 'The new pattern may reject saved values.';
        }
        foreach (['enum', 'block_types'] as $key) {
            if ($key === 'block_types' && empty($new[$key])) {
                continue;
            }
            $both = array_intersect($from[$key] ?? [], $field[$key] ?? []);
            $lost = array_diff($both, $new[$key] ?? []);
            if ($lost !== []) {
                return 'The new list leaves out ' . reset($lost) . '.';
            }
        }
        if (
            !empty($new['block_types']) && !empty($new['enforce_block_types'])
            && (empty($from['enforce_block_types']) || empty($from['block_types']))
            && (empty($field['enforce_block_types']) || empty($field['block_types']))
        ) {
            return 'The new list could exclude existing inner blocks.';
        }
        return null;
    }

    private static function tighter(string $key, array $from, array $new): bool
    {
        return isset($new[$key]) && (!isset($from[$key])
            || ($key === 'min' ? $new[$key] > $from[$key] : $new[$key] < $from[$key]));
    }

    private function conflict(?string $field, string $reason, bool $canMigrate): BlockConflict
    {
        $slug = $this->now->stored->slug;
        $what = $field === null ? $slug : "{$slug}.{$field}";
        $help = $canMigrate
            ? 'Keep the old field and add a new field. Or in Settings › Block types, rename the old field to keep '
                . 'its values, or delete the field with what is in it. Then try again.'
            : 'Use a compatible definition or add a new field that is optional or has a default.';
        return new BlockConflict($slug, $field, "{$what}. {$reason} {$help}", $canMigrate);
    }
}
