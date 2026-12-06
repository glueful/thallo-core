<?php

declare(strict_types=1);

use Glueful\Database\Connection;
use Glueful\Database\Migrations\MigrationInterface;
use Glueful\Database\Schema\Interfaces\SchemaBuilderInterface;
use Glueful\Helpers\Utils;

/**
 * Webhooks get their own permissions, `webhooks.view` and `webhooks.manage` (Thallo's capability
 * catalog), granted here to the global roles superuser, administrator and workspace_manager. The
 * catalog sync on provision declares the same rows; this makes them and the grants exist at once.
 *
 * The framework's webhook controller checks `system.config.view` / `.edit`, which also gate its
 * extension manager (/v1/extensions: install, enable, disable). Thallo withholds `system.config`
 * from administrators, so only the superuser could manage webhooks. The admin's webhook routes now
 * require these instead, and `system.config` keeps guarding the extension manager. With workspaces
 * on, the workspace role decides (owner and admin hold both by default), and a caller without
 * `tenancy.manage` works only with the selected workspace's webhooks.
 */
final class GrantWebhookPermissions implements MigrationInterface
{
    private const PERMISSIONS = [
        'webhooks.view' => 'View webhooks',
        'webhooks.manage' => 'Manage webhooks',
    ];

    private const ROLES = ['superuser', 'administrator', 'workspace_manager'];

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
        return 'Add webhooks.view and webhooks.manage; grant them to superuser, administrator and workspace_manager.';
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
                'category' => 'Developers',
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
