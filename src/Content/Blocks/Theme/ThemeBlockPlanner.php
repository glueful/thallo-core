<?php

declare(strict_types=1);

namespace Thallo\Core\Content\Blocks\Theme;

use Thallo\Contracts\ThemeBlocks\BlockConflict;
use Thallo\Contracts\ThemeBlocks\BlockPlan;
use Thallo\Contracts\ThemeBlocks\ThemeParts;
use Thallo\Core\Content\Blocks\BlockTypeRepository;
use Thallo\Core\Content\Blocks\Migration\BlockInstanceWalker;
use Thallo\Core\Content\Blocks\Migration\BlockMigrationRepository;
use Thallo\Core\Content\Blocks\Sources\DocumentRef;
use Thallo\Core\Content\Blocks\Sources\PublishedEntriesSource;

final readonly class ThemeBlockPlanner
{
    public function __construct(
        private ThemeBlockRepository $records,
        private BlockTypeRepository $types,
        private BlockMigrationRepository $migrations,
        private PublishedEntriesSource $published,
        private BlockInstanceWalker $walker,
    ) {
    }

    public function plan(
        string $theme,
        ThemeParts $parts,
        bool $restoreDeclined,
        bool $restore,
        array $reserved,
        bool $countLacking = true,
    ): array {
        $theme = strtolower($theme);
        $plans = $conflicts = $required = [];
        $needsWrite = false;
        // Include the input rows. An edit to Active, for instance, leaves the proposed definition identical.
        $mark = hash_init('sha256');
        hash_update($mark, serialize([$theme, $parts, $restoreDeclined, $restore]));
        foreach ($parts->problems as $problem) {
            $conflicts[] = new BlockConflict($problem['file'], null, $problem['message'], false, false);
        }
        foreach ($parts->blocks as $slug => $wanted) {
            $record = $wanted->slug === $slug ? $this->records->record($theme, $slug) : null;
            if ($wanted->slug !== $slug || in_array($slug, $reserved, true)) {
                // An extension that came later with a slug this theme brought here leaves the stored block as it
                // is (spec: "not touched"; the doctor names the clash). The theme keeps its other blocks.
                if ($wanted->slug === $slug && $record !== null && !$record['declined']) {
                    hash_update($mark, serialize(['reserved', $slug, $record]));
                    continue;
                }
                $conflicts[] = new BlockConflict(
                    $slug,
                    null,
                    "{$slug} is reserved by Thallo or an extension.",
                    false,
                    false,
                );
                continue;
            }
            $shape = $this->records->shape($slug);
            $row = $this->types->findBySlug($slug);
            hash_update($mark, serialize([$record, $shape, $row]));
            if (($record['declined'] ?? false) && !$restoreDeclined) {
                continue;
            }
            if ($row === null) {
                $needsWrite = true;
                $plans[] = new BlockPlan($wanted, BlockShape::introduced($wanted, $theme), [], true, true);
                continue;
            }
            if ($this->migrations->activeForType($row['uuid']) !== null) {
                $conflicts[] = new BlockConflict(
                    $slug,
                    null,
                    "Finish the migration of {$slug} in Settings › Block types before changing this theme.",
                    false,
                );
                continue;
            }

            $now = BlockShape::fromRow($row, $shape);
            $last = $record === null || $record['declined'] ? null : BlockShape::definition($record['applied']);
            $result = BlockUpdateRules::apply(
                $now,
                $wanted,
                // Even an old version can be this workspace's first use of the block.
                $restore && $last !== null ? $wanted : $last,
                $theme,
                $this->migratedAway($row, $record, $restore),
            );
            if ($result instanceof BlockConflict) {
                $conflicts[] = $result;
                continue;
            }
            // Sharing an unchanged block can still create an ownership record.
            $needsWrite = $needsWrite || $result->changes || $last?->toArray() !== $wanted->toArray()
                || $shape === null || $now->setBy !== $result->shape->setBy
                || $now->inactiveDefaults !== $result->shape->inactiveDefaults
                || $now->byThemes?->toArray() !== $result->shape->byThemes?->toArray();
            $plans[] = $result;
            if (!$countLacking) {
                continue;
            }
            $before = array_column($row['schema'], null, 'name');
            foreach ($result->stored->fields as $field) {
                $name = $field['name'];
                if (
                    ($field['required'] ?? false) && !isset($field['default'])
                    && !($before[$name]['required'] ?? false)
                ) {
                    $required[$slug][] = $name;
                }
            }
        }
        $lacking = $required === [] ? [] : $this->lacking($required);
        return [
            'needsWrite' => $needsWrite, 'plans' => $plans, 'conflicts' => $conflicts, 'lacking' => $lacking,
            'restoreDeclined' => $restoreDeclined, 'restore' => $restore, 'mark' => hash_final($mark),
        ];
    }

    /** A subsequent repair or an unrelated label change must not erase the fact of a migration. */
    private function migratedAway(array $row, ?array $record, bool $restore): array
    {
        $away = [];
        $declared = array_column($record['applied']['fields'] ?? [], null, 'name');
        foreach ($this->migrations->forType($row['uuid']) as $migration) {
            if ($migration['status'] === 'completed') {
                foreach ($migration['ops'] as $op) {
                    $name = $op['op'] === 'rename' ? $op['from'] : $op['name'];
                    // A genuinely new field may reuse a name removed before the previous definition.
                    // Restore and repairs of an already declared field must still respect that removal.
                    if (
                        $restore || $record === null || isset($declared[$name])
                        || $migration['created_at'] > $record['applied_at']
                    ) {
                        $away[] = $name;
                    }
                }
            }
        }
        return array_diff($away, array_column($row['schema'], 'name'));
    }

    /** Count each published page once per affected slug, even with several instances or missing fields. */
    private function lacking(array $required): array
    {
        $this->types->resetSchemaMemo();
        $counts = array_fill_keys(array_keys($required), 0);
        $this->published->each(function (DocumentRef $page) use ($required, &$counts): void {
            $missing = [];
            foreach ($this->walker->instances($page->fields, $page->schema) as [$slug, $data]) {
                foreach ($required[$slug] ?? [] as $name) {
                    if (in_array($data[$name] ?? null, [null, '', []], true)) {
                        $missing[$slug] = true;
                    }
                }
            }
            foreach ($missing as $slug => $_) {
                $counts[$slug]++;
            }
        });
        return $counts;
    }
}
