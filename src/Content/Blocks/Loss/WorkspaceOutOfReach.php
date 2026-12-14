<?php

declare(strict_types=1);

namespace Thallo\Core\Content\Blocks\Loss;

/**
 * A search names a workspace that this request cannot work in: it is suspended or gone, the key is for another
 * one, or the site has had its workspaces switched on or off since.
 */
final class WorkspaceOutOfReach extends \RuntimeException
{
    public function __construct(?\Throwable $previous = null)
    {
        parent::__construct('This workspace cannot be reached from here.', 0, $previous);
    }
}
