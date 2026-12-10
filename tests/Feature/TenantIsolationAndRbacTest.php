<?php

namespace Tests\Feature;

use App\Enums\PermissionName;
use App\Enums\RoleName;
use App\Exceptions\InvalidDomainOperationException;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\BranchUser;
use App\Models\Shop;
use App\Models\User;
use App\Services\Branch\EmployeeAssignmentService;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TenantIsolationAndRbacTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
    }

    public function test_super_admin_cannot_access_tenant_operational_endpoints_and_tenants_cannot_access_admin(): void
    {
        $superAdmin = User::factory()->platformAdmin()->create();
        $superAdmin->assignRole(RoleName::SUPER_ADMIN->value);

        $shopA = Shop::factory()->branchless()->create();
        $ownerA = User::factory()->forShop($shopA)->create();
        $ownerA->assignRole(RoleName::OWNER->value);

        Sanctum::actingAs($superAdmin);
        $this->getJson('/api/v1/shops/current')
            ->assertForbidden()
            ->assertJsonPath('error_code', 'TENANT_CONTEXT_REQUIRED');
        $this->getJson('/api/v1/shops/branches')
            ->assertForbidden()
            ->assertJsonPath('error_code', 'TENANT_CONTEXT_REQUIRED');

        Sanctum::actingAs($ownerA);
        $this->getJson('/api/v1/admin/shops')
            ->assertForbidden()
            ->assertJsonPath('error_code', 'PLATFORM_ADMIN_REQUIRED');
    }

    public function test_cross_tenant_url_tampering_and_assignment_attempts_are_rejected(): void
    {
        $shopA = Shop::factory()->branched()->create(['code' => 'SHP-A']);
        $branchA1 = Branch::factory()->main()->create(['shop_id' => $shopA->id, 'code' => 'BR-1']);
        $ownerA = User::factory()->forShop($shopA)->allBranches()->create();
        $ownerA->assignRole(RoleName::OWNER->value);
        $cashierA = User::factory()->forShop($shopA)->create();
        $cashierA->assignRole(RoleName::CASHIER->value);

        $shopB = Shop::factory()->branched()->create(['code' => 'SHP-B']);
        $branchB1 = Branch::factory()->main()->create(['shop_id' => $shopB->id, 'code' => 'BR-1']);
        $userB = User::factory()->forShop($shopB)->create();
        $userB->assignRole(RoleName::CASHIER->value);

        Sanctum::actingAs($ownerA);

        // Cannot access Shop B by changing ID in URL
        $this->getJson("/api/v1/shops/{$shopB->id}")->assertForbidden();
        $this->patchJson("/api/v1/shops/{$shopB->id}", ['name' => 'Hacked'])->assertForbidden();

        // Cannot view/update Shop B branch or user
        $this->getJson("/api/v1/shops/branches/{$branchB1->id}")->assertForbidden();
        $this->patchJson("/api/v1/shops/branches/{$branchB1->id}", ['name' => 'Hacked'])->assertForbidden();
        $this->getJson("/api/v1/shops/users/{$userB->id}")->assertForbidden();
        $this->patchJson("/api/v1/shops/users/{$userB->id}", ['name' => 'Hacked'])->assertForbidden();

        // Cannot assign a Shop A employee to Shop B's branch
        $this->putJson("/api/v1/shops/users/{$cashierA->id}/branches", [
            'branches' => [['branch_id' => $branchB1->id, 'is_default' => true]],
        ])->assertStatus(422)->assertJsonPath('error_code', 'INVALID_BRANCH_ASSIGNMENT');

        // Cannot pass shop_id in payload to create employee inside Shop B
        $created = $this->postJson('/api/v1/shops/users', [
            'shop_id' => $shopB->id,
            'employee_code' => 'EMP-NEW',
            'name' => 'Created User',
            'email' => 'created@shopa.local',
            'password' => 'Password123!',
            'roles' => [RoleName::CASHIER->value],
            'branches' => [['branch_id' => $branchA1->id, 'is_default' => true]],
        ]);
        $created->assertCreated()->assertJsonPath('data.shop_id', $shopA->id);

        // Cannot escalate tenant user to super_admin
        $this->putJson("/api/v1/shops/users/{$cashierA->id}/roles", [
            'roles' => [RoleName::SUPER_ADMIN->value],
        ])->assertStatus(422);
    }

    public function test_branch_access_isolation_and_unified_operating_context(): void
    {
        $shopA = Shop::factory()->branched()->create(['code' => 'SHP-A']);
        $branch1 = Branch::factory()->main()->create(['shop_id' => $shopA->id, 'code' => 'BR-1']);
        $branch2 = Branch::factory()->create(['shop_id' => $shopA->id, 'code' => 'BR-2']);

        $cashierB1 = User::factory()->forShop($shopA)->create();
        $cashierB1->assignRole(RoleName::CASHIER->value);
        BranchUser::query()->create([
            'shop_id' => $shopA->id,
            'branch_id' => $branch1->id,
            'user_id' => $cashierB1->id,
            'is_default' => true,
            'is_active' => true,
        ]);

        $multiBranchManager = User::factory()->forShop($shopA)->create();
        $multiBranchManager->assignRole(RoleName::MANAGER->value);
        BranchUser::query()->create([
            'shop_id' => $shopA->id,
            'branch_id' => $branch1->id,
            'user_id' => $multiBranchManager->id,
            'is_default' => false,
            'is_active' => true,
        ]);
        BranchUser::query()->create([
            'shop_id' => $shopA->id,
            'branch_id' => $branch2->id,
            'user_id' => $multiBranchManager->id,
            'is_default' => false,
            'is_active' => true,
        ]);

        // Cashier restricted to Branch 1 sees only Branch 1 (in /branches AND /shops/current) and cannot switch to Branch 2
        Sanctum::actingAs($cashierB1);
        $this->getJson('/api/v1/shops/branches')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $branch1->id);

        $this->getJson('/api/v1/shops/current')
            ->assertOk()
            ->assertJsonCount(1, 'data.branches')
            ->assertJsonPath('data.branches.0.id', $branch1->id);

        $this->getJson("/api/v1/shops/{$shopA->id}")
            ->assertOk()
            ->assertJsonCount(1, 'data.branches')
            ->assertJsonPath('data.branches.0.id', $branch1->id);

        $this->getJson('/api/v1/shops/branches/'.$branch2->id)->assertForbidden();
        $this->getJson('/api/v1/shops/branch-context', ['X-Branch-Id' => (string) $branch2->id])
            ->assertForbidden()
            ->assertJsonPath('error_code', 'BRANCH_ACCESS_DENIED');

        $this->getJson('/api/v1/shops/branch-context')
            ->assertOk()
            ->assertJsonPath('data.branch_id', $branch1->id)
            ->assertJsonPath('data.scope', 'branch');

        // Multi-branch user with no default requires explicit X-Branch-Id on branch-context route
        Sanctum::actingAs($multiBranchManager);
        $this->getJson('/api/v1/shops/branch-context')
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'BRANCH_CONTEXT_REQUIRED');

        $this->getJson('/api/v1/shops/branch-context', ['X-Branch-Id' => (string) $branch2->id])
            ->assertOk()
            ->assertJsonPath('data.branch_id', $branch2->id);

        // Branchless shop passes branch-context route seamlessly with branch_id = null
        $shopB = Shop::factory()->branchless()->create(['code' => 'SHP-B']);
        $cashierB = User::factory()->forShop($shopB)->create();
        $cashierB->assignRole(RoleName::CASHIER->value);

        Sanctum::actingAs($cashierB);
        $this->getJson('/api/v1/shops/branch-context')
            ->assertOk()
            ->assertJsonPath('data.shop_id', $shopB->id)
            ->assertJsonPath('data.branch_id', null)
            ->assertJsonPath('data.scope', 'shop');

        // Sending X-Branch-Id for a branchless shop fails cleanly
        $this->getJson('/api/v1/shops/operating-context', ['X-Branch-Id' => (string) $branch1->id])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'BRANCH_NOT_SUPPORTED');
    }

    public function test_multi_role_employee_combines_granular_permissions_and_audit_logs_are_tenant_scoped(): void
    {
        $shopA = Shop::factory()->branchless()->create();
        $ownerA = User::factory()->forShop($shopA)->create();
        $ownerA->assignRole(RoleName::OWNER->value);

        $hybridUser = User::factory()->forShop($shopA)->create();
        $hybridUser->assignRole([RoleName::CASHIER->value, RoleName::WAREHOUSE_KEEPER->value]);

        $this->assertTrue($hybridUser->can(PermissionName::SALES_CREATE->value));
        $this->assertTrue($hybridUser->can(PermissionName::TRANSFERS_CREATE->value));
        $this->assertFalse($hybridUser->can(PermissionName::WORKSHOP_APPROVE_WASTAGE->value));

        $shopB = Shop::factory()->branchless()->create();
        $ownerB = User::factory()->forShop($shopB)->create();
        $ownerB->assignRole(RoleName::OWNER->value);

        AuditLog::query()->create(['shop_id' => $shopA->id, 'actor_user_id' => $ownerA->id, 'action' => 'shop_a.event']);
        AuditLog::query()->create(['shop_id' => $shopB->id, 'actor_user_id' => $ownerB->id, 'action' => 'shop_b.event']);

        Sanctum::actingAs($ownerA);
        $res = $this->getJson('/api/v1/shops/audit-logs')->assertOk();
        $actions = collect($res->json('data'))->pluck('action')->all();

        $this->assertContains('shop_a.event', $actions);
        $this->assertNotContains('shop_b.event', $actions);
    }

    public function test_branch_restricted_manager_sees_only_assigned_branch_audit_logs_and_owner_respects_all_branches_flag(): void
    {
        $shop = Shop::factory()->branched()->create(['code' => 'SHP-ISO']);
        $branch1 = Branch::factory()->main()->create(['shop_id' => $shop->id, 'code' => 'BR-1']);
        $branch2 = Branch::factory()->create(['shop_id' => $shop->id, 'code' => 'BR-2']);

        // Owner or Accountant explicitly created with all_branches_access = false must remain restricted to Branch 1
        $restrictedOwner = User::factory()->forShop($shop)->create(['all_branches_access' => false]);
        $restrictedOwner->assignRole(RoleName::OWNER->value);
        BranchUser::query()->create([
            'shop_id' => $shop->id,
            'branch_id' => $branch1->id,
            'user_id' => $restrictedOwner->id,
            'is_default' => true,
            'is_active' => true,
        ]);

        $this->assertFalse($restrictedOwner->hasAllBranchesAccess());

        AuditLog::query()->create(['shop_id' => $shop->id, 'branch_id' => $branch1->id, 'action' => 'branch1.event']);
        AuditLog::query()->create(['shop_id' => $shop->id, 'branch_id' => $branch2->id, 'action' => 'branch2.event']);
        AuditLog::query()->create(['shop_id' => $shop->id, 'branch_id' => null, 'action' => 'shop_global.event']);

        Sanctum::actingAs($restrictedOwner);

        // Cannot view Branch 2 or switch X-Branch-Id to Branch 2 even with Owner role
        $this->getJson("/api/v1/shops/branches/{$branch2->id}")->assertForbidden();
        $this->getJson('/api/v1/shops/branch-context', ['X-Branch-Id' => (string) $branch2->id])->assertForbidden();

        // Audit logs must include only Branch 1 logs
        $auditRes = $this->getJson('/api/v1/shops/audit-logs')->assertOk();
        $actions = collect($auditRes->json('data'))->pluck('action')->all();

        $this->assertContains('branch1.event', $actions);
        $this->assertNotContains('branch2.event', $actions);
        $this->assertNotContains('shop_global.event', $actions);

        // Direct service rejection of super_admin role throws InvalidDomainOperationException (HTTP 422), not 500
        $service = app(EmployeeAssignmentService::class);
        $this->expectException(InvalidDomainOperationException::class);
        $service->assignRoles($restrictedOwner, [RoleName::SUPER_ADMIN->value]);
    }
}
