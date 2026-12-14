<?php

declare(strict_types=1);

namespace Thallo\Core\Content\Blocks\Loss;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Extensions\Contracts\Tenancy\CurrentTenantResolver;
use Glueful\Extensions\Contracts\Tenancy\TenantContextRequiredException;
use Glueful\Extensions\Contracts\Tenancy\TenantContextRunner;
use Thallo\Contracts\Themes\WorkspaceOutOfReach;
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

    /** Whether it is the one of this request. In a terminal none is. */
    public function isHere(string $workspace): bool
    {
        return $workspace === (string) ($this->flags->tenancyEnabled()
            ? $this->current?->tenantUuid($this->context)
            : '');
    }

    /**
     * @template T
     * @param callable(): T $work
     * @return T
     * @throws WorkspaceOutOfReach when the work could not even begin
     */
    public function in(string $workspace, callable $work): mixed
    {
        if (($workspace !== '') !== $this->flags->tenancyEnabled()) {
            throw new WorkspaceOutOfReach();
        }
        if ($workspace === '') {
            return $work();
        }
        if ($this->runner === null) {
            throw new TenantContextRequiredException('a search for blocks');
        }
        $hasBegun = false;
        try {
            return $this->runner->runAsTenant($workspace, static function () use ($work, &$hasBegun): mixed {
                $hasBegun = true;
                return $work();
            });
        } catch (\RuntimeException $e) {
            // The contract does not say how it refuses. A database that fails is no refusal.
            throw $hasBegun || $e instanceof \PDOException ? $e : new WorkspaceOutOfReach($e);
        }
    }
}
