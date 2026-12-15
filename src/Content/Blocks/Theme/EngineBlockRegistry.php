<?php

declare(strict_types=1);

namespace Thallo\Core\Content\Blocks\Theme;

use Thallo\Contracts\ThemeBlocks\BlockRegistry;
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
    ) {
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

    public function reservedSlugs(): array
    {
        return [...array_column($this->rows(), 'slug'), ...($this->starters?->hiddenSlugs() ?? [])];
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
            try {
                $validator->validate($schema, ['blocks' => $items]);
                return [];
            } catch (ValidationException $e) {
                $errors = $e->errors();
                // A disabled pack's slugs are known. Only an absent pack could supply an unknown one.
                foreach ($errors as $path => $error) {
                    if ($missing === [] || !preg_match("/^unknown block type '([^']+)'$/D", $error, $match)) {
                        continue;
                    }
                    $provider = $providers[$match[1]] ?? null;
                    if ($provider === null ? $absent : in_array($provider, $missing, true)) {
                        unset($errors[$path]);
                    }
                }
                return $errors;
            }
        };
    }
}
