<?php

declare(strict_types=1);

namespace Thallo\Core\Content\Delivery;

use Thallo\Core\Content\Repositories\ContentTypeRepository;
use Thallo\Core\Content\Schema\ContentTypeSchema;
use Thallo\Core\Content\Schema\Migration\SchemaProjector;
use Thallo\Core\Content\Seo\CanonicalProjector;
use Glueful\Support\FieldSelection\FieldSelector;
use Glueful\Support\FieldSelection\Projector;
use Symfony\Component\HttpFoundation\Request;

/**
 * The delivery item shaping, extracted from DeliveryController so the render-facing
 * PublicRouteResolver serves the IDENTICAL public shape. shape()/item() carry the
 * controller's exact semantics (the delivery suite is the regression harness);
 * shapePublic() is the anonymous, unselected variant with `seo` stamped the way the
 * delivery resolve endpoint stamps it.
 */
final class DeliveryItemShaper
{
    /** Descend through declared slots only. A JSON value that looks like a block is still JSON. */
    private function fillBlocks(
        ContentTypeSchema $schema,
        array $fields,
        array &$used,
        int $depth,
        ?FieldSelector $selection = null,
    ): array {
        if ($depth > \Thallo\Core\Content\Blocks\BlockDepth::MAX) {
            return $fields;
        }
        foreach ($schema->fields() as $field) {
            $name = $field->name;
            if (
                $field->type !== 'blocks' || !is_array($fields[$name] ?? null)
                || ($selection !== null && !$selection->requested($name))
            ) {
                continue;
            }
            foreach ($fields[$name] as $i => $block) {
                $type = $block['type'] ?? null;
                if (!is_string($type) || !is_array($block['data'] ?? null)) {
                    continue;
                }
                $child = $this->blocks?->schemasBySlug()[$type] ?? null;
                if ($child === null) {
                    continue;
                }
                $data = $this->defaults->fill($type, $block['data']);
                if ($data !== $block['data']) {
                    $used[$type] = true;
                }
                $fields[$name][$i]['data'] = $this->fillBlocks($child, $data, $used, $depth + 1);
            }
        }
        return $fields;
    }

    public function __construct(
        private readonly ContentTypeRepository $types,
        private readonly ReferenceResolver $references,
        private readonly Projector $projector,
        private readonly CanonicalProjector $canonical,
        private readonly ?SchemaProjector $schemaProjector = null,
        /** null = asset fields never expand (hosts without the media library). */
        private readonly ?AssetExpander $assets = null,
        private readonly ?\Thallo\Contracts\ThemeBlocks\BlockDefaults $defaults = null,
        private readonly ?\Thallo\Core\Content\Blocks\BlockTypeRepository $blocks = null,
    ) {
    }

    /**
     * Resolve references then project each row's schema fields against the schema-derived
     * allow-list. The envelope keys (uuid/version/published_at) are not projectable — only
     * the `fields` sub-object honours `?fields`.
     *
     * @param list<array<string,mixed>> $rows
     * @param list<string>|null $grantedScopes null = anonymous
     * @param ExpandedTargets|null $expanded records expansion targets for the
     *        caller's Cache-Tag/ETag (spec §4); never serialized into the rows
     * @param bool $narrow project `fields` to the selection (false: expand only)
     * @param list<string> $expandAssets top-level field names from `?expand`; the asset fields
     *        among them are described instead of left as uuids
     * @return list<array<string,mixed>>
     */
    public function shape(
        array $rows,
        ContentTypeSchema $schema,
        FieldSelector $selector,
        string $locale,
        string $typeUuid,
        ?array $grantedScopes,
        ?ExpandedTargets $expanded = null,
        bool $narrow = true,
        array $expandAssets = [],
    ): array {
        if ($rows === []) {
            return [];
        }

        if ($this->schemaProjector !== null) {
            foreach ($rows as $i => $row) {
                $rows[$i]['fields'] = $this->schemaProjector->project(
                    $typeUuid,
                    (int) ($row['schema_version'] ?? 0),
                    (array) ($row['fields'] ?? []),
                );
            }
        }

        $rows = $this->references->expand(
            $rows,
            $schema,
            $selector->empty() ? null : $selector,
            $locale,
            2,
            $grantedScopes,
            $expanded,
        );
        if ($this->assets !== null && $expandAssets !== []) {
            $rows = $this->assets->expand($rows, $schema, $expandAssets, $expanded);
        }

        // Reserved system keys (modern-default-theme spec §5a): `_`-prefixed
        // fields (_presentation) are draft/version state, NEVER public content.
        // Stripped HERE unconditionally — the empty-selector fast path below
        // returns rows without the allowlist projection, so relying on the
        // projection alone would leak them on bare requests.
        $used = [];
        $selection = $narrow && !$selector->empty() ? $selector : null;
        foreach ($rows as $i => $row) {
            $fields = $row['fields'] ?? null;
            if (!is_array($fields)) {
                continue;
            }
            foreach (array_keys($fields) as $key) {
                if (is_string($key) && str_starts_with($key, '_')) {
                    unset($fields[$key]);
                }
            }
            if ($this->defaults !== null) {
                $fields = $this->fillBlocks($schema, $fields, $used, 1, $selection);
            }
            $rows[$i]['fields'] = $fields;
        }
        if ($used !== [] && $expanded !== null) {
            $expanded->defaults = $this->defaults->fingerprint(array_keys($used));
        }

        // `$narrow` is false for an expand-only request: the selector (which folds ?expand into the
        // same tree) still decides which references expand, but no field is projected away.
        if ($selector->empty() || !$narrow) {
            return $rows;
        }

        $allowed = array_map(static fn($f): string => $f->name, $schema->fields());
        foreach ($rows as $i => $row) {
            /** @var array<string,mixed> $fields */
            $fields = $row['fields'] ?? [];
            /** @var array<string,mixed> $projected */
            $projected = (array) $this->projector->project($fields, $selector, $allowed);
            $rows[$i]['fields'] = $projected;
        }
        return $rows;
    }

    /**
     * The public envelope for one hydrated row.
     *
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    public function item(array $row): array
    {
        return [
            'uuid' => $row['entry_uuid'] ?? null,
            'locale' => $row['locale'] ?? null,
            'version' => $row['version'] ?? null,
            // ISO-8601, as docs/openapi.json declares (the column is a timestamp without zone).
            'published_at' => Timestamps::iso($row['published_at'] ?? null),
            'fields' => $row['fields'] ?? [],
        ];
    }

    /**
     * The FULL public item for one published row — no field selection, anonymous scopes —
     * with `seo` stamped exactly as the delivery resolve endpoint stamps it. This is the
     * render-facing shape; it MUST stay byte-identical to an unselected delivery item.
     *
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    public function shapePublic(
        array $row,
        string $typeUuid,
        string $typeSlug,
        ?ExpandedTargets $expanded = null,
    ): array {
        $typeRow = $this->types->findByUuid($typeUuid);
        $schema = ContentTypeSchema::fromArray((array) ($typeRow['schema'] ?? []));
        // A bare request yields the empty selector (no ?fields/?expand) — full item.
        $selector = FieldSelector::fromRequest(Request::create('/'));

        $shaped = $this->shape([$row], $schema, $selector, (string) $row['locale'], $typeUuid, null, $expanded);
        $item = $this->item($shaped[0]);
        $item['seo'] = $this->canonical->project(
            (string) $row['entry_uuid'],
            $typeUuid,
            $typeSlug,
            (string) $row['locale'],
        );
        return $item;
    }
}
