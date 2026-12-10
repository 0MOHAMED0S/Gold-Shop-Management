<?php

namespace Tests\Feature;

use App\Enums\RoleName;
use App\Exceptions\TenantContextException;
use App\Jobs\Concerns\InteractsWithTenantContext;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Shop;
use App\Models\User;
use App\Services\Shop\ShopService;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use LogicException;
use RuntimeException;
use Tests\TestCase;

class DatabaseIntegrityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
    }

    public function test_composite_foreign_keys_block_cross_shop_branch_user_assignment_in_mysql(): void
    {
        $shopA = Shop::factory()->branched()->create();
        $shopB = Shop::factory()->branched()->create();

        $branchB = Branch::factory()->create(['shop_id' => $shopB->id]);
        $userA = User::factory()->forShop($shopA)->create();

        $this->expectException(QueryException::class);

        DB::table('branch_user')->insert([
            'shop_id' => $shopA->id,
            'branch_id' => $branchB->id,
            'user_id' => $userA->id,
            'is_default' => false,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_on_delete_restrict_prevents_hard_deleting_shop_with_branches_or_audit_logs(): void
    {
        $shop = Shop::factory()->branched()->create();
        Branch::factory()->create(['shop_id' => $shop->id]);

        $this->expectException(QueryException::class);
        DB::table('shops')->where('id', $shop->id)->delete();
    }

    public function test_audit_log_model_is_immutable(): void
    {
        $shop = Shop::factory()->branchless()->create();
        $log = AuditLog::query()->create([
            'shop_id' => $shop->id,
            'action' => 'test.immutable',
        ]);

        try {
            $log->update(['action' => 'tampered']);
            $this->fail('Expected LogicException on AuditLog update.');
        } catch (LogicException $e) {
            $this->assertStringContainsString('immutable', $e->getMessage());
        }

        $this->expectException(LogicException::class);
        $log->delete();
    }

    public function test_failed_transaction_rolls_back_all_shop_creation_writes(): void
    {
        $shopService = app(ShopService::class);
        $beforeCount = Shop::count();

        try {
            DB::transaction(function () use ($shopService): void {
                $shopService->createShop([
                    'code' => 'SHP-ROLLBACK',
                    'name' => 'Rollback Shop',
                    'has_branches' => true,
                    'initial_branch' => ['code' => 'BR-1', 'name' => 'Branch 1'],
                ]);

                throw new RuntimeException('Simulated downstream failure');
            });
            $this->fail('Expected RuntimeException');
        } catch (RuntimeException) {
            // expected
        }

        $this->assertSame($beforeCount, Shop::count());
        $this->assertDatabaseMissing('shops', ['code' => 'SHP-ROLLBACK']);
        $this->assertDatabaseMissing('branches', ['code' => 'BR-1']);
    }

    public function test_tenant_aware_job_validates_active_shop_and_branch_before_execution(): void
    {
        $shop = Shop::factory()->branched()->create();
        $branch = Branch::factory()->create(['shop_id' => $shop->id]);

        $job = new class($shop->id, $branch->id)
        {
            use InteractsWithTenantContext;

            public function __construct(int $shopId, ?int $branchId)
            {
                $this->initializeTenantContext($shopId, $branchId);
            }

            public function runCheck(): int
            {
                return $this->resolveValidatedTenantContext()->shopId;
            }
        };

        $this->assertSame($shop->id, $job->runCheck());

        // Suspend shop -> job rejects execution
        $shop->update(['status' => 'suspended']);
        $this->expectException(TenantContextException::class);
        $job->runCheck();
    }

    public function test_soft_deleted_branch_and_employee_codes_cannot_be_reused_per_no_reuse_policy(): void
    {
        $shop = Shop::factory()->branched()->create(['code' => 'SHP-NOR']);
        $owner = User::factory()->forShop($shop)->allBranches()->create();
        $owner->assignRole(RoleName::OWNER->value);

        $branch = Branch::factory()->create(['shop_id' => $shop->id, 'code' => 'BR-OLD']);
        $branch->delete();

        $employee = User::factory()->forShop($shop)->create([
            'employee_code' => 'EMP-OLD',
            'email' => 'old.emp@shop.local',
        ]);
        $employee->delete();

        Sanctum::actingAs($owner);

        $this->postJson('/api/v1/shops/branches', [
            'code' => 'BR-OLD',
            'name' => 'Attempted Reuse Branch',
        ])->assertStatus(422);

        $this->postJson('/api/v1/shops/users', [
            'employee_code' => 'EMP-OLD',
            'name' => 'Attempted Reuse Employee',
            'email' => 'fresh@shop.local',
            'password' => 'Password123!',
            'roles' => [RoleName::CASHIER->value],
        ])->assertStatus(422);

        $this->postJson('/api/v1/shops/users', [
            'employee_code' => 'EMP-NEW',
            'name' => 'Attempted Reuse Email',
            'email' => 'old.emp@shop.local',
            'password' => 'Password123!',
            'roles' => [RoleName::CASHIER->value],
        ])->assertStatus(422);
    }
}
