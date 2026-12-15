<?php

declare(strict_types=1);

namespace Thallo\Core\Content\Blocks;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Cache\CacheStore;
use Thallo\Contracts\ThemeBlocks\BlockDefaults;
use Thallo\Tenancy\Cache\TenantCacheSegment;

final class BlockDefaultResolver implements BlockDefaults
{
    public function __construct(
        private readonly BlockTypeRepository $blocks,
        private readonly ApplicationContext $context,
        private readonly TenantCacheSegment $tenants,
        private readonly CacheStore $cache,
    ) {
    }

    public static function values(array $fields): array
    {
        $values = [];
        foreach ($fields as $field) {
            if (isset($field['default'])) {
                $values[$field['name']] = $field['default'];
            }
        }
        ksort($values);
        return $values;
    }

    public function fill(string $type, array $data, int $depth = 1, ?callable $onUse = null): array
    {
        $schema = $this->blocks->schemasBySlug()[$type] ?? null;
        foreach ($schema?->fields() ?? [] as $field) {
            $name = $field->name;
            $value = $data[$name] ?? null;
            if ($field->default !== null && in_array($value, [null, '', []], true)) {
                $data[$name] = $field->default;
                if ($onUse !== null) {
                    $onUse($type);
                }
            }
            if (
                $field->type !== 'blocks' || $depth >= BlockDepth::MAX
                || !is_array($value) || !array_is_list($value)
            ) {
                continue;
            }
            foreach ($value as $i => $child) {
                if (is_string($child['type'] ?? null) && is_array($child['data'] ?? null)) {
                    $data[$name][$i]['data'] = $this->fill($child['type'], $child['data'], $depth + 1, $onUse);
                }
            }
        }
        return $data;
    }

    public function fingerprint(array $types): string
    {
        $defaults = [];
        foreach ($types as $type) {
            $values = self::values($this->blocks->rowsBySlug()[$type]['schema'] ?? []);
            if ($values !== []) {
                $defaults[$type] = $values;
            }
        }
        ksort($defaults);
        return $defaults === [] ? '' : hash('sha256', json_encode($defaults, JSON_THROW_ON_ERROR));
    }

    private function key(): string
    {
        return $this->tenants->segment($this->context, 'block defaults') . 'thallo:block-defaults';
    }

    public function cacheMark(): string
    {
        $key = $this->key();
        $mark = $this->cache->get($key);
        if (is_string($mark)) {
            return $mark;
        }
        // An edit that commits during this read must keep its newer mark.
        $mark = $this->fingerprint(array_keys($this->blocks->rowsBySlug()));
        $this->cache->setNx($key, $mark, 86400);
        return $mark;
    }

    public function changed(): void
    {
        $this->blocks->resetSchemaMemo();
        $hasDefaults = $this->fingerprint(array_keys($this->blocks->rowsBySlug())) !== '';
        $key = $this->key();
        if (!$this->cache->set($key, $hasDefaults ? bin2hex(random_bytes(16)) : '', 86400)) {
            $this->cache->delete($key);
        }
    }
}
