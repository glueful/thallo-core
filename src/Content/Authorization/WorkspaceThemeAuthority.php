<?php

declare(strict_types=1);

namespace Thallo\Core\Content\Authorization;

use Symfony\Component\HttpFoundation\Request;
use Thallo\Contracts\Themes\ThemeChangeAuthority;
use Thallo\Tenancy\System\SystemFlags;

/**
 * With workspaces on, changing the themes takes the permission that reaches every workspace, because
 * every one of them uses the same files. A single site is not asked for it: its administrators do not
 * hold it.
 */
final class WorkspaceThemeAuthority implements ThemeChangeAuthority
{
    public function __construct(
        private readonly SystemFlags $flags,
        private readonly AuthenticatedPrincipalResolver $principals,
        private readonly PermissionAuthority $permissions,
    ) {
    }

    public function allows(Request $request): bool
    {
        if (!$this->flags->enforcementActive()) {
            return true;
        }
        $principal = $this->principals->resolve($request);
        return $principal !== null && $this->permissions->can(
            $principal['uuid'],
            'tenancy.access_any',
            'thallo',
            $this->principals->aegisContext($request, $principal),
        );
    }
}
