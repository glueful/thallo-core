<?php

declare(strict_types=1);

namespace Thallo\Core\Content\Starter\Kinds;

use Thallo\Core\Content\Blocks\StarterBlockTypeSync;
use Thallo\Core\Content\Blocks\BlockTypeRepository;
use Thallo\Core\Content\Blocks\StarterBlockTypes;
use Thallo\Core\Content\Blocks\Theme\ThemeBlockRepository;
use Thallo\Core\Content\Schema\SchemaParseException;
use Thallo\Core\Content\Style\Conversion\ConversionTables;
use Thallo\Core\Content\Starter\AbstractStarterKind;
use Thallo\Core\Content\Starter\Fingerprint;
use Thallo\Core\Content\Starter\SeedContext;
use Thallo\Core\Content\Starter\StarterApplyResult;
use Thallo\Core\Content\Starter\StarterDefinition;
use Glueful\Database\Connection;
use Thallo\Contracts\Capability\CapabilityRegistry;
use Thallo\Contracts\Starter\StarterBlockTypeDefinition;
use Thallo\Contracts\Starter\StarterBlockTypeRegistry;

final class BlockTypeKind extends AbstractStarterKind
{
    /** @var list<string>|null Only set on the copy used by one workspace transaction. */
    private ?array $syncThemeSlugs = null;

    /**
     * @param CapabilityRegistry|null $capabilities Applies each contribution's
     *        {@see StarterBlockTypeDefinition::$requiresCapability}: a gated definition is part
     *        of {@see definitions()} only while its capability is on, and is reported by
     *        {@see hiddenSlugs()} while it is off. Without a registry nothing is gated.
     */
    public function __construct(
        private readonly BlockTypeRepository $blocks,
        private readonly Connection $db,
        private readonly ?StarterBlockTypeRegistry $contributors = null,
        private readonly ?CapabilityRegistry $capabilities = null,
    ) {
    }

    /** The shared kind outlives the transaction and can serve another workspace next. */
    public function forSync(): self
    {
        $copy = clone $this;
        $copy->syncThemeSlugs = (new ThemeBlockRepository($this->db))->introduced();
        return $copy;
    }

    /** @return list<string> Theme names must still be visible to the collision check. */
    public function themeSlugs(): array
    {
        return $this->syncThemeSlugs ?? (new ThemeBlockRepository($this->db))->introduced();
    }

    public function locateForAdoption(StarterDefinition $definition): ?array
    {
        return in_array($definition->definitionKey, $this->themeSlugs(), true)
            ? null : parent::locateForAdoption($definition);
    }

    public function kind(): string
    {
        return 'block_type';
    }

    public function definitions(): array
    {
        $fixed = array_map(static function (array $definition): StarterDefinition {
            $definition['active'] = (bool) ($definition['active'] ?? true);
            return new StarterDefinition(
                'block_type:' . $definition['slug'],
                (string) $definition['slug'],
                $definition,
            );
        }, StarterBlockTypes::definitions());

        $contributions = $this->contributions();
        // Duplicates are checked over EVERY contribution, gated or not: a pack colliding with
        // the fixed library is a configuration error whatever its switch says today.
        $this->assertNoDuplicates([...$fixed, ...array_column($contributions, 'definition')]);

        $enabled = [];
        foreach ($contributions as $contribution) {
            if ($this->isOn($contribution['capability'])) {
                $enabled[] = $contribution['definition'];
            }
        }

        return [...$fixed, ...$enabled];
    }

    /**
     * Slugs of contributed block types whose capability is currently off. Their rows (seeded
     * while the capability was on) stay in the table — an admin's edits and the content that
     * references them survive the switch — but Settings › Block types and the picker leave
     * them out until the capability is on again.
     *
     * @return list<string>
     */
    public function hiddenSlugs(): array
    {
        $hidden = [];
        foreach ($this->contributions() as $contribution) {
            if (!$this->isOn($contribution['capability'])) {
                $hidden[] = $contribution['definition']->definitionKey;
            }
        }
        return $hidden;
    }

    /**
     * Every contribution gated by `$capability`, whatever its current state — what the first
     * boot after that capability turns on seeds.
     *
     * @return list<StarterDefinition>
     */
    public function contributionsFor(string $capability): array
    {
        $definitions = [];
        foreach ($this->contributions() as $contribution) {
            if ($contribution['capability'] === $capability) {
                $definitions[] = $contribution['definition'];
            }
        }
        return $definitions;
    }

    /** @return list<string> distinct capability ids that gate at least one contribution */
    public function gatedCapabilities(): array
    {
        $capabilities = [];
        foreach ($this->contributions() as $contribution) {
            if ($contribution['capability'] !== null) {
                $capabilities[$contribution['capability']] = true;
            }
        }
        return array_keys($capabilities);
    }

    private function isOn(?string $capability): bool
    {
        if ($capability === null || $this->capabilities === null) {
            return true;
        }
        return $this->capabilities->isEnabled($capability);
    }

    /**
     * In the shape of the row it seeds ({@see self::normalizeRow()}): a definition that leaves a
     * column out — most carry no starter content — fingerprints as the row that stores it empty, so
     * a seeded row is its definition to every later sync.
     */
    public function fingerprint(StarterDefinition $definition): string
    {
        $payload = $definition->payload;
        return Fingerprint::of($this->normalizeRow([
            'label' => $payload['label'] ?? '',
            'icon' => $payload['icon'] ?? null,
            'category' => $payload['category'] ?? null,
            'description' => $payload['description'] ?? null,
            'schema' => $payload['schema'] ?? [],
            'active' => $payload['active'] ?? true,
            'style_capabilities' => $payload['style_capabilities'] ?? null,
            'style_targets' => $payload['style_targets'] ?? null,
            'flags' => $payload['flags'] ?? null,
            'starter_content' => $payload['starter_content'] ?? null,
        ]));
    }

    public function locateExact(string $definitionKey): ?array
    {
        $row = $this->blocks->findBySlug($definitionKey);
        if ($row === null) {
            return null;
        }
        $normalized = $this->normalizeRow(self::withoutRetiredFields($row, $definitionKey));
        $located = ['key' => $definitionKey, 'fingerprint' => Fingerprint::of($normalized)];
        if ($normalized['starter_content'] === null) {
            // What a sync recorded for this row before 1.0.0-beta.68, when a definition's fingerprint
            // left out the starter content it did not carry.
            unset($normalized['starter_content']);
            $located['legacy_fingerprint'] = Fingerprint::of($normalized);
        }
        return $located;
    }

    /**
     * The row without the fields a shipped settings conversion retires from it (overlay control
     * spec, Part 3). The starter definition no longer declares them, yet they stay on the type
     * until the conversion removes them — for good where a block kept them — so they are not the
     * starter's to judge: a row that differs only by them is still its definition, and keeps
     * taking the starter's later updates.
     *
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private static function withoutRetiredFields(array $row, string $slug): array
    {
        $retired = [];
        foreach (ConversionTables::shipped()->all() as $stage) {
            $retired = [...$retired, ...($stage->retiredFields[$slug] ?? [])];
        }
        if ($retired === [] || !is_array($row['schema'] ?? null)) {
            return $row;
        }
        $row['schema'] = array_values(array_filter(
            $row['schema'],
            static fn (mixed $f): bool => !is_array($f) || !in_array($f['name'] ?? null, $retired, true),
        ));
        return $row;
    }

    public function apply(StarterDefinition $definition, SeedContext $seed): StarterApplyResult
    {
        if ($this->blocks->findBySlug($definition->definitionKey) !== null) {
            return StarterApplyResult::SkippedCollision;
        }
        $this->blocks->create($definition->payload);
        return StarterApplyResult::Applied;
    }

    public function updateTo(
        StarterDefinition $definition,
        string $rowKey,
        SeedContext $seed,
    ): void {
        if (in_array($rowKey, $this->themeSlugs(), true)) {
            return;
        }
        $row = $this->blocks->findBySlug($rowKey)
            ?? throw new \RuntimeException("block type {$rowKey} not found");
        $payload = $definition->payload;
        $owns = ($payload['owns_schema'] ?? false) === true;
        if ($owns) {
            // The definition owns the fields (StarterBlockTypeSync): dropped ones go, not only additions.
            $this->blocks->applyMigratedSchema((string) $row['uuid'], $payload['schema']);
        }
        $this->blocks->updateSchema(
            (string) $row['uuid'],
            // Otherwise additive, as StarterBlockTypeSync is: a field the definition dropped stays
            // until the flow that retires it (a migration, a settings conversion) removes it.
            $owns
                ? $payload['schema']
                : StarterBlockTypeSync::mergedSchema((array) $row['schema'], $payload['schema'])[0],
            (string) $payload['label'],
            isset($payload['icon']) ? (string) $payload['icon'] : null,
            isset($payload['description']) ? (string) $payload['description'] : null,
            isset($payload['category']) ? (string) $payload['category'] : null,
        );
        $this->blocks->updateStyle(
            (string) $row['uuid'],
            $payload['style_capabilities'] ?? null,
            $payload['style_targets'] ?? null,
            $payload['flags'] ?? null,
            $payload['starter_content'] ?? null,
        );
        if ((bool) $row['active'] !== (bool) $payload['active']) {
            $this->blocks->setActive((string) $row['uuid'], (bool) $payload['active']);
        }
    }

    public function rename(StarterDefinition $definition, string $oldKey): void
    {
        if (in_array($oldKey, $this->themeSlugs(), true)) {
            return;
        }
        $this->db->table('block_types')->where('slug', '=', $oldKey)->update([
            'slug' => $definition->definitionKey,
            'updated_at' => gmdate('Y-m-d H:i:s'),
        ]);
        $this->blocks->resetSchemaMemo();
    }

    public function syncable(): bool
    {
        return true;
    }

    /**
     * Converted contributed definitions, in registration/contributor order, each paired with the
     * capability that gates it (null = ungated). Each contributor's VOs are validated and
     * converted to the internal {@see StarterDefinition} shape BEFORE this method returns —
     * nothing here or downstream (TenantSeeder/StarterSync) writes to storage until the full
     * fixed+contributed set has been assembled and passed the duplicate check in
     * {@see definitions()}. The capability is kept beside the definition, not in its payload:
     * the payload is fingerprinted for drift detection and mirrors the row exactly.
     *
     * @return list<array{definition: StarterDefinition, capability: ?string}>
     */
    private function contributions(): array
    {
        $contributions = [];
        foreach ($this->contributors?->all() ?? [] as $contributor) {
            foreach ($contributor->blockTypeDefinitions() as $definition) {
                $capability = $definition->requiresCapability === null
                    ? null
                    : trim($definition->requiresCapability);
                $contributions[] = [
                    'definition' => $this->convert($definition),
                    'capability' => $capability === '' ? null : $capability,
                ];
            }
        }
        return $contributions;
    }

    private function convert(StarterBlockTypeDefinition $definition): StarterDefinition
    {
        $sourceId = trim($definition->sourceId);
        if ($sourceId === '') {
            throw new \InvalidArgumentException('starter block-type contribution has an empty sourceId');
        }
        $slug = trim($definition->slug);
        if ($slug === '') {
            throw new \InvalidArgumentException("starter block-type contribution '{$sourceId}' has an empty slug");
        }
        $label = trim($definition->label);
        if ($label === '') {
            throw new \InvalidArgumentException("starter block-type contribution '{$sourceId}' has an empty label");
        }

        // Same rule the fixed library satisfies (BlockTypeRepository::create()/updateSchema()):
        // no blocks/localized/filterable prohibitions plus full field-schema parsing.
        try {
            $this->blocks->assertBlockSchema($definition->schema);
        } catch (SchemaParseException $e) {
            throw new SchemaParseException(
                "starter block-type contribution '{$sourceId}' has an invalid schema: " . $e->getMessage(),
                previous: $e,
            );
        }

        return new StarterDefinition(
            sourceId: $definition->sourceId,
            definitionKey: $slug,
            payload: [
                'slug' => $slug,
                'label' => $label,
                'icon' => $definition->icon,
                'category' => $definition->category,
                'description' => $definition->description,
                'schema' => $definition->schema,
                'active' => true,
                'style_capabilities' => $definition->styleCapabilities,
                'style_targets' => $definition->styleTargets,
                'flags' => $definition->flags,
                'starter_content' => $definition->starterContent,
                'owns_schema' => $definition->ownsSchema,
            ],
        );
    }

    /** @param list<StarterDefinition> $definitions */
    private function assertNoDuplicates(array $definitions): void
    {
        $seenSourceIds = [];
        $seenSlugs = [];
        foreach ($definitions as $definition) {
            if (isset($seenSourceIds[$definition->sourceId])) {
                throw new \InvalidArgumentException(
                    "duplicate starter block-type sourceId '{$definition->sourceId}'"
                );
            }
            $seenSourceIds[$definition->sourceId] = true;

            if (isset($seenSlugs[$definition->definitionKey])) {
                throw new \InvalidArgumentException(
                    "duplicate starter block-type slug '{$definition->definitionKey}'"
                );
            }
            $seenSlugs[$definition->definitionKey] = true;
        }
    }

    /** @param array<string,mixed> $row @return array<string,mixed> */
    private function normalizeRow(array $row): array
    {
        return [
            'label' => (string) $row['label'],
            'icon' => $row['icon'] === null ? null : (string) $row['icon'],
            'category' => $row['category'] === null ? null : (string) $row['category'],
            'description' => $row['description'] === null ? null : (string) $row['description'],
            'schema' => (array) $row['schema'],
            'active' => (bool) $row['active'],
            'style_capabilities' => $row['style_capabilities'] ?? null,
            'style_targets' => $row['style_targets'] ?? null,
            'flags' => $row['flags'] ?? null,
            'starter_content' => $row['starter_content'] ?? null,
        ];
    }
}
