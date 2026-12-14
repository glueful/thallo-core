<?php

declare(strict_types=1);

namespace Thallo\Core\Content\Pipeline\Listeners;

use Glueful\Cache\CacheStore;
use Thallo\Contracts\ThemeBlocks\BlockDefaults;
use Thallo\Core\Content\Blocks\BlockUsageScanner;
use Thallo\Core\Content\Events\BlockTypeDefaultsChanged;
use Thallo\Core\Content\Events\ModelUpdated;

final class PurgeBlockDefaults
{
    public function __construct(
        private readonly BlockDefaults $defaults,
        private readonly BlockUsageScanner $usage,
        private readonly CacheStore $cache,
        private readonly PurgeCdnListener $cdn,
    ) {
    }

    public function __invoke(BlockTypeDefaultsChanged $event): void
    {
        $this->defaults->changed();
        $tags = ['thallo:render:page', 'thallo:shop:catalog'];
        foreach ($this->usage->usage($event->slug)['per_type'] as $type) {
            $tags[] = 'thallo:type:' . $type['type'];
            ($this->cdn)(new ModelUpdated($type['type']));
        }
        $this->cache->invalidateTags($tags);
    }
}
