<?php

declare(strict_types=1);

namespace Thallo\Core\Content\Style\Conversion;

use Thallo\Contracts\Style\ShippedTemplateCheck;
use Thallo\Contracts\Style\StyleSchema;
use Thallo\Core\Content\Blocks\BlockTypeRepository;
use Thallo\Core\Content\Blocks\Sources\DocumentRef;
use Thallo\Core\Content\Schema\ContentTypeSchema;
use Thallo\Core\Content\Style\Classes\StyleClassRepository;

/**
 * Converts one document's legacy presentation fields into typed settings (visual builder spec
 * §7.2–7.3): every block of a type a pending stage touches has each ruled field converted,
 * kept, discarded, superseded (an explicit settings value already exists and wins) or reported
 * unmappable — resolved through a decision keyed by the diagnostic identity and the document
 * hash. A block-level rule weighs the whole block once and moves its fields or retains them. A
 * document is stamped with the settings schema version and the completed stamp-based stages; a
 * stamp alone is never a change worth writing.
 */
final class Converter
{
    public const VERSION = 1;

    /** @var array<string, list<string>>|null block type slug => blocks-typed field names */
    private ?array $regions = null;

    /** @var array<string, bool> block type slug => renders with its shipped template */
    private array $shipped = [];

    /** @var array<string, array<string,mixed>>|null style class id => its style */
    private ?array $classStyles = null;

    /** The workspace the documents being converted belong to (null on a single site). */
    private ?string $workspace = null;

    public function __construct(
        private readonly BlockTypeRepository $blockTypes,
        private readonly ?StyleClassRepository $classes = null,
        private readonly ?ShippedTemplateCheck $templates = null,
    ) {
    }

    /**
     * Start on a workspace's documents: what was read for another workspace — its block types,
     * its style classes, its template verdicts — is never reused.
     */
    public function forWorkspace(?string $workspace): void
    {
        $this->workspace = $workspace;
        $this->regions = null;
        $this->shipped = [];
        $this->classStyles = null;
    }

    /** @param list<ConversionStage> $stages the document's pending stages, in order */
    public function convert(
        DocumentRef $ref,
        array $stages,
        DecisionsFile $decisions,
        DiagnosticsReport $report,
    ): ConvertedDocument {
        $fields = $ref->fields;
        $hash = self::hash($fields);
        $unresolved = 0;
        $changed = false;
        foreach (self::blocksFields($ref->schema) as $name) {
            if (!is_array($fields[$name] ?? null)) {
                continue;
            }
            $fields[$name] = $this->convertList(
                $fields[$name],
                $stages,
                $ref,
                $hash,
                $decisions,
                $report,
                $unresolved,
                $changed,
            );
        }
        $names = array_map(static fn (ConversionStage $s): string => $s->name, $stages);
        $stamped = array_values(array_map(
            static fn (ConversionStage $s): string => $s->name,
            array_filter($stages, static fn (ConversionStage $s): bool => $s->stamped()),
        ));
        if ($stamped !== []) {
            $done = array_values(array_unique([...ConversionStages::completed($ref->fields), ...$stamped]));
            $fields['_schema'] = ['settings' => StyleSchema::VERSION, 'conversions' => $done];
            $changed = $changed || ($ref->fields['_schema'] ?? null) !== $fields['_schema'];
        }
        return new ConvertedDocument($fields, $changed, $unresolved, $names);
    }

    /** @param array<string,mixed> $fields */
    public static function hash(array $fields): string
    {
        return sha1((string) json_encode($fields));
    }

    /**
     * @param list<mixed> $list
     * @param list<ConversionStage> $stages
     * @return list<mixed>
     */
    private function convertList(
        array $list,
        array $stages,
        DocumentRef $ref,
        string $hash,
        DecisionsFile $decisions,
        DiagnosticsReport $report,
        int &$unresolved,
        bool &$changed,
    ): array {
        foreach ($list as $i => $block) {
            if (!is_array($block) || !is_string($block['type'] ?? null)) {
                continue;
            }
            $type = $block['type'];
            $data = is_array($block['data'] ?? null) ? $block['data'] : [];
            $settings = is_array($block['settings'] ?? null) ? $block['settings'] : [];
            $blockId = is_string($block['id'] ?? null) ? $block['id'] : "#{$i}";
            foreach ($stages as $stage) {
                $weighed = false;
                foreach ($stage->rulesFor($type) as $field => $rule) {
                    if (!array_key_exists($field, $data)) {
                        continue;
                    }
                    if ($rule->kind === ConversionRule::BLOCK) {
                        if (!$weighed) {
                            $weighed = true;
                            $this->applyBlockRule(
                                $stage,
                                $rule,
                                $field,
                                $blockId,
                                $type,
                                $data,
                                $settings,
                                $ref,
                                $hash,
                                $report,
                                $changed,
                            );
                        }
                        continue;
                    }
                    $this->applyRule(
                        $stage->name,
                        $rule,
                        $field,
                        $blockId,
                        $data,
                        $settings,
                        $ref,
                        $hash,
                        $decisions,
                        $report,
                        $unresolved,
                        $changed,
                    );
                }
            }
            foreach ($this->regionsOf($type) as $region) {
                if (is_array($data[$region] ?? null)) {
                    $data[$region] = $this->convertList(
                        $data[$region],
                        $stages,
                        $ref,
                        $hash,
                        $decisions,
                        $report,
                        $unresolved,
                        $changed,
                    );
                }
            }
            $block['data'] = $data;
            if ($settings !== []) {
                $block['settings'] = $settings;
            }
            $list[$i] = $block;
        }
        return $list;
    }

    /**
     * @param array<string,mixed> $data
     * @param array<string,mixed> $settings
     */
    private function applyRule(
        string $stage,
        ConversionRule $rule,
        string $field,
        string $blockId,
        array &$data,
        array &$settings,
        DocumentRef $ref,
        string $hash,
        DecisionsFile $decisions,
        DiagnosticsReport $report,
        int &$unresolved,
        bool &$changed,
    ): void {
        $old = $data[$field];
        $line = fn (string $status, ?string $reason): array
            => $this->line($stage, $ref, $blockId, $field, $old, $status, $reason, $hash);
        $outcome = $rule->apply($old, $data);
        $status = ConversionOutcome::KEPT;
        $reason = null;

        if ($outcome->kind === ConversionOutcome::UNMAPPABLE) {
            $key = DecisionsFile::key($ref->sourceType, $ref->sourceId, $ref->revision, $blockId, $field);
            $decision = $decisions->find($key, $hash, self::VERSION, $stale);
            if ($decision === null) {
                $unresolved++;
                $reason = $stale
                    ? 'decision is stale: the document changed since it was reviewed'
                    : (string) $outcome->reason;
                $report->add($line('unmappable', $reason));
                return;
            }
            $outcome = $this->decided($rule, $decision);
            if ($outcome === null) {
                $unresolved++;
                $reason = 'decision is not applicable';
                $report->add($line('unmappable', $reason));
                return;
            }
        }

        switch ($outcome->kind) {
            case ConversionOutcome::SETTING:
                $status = 'converted';
                foreach (self::pathsFor((string) $outcome->target) as $path) {
                    $segments = ['style', ...explode('.', $path)];
                    $def = StyleSchema::property($path);
                    if ($def !== null && $def->responsive) {
                        $segments[] = $outcome->breakpoint;
                    }
                    if (self::has($settings, $segments)) {
                        $status = 'superseded';
                        $reason = 'an explicit settings value already exists and wins';
                        continue;
                    }
                    $settings = self::set($settings, $segments, $outcome->value);
                }
                unset($data[$field]);
                $changed = true;
                break;
            case ConversionOutcome::ADVANCED:
                $segments = ['advanced', ...explode('.', (string) $outcome->target)];
                $settings = self::set($settings, $segments, $outcome->value);
                unset($data[$field]);
                $status = 'converted';
                $changed = true;
                break;
            case ConversionOutcome::DATA:
                if ((string) $outcome->target !== $field) {
                    unset($data[$field]);
                }
                $data[(string) $outcome->target] = $outcome->value;
                $status = 'converted';
                $changed = true;
                break;
            case ConversionOutcome::DISCARD:
                unset($data[$field]);
                $status = 'discarded';
                $changed = true;
                break;
            default:
                $status = 'kept';
        }
        $report->add($line($status, $reason));
    }

    /**
     * A block-level rule, once per block: `moved` writes its settings as given (the rule weighed
     * what the block holds, so no superseded shortcut) and removes its fields; `retained` keeps
     * them, reported and never blocking. Every field present gets its own line.
     *
     * @param array<string,mixed> $data
     * @param array<string,mixed> $settings
     */
    private function applyBlockRule(
        ConversionStage $stage,
        ConversionRule $rule,
        string $field,
        string $blockId,
        string $type,
        array &$data,
        array &$settings,
        DocumentRef $ref,
        string $hash,
        DiagnosticsReport $report,
        bool &$changed,
    ): void {
        $ctx = new BlockConversionContext($settings, $this->classStylesOf($settings), $this->shippedTemplate($type));
        $outcome = $rule->apply($data[$field], $data, $ctx);
        if ($outcome->kind === ConversionOutcome::MOVED) {
            foreach ($outcome->settings as $path => $widths) {
                foreach ($widths as $breakpoint => $value) {
                    $settings = self::set($settings, ['style', ...explode('.', $path), $breakpoint], $value);
                }
            }
            foreach ($outcome->removeFields as $name) {
                if (array_key_exists($name, $data)) {
                    $old = $data[$name];
                    unset($data[$name]);
                    $changed = true;
                    $report->add($this->line($stage->name, $ref, $blockId, $name, $old, 'converted', null, $hash));
                }
            }
            return;
        }
        $status = $outcome->kind === ConversionOutcome::RETAINED ? 'retained' : 'kept';
        foreach ($stage->rulesFor($type) as $name => $covered) {
            if ($covered->kind === ConversionRule::BLOCK && array_key_exists($name, $data)) {
                $report->add(
                    $this->line($stage->name, $ref, $blockId, $name, $data[$name], $status, $outcome->reason, $hash),
                );
            }
        }
    }

    /**
     * @param array<string,mixed> $settings
     * @return list<array<string,mixed>>
     */
    private function classStylesOf(array $settings): array
    {
        $ids = is_array($settings['classes'] ?? null) ? $settings['classes'] : [];
        if ($ids === []) {
            return [];
        }
        if ($this->classStyles === null) {
            $this->classStyles = [];
            foreach ($this->classes?->all() ?? [] as $class) {
                $this->classStyles[(string) $class['id']] = (array) $class['style'];
            }
        }
        $styles = [];
        foreach ($ids as $id) {
            if (is_string($id) && isset($this->classStyles[$id])) {
                $styles[] = $this->classStyles[$id];
            }
        }
        return $styles;
    }

    /** Unknown without a renderer bound: nothing is verified, so nothing moves. */
    private function shippedTemplate(string $type): bool
    {
        return $this->shipped[$type] ??= $this->templates?->isShippedTemplate($type) ?? false;
    }

    /**
     * A decided outcome: `token` lands where the rule says (a settings path or a data field as a
     * typed token), `value` is written verbatim there, `discard` removes the field.
     *
     * @param array{action: string, value: mixed} $decision
     */
    private function decided(ConversionRule $rule, array $decision): ?ConversionOutcome
    {
        if ($decision['action'] === 'discard') {
            return ConversionOutcome::discard();
        }
        $target = (string) $rule->decisionTarget;
        [$kind, $name] = str_contains($target, ':') ? explode(':', $target, 2) : ['', ''];
        $value = $decision['value'];
        if ($decision['action'] === 'token') {
            $domain = $rule->tokenDomain;
            $ofDomain = is_string($value) && $domain !== null && str_starts_with($value, $domain . '.');
            if (!$ofDomain) {
                return null;
            }
            $value = ['type' => 'token', 'value' => $value];
        } elseif ($decision['action'] !== 'value') {
            return null;
        }
        return match ($kind) {
            'setting' => is_array($value) ? ConversionOutcome::setting($name, $value) : null,
            'data' => ConversionOutcome::data($name, $value),
            default => null,
        };
    }

    /**
     * The settings paths an outcome writes: a property path is itself; `spacing.padding` is the
     * four sides and `spacing.margin` the two, so one decision styles a whole box.
     *
     * @return list<string>
     */
    private static function pathsFor(string $target): array
    {
        return match ($target) {
            'spacing.padding' => array_map(
                static fn (string $s): string => "spacing.padding.{$s}",
                ['top', 'right', 'bottom', 'left'],
            ),
            'spacing.margin' => ['spacing.margin.top', 'spacing.margin.bottom'],
            default => [$target],
        };
    }

    /** @return array<string,mixed> */
    private function line(
        string $stage,
        DocumentRef $ref,
        string $blockId,
        string $field,
        mixed $old,
        string $status,
        ?string $reason,
        string $hash,
    ): array {
        return [
            'stage' => $stage,
            'workspace' => $this->workspace,
            'source_type' => $ref->sourceType,
            'source_id' => $ref->sourceId,
            'source_revision' => $ref->revision,
            'locale' => $ref->locale,
            'block_id' => $blockId,
            'field' => $field,
            'old_value' => $old,
            'status' => $status,
            'reason' => $reason,
            'document_hash' => $hash,
            'converter_version' => self::VERSION,
        ];
    }

    /** @return list<string> */
    private static function blocksFields(ContentTypeSchema $schema): array
    {
        $names = [];
        foreach ($schema->fields() as $field) {
            if ($field->type === 'blocks') {
                $names[] = $field->name;
            }
        }
        return $names;
    }

    /** @return list<string> */
    private function regionsOf(string $type): array
    {
        if ($this->regions === null) {
            $this->regions = [];
            foreach ($this->blockTypes->all() as $row) {
                $names = [];
                foreach ((array) ($row['schema'] ?? []) as $field) {
                    if (($field['type'] ?? null) === 'blocks' && is_string($field['name'] ?? null)) {
                        $names[] = $field['name'];
                    }
                }
                $this->regions[(string) $row['slug']] = $names;
            }
        }
        return $this->regions[$type] ?? [];
    }

    /**
     * @param array<string,mixed> $target
     * @param list<string> $segments
     */
    private static function has(array $target, array $segments): bool
    {
        $node = $target;
        foreach ($segments as $segment) {
            if (!is_array($node) || !array_key_exists($segment, $node)) {
                return false;
            }
            $node = $node[$segment];
        }
        return true;
    }

    /**
     * @param array<string,mixed> $target
     * @param list<string> $segments
     * @return array<string,mixed>
     */
    private static function set(array $target, array $segments, mixed $value): array
    {
        $head = array_shift($segments);
        if ($segments === []) {
            $target[$head] = $value;
            return $target;
        }
        $inner = is_array($target[$head] ?? null) ? $target[$head] : [];
        $target[$head] = self::set($inner, $segments, $value);
        return $target;
    }
}
