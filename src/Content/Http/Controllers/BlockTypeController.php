<?php

declare(strict_types=1);

namespace Thallo\Core\Content\Http\Controllers;

use Thallo\Core\Content\Blocks\ContributedBlockTypeReconciler;
use Thallo\Contracts\Style\BlockTemplateLayering;
use Thallo\Contracts\Style\BlockTemplateTargetCheck;
use Thallo\Contracts\Style\StyleTargets;
use Thallo\Core\Content\Blocks\BlockFactory;
use Thallo\Core\Content\Blocks\BlockTypeRepository;
use Thallo\Core\Content\Blocks\Theme\BlockShape;
use Thallo\Core\Content\Blocks\Theme\ThemeBlockRepository;
use Thallo\Contracts\ThemeBlocks\ThemeBlockOffer;
use Thallo\Contracts\ThemeBlocks\ThemeBlockRepairs;
use Thallo\Core\Content\Blocks\BlockTypeStylePaths;
use Thallo\Core\Content\Blocks\CustomBlockStyle;
use Thallo\Core\Content\Blocks\BlockUsageScanner;
use Thallo\Core\Content\Blocks\Migration\BlockMigrationRepository;
use Thallo\Core\Content\Http\DTOs\BlockTypeData;
use Thallo\Core\Content\Http\DTOs\FieldDefinitionData;
use Thallo\Core\Content\Http\DTOs\Responses\BlockTypes\BlockInstanceData;
use Thallo\Core\Content\Http\DTOs\Responses\BlockTypes\BlockTypeListData;
use Thallo\Core\Content\Http\DTOs\Responses\BlockTypes\BlockTypeResultData;
use Thallo\Core\Content\Http\DTOs\UpdateBlockTypeData;
use Thallo\Core\Content\Schema\SchemaParseException;
use Thallo\Core\Content\Starter\Kinds\BlockTypeKind;
use Thallo\Core\Http\DTOs\ErrorResponse;
use Glueful\Http\Response;
use Glueful\Routing\Attributes\ApiOperation;
use Glueful\Routing\Attributes\ApiResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * The global block-type registry API (block-builder spec §1–§2). Slugs are immutable
 * (blocks/{slug}.twig contract); removal is deactivation only — inactive types
 * disappear from the add-picker while existing content keeps validating and rendering.
 * Read routes require `content.view`; mutating routes require `content.manage`
 * (enforced by route middleware).
 */
final class BlockTypeController
{
    public function __construct(
        private readonly BlockTypeRepository $blockTypes,
        private readonly BlockUsageScanner $usageScanner,
        private readonly BlockMigrationRepository $blockMigrations,
        private readonly BlockTypeKind $starters,
        private readonly BlockFactory $factory,
        /** The renderer's word on a block's template; null when nothing renders (no render pack). */
        private readonly ?BlockTemplateTargetCheck $templateCheck = null,
        private readonly ?ContributedBlockTypeReconciler $reconciler = null,
        private readonly ?ThemeBlockRepository $themeBlocks = null,
        /** Whether the theme in effect draws a block; null when nothing renders (no render pack). */
        private readonly ?ThemeBlockOffer $offer = null,
        /** Brings the live theme's blocks first, when its files changed; null without a render pack. */
        private readonly ?ThemeBlockRepairs $repairs = null,
    ) {
    }

    /**
     * Which theme brought each of these blocks, whether the site has changed it since, and whether the theme in
     * effect offers it. Worked out, never stored: a switch of theme writes nothing to a block. A block that no
     * theme brought is always offered, and so is every block where this cannot be told.
     *
     * @param list<array<string,mixed>> $rows
     * @return array<string,array{theme: ?array{name: string, label: string, changed_here: bool}, offered: bool}>
     */
    private function ownership(array $rows): array
    {
        $facts = [];
        foreach ($rows as $row) {
            $facts[(string) $row['slug']] = ['theme' => null, 'offered' => true];
        }
        try {
            $by = $this->themeBlocks?->introducedBy(array_keys($facts)) ?? [];
            $shapes = $this->themeBlocks?->shapes(array_keys($by)) ?? [];
        } catch (\Throwable) {
            return $facts; // before the tables are there, during an upgrade: the list must still load
        }
        $themed = [];
        foreach ($rows as $row) {
            $slug = (string) $row['slug'];
            try {
                $shape = isset($by[$slug], $shapes[$slug]) ? BlockShape::fromRow($row, $shapes[$slug]) : null;
            } catch (\Throwable) {
                $shape = null;
            }
            // Without what the themes set, the block is the site's, whatever a record says.
            if ($shape?->byThemes !== null) {
                $themed[$slug] = $shape;
            }
        }
        if ($themed === []) {
            return $facts;
        }
        try {
            $drawn = $this->offer?->drawnAmong(array_keys($themed)) ?? array_keys($themed);
        } catch (\Throwable) {
            $drawn = array_keys($themed); // a failing check hides nothing
        }
        $labels = [];
        foreach ($themed as $slug => $shape) {
            $theme = $by[$slug];
            $labels[$theme] ??= $this->themeLabel($theme);
            $facts[$slug] = [
                'theme' => [
                    'name' => $theme,
                    'label' => $labels[$theme],
                    'changed_here' => self::isChangedHere($shape),
                ],
                'offered' => in_array($slug, $drawn, true),
            ];
        }
        return $facts;
    }

    private function themeLabel(string $theme): string
    {
        try {
            return $this->offer?->themeLabel($theme) ?? $theme;
        } catch (\Throwable) {
            return $theme;
        }
    }

    /**
     * Whether the row differs from what the themes last set. A part counts as
     * {@see \Thallo\Core\Content\Blocks\Theme\BlockUpdateRules} counts it: a key that is missing is the same as
     * one that is empty, as an admin save writes every key of a field.
     */
    private static function isChangedHere(BlockShape $shape): bool
    {
        return self::meaning($shape->stored->toArray()) !== self::meaning((array) $shape->byThemes?->toArray());
    }

    private static function meaning(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        $meant = [];
        foreach ($value as $key => $part) {
            $part = self::meaning($part);
            // A default of false or [] is a value; without the key there is none.
            if (is_int($key) || $key === 'default' || !in_array($part, [null, false, []], true)) {
                $meant[$key] = $part;
            }
        }
        return array_is_list($value) ? array_values($meant) : $meant;
    }

    /**
     * Why a block type may NOT be given these setting groups, or null. A code-declared type's
     * declaration is not the admin's to change (provision re-syncs it from code on every upgrade,
     * so a change would be silently overwritten). And settings are never switched on over a
     * template that does not emit them: that template would refuse to load, and the block would
     * break on every page that uses it.
     *
     * @param list<mixed> $capabilities
     */
    private function styleRefusal(string $slug, array $capabilities): ?string
    {
        if ($this->isCodeDeclared($slug)) {
            return "'{$slug}' is declared by Thallo: its style settings are set in code and "
                . 're-synced on every upgrade, so they cannot be changed here.';
        }
        $problem = CustomBlockStyle::problem($capabilities);
        if ($problem !== null || $capabilities === []) {
            return $problem;
        }
        /** @var list<string> $capabilities */
        $targets = StyleTargets::fromDeclaration(CustomBlockStyle::targets(array_values($capabilities)));
        $problems = $this->templateCheck?->problems($slug, $targets) ?? [];
        if ($problems === []) {
            return null;
        }
        return "blocks/{$slug}.twig does not emit these settings yet, and would stop rendering: "
            . implode(' ', $problems)
            . " Put {{ style_classes('root') }} inside the class attribute of the block's outermost"
            . " element and {{ style_attrs('root') }} on its tag, then save this again.";
    }

    /**
     * Store the (already accepted) setting groups: one `root` target carrying them all, or no
     * declaration for an empty list. The type's flags and starter content are left as they are.
     *
     * @param list<string> $capabilities
     */
    private function applyStyle(string $uuid, array $capabilities): void
    {
        $row = $this->blockTypes->findByUuid($uuid);
        $flags = is_array($row['flags'] ?? null) ? $row['flags'] : null;
        $starter = is_array($row['starter_content'] ?? null) ? $row['starter_content'] : null;
        $this->blockTypes->updateStyle(
            $uuid,
            $capabilities === [] ? null : $capabilities,
            $capabilities === [] ? null : CustomBlockStyle::targets($capabilities),
            $flags,
            $starter,
        );
    }

    /** @var array<string, true>|null slugs whose declaration is code's, resolved once per request */
    private ?array $codeDeclared = null;

    /**
     * A block type row as the admin reads it: what it offers (`style_paths`) and which of its
     * targets the active theme's template can give custom lengths to (`custom_targets`, custom style
     * values spec §3.6 — the inspector offers Custom only there) and which it draws the older way
     * (`custom_unsupported`, where Custom is shown disabled).
     *
     * @param array<string,mixed>|null $row
     * @return array<string,mixed>|null
     */
    private function present(?array $row, ?array $ownership = null): ?array
    {
        $row = BlockTypeStylePaths::attach($row);
        if ($row === null) {
            return null;
        }
        $ownership ??= $this->ownership([$row])[(string) $row['slug']];
        $custom = ['supported' => [], 'unsupported' => []];
        try {
            $declared = $row['style_targets'] ?? null;
            if ($this->templateCheck !== null && is_array($declared)) {
                $children = [];
                foreach ((array) ($row['schema'] ?? []) as $field) {
                    if (is_array($field) && ($field['type'] ?? null) === 'blocks') {
                        $children = [...$children, ...array_map('strval', (array) ($field['block_types'] ?? []))];
                    }
                }
                $custom = $this->templateCheck->customTargets(
                    (string) $row['slug'],
                    StyleTargets::fromDeclaration($declared),
                    array_values(array_unique($children)),
                );
            }
        } catch (\Throwable) {
            // A declaration the contract no longer parses offers nothing (as style_paths does), and
            // so does a check that fails: what a template offers is the inspector's advice, and the
            // list it rides on must still load.
            $custom = ['supported' => [], 'unsupported' => []];
        }
        // What each part is drawn over on one element (gradient backgrounds): the inspector shows a
        // part's gradient composed over theirs. Advice too: a failing check lists nothing.
        $drawnOver = [];
        try {
            if ($this->templateCheck instanceof BlockTemplateLayering) {
                $drawnOver = $this->templateCheck->drawnOver((string) $row['slug']);
            }
        } catch (\Throwable) {
            $drawnOver = [];
        }
        // `custom_unsupported`: targets a template draws the older way, where the inspector shows
        // Custom disabled with the reason. A target in neither list is offered nothing.
        return $row + $ownership + [
            'custom_targets' => $custom['supported'],
            'custom_unsupported' => $custom['unsupported'],
            'drawn_over' => $drawnOver,
        ];
    }

    private function isCodeDeclared(string $slug): bool
    {
        if ($this->codeDeclared === null) {
            $this->codeDeclared = array_fill_keys($this->starters->hiddenSlugs(), true);
            foreach ($this->starters->definitions() as $definition) {
                $this->codeDeclared[$definition->definitionKey] = true;
            }
        }
        return isset($this->codeDeclared[$slug]);
    }

    #[ApiOperation(
        summary: 'List block types',
        description: 'A pack\'s block types (Commerce, Accounts) are listed only while its capability '
            . 'is on; their rows are kept, not deleted, while it is off.',
        tags: ['Thallo Admin'],
    )]
    #[ApiResponse(200, schema: BlockTypeListData::class, description: 'All block types, active first.')]
    public function index(Request $request): Response
    {
        // A pack switched on since the last seed gets its blocks before they are listed. The
        // begin-request hook does this too, but a production install's compiled container has no
        // request lifecycle, so the hook never fires there; the palette and Settings › Block types
        // both load this list. One cached flag read when nothing changed; never fails the list.
        try {
            $this->reconciler?->reconcile();
        } catch (\Throwable) {
            // Seeding is a convenience; `thallo:provision` remains the repair.
        }
        // A theme live without a save gets its blocks: one cached read when nothing changed, never a failure.
        $this->repairs?->ifChanged();
        $hidden = $this->starters->hiddenSlugs();
        $listed = $hidden === []
            ? $this->blockTypes->all()
            : array_values(array_filter(
                $this->blockTypes->all(),
                static fn (array $row): bool => !in_array((string) $row['slug'], $hidden, true),
            ));

        $ownership = $this->ownership($listed);
        return Response::success([
            // Each with what it offers, expanded once (hover state spec §2.2.1).
            'block_types' => array_map(
                fn (array $row): array => (array) $this->present($row, $ownership[(string) $row['slug']]),
                $listed,
            ),
            // The setting groups a block type made here may be given: the picker is this list.
            'style_capability_options' => CustomBlockStyle::GROUPS,
            // Types whose declaration is code's (theirs is shown read-only, never offered for edit).
            'code_declared_slugs' => array_values(array_filter(
                array_map(static fn (array $row): string => (string) $row['slug'], $listed),
                fn (string $slug): bool => $this->isCodeDeclared($slug),
            )),
        ], 'Block types retrieved.');
    }

    #[ApiOperation(
        summary: 'Create a block type',
        description: '`slug` is a unique lowercase identifier and IMMUTABLE after creation — it is the '
            . 'blocks/{slug}.twig template contract.',
        tags: ['Thallo Admin'],
    )]
    #[ApiResponse(201, schema: BlockTypeResultData::class, description: 'Block type created.')]
    #[ApiResponse(
        422,
        schema: ErrorResponse::class,
        envelope: false,
        description: 'Duplicate slug or invalid block schema (no nested blocks/localized/filterable fields).',
    )]
    public function store(BlockTypeData $input, Request $request): Response
    {
        if ($this->blockTypes->findBySlug($input->slug) !== null) {
            return Response::validation(['slug' => "block type '{$input->slug}' already exists"]);
        }
        $capabilities = array_values($input->style_capabilities ?? []);
        $refusal = $capabilities === [] ? null : $this->styleRefusal($input->slug, $capabilities);
        if ($refusal !== null) {
            return Response::validation(['style_capabilities' => $refusal]);
        }
        try {
            $uuid = $this->blockTypes->create([
                'slug' => $input->slug,
                'label' => trim($input->label),
                'icon' => $input->icon,
                'category' => $input->category,
                'description' => $input->description,
                'schema' => array_map(
                    static fn (FieldDefinitionData $f): array => $f->toArray(),
                    $input->schema,
                ),
            ]);
        } catch (SchemaParseException $e) {
            return Response::validation(['schema' => $e->getMessage()]);
        }
        if ($capabilities !== []) {
            $this->applyStyle($uuid, $capabilities);
        }
        return Response::created(
            ['block_type' => $this->present($this->blockTypes->findByUuid($uuid))],
            'Block type created.',
        );
    }

    #[ApiOperation(
        summary: 'What keeps the live theme from bringing its blocks',
        description: 'The conflicts the last repair of this workspace met, each with what it clashes with and how '
            . 'to solve it. Empty when there are none. The admin shows them on every page until they are solved.',
        tags: ['Thallo Admin'],
    )]
    #[ApiResponse(
        200,
        description: '{conflicts: [{block, with, why, solve, site}]}; site is false when the fix is in the theme',
    )]
    public function themeWarning(Request $request): Response
    {
        try {
            // Asked on every admin page, so it only reads what the last repair met: the block list, the
            // schedule, provision and a workspace that is new or back do the repairing.
            $conflicts = $this->repairs?->conflicts() ?? [];
        } catch (\Throwable) {
            $conflicts = [];
        }
        return Response::success(['conflicts' => $conflicts]);
    }

    #[ApiOperation(summary: 'One block type', tags: ['Thallo Admin'])]
    #[ApiResponse(200, schema: BlockTypeResultData::class, description: 'The block type with its schema.')]
    #[ApiResponse(404, schema: ErrorResponse::class, envelope: false, description: 'Unknown slug.')]
    public function show(Request $request, string $slug): Response
    {
        $row = $this->blockTypes->findBySlug($slug);
        return $row === null
            ? Response::error('Unknown block type.', 404)
            : Response::success(['block_type' => $this->present($row)]);
    }

    #[ApiOperation(
        summary: 'A fresh block instance of a type',
        description: 'The server block factory (visual builder spec §5.5): the canonical structure and '
            . 'defaults of a new block — no id, every blocks field an empty list, every enum field its '
            . 'first option, settings empty — with the type\'s starter content alongside for the editor '
            . 'to merge and to mint ids for.',
        tags: ['Thallo Admin'],
    )]
    #[ApiResponse(200, schema: BlockInstanceData::class, description: 'The block and its starter content.')]
    #[ApiResponse(404, schema: ErrorResponse::class, envelope: false, description: 'Unknown slug.')]
    #[ApiResponse(422, schema: ErrorResponse::class, envelope: false, description: 'The type is inactive.')]
    public function instance(Request $request, string $slug): Response
    {
        $made = $this->factory->make($slug);
        if ($made === null) {
            return Response::notFound('Block type not found.');
        }
        if (!$made['active']) {
            return Response::error(
                'Block type is inactive.',
                Response::HTTP_UNPROCESSABLE_ENTITY,
                ['code' => 'BLOCK_TYPE_INACTIVE'],
            );
        }
        return Response::success(['block' => $made['block'], 'starter' => $made['starter']], 'Block instance.');
    }

    #[ApiOperation(summary: 'Update a block type (slug is immutable)', tags: ['Thallo Admin'])]
    #[ApiResponse(200, schema: BlockTypeResultData::class, description: 'Updated.')]
    #[ApiResponse(404, schema: ErrorResponse::class, envelope: false, description: 'Unknown slug.')]
    #[ApiResponse(
        422,
        schema: ErrorResponse::class,
        envelope: false,
        description: 'Invalid block schema (no nested blocks/localized/filterable fields).',
    )]
    public function update(UpdateBlockTypeData $input, Request $request, string $slug): Response
    {
        $row = $this->blockTypes->findBySlug($slug);
        if ($row === null) {
            return Response::error('Unknown block type.', 404);
        }
        // Judged before anything is written: a refusal leaves the fields unchanged too.
        $capabilities = $input->style_capabilities === null ? null : array_values($input->style_capabilities);
        if ($capabilities !== null) {
            $refusal = $this->styleRefusal($slug, $capabilities);
            if ($refusal !== null) {
                return Response::validation(['style_capabilities' => $refusal]);
            }
        }
        try {
            $this->blockTypes->updateSchema(
                (string) $row['uuid'],
                array_map(static fn (FieldDefinitionData $f): array => $f->toArray(), $input->schema),
                trim($input->label),
                $input->icon,
                $input->description,
                $input->category,
            );
        } catch (SchemaParseException $e) {
            return Response::validation(['schema' => $e->getMessage()]);
        }
        if ($capabilities !== null) {
            $this->applyStyle((string) $row['uuid'], $capabilities);
        }
        $this->repairs?->ifChanged(); // as after a delete
        return Response::success(
            ['block_type' => $this->present($this->blockTypes->findBySlug($slug))],
            'Block type updated.',
        );
    }

    #[ApiOperation(summary: 'Reactivate a block type', tags: ['Thallo Admin'])]
    #[ApiResponse(200, schema: BlockTypeResultData::class, description: 'Active — back in the block picker.')]
    #[ApiResponse(404, schema: ErrorResponse::class, envelope: false, description: 'Unknown slug.')]
    public function activate(string $slug): Response
    {
        return $this->setActive($slug, true);
    }

    #[ApiOperation(
        summary: 'Deactivate a block type (existing content keeps rendering/editing)',
        tags: ['Thallo Admin'],
    )]
    #[ApiResponse(200, schema: BlockTypeResultData::class, description: 'Inactive — hidden from the picker.')]
    #[ApiResponse(404, schema: ErrorResponse::class, envelope: false, description: 'Unknown slug.')]
    public function deactivate(string $slug): Response
    {
        return $this->setActive($slug, false);
    }

    private function setActive(string $slug, bool $active): Response
    {
        $row = $this->blockTypes->findBySlug($slug);
        if ($row === null) {
            return Response::error('Unknown block type.', 404);
        }
        $this->blockTypes->setActive((string) $row['uuid'], $active);
        return Response::success(
            ['block_type' => $this->present($this->blockTypes->findBySlug($slug))],
            $active ? 'Block type activated.' : 'Block type deactivated.',
        );
    }

    #[ApiOperation(
        summary: 'Block type usage across current content',
        description: 'On-demand scan of current drafts + pinned publications (non-deleted entries, '
            . 'archived included, nested blocks counted), layouts, the header and footer, and saved '
            . 'sections. Historical versions never count. '
            . 'Content-type blockTypes picker allowlists are reported but never gate deletion.',
        tags: ['Thallo Admin'],
    )]
    #[ApiResponse(200, description: 'Usage counts per content type with samples, counts of `layouts`, '
        . '`regions` and `saved_sections`, the `total`, and allowlist appearances.')]
    #[ApiResponse(404, schema: ErrorResponse::class, envelope: false, description: 'Unknown slug.')]
    public function usage(Request $request, string $slug): Response
    {
        if ($this->blockTypes->findBySlug($slug) === null) {
            return Response::notFound('Block type not found.');
        }
        return Response::success($this->usageScanner->usage($slug), 'Block type usage.');
    }

    #[ApiOperation(
        summary: 'Hard-delete an UNUSED block type',
        description: 'Destructive cleanup for unused/mistaken types only (block-migrations spec §6): '
            . 'refuses while any current draft/publication, layout, region or saved section uses the type '
            . '(the usage scan re-runs '
            . 'server-side) or while a migration is active. No force flag — deactivate is the '
            . 'editorial path.',
        tags: ['Thallo Admin'],
    )]
    #[ApiResponse(200, description: 'Block type deleted.')]
    #[ApiResponse(404, schema: ErrorResponse::class, envelope: false, description: 'Unknown slug.')]
    #[ApiResponse(
        409,
        schema: ErrorResponse::class,
        envelope: false,
        description: 'In use by current content, or a migration is active.',
    )]
    public function destroy(Request $request, string $slug): Response
    {
        $row = $this->blockTypes->findBySlug($slug);
        if ($row === null) {
            return Response::notFound('Block type not found.');
        }
        if ($this->blockMigrations->activeForType((string) $row['uuid']) !== null) {
            return Response::error(
                'A migration is active for this block type.',
                Response::HTTP_CONFLICT,
                ['code' => 'BLOCK_MIGRATION_IN_PROGRESS'],
            );
        }
        $usage = $this->usageScanner->usage($slug); // server-side re-scan (spec §6)
        if ($usage['total'] > 0) {
            return Response::error(
                'Block type is in use by current content.',
                Response::HTTP_CONFLICT,
                ['code' => 'BLOCK_TYPE_IN_USE', 'usage' => $usage],
            );
        }
        if ($this->themeBlocks !== null) {
            $this->themeBlocks->decline($slug, $this->blockTypes);
        } else {
            $this->blockTypes->deleteBySlug($slug);
        }
        // A conflict this solves is solved now, before the admin asks for its warning again.
        $this->repairs?->ifChanged();
        return Response::success(['slug' => $slug], 'Block type deleted.');
    }
}
