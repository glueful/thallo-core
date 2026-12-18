<?php

declare(strict_types=1);

namespace Thallo\Core\Content\Blocks\Theme;

use Thallo\Contracts\ThemeBlocks\BlockRegistry;
use Thallo\Contracts\ThemeBlocks\ThemeParts;
use Thallo\Core\Content\Blocks\BlockTypeRepository;
use Thallo\Core\Content\Blocks\StarterBlockTypes;
use Thallo\Core\Content\Schema\ContentTypeSchema;
use Thallo\Core\Content\Starter\Kinds\BlockTypeKind;
use Thallo\Core\Content\Validation\FieldValidator;
use Thallo\Core\Content\Validation\ValidationException;

final class EngineBlockRegistry implements BlockRegistry
{
    public function __construct(
        private readonly BlockTypeRepository $types,
        private readonly ?BlockTypeKind $starters = null,
        private readonly ?ThemeBlockRepository $records = null,
        private readonly ?ThemeBlockPlanner $planner = null,
        private readonly ?ThemeBlockWriter $writer = null,
    ) {
    }

    public function knows(string $theme): bool
    {
        return ($this->records ?? throw new \LogicException('Missing theme block storage.'))->knows($theme);
    }

    public function plan(string $theme, ThemeParts $parts, bool $restoreDeclined, bool $restore = false): array
    {
        $planner = $this->planner ?? throw new \LogicException('Missing theme block planner.');
        return $planner->plan($theme, $parts, $restoreDeclined, $restore, $this->reservedSlugs());
    }

    public function write(string $theme, ThemeParts $parts, array $plan): void
    {
        $writer = $this->writer ?? throw new \LogicException('Missing theme block writer.');
        $planner = $this->planner ?? throw new \LogicException('Missing theme block planner.');
        $writer->write($theme, $parts, $plan, fn (): array => $planner->plan(
            $theme,
            $parts,
            $plan['restoreDeclined'],
            $plan['restore'],
            $this->reservedSlugs(),
            countLacking: false,
        ));
    }

    public function assertFields(array $fields): array
    {
        return $this->types->assertBlockSchema($fields);
    }

    private function rows(): array
    {
        return $this->starters === null ? StarterBlockTypes::definitions()
            : array_column($this->starters->definitions(), 'payload');
    }

    public function reservedSlugs(?string $theme = null): array
    {
        $reserved = [...array_column($this->rows(), 'slug'), ...($this->starters?->hiddenSlugs() ?? [])];
        if ($theme === null || $this->records === null) {
            return $reserved;
        }
        try {
            $kept = $this->records->kept($theme);
        } catch (\Throwable) {
            return $reserved; // before the tables are there, during an upgrade: no theme has brought any
        }
        return array_values(array_diff($reserved, $kept));
    }

    public function pageValidator(array $blocks): \Closure
    {
        $rows = $this->rows();
        foreach ($blocks as $block) {
            $rows[] = [
                'slug' => $block->slug, 'schema' => $block->fields, 'flags' => $block->flags,
                'style_capabilities' => $block->styleCapabilities, 'style_targets' => $block->styleTargets,
            ];
        }
        // Pictures have already been checked on disk. No media or entry lookup on this site.
        $validator = new FieldValidator(blockTypes: $this->types->forValidation($rows));
        $schema = ContentTypeSchema::fromArray([['name' => 'blocks', 'type' => 'blocks']]);
        $providers = [];
        foreach ($this->starters?->gatedCapabilities() ?? [] as $id) {
            foreach ($this->starters->contributionsFor($id) as $definition) {
                $providers[$definition->definitionKey] = $id;
            }
        }
        return static function (
            array $items,
            array $missing,
            bool $absent,
        ) use (
            $validator,
            $schema,
            $providers,
        ): array {
            // A disabled pack's slugs are known. Only an absent pack could supply an unknown one.
            $defer = static fn (string $slug): bool => isset($providers[$slug])
                ? in_array($providers[$slug], $missing, true)
                : $absent;
            try {
                $validator->checkStarterPage($schema, ['blocks' => $items], $defer);
                return [];
            } catch (ValidationException $e) {
                return $e->errors();
            }
        };
    }
}
