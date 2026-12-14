<?php

declare(strict_types=1);

namespace Thallo\Core\Content\Blocks\Loss;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Extensions\Contracts\Tenancy\CurrentTenantResolver;
use Glueful\Extensions\Contracts\Tenancy\TenantContextRequiredException;
use Glueful\Extensions\Contracts\Tenancy\TenantContextRunner;
use Thallo\Tenancy\System\SystemFlags;

/** The workspaces a search looks through, by uuid; '' is a site without workspaces. */
final class LossWorkspaces
{
    public function __construct(
        private readonly ApplicationContext $context,
        private readonly SystemFlags $flags,
        private readonly ?CurrentTenantResolver $current = null,
        private readonly ?TenantContextRunner $runner = null,
    ) {
    }

    /** The one of this request. */
    public function here(): string
    {
        if (!$this->flags->tenancyEnabled()) {
            return '';
        }
        $uuid = $this->current?->tenantUuid($this->context) ?? '';
        return $uuid !== '' ? $uuid : throw new TenantContextRequiredException('a search for blocks');
    }

    /**
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public function in(string $workspace, callable $work): mixed
    {
        if ($workspace === '') {
            return $work();
        }
        return $this->runner === null
            ? throw new TenantContextRequiredException('a search for blocks')
            : $this->runner->runAsTenant($workspace, $work);
    }
}
