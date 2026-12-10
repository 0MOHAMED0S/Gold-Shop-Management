<?php

namespace Database\Seeders;

use App\Enums\PermissionName;
use App\Enums\RoleName;
use App\Enums\ShopStatus;
use App\Enums\WastageLimitMode;
use App\Models\Branch;
use App\Models\BranchUser;
use App\Models\Shop;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use RuntimeException;

class DevelopmentShopSeeder extends Seeder
{
    public const DEV_PASSWORD = 'Password123!';

    public function run(): void
    {
        if (app()->isProduction()) {
            throw new RuntimeException('DevelopmentShopSeeder must never be executed in production.');
        }

        // 1. Platform Super Admin
        $superAdmin = User::query()->firstOrCreate(
            ['email' => 'superadmin@goldshop.local'],
            [
                'shop_id' => null,
                'employee_code' => null,
                'name' => 'Platform Super Admin',
                'phone' => '+201000000000',
                'password' => Hash::make(self::DEV_PASSWORD),
                'is_platform_admin' => true,
                'is_active' => true,
                'all_branches_access' => false,
                'email_verified_at' => now(),
            ]
        );
        $superAdmin->syncRoles([RoleName::SUPER_ADMIN->value]);

        // 2. Shop A (Type A: Branched Shop with Branch 1 & Branch 2)
        $shopA = Shop::query()->firstOrCreate(
            ['code' => 'SHOP-A'],
            [
                'name' => 'Al-Noor Gold & Jewelry (Shop A)',
                'slug' => 'shop-a',
                'has_branches' => true,
                'status' => ShopStatus::ACTIVE,
                'currency_code' => 'EGP',
                'timezone' => 'Africa/Cairo',
            ]
        );

        $shopA->settings()->firstOrCreate(
            ['shop_id' => $shopA->id],
            [
                'default_karat' => 21,
                'allowed_wastage_mg' => 200,
                'wastage_limit_mode' => WastageLimitMode::FIXED_MG,
                'require_owner_approval_above_wastage' => true,
                'allow_sale_on_closed_day' => false,
                'auto_open_next_period_on_close' => false,
                'receipt_delivery_enabled' => true,
            ]
        );

        $branch1 = Branch::query()->firstOrCreate(
            ['shop_id' => $shopA->id, 'code' => 'BR-01'],
            [
                'name' => 'Branch 1 - Downtown',
                'phone' => '+201000000101',
                'address' => '10 Khan El-Khalili St, Cairo',
                'is_main' => true,
                'is_active' => true,
            ]
        );

        $branch2 = Branch::query()->firstOrCreate(
            ['shop_id' => $shopA->id, 'code' => 'BR-02'],
            [
                'name' => 'Branch 2 - Zamalek',
                'phone' => '+201000000102',
                'address' => '25 Brazil St, Zamalek, Cairo',
                'is_main' => false,
                'is_active' => true,
            ]
        );

        $ownerA = $this->upsertShopUser($shopA, 'owner.a@goldshop.local', 'OWN-A01', 'Ahmed Hassan (Owner A)', RoleName::OWNER, true);
        $shopA->update(['owner_user_id' => $ownerA->id]);

        $managerA = $this->upsertShopUser($shopA, 'manager.a@goldshop.local', 'MGR-A01', 'Mahmoud Adel (Manager A)', RoleName::MANAGER, false);
        $this->assignBranch($shopA, $managerA, $branch1, true, $ownerA);
        $this->assignBranch($shopA, $managerA, $branch2, false, $ownerA);

        $cashierA = $this->upsertShopUser($shopA, 'cashier.a@goldshop.local', 'CSH-A01', 'Sara Ali (Cashier A)', RoleName::CASHIER, false);
        $this->assignBranch($shopA, $cashierA, $branch1, true, $ownerA);

        $this->upsertShopUser($shopA, 'accountant.a@goldshop.local', 'ACC-A01', 'Khaled Youssef (Accountant A)', RoleName::ACCOUNTANT, true);

        $workshopA = $this->upsertShopUser($shopA, 'workshop.a@goldshop.local', 'WKS-A01', 'Tarek Mansour (Workshop Manager A)', RoleName::WORKSHOP_MANAGER, false);
        $this->assignBranch($shopA, $workshopA, $branch1, true, $ownerA);

        $warehouseA = $this->upsertShopUser($shopA, 'warehouse.a@goldshop.local', 'WHS-A01', 'Omar Nabil (Warehouse Keeper A)', RoleName::WAREHOUSE_KEEPER, false);
        $this->assignBranch($shopA, $warehouseA, $branch1, true, $ownerA);
        $this->assignBranch($shopA, $warehouseA, $branch2, false, $ownerA);

        // 3. Shop B (Type B: Branchless Shop — ZERO branch records)
        $shopB = Shop::query()->firstOrCreate(
            ['code' => 'SHOP-B'],
            [
                'name' => 'Al-Amal Independent Gold (Shop B)',
                'slug' => 'shop-b',
                'has_branches' => false,
                'status' => ShopStatus::ACTIVE,
                'currency_code' => 'EGP',
                'timezone' => 'Africa/Cairo',
            ]
        );

        $shopB->settings()->firstOrCreate(
            ['shop_id' => $shopB->id],
            [
                'default_karat' => 21,
                'allowed_wastage_mg' => 200,
                'wastage_limit_mode' => WastageLimitMode::FIXED_MG,
                'require_owner_approval_above_wastage' => true,
                'allow_sale_on_closed_day' => false,
                'auto_open_next_period_on_close' => false,
                'receipt_delivery_enabled' => true,
            ]
        );

        $ownerB = $this->upsertShopUser($shopB, 'owner.b@goldshop.local', 'OWN-B01', 'Mona Samir (Owner B)', RoleName::OWNER, false);
        $shopB->update(['owner_user_id' => $ownerB->id]);

        $this->upsertShopUser($shopB, 'cashier.b@goldshop.local', 'CSH-B01', 'Yasser Kamal (Cashier B)', RoleName::CASHIER, false);
        $this->upsertShopUser($shopB, 'accountant.b@goldshop.local', 'ACC-B01', 'Nadia Farouk (Accountant B)', RoleName::ACCOUNTANT, false);

        $this->call([
            DevelopmentLedgerSeeder::class,
            DevelopmentInventorySeeder::class,
        ]);
    }

    private function upsertShopUser(
        Shop $shop,
        string $email,
        string $employeeCode,
        string $name,
        RoleName $role,
        bool $allBranchesAccess,
    ): User {
        $user = User::query()->firstOrCreate(
            ['email' => $email],
            [
                'shop_id' => $shop->id,
                'employee_code' => $employeeCode,
                'name' => $name,
                'password' => Hash::make(self::DEV_PASSWORD),
                'is_platform_admin' => false,
                'is_active' => true,
                'all_branches_access' => $shop->has_branches ? $allBranchesAccess : false,
                'email_verified_at' => now(),
            ]
        );

        $user->syncRoles([$role->value]);

        $allBranchesPerm = PermissionName::BRANCHES_ACCESS_ALL->value;
        if ($shop->has_branches && $allBranchesAccess) {
            $user->givePermissionTo($allBranchesPerm);
        } elseif ($user->hasDirectPermission($allBranchesPerm)) {
            $user->revokePermissionTo($allBranchesPerm);
        }

        return $user;
    }

    private function assignBranch(Shop $shop, User $user, Branch $branch, bool $isDefault, User $assignedBy): void
    {
        BranchUser::query()->updateOrCreate(
            [
                'branch_id' => $branch->id,
                'user_id' => $user->id,
            ],
            [
                'shop_id' => $shop->id,
                'is_default' => $isDefault,
                'is_active' => true,
                'assigned_by' => $assignedBy->id,
            ]
        );
    }
}
