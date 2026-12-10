<?php

namespace Database\Seeders;

use App\Enums\PermissionName;
use App\Enums\RoleName;
use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class RoleAndPermissionSeeder extends Seeder
{
    public function run(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $guard = 'sanctum';

        foreach (PermissionName::cases() as $permission) {
            Permission::query()->firstOrCreate([
                'name' => $permission->value,
                'guard_name' => $guard,
            ]);
        }

        $rolePermissions = [
            RoleName::SUPER_ADMIN->value => [
                PermissionName::PLATFORM_SHOPS_VIEW_ANY->value,
                PermissionName::PLATFORM_SHOPS_VIEW->value,
                PermissionName::PLATFORM_SHOPS_CREATE->value,
                PermissionName::PLATFORM_SHOPS_UPDATE->value,
                PermissionName::PLATFORM_SHOPS_TRANSFER_OWNERSHIP->value,
            ],

            RoleName::OWNER->value => array_values(array_filter(
                PermissionName::tenantAssignableValues(),
                static fn (string $perm): bool => $perm !== PermissionName::BRANCHES_ACCESS_ALL->value
            )),

            RoleName::MANAGER->value => [
                PermissionName::SHOPS_VIEW->value,
                PermissionName::BRANCHES_VIEW->value,
                PermissionName::BRANCHES_UPDATE->value,
                PermissionName::USERS_VIEW->value,
                PermissionName::USERS_CREATE->value,
                PermissionName::USERS_UPDATE->value,
                PermissionName::USERS_ASSIGN_BRANCHES->value,
                PermissionName::AUDIT_LOGS_VIEW->value,
                PermissionName::INVENTORY_VIEW->value,
                PermissionName::INVENTORY_MANAGE->value,
                PermissionName::TRANSFERS_CREATE->value,
                PermissionName::TRANSFERS_ACCEPT->value,
                PermissionName::TRANSFERS_CANCEL->value,
                PermissionName::SALES_CREATE->value,
                PermissionName::SALES_VIEW->value,
                PermissionName::TREASURY_VIEW->value,
                PermissionName::MERCHANTS_VIEW->value,
                PermissionName::LEDGER_VIEW->value,
                PermissionName::SYNC_DEVICES_MANAGE->value,
                PermissionName::SYNC_SUBMIT->value,
                PermissionName::SYNC_VIEW->value,
            ],

            RoleName::CASHIER->value => [
                PermissionName::SHOPS_VIEW->value,
                PermissionName::BRANCHES_VIEW->value,
                PermissionName::INVENTORY_VIEW->value,
                PermissionName::SALES_CREATE->value,
                PermissionName::SALES_VIEW->value,
                PermissionName::TREASURY_VIEW->value,
                PermissionName::SYNC_SUBMIT->value,
                PermissionName::SYNC_VIEW->value,
            ],

            RoleName::ACCOUNTANT->value => [
                PermissionName::SHOPS_VIEW->value,
                PermissionName::BRANCHES_VIEW->value,
                PermissionName::AUDIT_LOGS_VIEW->value,
                PermissionName::SALES_VIEW->value,
                PermissionName::TREASURY_VIEW->value,
                PermissionName::TREASURY_MANAGE->value,
                PermissionName::MERCHANTS_VIEW->value,
                PermissionName::MERCHANTS_MANAGE->value,
                PermissionName::LEDGER_VIEW->value,
                PermissionName::LEDGER_POST->value,
                PermissionName::LEDGER_REVERSE->value,
                PermissionName::PERIOD_CLOSE->value,
                PermissionName::RECOVERY_RECONCILE->value,
            ],

            RoleName::WORKSHOP_MANAGER->value => [
                PermissionName::SHOPS_VIEW->value,
                PermissionName::BRANCHES_VIEW->value,
                PermissionName::INVENTORY_VIEW->value,
                PermissionName::WORKSHOP_MANAGE->value,
            ],

            RoleName::WAREHOUSE_KEEPER->value => [
                PermissionName::SHOPS_VIEW->value,
                PermissionName::BRANCHES_VIEW->value,
                PermissionName::INVENTORY_VIEW->value,
                PermissionName::INVENTORY_MANAGE->value,
                PermissionName::TRANSFERS_CREATE->value,
                PermissionName::TRANSFERS_ACCEPT->value,
                PermissionName::TRANSFERS_CANCEL->value,
                PermissionName::CONSIGNMENT_MANAGE->value,
            ],
        ];

        foreach ($rolePermissions as $roleName => $permissions) {
            /** @var Role $role */
            $role = Role::query()->firstOrCreate([
                'name' => $roleName,
                'guard_name' => $guard,
            ]);

            $role->syncPermissions($permissions);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
