<?php

namespace Tests\Feature\Sync;

use App\Enums\PermissionName;
use App\Enums\RoleName;
use App\Enums\SyncOperationStatus;
use App\Models\AuditLog;
use App\Models\BranchUser;
use App\Models\Invoice;
use App\Models\SyncOperation;
use App\Models\User;
use App\Services\Sync\SyncDeviceDrainService;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Spatie\Permission\Models\Role;
use Tests\Support\CreatesSyncFixtures;
use Tests\Support\TruncatesDatabaseTables;
use Tests\TestCase;

class OfflineSyncSecurityTest extends TestCase
{
    use CreatesSyncFixtures;
    use DatabaseTruncation;
    use TruncatesDatabaseTables;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
        config()->set('sync.inline_drain_enabled', true);
        $this->initIsolatedFakeReceiptStore();
    }

    protected function tearDown(): void
    {
        try {
            $this->cleanupIsolatedFakeReceiptStore();
            $this->truncateAllTables();
        } finally {
            parent::tearDown();
        }
    }

    /**
     * T-SYNC-10 (Part 1 — R-Q3 & Q6):
     * Verify `sync.devices.manage` is granted exclusively to Owner & Manager via seeder (no hardcoded role names),
     * Cashiers cannot register/update/revoke/activate devices, and device revocation freezes new & queued operations.
     */
    public function test_t_sync_10_device_management_rbac_and_revocation_lifecycle(): void
    {
        // Verify seeder permission mapping (R-Q3).
        $ownerRole = Role::findByName(RoleName::OWNER->value, 'sanctum');
        $managerRole = Role::findByName(RoleName::MANAGER->value, 'sanctum');
        $cashierRole = Role::findByName(RoleName::CASHIER->value, 'sanctum');
        $accountantRole = Role::findByName(RoleName::ACCOUNTANT->value, 'sanctum');

        $this->assertTrue($ownerRole->hasPermissionTo(PermissionName::SYNC_DEVICES_MANAGE->value));
        $this->assertTrue($managerRole->hasPermissionTo(PermissionName::SYNC_DEVICES_MANAGE->value));
        $this->assertFalse($cashierRole->hasPermissionTo(PermissionName::SYNC_DEVICES_MANAGE->value));
        $this->assertFalse($accountantRole->hasPermissionTo(PermissionName::SYNC_DEVICES_MANAGE->value));

        $fx = $this->createBranchedSyncShopFixture('SYNC-SEC1');
        $shop = $fx['shop'];
        $branch1 = $fx['branch1'];
        $branch2 = $fx['branch2'];
        $owner = $fx['owner'];
        $manager = $fx['manager'];
        $cashier = $fx['cashier'];
        $headers1 = ['X-Branch-Id' => (string) $branch1->id];
        $headers2 = ['X-Branch-Id' => (string) $branch2->id];

        // Cashier denied device registration (403).
        $this->actingAs($cashier)->postJson('/api/v1/sync/devices', [
            'device_code' => 'ROGUE-POS',
            'name' => 'Rogue Terminal',
        ], $headers1)->assertStatus(403);

        // Branch-1 manager cannot register a device in Branch 2 (403).
        $this->actingAs($manager)->postJson('/api/v1/sync/devices', [
            'device_code' => 'BR2-POS',
            'name' => 'Unauthorized Branch Device',
        ], $headers2)->assertStatus(403);

        // Manager registers device in Branch 1 (201).
        $device = $this->registerPosDeviceViaApi($manager, $branch1->id, 'POS-A', 'Branch 1 Counter');

        // Cashier cannot update, revoke, or activate the device (403).
        $this->actingAs($cashier)->patchJson("/api/v1/sync/devices/{$device->id}", ['name' => 'Hacked'])->assertStatus(403);
        $this->actingAs($cashier)->postJson("/api/v1/sync/devices/{$device->id}/revoke", ['reason' => 'Unauthorized'])->assertStatus(403);
        $this->actingAs($cashier)->postJson("/api/v1/sync/devices/{$device->id}/activate")->assertStatus(403);

        // Cashier queues seq 2 (waiting) before device is revoked.
        $this->createDirectAvailableGoldItem($shop, $branch1, 'REV-1', 1_000_000);
        $this->createDirectAvailableGoldItem($shop, $branch1, 'REV-2', 1_100_000);

        $this->actingAs($cashier)->postJson('/api/v1/sync/operations', [
            'device_code' => 'POS-A',
            'sequence_number' => 2,
            'client_created_at' => $this->recentIsoTimestamp(120),
            'payload' => ['item_codes' => ['REV-2']],
        ], $headers1)->assertStatus(202)->assertJsonPath('data.status', 'waiting');

        // Manager revokes device (mandatory reason).
        $this->actingAs($manager)->postJson("/api/v1/sync/devices/{$device->id}/revoke", [
            'reason' => 'Suspected device theft at Branch 1',
        ])->assertStatus(200)
            ->assertJsonPath('data.is_active', false)
            ->assertJsonPath('data.revoked_by', $manager->id)
            ->assertJsonPath('data.revocation_reason', 'Suspected device theft at Branch 1');

        // Double revoke returns 409 POS_DEVICE_ALREADY_REVOKED.
        $this->actingAs($manager)->postJson("/api/v1/sync/devices/{$device->id}/revoke", [
            'reason' => 'Duplicate revoke',
        ])->assertStatus(409)->assertJsonPath('error_code', 'POS_DEVICE_ALREADY_REVOKED');

        // Cashier cannot submit new operation to revoked device (403 POS_DEVICE_REVOKED)!
        $this->actingAs($cashier)->postJson('/api/v1/sync/operations', [
            'device_code' => 'POS-A',
            'sequence_number' => 1,
            'client_created_at' => $this->recentIsoTimestamp(130),
            'payload' => ['item_codes' => ['REV-1']],
        ], $headers1)->assertStatus(403)->assertJsonPath('error_code', 'POS_DEVICE_REVOKED');

        // Even if an op was waiting at seq=1, background sync:work skips revoked devices!
        $device->update(['last_processed_sequence' => 1]);
        $statsWhileRevoked = app(SyncDeviceDrainService::class)->drainPendingDevices(shopId: $shop->id);
        $this->assertSame(0, $statsWhileRevoked['operations_processed']);
        $this->assertSame(0, Invoice::query()->forShop($shop->id)->count());

        // Owner reactivates device -> queued seq 2 drains cleanly!
        $this->actingAs($owner)->postJson("/api/v1/sync/devices/{$device->id}/activate")
            ->assertStatus(200)
            ->assertJsonPath('data.is_active', true);

        $statsAfterActivate = app(SyncDeviceDrainService::class)->drainPendingDevices(shopId: $shop->id);
        $this->assertSame(1, $statsAfterActivate['succeeded']);
        $this->assertSame(1, Invoice::query()->forShop($shop->id)->count());
    }

    /**
     * T-SYNC-10 (Part 2 — Q4):
     * Employee deactivation or branch-access revocation AFTER queuing a WAITING operation and BEFORE drain
     * results in terminal REJECTED with zero financial posting, immutable audit log, and cursor advancement
     * so subsequent active employees' operations on the same device continue cleanly!
     */
    public function test_t_sync_10_q4_employee_deactivation_and_branch_revocation_mid_queue_rejects_and_advances_cursor(): void
    {
        $fx = $this->createBranchedSyncShopFixture('SYNC-Q4');
        $shop = $fx['shop'];
        $branch1 = $fx['branch1'];
        $owner = $fx['owner'];
        $cashierA = $fx['cashier'];
        $cashierB = $this->createSyncUser($shop, RoleName::CASHIER, 'CSHB', false, [$branch1], $branch1);
        $cashierC = $this->createSyncUser($shop, RoleName::CASHIER, 'CSHC', false, [$branch1], $branch1);
        $headers = ['X-Branch-Id' => (string) $branch1->id];

        $this->createDirectAvailableGoldItem($shop, $branch1, 'Q4-1', 1_000_000);
        $this->createDirectAvailableGoldItem($shop, $branch1, 'Q4-2', 1_100_000);
        $this->createDirectAvailableGoldItem($shop, $branch1, 'Q4-3', 1_200_000);
        $this->createDirectAvailableGoldItem($shop, $branch1, 'Q4-4', 1_300_000);

        $device = $this->registerPosDeviceViaApi($owner, $branch1->id, 'POS-Q4', 'Shared Terminal');

        // Cashier A queues seq 2 (will be deactivated before drain).
        $this->actingAs($cashierA)->postJson('/api/v1/sync/operations', [
            'device_code' => 'POS-Q4',
            'sequence_number' => 2,
            'client_created_at' => $this->recentIsoTimestamp(180),
            'payload' => ['item_codes' => ['Q4-2']],
        ], $headers)->assertStatus(202)->assertJsonPath('data.status', 'waiting');

        // Cashier B queues seq 3 (will have Branch 1 access revoked before drain).
        $this->actingAs($cashierB)->postJson('/api/v1/sync/operations', [
            'device_code' => 'POS-Q4',
            'sequence_number' => 3,
            'client_created_at' => $this->recentIsoTimestamp(170),
            'payload' => ['item_codes' => ['Q4-3']],
        ], $headers)->assertStatus(202)->assertJsonPath('data.status', 'waiting');

        // Cashier C queues seq 4 (remains active & authorized -> MUST succeed after seq 2 & seq 3 reject!).
        $this->actingAs($cashierC)->postJson('/api/v1/sync/operations', [
            'device_code' => 'POS-Q4',
            'sequence_number' => 4,
            'client_created_at' => $this->recentIsoTimestamp(160),
            'payload' => ['item_codes' => ['Q4-4']],
        ], $headers)->assertStatus(202)->assertJsonPath('data.status', 'waiting');

        // Deactivate Cashier A and revoke Cashier B's branch membership BEFORE seq 1 arrives!
        $cashierA->update(['is_active' => false]);
        BranchUser::query()
            ->where('shop_id', $shop->id)
            ->where('branch_id', $branch1->id)
            ->where('user_id', $cashierB->id)
            ->update(['is_active' => false]);

        // Now active Cashier C submits seq 1 -> cascades seq 1 (succeeded), seq 2 (rejected ACTOR_INACTIVE),
        // seq 3 (rejected ACTOR_BRANCH_ACCESS_REVOKED), seq 4 (succeeded)!
        $seq1Resp = $this->actingAs($cashierC)->postJson('/api/v1/sync/operations', [
            'device_code' => 'POS-Q4',
            'sequence_number' => 1,
            'client_created_at' => $this->recentIsoTimestamp(190),
            'payload' => ['item_codes' => ['Q4-1']],
        ], $headers);
        $seq1Resp->assertStatus(200)
            ->assertJsonPath('data.device_last_processed_sequence', 4)
            ->assertJsonPath('data.drained_sequences.0.status', 'succeeded')
            ->assertJsonPath('data.drained_sequences.1.status', 'rejected')
            ->assertJsonPath('data.drained_sequences.1.error_code', 'ACTOR_INACTIVE')
            ->assertJsonPath('data.drained_sequences.2.status', 'rejected')
            ->assertJsonPath('data.drained_sequences.2.error_code', 'ACTOR_BRANCH_ACCESS_REVOKED')
            ->assertJsonPath('data.drained_sequences.3.status', 'succeeded');

        // Strictly 2 invoices created (Q4-1 and Q4-4); ZERO invoices for Q4-2 or Q4-3!
        $this->assertSame(2, Invoice::query()->forShop($shop->id)->count());
        $this->assertSame(2, SyncOperation::query()->forShop($shop->id)->where('status', SyncOperationStatus::REJECTED)->count());
        $this->assertSame(2, AuditLog::query()->where('shop_id', $shop->id)->where('action', 'sync.operation.rejected')->count());
    }

    /**
     * T-SYNC-10 (Part 3): Cross-tenant isolation, cross-branch submission/visibility guards,
     * forged shop_id immunity, and Super Admin isolation.
     */
    public function test_t_sync_10_cross_tenant_cross_branch_forged_shop_id_and_super_admin_isolation(): void
    {
        $fxA = $this->createBranchedSyncShopFixture('SYNC-ISOA');
        $fxB = $this->createBranchedSyncShopFixture('SYNC-ISOB');

        $shopA = $fxA['shop'];
        $branchA1 = $fxA['branch1'];
        $branchA2 = $fxA['branch2'];
        $ownerA = $fxA['owner'];
        $cashierA1 = $fxA['cashier'];
        $cashierA2 = $this->createSyncUser($shopA, RoleName::CASHIER, 'CSHA2', false, [$branchA2], $branchA2);

        $shopB = $fxB['shop'];
        $branchB1 = $fxB['branch1'];
        $ownerB = $fxB['owner'];

        $this->createDirectAvailableGoldItem($shopA, $branchA1, 'ISO-1', 1_000_000);
        $deviceA1 = $this->registerPosDeviceViaApi($ownerA, $branchA1->id, 'POS-SHARED', 'Shop A Branch 1 POS');
        // Shop B registers identical device_code 'POS-SHARED' without collision!
        $deviceB1 = $this->registerPosDeviceViaApi($ownerB, $branchB1->id, 'POS-SHARED', 'Shop B Branch 1 POS');
        $this->assertNotSame($deviceA1->id, $deviceB1->id);

        // F-P4-05: Branch-2-only Cashier A2 probing Branch 1's device receives uniform 404 POS_DEVICE_NOT_FOUND
        // (indistinguishable from a non-existent device ID -> zero cross-branch existence oracle!).
        $this->actingAs($cashierA2)->postJson('/api/v1/sync/operations', [
            'device_id' => $deviceA1->id,
            'sequence_number' => 1,
            'client_created_at' => $this->recentIsoTimestamp(60),
            'payload' => ['item_codes' => ['ISO-1']],
        ], ['X-Branch-Id' => (string) $branchA2->id])->assertStatus(404)->assertJsonPath('error_code', 'POS_DEVICE_NOT_FOUND');

        // All-branches Owner (authorized for both branches) using Branch 1's device under Branch 2 context -> 403 POS_DEVICE_BRANCH_MISMATCH!
        $this->actingAs($ownerA)->postJson('/api/v1/sync/operations', [
            'device_id' => $deviceA1->id,
            'sequence_number' => 1,
            'client_created_at' => $this->recentIsoTimestamp(60),
            'payload' => ['item_codes' => ['ISO-1']],
        ], ['X-Branch-Id' => (string) $branchA2->id])->assertStatus(403)->assertJsonPath('error_code', 'POS_DEVICE_BRANCH_MISMATCH');

        // Cashier A1 sends forged shop_id = shopB->id -> ignored, operation commits strictly inside Shop A!
        $opResp = $this->actingAs($cashierA1)->postJson('/api/v1/sync/operations', [
            'shop_id' => $shopB->id,
            'device_code' => 'POS-SHARED',
            'sequence_number' => 1,
            'client_created_at' => $this->recentIsoTimestamp(50),
            'payload' => ['shop_id' => $shopB->id, 'item_codes' => ['ISO-1']],
        ], ['X-Branch-Id' => (string) $branchA1->id]);
        $opResp->assertStatus(200)
            ->assertJsonPath('data.shop_id', $shopA->id)
            ->assertJsonPath('data.branch_id', $branchA1->id);
        $opAId = (int) $opResp->json('data.id');

        // Branch-2-only Cashier A2 cannot view Branch 1's device, operation, or receipt delivery (403 & filtered index)!
        $this->actingAs($cashierA2)->getJson("/api/v1/sync/devices/{$deviceA1->id}")->assertStatus(403);
        $this->actingAs($cashierA2)->getJson("/api/v1/sync/operations/{$opAId}")->assertStatus(403);
        $this->actingAs($cashierA2)->getJson('/api/v1/sync/devices')->assertStatus(200)->assertJsonCount(0, 'data');
        $this->actingAs($cashierA2)->getJson('/api/v1/sync/operations')->assertStatus(200)->assertJsonCount(0, 'data');
        $this->actingAs($cashierA2)->getJson('/api/v1/receipts/deliveries')->assertStatus(200)->assertJsonCount(0, 'data');

        // Shop B Owner cannot view or manage Shop A's device or sync operation (403)!
        $this->actingAs($ownerB)->getJson("/api/v1/sync/devices/{$deviceA1->id}")->assertStatus(403);
        $this->actingAs($ownerB)->postJson("/api/v1/sync/devices/{$deviceA1->id}/revoke", ['reason' => 'Cross tenant attack'])->assertStatus(403);
        $this->actingAs($ownerB)->getJson("/api/v1/sync/operations/{$opAId}")->assertStatus(403);

        // Super Admin is strictly isolated from all tenant sync & receipt endpoints (403)!
        $superAdmin = User::factory()->create([
            'shop_id' => null,
            'is_platform_admin' => true,
            'is_active' => true,
        ]);
        $superAdmin->assignRole(RoleName::SUPER_ADMIN->value);

        $this->actingAs($superAdmin)->getJson('/api/v1/sync/devices')->assertStatus(403);
        $this->actingAs($superAdmin)->getJson('/api/v1/sync/operations')->assertStatus(403);
        $this->actingAs($superAdmin)->getJson('/api/v1/receipts/deliveries')->assertStatus(403);
    }
}
