<?php

namespace Tests\Feature;

use App\Enums\RoleName;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Shop;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ShopAndBranchManagementTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
    }

    private function createSuperAdmin(): User
    {
        $admin = User::factory()->platformAdmin()->create();
        $admin->assignRole(RoleName::SUPER_ADMIN->value);

        return $admin;
    }

    public function test_super_admin_can_create_branched_and_branchless_shops_and_list_them(): void
    {
        Sanctum::actingAs($this->createSuperAdmin());

        $branchedRes = $this->postJson('/api/v1/admin/shops', [
            'code' => 'SHP-A',
            'name' => 'Shop A Gold',
            'has_branches' => true,
            'settings' => ['default_karat' => 21, 'allowed_wastage_mg' => 200],
            'owner' => [
                'name' => 'Owner A',
                'email' => 'owner.a@example.com',
                'password' => 'Password123!',
            ],
            'initial_branch' => [
                'code' => 'BR-01',
                'name' => 'Main Branch',
                'is_main' => true,
            ],
        ]);
        $branchedRes->assertCreated()
            ->assertJsonPath('data.code', 'SHP-A')
            ->assertJsonPath('data.has_branches', true)
            ->assertJsonPath('data.settings.allowed_wastage_mg', 200);

        $branchlessRes = $this->postJson('/api/v1/admin/shops', [
            'code' => 'SHP-B',
            'name' => 'Shop B Independent',
            'has_branches' => false,
            'owner' => [
                'name' => 'Owner B',
                'email' => 'owner.b@example.com',
                'password' => 'Password123!',
            ],
        ]);
        $branchlessRes->assertCreated()
            ->assertJsonPath('data.code', 'SHP-B')
            ->assertJsonPath('data.has_branches', false);

        $shopBId = $branchlessRes->json('data.id');
        $this->assertDatabaseCount('branches', 1);
        $this->assertDatabaseMissing('branches', ['shop_id' => $shopBId]);

        // Super Admin cannot create branchless shop with initial_branch
        $this->postJson('/api/v1/admin/shops', [
            'code' => 'SHP-BAD-BRANCH',
            'name' => 'Invalid Branchless Shop',
            'has_branches' => false,
            'initial_branch' => [
                'code' => 'BR-01',
                'name' => 'Disallowed Branch',
            ],
        ])->assertStatus(422);

        $this->getJson('/api/v1/admin/shops')
            ->assertOk()
            ->assertJsonCount(2, 'data');
    }

    public function test_branchless_shop_cannot_create_branches_until_explicitly_enabled_and_cannot_disable_with_branches(): void
    {
        $admin = $this->createSuperAdmin();
        $shopB = Shop::factory()->branchless()->create(['code' => 'SHP-B']);
        $ownerB = User::factory()->forShop($shopB)->create();
        $ownerB->assignRole(RoleName::OWNER->value);
        $shopB->update(['owner_user_id' => $ownerB->id]);

        Sanctum::actingAs($ownerB);

        // Cannot create branch while has_branches = false
        $this->postJson('/api/v1/shops/branches', [
            'code' => 'BR-01',
            'name' => 'Illegal Branch',
        ])->assertStatus(422)->assertJsonPath('error_code', 'BRANCHES_NOT_ENABLED');

        // Explicitly enable branches on shop configuration
        Sanctum::actingAs($admin);
        $this->patchJson("/api/v1/admin/shops/{$shopB->id}", [
            'has_branches' => true,
        ])->assertOk()->assertJsonPath('data.has_branches', true);

        // Now Owner can create a branch
        $ownerB->refresh();
        $ownerB->update(['all_branches_access' => true]);
        Sanctum::actingAs($ownerB);

        $this->postJson('/api/v1/shops/branches', [
            'code' => 'BR-01',
            'name' => 'First Authorized Branch',
            'is_main' => true,
        ])->assertCreated()->assertJsonPath('data.code', 'BR-01');

        // Cannot convert back to branchless while branches exist
        Sanctum::actingAs($admin);
        $this->patchJson("/api/v1/admin/shops/{$shopB->id}", [
            'has_branches' => false,
        ])->assertStatus(422)->assertJsonPath('error_code', 'ACTIVE_BRANCHES_EXIST');

        // Super Admin can inspect shop details and onboard an employee with mixed-case email/code normalization
        $this->getJson("/api/v1/admin/shops/{$shopB->id}")
            ->assertOk()
            ->assertJsonPath('data.code', 'SHP-B');

        $this->postJson("/api/v1/admin/shops/{$shopB->id}/employees", [
            'employee_code' => '  mgr-b01 ',
            'name' => 'Manager B',
            'email' => '  MGR.B@Example.COM ',
            'password' => 'Password123!',
            'roles' => [RoleName::MANAGER->value],
        ])->assertCreated()
            ->assertJsonPath('data.shop_id', $shopB->id)
            ->assertJsonPath('data.employee_code', 'MGR-B01')
            ->assertJsonPath('data.email', 'mgr.b@example.com');

        // Owner can view/update current shop settings, branches, and employees
        Sanctum::actingAs($ownerB);
        $this->getJson('/api/v1/shops/current')
            ->assertOk()
            ->assertJsonPath('data.code', 'SHP-B');

        $this->patchJson('/api/v1/shops/current', [
            'name' => 'Shop B Updated',
            'settings' => ['allowed_wastage_mg' => 150],
        ])->assertOk()
            ->assertJsonPath('data.name', 'Shop B Updated')
            ->assertJsonPath('data.settings.allowed_wastage_mg', 150);

        $branchId = $this->getJson('/api/v1/shops/branches')->assertOk()->json('data.0.id');
        $this->getJson("/api/v1/shops/branches/{$branchId}")->assertOk();
        $this->patchJson("/api/v1/shops/branches/{$branchId}", ['name' => 'Main Branch Renamed'])
            ->assertOk()
            ->assertJsonPath('data.name', 'Main Branch Renamed');

        $usersRes = $this->getJson('/api/v1/shops/users')->assertOk();
        $mgrId = collect($usersRes->json('data'))->firstWhere('employee_code', 'MGR-B01')['id'];

        $this->getJson("/api/v1/shops/users/{$mgrId}")->assertOk();
        $this->patchJson("/api/v1/shops/users/{$mgrId}", ['name' => 'Manager B Updated'])
            ->assertOk()
            ->assertJsonPath('data.name', 'Manager B Updated');

        $this->putJson("/api/v1/shops/users/{$mgrId}/branches", [
            'branches' => [['branch_id' => $branchId, 'is_default' => true, 'is_active' => true]],
        ])->assertOk()->assertJsonPath('data.branches.0.id', $branchId);

        $this->putJson("/api/v1/shops/users/{$mgrId}/roles", [
            'roles' => [RoleName::MANAGER->value, RoleName::CASHIER->value],
        ])->assertOk();
    }

    public function test_identical_branch_and_employee_codes_work_across_different_shops(): void
    {
        $shopA = Shop::factory()->branched()->create(['code' => 'SHP-A']);
        $ownerA = User::factory()->forShop($shopA)->allBranches()->create();
        $ownerA->assignRole(RoleName::OWNER->value);

        $shopB = Shop::factory()->branched()->create(['code' => 'SHP-B']);
        $ownerB = User::factory()->forShop($shopB)->allBranches()->create();
        $ownerB->assignRole(RoleName::OWNER->value);

        Sanctum::actingAs($ownerA);
        $this->postJson('/api/v1/shops/branches', ['code' => 'BR-01', 'name' => 'Shop A Branch 1'])->assertCreated();
        $this->postJson('/api/v1/shops/users', [
            'employee_code' => 'EMP-001',
            'name' => 'Cashier A',
            'email' => 'c1@a.local',
            'password' => 'Password123!',
            'roles' => [RoleName::CASHIER->value],
        ])->assertCreated();

        // Duplicate inside Shop A fails
        $this->postJson('/api/v1/shops/branches', ['code' => 'BR-01', 'name' => 'Duplicate Branch'])->assertStatus(422);

        Sanctum::actingAs($ownerB);
        // Same BR-01 and EMP-001 succeed cleanly inside Shop B
        $this->postJson('/api/v1/shops/branches', ['code' => 'BR-01', 'name' => 'Shop B Branch 1'])->assertCreated();
        $this->postJson('/api/v1/shops/users', [
            'employee_code' => 'EMP-001',
            'name' => 'Cashier B',
            'email' => 'c1@b.local',
            'password' => 'Password123!',
            'roles' => [RoleName::CASHIER->value],
        ])->assertCreated();
    }

    public function test_ownership_transfer_authorization_and_same_shop_rules(): void
    {
        $shopA = Shop::factory()->branched()->create();
        $ownerA = User::factory()->forShop($shopA)->allBranches()->create();
        $ownerA->assignRole(RoleName::OWNER->value);
        $shopA->update(['owner_user_id' => $ownerA->id]);

        $managerA = User::factory()->forShop($shopA)->create();
        $managerA->assignRole(RoleName::MANAGER->value);

        $shopB = Shop::factory()->branchless()->create();
        $employeeB = User::factory()->forShop($shopB)->create();

        // Manager cannot transfer ownership
        Sanctum::actingAs($managerA);
        $this->postJson('/api/v1/shops/current/transfer-ownership', [
            'owner_user_id' => $managerA->id,
        ])->assertForbidden();

        // Owner A cannot transfer ownership to Shop B employee or non-existent user (identical response prevents disclosure)
        Sanctum::actingAs($ownerA);
        $foreignRes = $this->postJson('/api/v1/shops/current/transfer-ownership', [
            'owner_user_id' => $employeeB->id,
        ])->assertForbidden()->assertJsonPath('error_code', 'CROSS_TENANT_ACCESS_DENIED');

        $missingRes = $this->postJson('/api/v1/shops/current/transfer-ownership', [
            'owner_user_id' => 999999,
        ])->assertForbidden()->assertJsonPath('error_code', 'CROSS_TENANT_ACCESS_DENIED');

        $this->assertSame($foreignRes->json('message'), $missingRes->json('message'));

        // Inactive same-shop user fails with 422 DomainException (not 500)
        $inactiveEmployeeA = User::factory()->forShop($shopA)->inactive()->create();
        $this->postJson('/api/v1/shops/current/transfer-ownership', [
            'owner_user_id' => $inactiveEmployeeA->id,
        ])->assertStatus(422)->assertJsonPath('error_code', 'INACTIVE_TARGET_USER');

        // Owner A can transfer ownership to Manager A
        $this->postJson('/api/v1/shops/current/transfer-ownership', [
            'owner_user_id' => $managerA->id,
        ])->assertOk()->assertJsonPath('data.owner_user_id', $managerA->id);

        $this->assertTrue($managerA->fresh()->hasRole(RoleName::OWNER->value));
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'shop.ownership_transferred',
            'shop_id' => $shopA->id,
        ]);
    }

    public function test_database_seeder_seeds_shop_a_and_shop_b_idempotently(): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->seed(DatabaseSeeder::class);

        $shopA = Shop::query()->where('code', 'SHOP-A')->firstOrFail();
        $shopB = Shop::query()->where('code', 'SHOP-B')->firstOrFail();

        $this->assertTrue($shopA->has_branches);
        $this->assertCount(2, $shopA->branches);
        $this->assertFalse($shopB->has_branches);
        $this->assertCount(0, $shopB->branches);
        $this->assertSame(2, Shop::count());
        $this->assertSame(10, User::count());
    }

    public function test_shop_settings_authorization_and_audit_logging_are_strictly_enforced(): void
    {
        $shop = Shop::factory()->branchless()->create(['code' => 'SHP-AUD']);
        $shop->settings()->create(['default_karat' => 21, 'allowed_wastage_mg' => 200]);

        // Employee with shops.update ONLY (no shops.settings.update)
        $shopUpdater = User::factory()->forShop($shop)->create();
        $shopUpdater->givePermissionTo(['shops.view', 'shops.update']);

        Sanctum::actingAs($shopUpdater);
        // Mixed payload via /current and /{shop} must reject settings mutation
        $this->patchJson('/api/v1/shops/current', [
            'name' => 'Allowed Name Change',
            'settings' => ['allowed_wastage_mg' => 999],
        ])->assertForbidden();

        $this->patchJson("/api/v1/shops/{$shop->id}", [
            'name' => 'Allowed Name Change',
            'settings' => ['allowed_wastage_mg' => 999],
        ])->assertForbidden();

        $this->assertSame(200, $shop->settings()->first()->allowed_wastage_mg);

        // Employee with shops.settings.update ONLY can update settings, not shop name
        $settingsUpdater = User::factory()->forShop($shop)->create();
        $settingsUpdater->givePermissionTo(['shops.view', 'shops.settings.update']);

        Sanctum::actingAs($settingsUpdater);
        $this->patchJson('/api/v1/shops/current', [
            'name' => 'Forbidden Name Change',
            'settings' => ['allowed_wastage_mg' => 175],
        ])->assertForbidden();

        $this->patchJson('/api/v1/shops/current', [
            'settings' => [
                'allowed_wastage_mg' => 175,
                'allow_sale_on_closed_day' => true,
            ],
        ])->assertOk()->assertJsonPath('data.settings.allowed_wastage_mg', 175);

        $audit = AuditLog::query()
            ->where('shop_id', $shop->id)
            ->where('action', 'shop.updated')
            ->latest('id')
            ->firstOrFail();

        $this->assertSame(200, $audit->old_values['settings']['allowed_wastage_mg']);
        $this->assertFalse($audit->old_values['settings']['allow_sale_on_closed_day']);
        $this->assertSame(175, $audit->new_values['settings']['allowed_wastage_mg']);
        $this->assertTrue($audit->new_values['settings']['allow_sale_on_closed_day']);
    }
}
