<?php

declare(strict_types=1);

namespace Thallo\Core\Http\Controllers;

use Glueful\Extensions\Aegis\Controllers\PermissionController;
use Glueful\Extensions\Aegis\Controllers\RoleController;
use Glueful\Extensions\Aegis\Http\DTOs\BatchAssignPermissionsData;
use Glueful\Extensions\Aegis\Http\DTOs\BatchRevokePermissionsData;
use Glueful\Extensions\Aegis\Http\DTOs\CreateRoleData;
use Glueful\Extensions\Aegis\Http\DTOs\RolePermissionsData;
use Glueful\Extensions\Aegis\Http\DTOs\UpdateRoleData;
use Glueful\Extensions\Aegis\Models\Permission;
use Glueful\Extensions\Aegis\Models\Role;
use Glueful\Extensions\Aegis\Repositories\PermissionRepository;
use Glueful\Extensions\Aegis\Repositories\RoleRepository;
use Glueful\Http\Response;
use Glueful\Routing\Attributes\ApiOperation;
use Glueful\Routing\Attributes\ApiResponse;
use Symfony\Component\HttpFoundation\Request;
use Thallo\Core\Support\ActorHelper;
use Thallo\Core\Support\RbacChangePolicy;
use Thallo\Core\Support\RoleAssignmentException;
use Thallo\Core\Support\RoleAuthority;

/**
 * The admin's role and permission changes, under {@see RbacChangePolicy}. Each write is checked here
 * and then done by glueful/aegis's own controller, so responses keep aegis's shape. Aegis's /rbac
 * routes are off in Thallo (`rbac.routes.enabled`): they checked a permission slug and nothing else.
 */
final class RbacAdminController
{
    public function __construct(
        private readonly RbacChangePolicy $policy,
        private readonly RoleController $roles,
        private readonly PermissionController $permissions,
        private readonly RoleRepository $roleRepository,
        private readonly PermissionRepository $permissionRepository,
        private readonly RoleAuthority $authority,
    ) {
    }

    #[ApiOperation(
        summary: 'Create a role',
        description: 'Requires `roles.create`. Below the superuser, the level must be below your own and '
            . 'the parent a role you could change.',
        tags: ['Roles and permissions'],
    )]
    #[ApiResponse(201, description: 'Role created.')]
    #[ApiResponse(403, description: 'Not allowed for your level.')]
    public function createRole(CreateRoleData $input, Request $request): Response
    {
        return $this->guarded(
            fn () => $this->policy->assertCanCreateRole($this->actor($request), $input->level, $input->parent_uuid),
            fn (): Response => $this->roles->create($input, $request),
        );
    }

    #[ApiOperation(
        summary: 'Update a role',
        description: 'Requires `roles.edit`. Below the superuser, only roles below your own level; the '
            . 'superuser role cannot be changed.',
        tags: ['Roles and permissions'],
    )]
    #[ApiResponse(200, description: 'Role updated.')]
    #[ApiResponse(403, description: 'Not allowed for your level.')]
    public function updateRole(UpdateRoleData $input, Request $request, string $uuid): Response
    {
        return $this->guarded(
            fn () => $this->policy->assertCanChangeRole($this->actor($request), $uuid, $input->parent_uuid),
            fn (): Response => $this->roles->update($input, $request),
        );
    }

    #[ApiOperation(
        summary: 'Delete a role',
        description: 'Requires `roles.delete`. Below the superuser, only roles below your own level.',
        tags: ['Roles and permissions'],
    )]
    #[ApiResponse(200, description: 'Role deleted.')]
    #[ApiResponse(403, description: 'Not allowed for your level.')]
    public function deleteRole(Request $request, string $uuid): Response
    {
        return $this->guarded(
            fn () => $this->policy->assertCanChangeRole($this->actor($request), $uuid),
            fn (): Response => $this->roles->delete($request),
        );
    }

    #[ApiOperation(
        summary: "Replace a role's permissions",
        description: 'Requires `roles.edit`. Below the superuser, only roles below your own level, and '
            . 'only permissions you hold yourself can be added.',
        tags: ['Roles and permissions'],
    )]
    #[ApiResponse(200, description: 'Role permissions replaced.')]
    #[ApiResponse(403, description: 'Not allowed for your level, or a permission you do not hold.')]
    #[ApiResponse(422, description: 'An unknown permission.')]
    public function replaceRolePermissions(RolePermissionsData $input, Request $request, string $uuid): Response
    {
        $role = $this->roleRepository->findRoleByUuid($uuid);
        if (!$role instanceof Role) {
            return Response::notFound('Role not found.');
        }
        $desired = [];
        foreach ($input->permission_uuids as $permissionUuid) {
            $permission = $this->permissionRepository->findPermissionByUuid((string) $permissionUuid);
            if (!$permission instanceof Permission) {
                return Response::validation(['permission_uuids' => 'Unknown permission.']);
            }
            $desired[] = $permission->getSlug();
        }

        return $this->guarded(
            fn () => $this->policy->assertCanSetRolePermissions(
                $this->actor($request),
                $uuid,
                $this->authority->rolePermissionSlugs($role->getSlug()),
                $desired,
            ),
            fn (): Response => $this->roles->replacePermissions($input, $request),
        );
    }

    #[ApiOperation(
        summary: 'Grant a user direct permissions',
        description: 'Requires `users.edit`. Below the superuser, never yourself, only users below your '
            . 'own level, and only permissions you hold yourself.',
        tags: ['Roles and permissions'],
    )]
    #[ApiResponse(200, description: 'Permissions granted.')]
    #[ApiResponse(403, description: 'Not allowed for this user or permission.')]
    public function grantUserPermissions(BatchAssignPermissionsData $input, Request $request): Response
    {
        $slugs = array_values(array_map(
            static fn (mixed $p): string => is_array($p) ? (string) ($p['permission'] ?? '') : '',
            $input->permissions,
        ));

        return $this->guarded(
            fn () => $this->policy->assertCanChangeUserPermissions($this->actor($request), $input->user_uuid, $slugs),
            fn (): Response => $this->permissions->batchAssign($input, $request),
        );
    }

    #[ApiOperation(
        summary: "Revoke a user's direct permissions",
        description: 'Requires `users.edit`. Below the superuser, never yourself and only users below your '
            . 'own level.',
        tags: ['Roles and permissions'],
    )]
    #[ApiResponse(200, description: 'Permissions revoked.')]
    #[ApiResponse(403, description: 'Not allowed for this user.')]
    public function revokeUserPermissions(BatchRevokePermissionsData $input, Request $request): Response
    {
        return $this->guarded(
            fn () => $this->policy->assertCanChangeUserPermissions($this->actor($request), $input->user_uuid, []),
            fn (): Response => $this->permissions->batchRevoke($input, $request),
        );
    }

    /**
     * @param callable(): void $check
     * @param callable(): Response $write
     */
    private function guarded(callable $check, callable $write): Response
    {
        try {
            $check();
        } catch (RoleAssignmentException $e) {
            if ($e->status === 422) {
                return Response::validation(['role' => $e->getMessage()]);
            }
            return Response::error($e->getMessage(), Response::HTTP_FORBIDDEN, ['code' => 'FORBIDDEN']);
        }

        return $write();
    }

    private function actor(Request $request): string
    {
        return ActorHelper::uuidFromRequest($request) ?? '';
    }
}
