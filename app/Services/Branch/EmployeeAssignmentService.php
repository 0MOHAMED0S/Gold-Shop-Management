<?php

namespace App\Services\Branch;

use App\Enums\PermissionName;
use App\Enums\RoleName;
use App\Exceptions\BranchesNotEnabledForShopException;
use App\Exceptions\CrossTenantAccessException;
use App\Exceptions\InvalidBranchAssignmentException;
use App\Exceptions\InvalidDomainOperationException;
use App\Models\Branch;
use App\Models\BranchUser;
use App\Models\Shop;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use Illuminate\Support\Facades\DB;

class EmployeeAssignmentService
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
    ) {}

    public function createEmployee(Shop $shop, array $data, ?User $actor = null): User
    {
        return DB::transaction(function () use ($shop, $data, $actor): User {
            /** @var Shop $lockedShop */
            $lockedShop = Shop::query()->lockForUpdate()->findOrFail($shop->id);

            $roles = $data['roles'] ?? [];
            $this->assertTenantRolesOnly($roles);

            $branchAssignments = $data['branches'] ?? [];
            if ($branchAssignments !== [] && ! $lockedShop->has_branches) {
                throw new BranchesNotEnabledForShopException;
            }

            $allBranchesAccess = $lockedShop->has_branches && (bool) ($data['all_branches_access'] ?? false);

            $employee = User::query()->create([
                'shop_id' => $lockedShop->id,
                'employee_code' => isset($data['employee_code']) ? strtoupper(trim($data['employee_code'])) : null,
                'name' => trim($data['name']),
                'email' => strtolower(trim($data['email'])),
                'phone' => $data['phone'] ?? null,
                'password' => $data['password'],
                'is_platform_admin' => false,
                'is_active' => (bool) ($data['is_active'] ?? true),
                'all_branches_access' => $allBranchesAccess,
                'email_verified_at' => now(),
            ]);

            if ($roles !== []) {
                $employee->syncRoles($roles);
            }

            $this->syncAllBranchesPermission($employee, $allBranchesAccess);

            if ($branchAssignments !== []) {
                $this->syncBranchPivot($lockedShop, $employee, $branchAssignments, $actor);
            }

            $this->auditLogger->log(
                action: 'employee.created',
                auditable: $employee,
                shopId: $lockedShop->id,
                actor: $actor,
                newValues: [
                    'employee_code' => $employee->employee_code,
                    'email' => $employee->email,
                    'roles' => $roles,
                    'all_branches_access' => $employee->all_branches_access,
                    'branches' => $branchAssignments,
                ],
            );

            return $employee->fresh(['roles', 'branches']);
        }, 3);
    }

    public function updateEmployee(User $employee, array $data, ?User $actor = null): User
    {
        return DB::transaction(function () use ($employee, $data, $actor): User {
            if (! $employee->isTenantUser()) {
                throw new CrossTenantAccessException('Cannot modify platform administrator via tenant employee service.');
            }

            /** @var Shop $lockedShop */
            $lockedShop = Shop::query()->lockForUpdate()->findOrFail($employee->shop_id);

            /** @var User $lockedEmployee */
            $lockedEmployee = User::query()->lockForUpdate()->findOrFail($employee->id);

            if (! $lockedEmployee->isTenantUser()) {
                throw new CrossTenantAccessException('Cannot modify platform administrator via tenant employee service.');
            }

            $oldValues = $lockedEmployee->only(['name', 'phone', 'employee_code', 'is_active', 'all_branches_access']);

            $updatable = array_intersect_key($data, array_flip([
                'name',
                'phone',
                'employee_code',
                'is_active',
                'all_branches_access',
                'password',
            ]));

            if (isset($updatable['employee_code'])) {
                $updatable['employee_code'] = strtoupper(trim($updatable['employee_code']));
            }

            if (array_key_exists('all_branches_access', $updatable) && ! $lockedShop->has_branches) {
                $updatable['all_branches_access'] = false;
            }

            if ($updatable !== []) {
                $lockedEmployee->update($updatable);
            }

            if (array_key_exists('all_branches_access', $updatable)) {
                $this->syncAllBranchesPermission($lockedEmployee, (bool) $lockedEmployee->all_branches_access);
            }

            if (array_key_exists('is_active', $updatable) && ! $lockedEmployee->is_active) {
                $lockedEmployee->tokens()->delete();
            }

            $metadata = array_key_exists('password', $updatable) ? ['password_changed' => true] : [];

            $this->auditLogger->log(
                action: 'employee.updated',
                auditable: $lockedEmployee,
                shopId: $lockedEmployee->shop_id,
                actor: $actor,
                oldValues: $oldValues,
                newValues: $lockedEmployee->only(['name', 'phone', 'employee_code', 'is_active', 'all_branches_access']),
                metadata: $metadata,
            );

            return $lockedEmployee->fresh(['roles', 'branches']);
        }, 3);
    }

    /**
     * @param  list<string>  $roles
     */
    public function assignRoles(User $employee, array $roles, ?User $actor = null): User
    {
        $this->assertTenantRolesOnly($roles);

        return DB::transaction(function () use ($employee, $roles, $actor): User {
            /** @var User $lockedEmployee */
            $lockedEmployee = User::query()->lockForUpdate()->findOrFail($employee->id);

            if (! $lockedEmployee->isTenantUser()) {
                throw new CrossTenantAccessException('Cannot assign tenant roles to a platform administrator.');
            }

            $oldRoles = $lockedEmployee->getRoleNames()->values()->all();
            $lockedEmployee->syncRoles($roles);
            $this->syncAllBranchesPermission($lockedEmployee, (bool) $lockedEmployee->all_branches_access);

            $this->auditLogger->log(
                action: 'employee.roles_assigned',
                auditable: $lockedEmployee,
                shopId: $lockedEmployee->shop_id,
                actor: $actor,
                oldValues: ['roles' => $oldRoles],
                newValues: ['roles' => $roles],
            );

            return $lockedEmployee->fresh(['roles', 'branches']);
        }, 3);
    }

    /**
     * @param  list<array{branch_id: int, is_default?: bool, is_active?: bool}>  $assignments
     */
    public function assignBranches(User $employee, array $assignments, ?User $actor = null): User
    {
        return DB::transaction(function () use ($employee, $assignments, $actor): User {
            if (! $employee->isTenantUser()) {
                throw new CrossTenantAccessException('Platform administrators cannot be assigned to shop branches.');
            }

            /** @var Shop $lockedShop */
            $lockedShop = Shop::query()->lockForUpdate()->findOrFail($employee->shop_id);

            /** @var User $lockedEmployee */
            $lockedEmployee = User::query()->lockForUpdate()->findOrFail($employee->id);

            if (! $lockedShop->has_branches) {
                throw new BranchesNotEnabledForShopException;
            }

            $oldAssignments = BranchUser::query()
                ->where('user_id', $lockedEmployee->id)
                ->get(['branch_id', 'is_default', 'is_active'])
                ->toArray();

            $this->syncBranchPivot($lockedShop, $lockedEmployee, $assignments, $actor);

            $this->auditLogger->log(
                action: 'employee.branches_assigned',
                auditable: $lockedEmployee,
                shopId: $lockedShop->id,
                actor: $actor,
                oldValues: ['branches' => $oldAssignments],
                newValues: ['branches' => $assignments],
            );

            return $lockedEmployee->fresh(['roles', 'branches']);
        }, 3);
    }

    /**
     * @param  list<string>  $roles
     */
    private function assertTenantRolesOnly(array $roles): void
    {
        $allowed = array_map(static fn (RoleName $role): string => $role->value, RoleName::tenantRoles());

        foreach ($roles as $role) {
            if (! in_array($role, $allowed, true)) {
                throw InvalidDomainOperationException::invalidRoleAssignment($role);
            }
        }
    }

    private function syncAllBranchesPermission(User $employee, bool $enabled): void
    {
        $permission = PermissionName::BRANCHES_ACCESS_ALL->value;

        if ($enabled) {
            if (! $employee->hasDirectPermission($permission)) {
                $employee->givePermissionTo($permission);
            }
        } elseif ($employee->hasDirectPermission($permission)) {
            $employee->revokePermissionTo($permission);
        }
    }

    /**
     * @param  list<array{branch_id: int, is_default?: bool, is_active?: bool}>  $assignments
     */
    private function syncBranchPivot(Shop $shop, User $employee, array $assignments, ?User $actor): void
    {
        $branchIds = array_values(array_unique(array_map(
            static fn (array $item): int => (int) $item['branch_id'],
            $assignments
        )));

        if ($branchIds !== []) {
            $validBranchCount = Branch::query()
                ->where('shop_id', $shop->id)
                ->where('is_active', true)
                ->whereIn('id', $branchIds)
                ->count();

            if ($validBranchCount !== count($branchIds)) {
                throw new InvalidBranchAssignmentException(
                    'One or more branch IDs are inactive or do not belong to the employee\'s shop.'
                );
            }
        }

        $defaultCount = 0;
        foreach ($assignments as $item) {
            $isDefault = (bool) ($item['is_default'] ?? false);
            $isActive = (bool) ($item['is_active'] ?? true);

            if ($isDefault && ! $isActive) {
                throw new InvalidBranchAssignmentException('An inactive branch assignment cannot be marked as default.');
            }

            if ($isDefault) {
                $defaultCount++;
            }
        }

        if ($defaultCount > 1) {
            throw new InvalidBranchAssignmentException('Only one branch can be marked as default for an employee.');
        }

        BranchUser::query()->where('user_id', $employee->id)->delete();

        foreach ($assignments as $assignment) {
            BranchUser::query()->create([
                'shop_id' => $shop->id,
                'branch_id' => (int) $assignment['branch_id'],
                'user_id' => $employee->id,
                'is_default' => (bool) ($assignment['is_default'] ?? false),
                'is_active' => (bool) ($assignment['is_active'] ?? true),
                'assigned_by' => $actor?->id,
            ]);
        }
    }
}
