<?php

declare(strict_types=1);

namespace Thallo\Core\Content\Events;

use Glueful\Events\Contracts\BaseEvent;

final class BlockTypeDefaultsChanged extends BaseEvent
{
    public function __construct(public readonly string $slug)
    {
        parent::__construct();
    }
}
