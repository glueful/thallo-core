<?php

declare(strict_types=1);

namespace Thallo\Core\Content\Blocks\Theme;

use Thallo\Contracts\Content\LiveContentLock;
use Thallo\Contracts\ThemeBlocks\BlockRegistry;
use Thallo\Contracts\ThemeBlocks\BlocksChangedMeanwhile;
use Thallo\Contracts\ThemeBlocks\ThemeParts;
use Thallo\Core\Content\Blocks\BlockTypeRepository;

final readonly class ThemeBlockWriter
{
    public function __construct(
        private ThemeBlockRepository $records,
        private BlockTypeRepository $types,
        private LiveContentLock $live,
        private \Glueful\Database\Connection $db,
    ) {
    }

    public function write(BlockRegistry $registry, string $theme, ThemeParts $parts, array $plan): void
    {
        if (!$this->db->withinTransaction()) {
            throw new \LogicException('The theme and its blocks must commit together.');
        }
        $this->live->whileWriting(function () use ($registry, $theme, $parts, $plan): void {
            $locked = $this->records->lock(array_keys($parts->blocks));
            $fresh = $registry->plan($theme, $parts, $plan['restoreDeclined'], $plan['restore']);
            if ($fresh['conflicts'] !== [] || serialize($fresh) !== serialize($plan)) {
                throw new BlocksChangedMeanwhile();
            }
            foreach ($fresh['plans'] as $block) {
                $definition = $block->stored;
                $slug = $definition->slug;
                $uuid = $locked[$slug] ?? null;
                if ($uuid === null) {
                    try {
                        $this->types->create(['schema' => $definition->fields] + $definition->toArray());
                    } catch (\PDOException $e) {
                        // An absent slug has no row to lock. Another creator may have won the unique index.
                        if ($e->getCode() === '23505') {
                            throw new BlocksChangedMeanwhile($e);
                        }
                        throw $e;
                    }
                } elseif ($block->changes) {
                    $this->types->updateSchema(
                        $uuid,
                        $definition->fields,
                        $definition->label,
                        $definition->icon,
                        $definition->description,
                        $definition->category,
                    );
                    $this->types->updateStyle(
                        $uuid,
                        $definition->styleCapabilities,
                        $definition->styleTargets,
                        $definition->flags,
                        $definition->starterContent,
                    );
                }
                $this->records->remember($theme, $parts->blocks[$slug], $block->shape, $uuid === null);
            }
        });
    }
}
