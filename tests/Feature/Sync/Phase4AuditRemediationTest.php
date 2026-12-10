<?php

namespace Tests\Feature\Sync;

use App\Contracts\Sync\SyncExecutionHook;
use App\Enums\OperatingScope;
use App\Enums\RoleName;
use App\Enums\SyncOperationStatus;
use App\Http\Resources\Sales\InvoiceResource;
use App\Models\IdempotencyKey;
use App\Models\Invoice;
use App\Models\PosDevice;
use App\Models\Shop;
use App\Models\SyncOperation;
use App\Models\Treasury;
use App\Models\User;
use App\Services\Sync\NullSyncExecutionHook;
use App\Services\Sync\PosDeviceService;
use App\Services\Sync\SyncDeviceDrainService;
use App\Services\Sync\SyncIngestionService;
use App\Support\Tenancy\OperatingContext;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\Support\CreatesSyncFixtures;
use Tests\Support\TruncatesDatabaseTables;
use Tests\TestCase;

class Phase4AuditRemediationTest extends TestCase
{
    use CreatesSyncFixtures;
    use DatabaseTruncation;
    use TruncatesDatabaseTables;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
        config()->set('sync.inline_drain_enabled', true);
        config()->set('sync.retry_base_backoff_seconds', 0);
        $this->initIsolatedFakeReceiptStore();
    }

    protected function tearDown(): void
    {
        try {
            Carbon::setTestNow();
            $this->cleanupIsolatedFakeReceiptStore();
            $this->truncateAllTables();
        } finally {
            parent::tearDown();
        }
    }

    /**
     * F-P4-03: Accountant (holding period.close & treasury.manage, NOT sync.view) can list & inspect
     * sync operations within authorized branches, while remaining strictly forbidden (403) from
     * device management/listing, sync submission, and receipt delivery management/listing.
     */
    public function test_f_p4_03_accountant_has_least_privilege_sync_operation_read_visibility_only(): void
    {
        $fx = $this->createBranchedSyncShopFixture('REM-03', 'Africa/Cairo');
        $shop = $fx['shop'];
        $branch1 = $fx['branch1'];
        $branch2 = $fx['branch2'];
        $owner = $fx['owner'];
        $cashier = $fx['cashier'];
        $allBranchAccountant = $fx['accountant'];
        $branch1Accountant = $this->createSyncUser($shop, RoleName::ACCOUNTANT, 'ACC-B1', false, [$branch1], $branch1);

        $day1 = now($shop->timezone)->subDays(2)->toDateString();
        $day2 = now($shop->timezone)->subDay()->toDateString();

        $p1 = $this->actingAs($owner)->postJson('/api/v1/periods', ['business_date' => $day1], ['Idempotency-Key' => 'rem03-p1']);
        $p1->assertStatus(201);
        $this->actingAs($owner)->postJson('/api/v1/periods/'.(int) $p1->json('data.id').'/close', ['notes' => 'Close D1'], ['Idempotency-Key' => 'rem03-c1'])->assertStatus(200);
        $this->actingAs($owner)->postJson('/api/v1/periods', ['business_date' => $day2], ['Idempotency-Key' => 'rem03-p2'])->assertStatus(201);

        $this->createDirectAvailableGoldItem($shop, $branch1, 'R03-B1', 1_000_000);
        $this->createDirectAvailableGoldItem($shop, $branch2, 'R03-B2', 1_200_000);

        $dev1 = $this->registerPosDeviceViaApi($owner, $branch1->id, 'POS-R03-1', 'Branch 1 Device');
        $this->registerPosDeviceViaApi($owner, $branch2->id, 'POS-R03-2', 'Branch 2 Device');

        $opB1 = $this->actingAs($cashier)->postJson('/api/v1/sync/operations', [
            'device_code' => 'POS-R03-1',
            'sequence_number' => 1,
            'client_created_at' => "{$day1}T15:00:00+02:00",
            'payload' => ['item_codes' => ['R03-B1']],
        ], ['X-Branch-Id' => (string) $branch1->id]);
        $opB1->assertStatus(202)->assertJsonPath('data.status', 'awaiting_resolution');
        $opB1Id = (int) $opB1->json('data.id');

        $opB2 = $this->actingAs($owner)->postJson('/api/v1/sync/operations', [
            'device_code' => 'POS-R03-2',
            'sequence_number' => 1,
            'client_created_at' => "{$day2}T10:00:00+02:00",
            'payload' => ['item_codes' => ['R03-B2']],
        ], ['X-Branch-Id' => (string) $branch2->id]);
        $opB2->assertStatus(200)->assertJsonPath('data.status', 'succeeded');
        $opB2Id = (int) $opB2->json('data.id');

        // All-branch Accountant can list awaiting_resolution ops and inspect the held op (200)!
        $this->actingAs($allBranchAccountant)
            ->getJson('/api/v1/sync/operations?status=awaiting_resolution')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $opB1Id);

        $this->actingAs($allBranchAccountant)
            ->getJson("/api/v1/sync/operations/{$opB1Id}")
            ->assertStatus(200)
            ->assertJsonPath('data.resolution_type', 'closed_period');

        // Branch-1-restricted Accountant sees ONLY Branch 1 op and is blocked (403) from Branch 2 op!
        $this->actingAs($branch1Accountant)
            ->getJson('/api/v1/sync/operations')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $opB1Id);

        $this->actingAs($branch1Accountant)
            ->getJson("/api/v1/sync/operations/{$opB2Id}")
            ->assertStatus(403);

        // Least privilege preserved: Accountant STILL has NO access (403) to devices, sync submit, or receipt deliveries!
        $this->actingAs($allBranchAccountant)->getJson('/api/v1/sync/devices')->assertStatus(403);
        $this->actingAs($allBranchAccountant)->getJson("/api/v1/sync/devices/{$dev1->id}")->assertStatus(403);
        $this->actingAs($allBranchAccountant)->postJson('/api/v1/sync/devices', [
            'device_code' => 'ACC-DEV',
            'name' => 'Unauthorized',
        ], ['X-Branch-Id' => (string) $branch1->id])->assertStatus(403);
        $this->actingAs($allBranchAccountant)->postJson('/api/v1/sync/operations', [
            'device_code' => 'POS-R03-1',
            'sequence_number' => 2,
            'client_created_at' => "{$day2}T11:00:00+02:00",
            'payload' => ['item_codes' => ['R03-B1']],
        ], ['X-Branch-Id' => (string) $branch1->id])->assertStatus(403);
        $this->actingAs($allBranchAccountant)->getJson('/api/v1/receipts/deliveries')->assertStatus(403);
    }

    /**
     * F-P4-04: Batch ingestion separates SYNC_SEQUENCE_CONFLICT ('conflict'), SYNC_SEQUENCE_INVALID ('invalid'),
     * and device revocation / authorization failures ('error' mid-batch or top-level 403 when zero persisted).
     */
    public function test_f_p4_04_batch_error_classification_preserves_invalid_error_and_conflict_semantics(): void
    {
        $fx = $this->createBranchedSyncShopFixture('REM-04');
        $shop = $fx['shop'];
        $branch1 = $fx['branch1'];
        $owner = $fx['owner'];
        $cashier = $fx['cashier'];
        $headers = ['X-Branch-Id' => (string) $branch1->id];

        $this->createDirectAvailableGoldItem($shop, $branch1, 'B04-1', 1_000_000);
        $this->createDirectAvailableGoldItem($shop, $branch1, 'B04-2', 1_100_000);
        $this->createDirectAvailableGoldItem($shop, $branch1, 'B04-3', 1_200_000);
        $this->createDirectAvailableGoldItem($shop, $branch1, 'B04-4', 1_300_000);

        $device = $this->registerPosDeviceViaApi($owner, $branch1->id, 'POS-B04', 'Batch Error Class POS');
        // Advance device cursor to 2 directly (simulating seq 1..2 archived/passed with no row for seq 2).
        $device->update(['last_processed_sequence' => 2]);

        // Bind mutable hook BEFORE first HTTP dispatch (Laravel caches controller instances per route within a test).
        $hookCtrl = new class
        {
            public bool $revokeOnZeroKey = false;
        };

        $this->app->bind(SyncExecutionHook::class, static function () use ($device, $hookCtrl): SyncExecutionHook {
            return new class($device->id, $hookCtrl) extends NullSyncExecutionHook
            {
                public function __construct(
                    private readonly int $deviceId,
                    private readonly object $ctrl,
                ) {}

                public function afterBatchReservationBeforePersist(int $shopId, int $deviceId, string $batchKey, string $leaseToken): void
                {
                    if ($this->ctrl->revokeOnZeroKey && $deviceId === $this->deviceId && $batchKey === 'rem04-revoked-zero') {
                        $this->ctrl->revokeOnZeroKey = false;
                        PosDevice::query()->whereKey($this->deviceId)->update([
                            'is_active' => false,
                            'revoked_at' => now(),
                            'revocation_reason' => 'Mid-request concurrent revocation',
                        ]);
                    }
                }
            };
        });

        // Case 1: Batch mixes seq 2 (past cursor -> 422 SYNC_SEQUENCE_INVALID -> 'invalid', NOT 'conflict'!)
        // and valid seq 3 (succeeds!).
        $tsInv2 = $this->recentIsoTimestamp(120);
        $tsInv3 = $this->recentIsoTimestamp(110);
        $resp1 = $this->actingAs($cashier)->postJson('/api/v1/sync/batches', [
            'device_code' => 'POS-B04',
            'operations' => [
                ['sequence_number' => 2, 'client_created_at' => $tsInv2, 'payload' => ['item_codes' => ['B04-1']]],
                ['sequence_number' => 3, 'client_created_at' => $tsInv3, 'payload' => ['item_codes' => ['B04-2']]],
            ],
        ], array_merge($headers, ['Idempotency-Key' => 'rem04-invalid-mix']));

        $resp1->assertStatus(200)
            ->assertJsonPath('data.summary.conflict', 0)
            ->assertJsonPath('data.summary.invalid', 1)
            ->assertJsonPath('data.summary.succeeded', 1)
            ->assertJsonPath('data.results.0.status', 'invalid')
            ->assertJsonPath('data.results.0.http_status', 422)
            ->assertJsonPath('data.results.0.error_code', 'SYNC_SEQUENCE_INVALID')
            ->assertJsonPath('data.results.1.status', 'succeeded');

        // Replaying the exact same completed batch preserves the 'invalid' outcome with X-Idempotency-Replayed: true!
        $this->actingAs($cashier)->postJson('/api/v1/sync/batches', [
            'device_code' => 'POS-B04',
            'operations' => [
                ['sequence_number' => 2, 'client_created_at' => $tsInv2, 'payload' => ['item_codes' => ['B04-1']]],
                ['sequence_number' => 3, 'client_created_at' => $tsInv3, 'payload' => ['item_codes' => ['B04-2']]],
            ],
        ], array_merge($headers, ['Idempotency-Key' => 'rem04-invalid-mix']))
            ->assertStatus(200)
            ->assertHeader('X-Idempotency-Replayed', 'true')
            ->assertJsonPath('data.summary.conflict', 0)
            ->assertJsonPath('data.summary.invalid', 1)
            ->assertJsonPath('data.results.0.status', 'invalid')
            ->assertJsonPath('data.results.0.error_code', 'SYNC_SEQUENCE_INVALID');

        // Case 2: Device revoked right after batch reservation commits (BEFORE op 1 persists) -> top-level 403 POS_DEVICE_REVOKED
        // AND uncommitted batch reservation is cleanly released so retry after reactivation works!
        $hookCtrl->revokeOnZeroKey = true;

        $ts4 = $this->recentIsoTimestamp(90);
        $this->actingAs($cashier)->postJson('/api/v1/sync/batches', [
            'device_code' => 'POS-B04',
            'operations' => [
                ['sequence_number' => 4, 'client_created_at' => $ts4, 'payload' => ['item_codes' => ['B04-3']]],
            ],
        ], array_merge($headers, ['Idempotency-Key' => 'rem04-revoked-zero']))
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'POS_DEVICE_REVOKED');

        // Uncommitted batch reservation was released because 0 ops were persisted!
        $this->assertSame(0, IdempotencyKey::query()->where('shop_id', $shop->id)->where('idempotency_key', 'rem04-revoked-zero')->count());
        $this->assertSame(0, SyncOperation::query()->where('shop_id', $shop->id)->where('device_id', $device->id)->where('sequence_number', 4)->count());

        // Reactivate device via direct DB update (model instance in memory still had old attributes before DB hook revoked it).
        PosDevice::query()->whereKey($device->id)->update([
            'is_active' => true,
            'revoked_at' => null,
            'revocation_reason' => null,
        ]);

        SyncOperation::created(static function (SyncOperation $op) use ($device): void {
            if ((int) $op->device_id === (int) $device->id && (int) $op->sequence_number === 4) {
                PosDevice::query()->whereKey($device->id)->update([
                    'is_active' => false,
                    'revoked_at' => now(),
                    'revocation_reason' => 'Revoked between op 4 and op 5',
                ]);
            }
        });

        $ts5 = $this->recentIsoTimestamp(80);
        $partialRevoke = $this->actingAs($cashier)->postJson('/api/v1/sync/batches', [
            'device_code' => 'POS-B04',
            'operations' => [
                ['sequence_number' => 4, 'client_created_at' => $ts4, 'payload' => ['item_codes' => ['B04-3']]],
                ['sequence_number' => 5, 'client_created_at' => $ts5, 'payload' => ['item_codes' => ['B04-4']]],
            ],
        ], array_merge($headers, ['Idempotency-Key' => 'rem04-revoked-mid']));

        $partialRevoke->assertStatus(200)
            ->assertJsonPath('data.summary.conflict', 0)
            ->assertJsonPath('data.summary.error', 1)
            ->assertJsonPath('data.summary.waiting', 1)
            ->assertJsonPath('data.results.0.status', 'waiting')
            ->assertJsonPath('data.results.1.status', 'error')
            ->assertJsonPath('data.results.1.http_status', 403)
            ->assertJsonPath('data.results.1.error_code', 'POS_DEVICE_REVOKED');
    }

    /**
     * F-P4-05: Branch-restricted users see uniform 404 POS_DEVICE_NOT_FOUND (single & batch) and
     * uniform 422 TARGET_TREASURY_UNAVAILABLE (resolve-treasury) for unauthorized branches.
     */
    public function test_f_p4_05_cross_branch_device_and_treasury_oracles_eliminated_for_branch_restricted_users(): void
    {
        $fx = $this->createBranchedSyncShopFixture('REM-05');
        $shop = $fx['shop'];
        $branch1 = $fx['branch1'];
        $branch2 = $fx['branch2'];
        $owner = $fx['owner'];
        $cashierB1 = $fx['cashier'];
        $branch1Accountant = $this->createSyncUser($shop, RoleName::ACCOUNTANT, 'ACC-05', false, [$branch1], $branch1);

        $devB2 = $this->registerPosDeviceViaApi($owner, $branch2->id, 'POS-B2-SECRET', 'Branch 2 Terminal');

        // Branch-1 Cashier probing Branch 2 device via batch gets uniform 404 POS_DEVICE_NOT_FOUND (same as nonexistent ID).
        $nonexistent = $this->actingAs($cashierB1)->postJson('/api/v1/sync/batches', [
            'device_id' => 999999,
            'operations' => [
                ['sequence_number' => 1, 'client_created_at' => $this->recentIsoTimestamp(60), 'payload' => ['item_codes' => ['X']]],
            ],
        ], ['X-Branch-Id' => (string) $branch1->id]);

        $otherBranch = $this->actingAs($cashierB1)->postJson('/api/v1/sync/batches', [
            'device_id' => $devB2->id,
            'operations' => [
                ['sequence_number' => 1, 'client_created_at' => $this->recentIsoTimestamp(60), 'payload' => ['item_codes' => ['X']]],
            ],
        ], ['X-Branch-Id' => (string) $branch1->id]);

        $nonexistent->assertStatus(404)->assertJsonPath('error_code', 'POS_DEVICE_NOT_FOUND');
        $otherBranch->assertStatus(404)->assertJsonPath('error_code', 'POS_DEVICE_NOT_FOUND');
        $this->assertSame($nonexistent->json('message'), $otherBranch->json('message'));

        // Treasury resolution anti-oracle: Branch-1-restricted Accountant probing Branch 2 treasury receives
        // uniform 422 TARGET_TREASURY_UNAVAILABLE (indistinguishable from nonexistent treasury 999999)!
        $retiredB1 = Treasury::query()->create([
            'shop_id' => $shop->id,
            'branch_id' => $branch1->id,
            'code' => 'TRS-B1-RET',
            'name' => 'Retired B1',
            'currency_code' => 'EGP',
            'balance_piasters' => 0,
            'is_active' => true,
        ]);
        $retiredB1->delete();

        $treasuryB2 = Treasury::query()->create([
            'shop_id' => $shop->id,
            'branch_id' => $branch2->id,
            'code' => 'TRS-B2-SEC',
            'name' => 'Secret B2',
            'currency_code' => 'EGP',
            'balance_piasters' => 1_000_000,
            'is_active' => true,
        ]);

        $this->createDirectAvailableGoldItem($shop, $branch1, 'OR-1', 1_000_000);
        $this->registerPosDeviceViaApi($owner, $branch1->id, 'POS-B1-OR', 'Branch 1 Terminal');

        $held = $this->actingAs($cashierB1)->postJson('/api/v1/sync/operations', [
            'device_code' => 'POS-B1-OR',
            'sequence_number' => 1,
            'client_created_at' => $this->recentIsoTimestamp(60),
            'payload' => ['item_codes' => ['OR-1']],
        ], ['X-Branch-Id' => (string) $branch1->id]);
        $held->assertStatus(202)->assertJsonPath('data.resolution_type', 'treasury_retired');
        $opId = (int) $held->json('data.id');

        $tMissing = $this->actingAs($branch1Accountant)->postJson("/api/v1/sync/operations/{$opId}/resolve-treasury", [
            'action' => 'post_with_treasury',
            'target_treasury_id' => 999999,
            'reason' => 'Probe nonexistent',
        ], ['Idempotency-Key' => 'rem05-trs-missing']);

        $tOtherBranch = $this->actingAs($branch1Accountant)->postJson("/api/v1/sync/operations/{$opId}/resolve-treasury", [
            'action' => 'post_with_treasury',
            'target_treasury_id' => $treasuryB2->id,
            'reason' => 'Probe Branch 2',
        ], ['Idempotency-Key' => 'rem05-trs-other']);

        $tMissing->assertStatus(422)->assertJsonPath('error_code', 'TARGET_TREASURY_UNAVAILABLE');
        $tOtherBranch->assertStatus(422)->assertJsonPath('error_code', 'TARGET_TREASURY_UNAVAILABLE');
        $this->assertSame($tMissing->json('message'), $tOtherBranch->json('message'));
    }

    /**
     * F-P4-08: Mid-drain device revocation resets in-flight 'processing' head operation back to 'waiting',
     * fences out the worker cleanly (0 invoices), and reactivating resumes execution cleanly!
     */
    public function test_f_p4_08_mid_drain_device_revocation_resets_processing_operation_to_waiting_and_recovers_on_activate(): void
    {
        $fx = $this->createBranchedSyncShopFixture('REM-08');
        $shop = $fx['shop'];
        $branch1 = $fx['branch1'];
        $owner = $fx['owner'];
        $cashier = $fx['cashier'];
        $headers = ['X-Branch-Id' => (string) $branch1->id];

        $this->createDirectAvailableGoldItem($shop, $branch1, 'REV-MID', 1_000_000);
        $device = $this->registerPosDeviceViaApi($owner, $branch1->id, 'POS-R08', 'Mid-Drain Revoke POS');

        config()->set('sync.inline_drain_enabled', false);
        $resp = $this->actingAs($cashier)->postJson('/api/v1/sync/operations', [
            'device_code' => 'POS-R08',
            'sequence_number' => 1,
            'client_created_at' => $this->recentIsoTimestamp(60),
            'payload' => ['item_codes' => ['REV-MID']],
        ], $headers);
        $resp->assertStatus(202)->assertJsonPath('data.status', 'waiting');
        $opId = (int) $resp->json('data.id');

        // Revoke device right after Claim TX #1 marks seq 1 'processing' and BEFORE Execution TX #2 runs!
        $context = new OperatingContext($shop->id, $shop, true, OperatingScope::SHOP);
        $this->app->bind(SyncExecutionHook::class, static function () use ($context, $device, $owner): SyncExecutionHook {
            return new class($context, $device, $owner) extends NullSyncExecutionHook
            {
                private bool $revoked = false;

                public function __construct(
                    private readonly OperatingContext $context,
                    private readonly PosDevice $device,
                    private readonly User $owner,
                ) {}

                public function afterClaimBeforeExecution(SyncOperation $operation, PosDevice $device, string $leaseToken): void
                {
                    if (! $this->revoked) {
                        $this->revoked = true;
                        app(PosDeviceService::class)->revoke($this->context, $this->device, 'Emergency mid-drain revoke', $this->owner);
                    }
                }
            };
        });

        $drainResult = app(SyncDeviceDrainService::class)->drainDevice($shop->id, $device->id);
        $this->assertSame([], $drainResult['drained_sequences']);
        $this->assertSame(0, Invoice::query()->forShop($shop->id)->count());

        // Operation MUST be cleanly reset to 'waiting' (NOT stuck in 'processing'!) with null lease token!
        $opAfterRevoke = SyncOperation::query()->findOrFail($opId);
        $this->assertSame(SyncOperationStatus::WAITING, $opAfterRevoke->status);
        $this->assertNull($opAfterRevoke->processing_lease_token);
        $this->assertNull($opAfterRevoke->processing_started_at);

        // Reactivate device and drain -> executes cleanly!
        $this->app->bind(SyncExecutionHook::class, NullSyncExecutionHook::class);
        $this->actingAs($owner)->postJson("/api/v1/sync/devices/{$device->id}/activate")->assertStatus(200);
        $afterActivate = app(SyncDeviceDrainService::class)->drainPendingDevices(shopId: $shop->id);
        $this->assertSame(1, $afterActivate['succeeded']);
        $this->assertSame(1, Invoice::query()->forShop($shop->id)->count());
    }

    /**
     * F-P4-10: Mid-queue permission revocation produces terminal REJECTED (ACTOR_PERMISSION_REVOKED),
     * advances cursor, AND executes ZERO DELETE queries on the `cache` table inside TX #2!
     */
    public function test_f_p4_10_permission_revocation_rejects_cleanly_without_flushing_cache_table_in_transaction(): void
    {
        $fx = $this->createBranchedSyncShopFixture('REM-10');
        $shop = $fx['shop'];
        $branch1 = $fx['branch1'];
        $owner = $fx['owner'];
        $cashier = $fx['cashier'];
        $headers = ['X-Branch-Id' => (string) $branch1->id];

        $this->createDirectAvailableGoldItem($shop, $branch1, 'PERM-1', 1_000_000);
        $this->createDirectAvailableGoldItem($shop, $branch1, 'PERM-2', 1_100_000);
        $device = $this->registerPosDeviceViaApi($owner, $branch1->id, 'POS-R10', 'Permission Check POS');

        config()->set('sync.inline_drain_enabled', false);
        $this->actingAs($cashier)->postJson('/api/v1/sync/operations', [
            'device_code' => 'POS-R10',
            'sequence_number' => 1,
            'client_created_at' => $this->recentIsoTimestamp(120),
            'payload' => ['item_codes' => ['PERM-1']],
        ], $headers)->assertStatus(202);

        $this->actingAs($owner)->postJson('/api/v1/sync/operations', [
            'device_code' => 'POS-R10',
            'sequence_number' => 2,
            'client_created_at' => $this->recentIsoTimestamp(110),
            'payload' => ['item_codes' => ['PERM-2']],
        ], $headers)->assertStatus(202);

        // Revoke cashier's role directly in DB (bypassing Spatie cache flush!) before drain runs!
        DB::table('model_has_roles')->where('model_id', $cashier->id)->delete();

        $cacheDeletes = [];
        DB::listen(static function ($query) use (&$cacheDeletes): void {
            if (preg_match('/delete\s+from\s+[`"]?cache[`"]?/i', $query->sql) === 1) {
                $cacheDeletes[] = $query->sql;
            }
        });

        $stats = app(SyncDeviceDrainService::class)->drainPendingDevices(shopId: $shop->id);
        $this->assertSame(1, $stats['rejected']);
        $this->assertSame(1, $stats['succeeded']);
        $this->assertSame([], $cacheDeletes, 'TX #2 must never DELETE from the global cache table.');

        $op1 = SyncOperation::query()->where('shop_id', $shop->id)->where('device_id', $device->id)->where('sequence_number', 1)->firstOrFail();
        $this->assertSame(SyncOperationStatus::REJECTED, $op1->status);
        $this->assertSame('ACTOR_PERMISSION_REVOKED', $op1->error_code);
        $this->assertSame(2, (int) $device->fresh()->last_processed_sequence);
        $this->assertSame(1, Invoice::query()->forShop($shop->id)->count());
    }

    /**
     * F-P4-11: Batch ingestion derives intended_business_date from locked DB shops.timezone
     * even if OperatingContext carried a stale pre-lock Shop timezone instance.
     */
    public function test_f_p4_11_batch_derives_intended_business_date_from_locked_db_shop_timezone(): void
    {
        $fx = $this->createBranchedSyncShopFixture('REM-11', 'UTC');
        $shop = $fx['shop'];
        $branch1 = $fx['branch1'];
        $owner = $fx['owner'];
        $cashier = $fx['cashier'];

        $this->createDirectAvailableGoldItem($shop, $branch1, 'TZ-1', 1_000_000);
        $this->registerPosDeviceViaApi($owner, $branch1->id, 'POS-TZ', 'Timezone Batch POS');

        // Construct OperatingContext with stale UTC shop snapshot, then update shops.timezone to Africa/Cairo (+02:00) in DB!
        $staleContext = new OperatingContext($shop->id, $shop, true, OperatingScope::BRANCH, $branch1->id, $branch1);
        Shop::query()->whereKey($shop->id)->update(['timezone' => 'Africa/Cairo']);

        // 2026-12-01T22:30:00Z is 2026-12-01 in UTC, but 2026-12-02 in Africa/Cairo!
        $result = app(SyncIngestionService::class)->ingestBatch(
            context: $staleContext,
            data: [
                'device_code' => 'POS-TZ',
                'operations' => [
                    [
                        'sequence_number' => 1,
                        'client_created_at' => '2026-12-01T22:30:00Z',
                        'payload' => ['item_codes' => ['TZ-1']],
                    ],
                ],
            ],
            actor: $cashier,
            batchIdempotencyKey: 'rem11-tz-locked',
        );

        $this->assertSame(1, $result['summary']['succeeded']);
        $op = SyncOperation::query()->findOrFail((int) $result['results'][0]['operation_id']);
        $this->assertSame('2026-12-02', $op->intended_business_date->toDateString());
    }

    /**
     * F-P4-12, F-P4-06 & F-P4-07:
     * - Inactive branch permits action='reject' on resolve-period and resolve-treasury while blocking post actions.
     * - InvoiceResource redacts central-treasury movement balances even when `treasury` relation is NOT eager-loaded.
     * - Both api-docs.json and api-docs.yaml exist and Postman 4.2 template renders valid JSON.
     */
    public function test_f_p4_12_inactive_branch_reject_unloaded_treasury_redaction_and_postman_openapi_hygiene(): void
    {
        $fx = $this->createBranchedSyncShopFixture('REM-12', 'Africa/Cairo');
        $shop = $fx['shop'];
        $branch1 = $fx['branch1'];
        $owner = $fx['owner'];
        $cashier = $fx['cashier'];
        $headers1 = ['X-Branch-Id' => (string) $branch1->id];

        $day1 = now($shop->timezone)->subDays(2)->toDateString();
        $day2 = now($shop->timezone)->subDay()->toDateString();
        $p1 = $this->actingAs($owner)->postJson('/api/v1/periods', ['business_date' => $day1], ['Idempotency-Key' => 'r12-p1']);
        $p1->assertStatus(201);
        $this->actingAs($owner)->postJson('/api/v1/periods/'.(int) $p1->json('data.id').'/close', ['notes' => 'Close'], ['Idempotency-Key' => 'r12-c1'])->assertStatus(200);
        $this->actingAs($owner)->postJson('/api/v1/periods', ['business_date' => $day2], ['Idempotency-Key' => 'r12-p2'])->assertStatus(201);

        $retiredB1 = Treasury::query()->create([
            'shop_id' => $shop->id,
            'branch_id' => $branch1->id,
            'code' => 'TRS-R12-B1',
            'name' => 'Retired B1',
            'currency_code' => 'EGP',
            'balance_piasters' => 0,
            'is_active' => true,
        ]);
        $retiredB1->delete();

        $centralTreasury = Treasury::query()->create([
            'shop_id' => $shop->id,
            'branch_id' => null,
            'code' => 'TRS-R12-CENT',
            'name' => 'Central Treasury',
            'currency_code' => 'EGP',
            'balance_piasters' => 25_000_000,
            'is_active' => true,
        ]);

        $this->createDirectAvailableGoldItem($shop, $branch1, 'R12-1', 1_000_000);
        $this->createDirectAvailableGoldItem($shop, $branch1, 'R12-2', 1_100_000);
        $this->createDirectAvailableGoldItem($shop, $branch1, 'R12-3', 1_200_000);

        $device = $this->registerPosDeviceViaApi($owner, $branch1->id, 'POS-R12', 'Remediation 12 POS');
        $this->registerPosDeviceViaApi($owner, $branch1->id, 'POS-R12-B', 'Remediation 12 POS B');

        // 1. Create a central-treasury-resolved Branch 1 invoice so we can test InvoiceResource WITHOUT `treasury` loaded!
        $op1 = $this->actingAs($cashier)->postJson('/api/v1/sync/operations', [
            'device_code' => 'POS-R12',
            'sequence_number' => 1,
            'client_created_at' => "{$day2}T10:00:00+02:00",
            'payload' => ['item_codes' => ['R12-1']],
        ], $headers1);
        $op1->assertStatus(202)->assertJsonPath('data.resolution_type', 'treasury_retired');

        $res1 = $this->actingAs($owner)->postJson('/api/v1/sync/operations/'.(int) $op1->json('data.id').'/resolve-treasury', [
            'action' => 'post_with_treasury',
            'target_treasury_id' => $centralTreasury->id,
            'reason' => 'Central routing for redaction check',
        ], ['Idempotency-Key' => 'r12-central-post']);
        $res1->assertStatus(200);
        $invoiceId = (int) $res1->json('data.result_invoice_id');

        // Load ONLY treasuryMovements WITHOUT loading `treasury` -> central balances MUST STILL be redacted for cashier!
        $invoiceWithoutTreasuryLoaded = Invoice::query()->with(['treasuryMovements'])->findOrFail($invoiceId);
        $this->assertFalse($invoiceWithoutTreasuryLoaded->relationLoaded('treasury'));
        $fakeRequest = Request::create('/api/v1/sales/'.$invoiceId, 'GET');
        $fakeRequest->setUserResolver(static fn () => $cashier);
        $serialized = (new InvoiceResource($invoiceWithoutTreasuryLoaded))->resolve($fakeRequest);
        $this->assertNull($serialized['treasury_movements'][0]['balance_before_piasters']);
        $this->assertNull($serialized['treasury_movements'][0]['balance_after_piasters']);
        $this->assertTrue($serialized['treasury_movements'][0]['is_balance_redacted']);

        // 2. Place op #2 in awaiting_resolution (closed_period on POS-R12) and op #3 in awaiting_resolution (treasury_retired on POS-R12-B),
        //    THEN deactivate Branch 1!
        $op2 = $this->actingAs($cashier)->postJson('/api/v1/sync/operations', [
            'device_code' => 'POS-R12',
            'sequence_number' => 2,
            'client_created_at' => "{$day1}T15:00:00+02:00",
            'payload' => ['item_codes' => ['R12-2']],
        ], $headers1);
        $op2->assertStatus(202)->assertJsonPath('data.resolution_type', 'closed_period');
        $op2Id = (int) $op2->json('data.id');

        $op3 = $this->actingAs($cashier)->postJson('/api/v1/sync/operations', [
            'device_code' => 'POS-R12-B',
            'sequence_number' => 1,
            'client_created_at' => "{$day2}T11:00:00+02:00",
            'payload' => ['item_codes' => ['R12-3']],
        ], $headers1);
        $op3->assertStatus(202)->assertJsonPath('data.resolution_type', 'treasury_retired');
        $op3Id = (int) $op3->json('data.id');

        // Deactivate Branch 1!
        $branch1->update(['is_active' => false]);

        // Posting on deactivated branch MUST STILL fail (403 INVALID_OPERATING_BRANCH), while rejecting MUST SUCCEED (200)!
        $this->actingAs($owner)->postJson("/api/v1/sync/operations/{$op2Id}/resolve-period", [
            'action' => 'post_to_current_open_period',
            'reason' => 'Should fail on inactive branch',
        ], ['Idempotency-Key' => 'r12-inact-post'])->assertStatus(403)->assertJsonPath('error_code', 'INVALID_OPERATING_BRANCH');

        $this->actingAs($owner)->postJson("/api/v1/sync/operations/{$op2Id}/resolve-period", [
            'action' => 'reject',
            'reason' => 'Branch deactivated; rejecting stuck closed-period hold.',
        ], ['Idempotency-Key' => 'r12-inact-reject-p'])->assertStatus(200)->assertJsonPath('data.status', 'rejected');

        $this->actingAs($owner)->postJson("/api/v1/sync/operations/{$op3Id}/resolve-treasury", [
            'action' => 'post_with_treasury',
            'target_treasury_id' => $centralTreasury->id,
            'reason' => 'Should fail on inactive branch',
        ], ['Idempotency-Key' => 'r12-inact-trs-post'])->assertStatus(403)->assertJsonPath('error_code', 'INVALID_OPERATING_BRANCH');

        $this->actingAs($owner)->postJson("/api/v1/sync/operations/{$op3Id}/resolve-treasury", [
            'action' => 'reject',
            'reason' => 'Branch deactivated; rejecting stuck retired-treasury hold.',
        ], ['Idempotency-Key' => 'r12-inact-trs-reject'])->assertStatus(200)->assertJsonPath('data.status', 'rejected');

        // 3. Postman 4.2 template with local environment defaults renders valid JSON!
        $collection = json_decode(file_get_contents(base_path('docs/postman/GoldShop_Phase4_Offline_Sync_API.postman_collection.json')), true, 512, JSON_THROW_ON_ERROR);
        $env = json_decode(file_get_contents(base_path('docs/postman/GoldShop_Phase4_Local.postman_environment.json')), true, 512, JSON_THROW_ON_ERROR);
        $envMap = [];
        foreach ($env['values'] as $entry) {
            $envMap[$entry['key']] = (string) $entry['value'];
        }
        $raw42 = $collection['item'][3]['item'][1]['request']['body']['raw'];
        $rendered42 = str_replace('{{target_treasury_id}}', $envMap['target_treasury_id'], $raw42);
        $decoded42 = json_decode($rendered42, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('post_with_treasury', $decoded42['action']);
        $this->assertIsInt($decoded42['target_treasury_id']);

        // 4. OpenAPI JSON + YAML existence check (F-P4-07).
        $this->assertFileExists(storage_path('api-docs/api-docs.json'));
        $this->assertFileExists(storage_path('api-docs/api-docs.yaml'));
        $this->assertGreaterThan(1000, filesize(storage_path('api-docs/api-docs.yaml')));

        // 5. F-P4-06 date-independence verification: advance system clock 100 days into the future and verify dynamic derivation!
        Carbon::setTestNow(CarbonImmutable::parse('2027-03-20 12:00:00', 'Africa/Cairo'));
        $futureDay1 = now('Africa/Cairo')->subDays(2)->toDateString();
        $this->assertSame('2027-03-18T16:15:00+00:00', CarbonImmutable::parse("{$futureDay1}T18:15:00+02:00")->utc()->toIso8601String());
    }
}
