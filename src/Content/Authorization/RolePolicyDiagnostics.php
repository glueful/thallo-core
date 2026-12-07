<?php

declare(strict_types=1);

namespace Thallo\Core\Content\Authorization;

use Thallo\Contracts\Tenancy\RolePolicyDiagnostics as RolePolicyDiagnosticsContract;

final class RolePolicyDiagnostics implements RolePolicyDiagnosticsContract
{
    public function __construct(
        private readonly TenantRoleOverrideRepository $overrides,
        private readonly RoleMatrix $matrix,
    ) {
    }

    public function driftRows(): array
    {
        return $this->overrides->driftRows();
    }

    public function costCapabilityGaps(): array
    {
        return self::costCapabilityGapsIn($this->matrix->capabilities());
    }

    /**
     * @param array<string,list<string>> $matrix role slug => capabilities
     * @return list<string>
     */
    public static function costCapabilityGapsIn(array $matrix): array
    {
        $gaps = [];
        foreach ($matrix as $role => $capabilities) {
            if (
                in_array('commerce.manage', $capabilities, true)
                && !in_array('commerce.costs.view', $capabilities, true)
                && !in_array('commerce.costs.edit', $capabilities, true)
            ) {
                $gaps[] = (string) $role;
            }
        }

        return $gaps;
    }
}
