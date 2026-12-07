<?php

declare(strict_types=1);

use Glueful\Database\Connection;
use Glueful\Database\Migrations\MigrationInterface;
use Glueful\Database\Schema\Interfaces\SchemaBuilderInterface;
use Glueful\Helpers\Utils;

/**
 * Costs get their own permissions, `commerce.costs.view` ("View costs") and `commerce.costs.edit`
 * ("Edit costs", which implies view) in Thallo's capability catalog, granted here to the global
 * roles superuser and administrator — never workspace_manager. Commerce 1.19 asks the host's
 * CostAccessPolicy whether the caller may see or set costs; Thallo answers from these.
 *
 * With workspaces on, the workspace role decides: a new install's config/tenancy.php gives owner
 * and admin both; an existing install's copy is the operator's and is never rewritten here.
 */
final class GrantCostPermissions implements MigrationInterface
{
    private const PERMISSIONS = [
        'commerce.costs.view' => 'View costs',
        'commerce.costs.edit' => 'Edit costs',
    ];

    private const ROLES = ['superuser', 'administrator'];

    private Connection $db;

    public function up(SchemaBuilderInterface $schema): void
    {
        $this->db = new Connection();
        $permissions = $this->ensurePermissions();
        foreach (self::ROLES as $slug) {
            $role = $this->roleUuid($slug);
            if ($role !== null) {
                $this->grant($role, $permissions);
            }
        }
    }

    public function down(SchemaBuilderInterface $schema): void
    {
        $this->db = new Connection();
        $permissions = array_column(
            $this->db->table('permissions')->select(['uuid'])
                ->whereIn('slug', array_keys(self::PERMISSIONS))->get(),
            'uuid',
        );
        if ($permissions === []) {
            return;
        }
        $this->db->table('role_permissions')->whereIn('permission_uuid', $permissions)->delete();
        $this->db->table('user_permissions')->whereIn('permission_uuid', $permissions)->delete();
        $this->db->table('permissions')->whereIn('uuid', $permissions)->delete();
    }

    public function getDescription(): string
    {
        return 'Add commerce.costs.view and commerce.costs.edit; grant them to superuser and administrator.';
    }

    /** @return array<string,string> slug => uuid */
    private function ensurePermissions(): array
    {
        $bySlug = [];
        foreach (
            $this->db->table('permissions')->select(['uuid', 'slug'])
                ->whereIn('slug', array_keys(self::PERMISSIONS))->get() as $row
        ) {
            $bySlug[(string) $row['slug']] = (string) $row['uuid'];
        }

        $insert = [];
        foreach (self::PERMISSIONS as $slug => $name) {
            if (isset($bySlug[$slug])) {
                continue;
            }
            $uuid = Utils::generateNanoID(12);
            $bySlug[$slug] = $uuid;
            $insert[] = [
                'uuid' => $uuid,
                'slug' => $slug,
                'name' => $name,
                'category' => 'commerce',
                'description' => $name,
                'is_system' => true,
            ];
        }
        if ($insert !== []) {
            $this->db->table('permissions')->insertBatch($insert);
        }

        return $bySlug;
    }

    private function roleUuid(string $slug): ?string
    {
        $row = $this->db->table('roles')->select(['uuid'])->where('slug', '=', $slug)->first();

        return is_array($row) ? (string) $row['uuid'] : null;
    }

    /** @param array<string,string> $permissions slug => uuid */
    private function grant(string $roleUuid, array $permissions): void
    {
        $held = [];
        foreach (
            $this->db->table('role_permissions')->select(['permission_uuid'])
                ->where('role_uuid', '=', $roleUuid)->get() as $row
        ) {
            $held[(string) $row['permission_uuid']] = true;
        }
        $new = [];
        foreach ($permissions as $permissionUuid) {
            if (!isset($held[$permissionUuid])) {
                $new[] = [
                    'uuid' => Utils::generateNanoID(12),
                    'role_uuid' => $roleUuid,
                    'permission_uuid' => $permissionUuid,
                ];
            }
        }
        if ($new !== []) {
            $this->db->table('role_permissions')->insertBatch($new);
        }
    }
}
