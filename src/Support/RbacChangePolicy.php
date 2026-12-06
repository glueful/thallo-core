<?php

declare(strict_types=1);

namespace Thallo\Core\Support;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Extensions\Aegis\AegisPermissionProvider;
use Glueful\Extensions\Aegis\Models\Role;
use Glueful\Extensions\Aegis\Repositories\RoleRepository;

/**
 * Escalation policy for changing roles themselves and direct user permissions (the admin's
 * /v1/admin/rbac routes). User role assignment has its own policy, {@see UserRoleAssignmentPolicy}.
 *
 * The superuser may change any role but the superuser role. Anyone else may only:
 * - create or change roles below their own level, never superuser or workspace_manager;
 * - make a role inherit only from a role they could change;
 * - grant a role, or a user, only permissions they hold themselves;
 * - change the direct permissions of users below their own level, never their own.
 *
 * Every refusal is a {@see RoleAssignmentException} (403) and is written to the authority audit.
 */
final class RbacChangePolicy
{
    private ?RoleRepository $roles = null;

    public function __construct(
        private readonly ApplicationContext $context,
        private readonly AegisPermissionProvider $aegis,
        private readonly RoleAuthority $authority,
        private readonly AuthorityAudit $audit,
    ) {
    }

    public function assertCanCreateRole(string $actorUuid, ?int $level, ?string $parentUuid): void
    {
        if ($this->authority->isCanonicalSuperuser($actorUuid)) {
            return;
        }
        if (($level ?? 0) >= $this->maxLevel($actorUuid)) {
            $this->deny($actorUuid, null, 'role_level', 'You can only create roles below your own level.');
        }
        $this->assertCanInheritFrom($actorUuid, $parentUuid);
    }

    /** Changing a role's name, description, status or parent, or deleting it. */
    public function assertCanChangeRole(string $actorUuid, string $roleUuid, ?string $newParentUuid = null): void
    {
        $role = $this->requireRole($actorUuid, $roleUuid);
        if ($role->getSlug() === RoleAuthority::SUPERUSER) {
            $this->deny($actorUuid, $roleUuid, 'superuser_role', 'The superuser role cannot be changed.');
        }
        if ($this->authority->isCanonicalSuperuser($actorUuid)) {
            return;
        }
        if (!$this->mayChange($actorUuid, $role)) {
            $this->deny($actorUuid, $roleUuid, 'role_level', "You cannot change the role '{$role->getSlug()}'.");
        }
        $this->assertCanInheritFrom($actorUuid, $newParentUuid);
    }

    /**
     * @param list<string> $currentPermissionSlugs
     * @param list<string> $desiredPermissionSlugs
     */
    public function assertCanSetRolePermissions(
        string $actorUuid,
        string $roleUuid,
        array $currentPermissionSlugs,
        array $desiredPermissionSlugs,
    ): void {
        $this->assertCanChangeRole($actorUuid, $roleUuid);
        $this->assertHoldsAll(
            $actorUuid,
            $roleUuid,
            array_values(array_diff($desiredPermissionSlugs, $currentPermissionSlugs)),
        );
    }

    /** @param list<string> $addedPermissionSlugs empty when only revoking */
    public function assertCanChangeUserPermissions(
        string $actorUuid,
        string $targetUuid,
        array $addedPermissionSlugs,
    ): void {
        if ($this->authority->isCanonicalSuperuser($actorUuid)) {
            return;
        }
        if ($actorUuid === $targetUuid) {
            $this->deny($actorUuid, $targetUuid, 'self_change', 'You cannot change your own permissions.');
        }
        if ($this->maxLevel($targetUuid) >= $this->maxLevel($actorUuid)) {
            $this->deny(
                $actorUuid,
                $targetUuid,
                'target_level',
                'You can only change the permissions of users below your own level.',
            );
        }
        $this->assertHoldsAll($actorUuid, $targetUuid, $addedPermissionSlugs);
    }

    private function mayChange(string $actorUuid, Role $role): bool
    {
        return !in_array($role->getSlug(), [RoleAuthority::SUPERUSER, RoleAuthority::WORKSPACE_MANAGER], true)
            && $role->getLevel() < $this->maxLevel($actorUuid);
    }

    private function assertCanInheritFrom(string $actorUuid, ?string $parentUuid): void
    {
        if ($parentUuid === null || $parentUuid === '') {
            return;
        }
        $parent = $this->requireRole($actorUuid, $parentUuid);
        if (
            !$this->mayChange($actorUuid, $parent)
            || !$this->authority->actorHoldsAllPermissionsOf($actorUuid, $parent->getSlug())
        ) {
            $this->deny(
                $actorUuid,
                $parentUuid,
                'parent_role',
                "A role cannot inherit from '{$parent->getSlug()}'.",
            );
        }
    }

    /** @param list<string> $permissionSlugs */
    private function assertHoldsAll(string $actorUuid, ?string $targetUuid, array $permissionSlugs): void
    {
        if ($this->authority->isCanonicalSuperuser($actorUuid)) {
            return;
        }
        foreach ($permissionSlugs as $slug) {
            try {
                $held = $this->aegis->can($actorUuid, $slug, 'thallo');
            } catch (\Throwable) {
                $held = false;
            }
            if (!$held) {
                $this->deny($actorUuid, $targetUuid, 'permission_not_held', "You cannot grant '{$slug}'.");
            }
        }
    }

    private function requireRole(string $actorUuid, string $roleUuid): Role
    {
        $role = $this->roles()->findRoleByUuid($roleUuid);
        if ($role instanceof Role) {
            return $role;
        }
        $this->audit->record('security.rbac_change_denied', $actorUuid, $roleUuid, [
            'outcome' => 'denied',
            'reason' => 'unknown_role',
        ]);
        throw RoleAssignmentException::unprocessable('Unknown role.');
    }

    private function maxLevel(string $userUuid): int
    {
        $max = 0;
        foreach ($this->aegis->getUserRoles($userUuid) as $role) {
            if ($role instanceof Role && $role->isActive()) {
                $max = max($max, $role->getLevel());
            }
        }
        return $max;
    }

    private function deny(string $actorUuid, ?string $targetUuid, string $reason, string $message): never
    {
        $this->audit->record('security.rbac_change_denied', $actorUuid, $targetUuid, [
            'outcome' => 'denied',
            'reason' => $reason,
        ]);
        throw RoleAssignmentException::forbidden($message);
    }

    private function roles(): RoleRepository
    {
        return $this->roles ??= new RoleRepository(null, $this->context);
    }
}
