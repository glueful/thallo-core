<?php

declare(strict_types=1);

namespace Thallo\Core\Content\Blocks\Theme;

use Glueful\Database\Connection;
use Thallo\Contracts\ThemeBlocks\BlockDefinition;
use Thallo\Contracts\ThemeBlocks\BlockShape;
use Thallo\Core\Content\Blocks\BlockTypeRepository;

/** Both tables follow the workspace of block_types. Never cache a row across workspaces or a lock. */
final readonly class ThemeBlockRepository
{
    public function __construct(private Connection $db)
    {
    }

    public function knows(string $theme): bool
    {
        return $this->db->table('theme_blocks')->where('theme', '=', strtolower($theme))->first() !== null;
    }

    public function record(string $theme, string $slug): ?array
    {
        $row = $this->db->table('theme_blocks')->where(['theme' => strtolower($theme), 'slug' => $slug])->first();
        if ($row !== null) {
            $row['applied'] = json_decode($row['applied'], true, flags: JSON_THROW_ON_ERROR);
        }
        return $row;
    }

    public function shape(string $slug): ?array
    {
        $row = $this->db->table('theme_block_shapes')->where('slug', '=', $slug)->first();
        if ($row !== null) {
            foreach (['shape', 'set_by'] as $key) {
                $row[$key] = json_decode($row[$key], true, flags: JSON_THROW_ON_ERROR);
            }
        }
        return $row;
    }

    /**
     * Which theme brought each block that one brought and the site has not deleted. A block the site made stays
     * the site's, whichever theme shares it.
     *
     * @return array<string,string> slug => theme
     */
    public function introducedBy(): array
    {
        $rows = $this->db->table('theme_blocks')->where('introduced', '=', true)->where('declined', '=', false)
            ->select(['slug', 'theme'])->orderBy('applied_at')->orderBy('theme')->get();
        $by = [];
        foreach ($rows as $row) {
            $by[(string) $row['slug']] ??= (string) $row['theme'];
        }
        return $by;
    }

    /** @return list<string> */
    public function introduced(): array
    {
        $rows = $this->db->table('theme_blocks')->where('introduced', '=', true)
            ->where('declined', '=', false)->select(['slug'])->get();
        return array_values(array_unique(array_column($rows, 'slug')));
    }

    /**
     * Lock the whole set before planning again. Deletion takes the same locks in the same order.
     * @return array<string,string> locked type UUID by slug
     */
    public function lock(array $slugs): array
    {
        if (!$this->db->withinTransaction()) {
            throw new \LogicException('Theme blocks must be written in the transaction that changes the theme.');
        }
        if ($slugs === []) {
            return [];
        }
        $ids = [];
        foreach (['block_types', 'theme_blocks', 'theme_block_shapes'] as $table) {
            $rows = $this->db->table($table)->whereIn('slug', $slugs)
                ->orderBy('slug')->orderBy('id')->lockForUpdate()->get();
            if ($table === 'block_types') {
                $ids = array_column($rows, 'uuid', 'slug');
            }
        }
        return $ids;
    }

    public function decline(string $slug, BlockTypeRepository $types): void
    {
        $this->db->transaction(function () use ($slug, $types): void {
            $this->lock([$slug]);
            $this->db->table('theme_blocks')->where('slug', '=', $slug)->update(['declined' => 1]);
            $this->db->table('theme_block_shapes')->where('slug', '=', $slug)->delete();
            $types->deleteBySlug($slug);
        });
    }

    public function remember(string $theme, BlockDefinition $wanted, BlockShape $shape, bool $created): void
    {
        $slug = $wanted->slug;
        $key = ['theme' => strtolower($theme), 'slug' => $slug];
        $prior = $this->record($theme, $slug);
        $applied = json_encode($wanted->toArray(), JSON_THROW_ON_ERROR);
        $values = [
            'applied' => $applied,
            'applied_at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s.u'),
            'declined' => 0,
        ];
        if ($prior === null) {
            $this->db->table('theme_blocks')->insert($key + $values + [
                'original' => $applied,
                'introduced' => (int) $created,
            ]);
        } elseif ($prior['declined'] || $prior['applied'] !== $wanted->toArray() || $created) {
            if ($created) {
                $values['introduced'] = 1;
            }
            $this->db->table('theme_blocks')->where($key)->update($values);
        }

        $data = [
            'byThemes' => $shape->byThemes?->toArray(),
            'inactiveDefaults' => $shape->inactiveDefaults,
        ];
        $current = $this->shape($slug);
        if ($current !== null && $current['shape'] === $data && $current['set_by'] === $shape->setBy) {
            return;
        }
        $values = [
            'shape' => json_encode($data, JSON_THROW_ON_ERROR),
            'set_by' => json_encode($shape->setBy, JSON_THROW_ON_ERROR),
        ];
        if ($current === null) {
            $this->db->table('theme_block_shapes')->insert(['slug' => $slug] + $values);
        } else {
            $this->db->table('theme_block_shapes')->where('slug', '=', $slug)->update($values);
        }
    }
}
