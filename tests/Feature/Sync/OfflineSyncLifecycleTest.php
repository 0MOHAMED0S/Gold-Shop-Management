<?php

namespace Tests\Feature\Sync;

use App\Contracts\Sync\SyncExecutionHook;
use App\Enums\GoldItemStatus;
use App\Enums\InventoryLocationType;
use App\Enums\OperatingScope;
use App\Enums\OwnershipType;
use App\Enums\ReceiptDeliveryStatus;
use App\Enums\SyncOperationStatus;
use App\Exceptions\SyncTransientException;
use App\Models\GoldItem;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\Merchant;
use App\Models\PosDevice;
use App\Models\ReceiptDelivery;
use App\Models\SyncOperation;
use App\Models\Treasury;
use App\Services\Inventory\InventoryReconciliationService;
use App\Services\Receipts\ReceiptOutboxRecorder;
use App\Services\Sync\NullSyncExecutionHook;
use App\Services\Sync\SyncDeviceDrainService;
use App\Support\Tenancy\OperatingContext;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use RuntimeException;
use Tests\Support\CreatesSyncFixtures;
use Tests\Support\TruncatesDatabaseTables;
use Tests\TestCase;

class OfflineSyncLifecycleTest extends TestCase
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
            $this->cleanupIsolatedFakeReceiptStore();
            $this->truncateAllTables();
        } finally {
            parent::tearDown();
        }
    }

    /**
     * T-SYNC-01 & T-SYNC-02:
     * Exact 11-step authoritative Ticket 03 walkthrough (Device A & B out-of-order sequences -> 3 invoices,
     * 3 receipt jobs, 2 rejections) PLUS full replay idempotency & HTTP 409 payload mismatch conflict.
     */
    public function test_t_sync_01_and_02_exact_ticket_03_walkthrough_replays_and_409_conflicts(): void
    {
        $fx = $this->createBranchedSyncShopFixture('SYNC-T01');
        $shop = $fx['shop'];
        $branch1 = $fx['branch1'];
        $owner = $fx['owner'];
        $manager = $fx['manager'];
        $cashier = $fx['cashier'];

        $this->seedAvailableGoldItemsViaWorkshop($owner, $branch1->id, [
            ['code' => 'P1', 'name' => 'Ring P1', 'karat' => 21, 'weight_mg' => 10_000, 'price_piasters' => 1_200_000],
            ['code' => 'P2', 'name' => 'Necklace P2', 'karat' => 21, 'weight_mg' => 15_000, 'price_piasters' => 1_800_000],
            ['code' => 'P3', 'name' => 'Bracelet P3', 'karat' => 21, 'weight_mg' => 20_000, 'price_piasters' => 2_500_000],
        ]);

        $deviceA = $this->registerPosDeviceViaApi($manager, $branch1->id, 'POS-A', 'Counter Device A');
        $deviceB = $this->registerPosDeviceViaApi($manager, $branch1->id, 'POS-B', 'Counter Device B');
        $headers = ['X-Branch-Id' => (string) $branch1->id];

        $tsA3 = $this->recentIsoTimestamp(180);
        $tsA2 = $this->recentIsoTimestamp(190);
        $tsB1 = $this->recentIsoTimestamp(170);
        $tsA1 = $this->recentIsoTimestamp(200);
        $tsB2 = $this->recentIsoTimestamp(120);

        // Step 1: Device A sends seq 3 (sell P2) -> WAITING
        $step1 = $this->actingAs($cashier)->postJson('/api/v1/sync/operations', [
            'device_code' => 'POS-A',
            'sequence_number' => 3,
            'operation_type' => 'sale',
            'client_created_at' => $tsA3,
            'payload' => ['item_codes' => ['P2'], 'payment_method' => 'cash'],
        ], $headers);
        $step1->assertStatus(202)
            ->assertHeader('X-Sync-Replayed', 'false')
            ->assertJsonPath('data.status', 'waiting')
            ->assertJsonPath('data.device_last_processed_sequence', 0);

        // Step 2: Device A sends seq 2 (sell P1) -> WAITING
        $step2 = $this->actingAs($cashier)->postJson('/api/v1/sync/operations', [
            'device_code' => 'POS-A',
            'sequence_number' => 2,
            'operation_type' => 'sale',
            'client_created_at' => $tsA2,
            'payload' => ['item_codes' => ['P1'], 'payment_method' => 'cash'],
        ], $headers);
        $step2->assertStatus(202)
            ->assertJsonPath('data.status', 'waiting')
            ->assertJsonPath('data.device_last_processed_sequence', 0);

        // Step 3: Device B sends seq 1 (sell P3) -> SUCCEEDED (unblocked by Device A gap!)
        $step3 = $this->actingAs($cashier)->postJson('/api/v1/sync/operations', [
            'device_code' => 'POS-B',
            'sequence_number' => 1,
            'operation_type' => 'sale',
            'client_created_at' => $tsB1,
            'payload' => ['item_codes' => ['P3'], 'payment_method' => 'cash'],
        ], $headers);
        $step3->assertStatus(200)
            ->assertJsonPath('data.status', 'succeeded')
            ->assertJsonPath('data.device_last_processed_sequence', 1);
        $invP3Id = (int) $step3->json('data.result_invoice_id');
        $this->assertGreaterThan(0, $invP3Id);

        // Step 4-6: Device A sends seq 1 (sell P1) -> SUCCEEDED, cascades seq 2 -> REJECTED (P1 sold), seq 3 -> SUCCEEDED (P2)!
        $step4 = $this->actingAs($cashier)->postJson('/api/v1/sync/operations', [
            'device_code' => 'POS-A',
            'sequence_number' => 1,
            'operation_type' => 'sale',
            'client_created_at' => $tsA1,
            'payload' => ['item_codes' => ['P1'], 'payment_method' => 'cash'],
        ], $headers);
        $step4->assertStatus(200)
            ->assertJsonPath('data.status', 'succeeded')
            ->assertJsonPath('data.device_last_processed_sequence', 3)
            ->assertJsonPath('data.drained_sequences.0.sequence_number', 1)
            ->assertJsonPath('data.drained_sequences.0.status', 'succeeded')
            ->assertJsonPath('data.drained_sequences.1.sequence_number', 2)
            ->assertJsonPath('data.drained_sequences.1.status', 'rejected')
            ->assertJsonPath('data.drained_sequences.2.sequence_number', 3)
            ->assertJsonPath('data.drained_sequences.2.status', 'succeeded');

        // Step 7: Device B sends seq 2 (sell P2) -> REJECTED (P2 already sold by Device A seq 3)
        $step7 = $this->actingAs($cashier)->postJson('/api/v1/sync/operations', [
            'device_code' => 'POS-B',
            'sequence_number' => 2,
            'operation_type' => 'sale',
            'client_created_at' => $tsB2,
            'payload' => ['item_codes' => ['P2'], 'payment_method' => 'cash'],
        ], $headers);
        $step7->assertStatus(200)
            ->assertJsonPath('data.status', 'rejected')
            ->assertJsonPath('data.error_code', 'ITEM_NOT_AVAILABLE')
            ->assertJsonPath('data.device_last_processed_sequence', 2);

        // Verify exact Ticket 03 final counts: 3 invoices (P3, P1, P2), 3 receipt jobs, 2 rejections!
        $this->assertSame(3, Invoice::query()->forShop($shop->id)->count());
        $this->assertSame(3, ReceiptDelivery::query()->forShop($shop->id)->where('status', ReceiptDeliveryStatus::PENDING)->count());
        $this->assertSame(2, SyncOperation::query()->forShop($shop->id)->where('status', SyncOperationStatus::REJECTED)->count());
        $this->assertSame(3, SyncOperation::query()->forShop($shop->id)->where('status', SyncOperationStatus::SUCCEEDED)->count());

        $treasury = Treasury::query()->forShop($shop->id)->where('branch_id', $branch1->id)->firstOrFail();
        $this->assertSame(5_500_000, (int) $treasury->balance_piasters);

        // Verify Phase 1 InventoryReconciliationService remains 100% balanced after synced sales.
        $reconciliation = app(InventoryReconciliationService::class)->generate(
            new OperatingContext($shop->id, $shop, true, OperatingScope::SHOP),
            $owner
        );
        $this->assertTrue($reconciliation['is_balanced']);
        $this->assertSame([], $reconciliation['discrepancies']);
        $this->assertSame(45_000, $reconciliation['shop_owned']['sold_mg']);
        $this->assertSame(0, $reconciliation['shop_owned']['available_in_locations_mg']);

        // T-SYNC-02: Replay ALL 5 prior requests -> identical outcomes, X-Sync-Replayed: true, zero new DB rows!
        $replayA1 = $this->actingAs($cashier)->postJson('/api/v1/sync/operations', [
            'device_code' => 'POS-A',
            'sequence_number' => 1,
            'operation_type' => 'sale',
            'client_created_at' => $tsA1,
            'payload' => ['item_codes' => ['p1'], 'payment_method' => 'CASH'],
        ], $headers);
        $replayA1->assertStatus(200)
            ->assertHeader('X-Sync-Replayed', 'true')
            ->assertJsonPath('data.replayed', true)
            ->assertJsonPath('data.status', 'succeeded')
            ->assertJsonPath('data.result_invoice_id', $step4->json('data.result_invoice_id'));

        $replayA2 = $this->actingAs($cashier)->postJson('/api/v1/sync/operations', [
            'device_code' => 'POS-A',
            'sequence_number' => 2,
            'operation_type' => 'sale',
            'client_created_at' => $tsA2,
            'payload' => ['item_codes' => ['P1'], 'payment_method' => 'cash'],
        ], $headers);
        $replayA2->assertStatus(200)
            ->assertHeader('X-Sync-Replayed', 'true')
            ->assertJsonPath('data.status', 'rejected');

        $replayA3 = $this->actingAs($cashier)->postJson('/api/v1/sync/operations', [
            'device_code' => 'POS-A',
            'sequence_number' => 3,
            'operation_type' => 'sale',
            'client_created_at' => $tsA3,
            'payload' => ['item_codes' => ['P2'], 'payment_method' => 'cash'],
        ], $headers);
        $replayA3->assertStatus(200)
            ->assertHeader('X-Sync-Replayed', 'true')
            ->assertJsonPath('data.status', 'succeeded');

        $replayB1 = $this->actingAs($cashier)->postJson('/api/v1/sync/operations', [
            'device_code' => 'POS-B',
            'sequence_number' => 1,
            'operation_type' => 'sale',
            'client_created_at' => $tsB1,
            'payload' => ['item_codes' => ['P3'], 'payment_method' => 'cash'],
        ], $headers);
        $replayB1->assertStatus(200)
            ->assertHeader('X-Sync-Replayed', 'true')
            ->assertJsonPath('data.result_invoice_id', $invP3Id);

        $replayB2 = $this->actingAs($cashier)->postJson('/api/v1/sync/operations', [
            'device_code' => 'POS-B',
            'sequence_number' => 2,
            'operation_type' => 'sale',
            'client_created_at' => $tsB2,
            'payload' => ['item_codes' => ['P2'], 'payment_method' => 'cash'],
        ], $headers);
        $replayB2->assertStatus(200)
            ->assertHeader('X-Sync-Replayed', 'true')
            ->assertJsonPath('data.status', 'rejected');

        // Confirm counts completely unchanged!
        $this->assertSame(3, Invoice::query()->forShop($shop->id)->count());
        $this->assertSame(3, ReceiptDelivery::query()->forShop($shop->id)->count());
        $this->assertSame(2, SyncOperation::query()->forShop($shop->id)->where('status', SyncOperationStatus::REJECTED)->count());

        // Altered payload on same (POS-A, seq 1) -> HTTP 409 SYNC_SEQUENCE_CONFLICT!
        $conflict = $this->actingAs($cashier)->postJson('/api/v1/sync/operations', [
            'device_code' => 'POS-A',
            'sequence_number' => 1,
            'operation_type' => 'sale',
            'client_created_at' => $tsA1,
            'payload' => ['item_codes' => ['P3'], 'payment_method' => 'cash'],
        ], $headers);
        $conflict->assertStatus(409)
            ->assertJsonPath('error_code', 'SYNC_SEQUENCE_CONFLICT');
    }

    /**
     * T-SYNC-04: Temporary execution failure on Device A + inactive recoverable treasury (Q5)
     * keep Device A paused in RETRY_WAIT without blocking Device B, then recover via worker.
     */
    public function test_t_sync_04_temporary_error_and_inactive_treasury_pause_device_a_without_blocking_device_b(): void
    {
        $fx = $this->createBranchedSyncShopFixture('SYNC-T04');
        $shop = $fx['shop'];
        $branch1 = $fx['branch1'];
        $branch2 = $fx['branch2'];
        $owner = $fx['owner'];
        $cashier = $fx['cashier'];

        $this->createDirectAvailableGoldItem($shop, $branch1, 'A1', 1_000_000);
        $this->createDirectAvailableGoldItem($shop, $branch1, 'A2', 1_100_000);
        $this->createDirectAvailableGoldItem($shop, $branch1, 'B1', 1_500_000);

        $deviceA = $this->registerPosDeviceViaApi($owner, $branch1->id, 'POS-A', 'Device A');
        $deviceB = $this->registerPosDeviceViaApi($owner, $branch1->id, 'POS-B', 'Device B');
        $headers = ['X-Branch-Id' => (string) $branch1->id];

        $faultActive = new class
        {
            public bool $failDeviceA = true;
        };

        $this->app->bind(SyncExecutionHook::class, static function () use ($faultActive, $deviceA): SyncExecutionHook {
            return new class($faultActive, $deviceA->id) extends NullSyncExecutionHook
            {
                public function __construct(
                    private readonly object $ctrl,
                    private readonly int $targetDeviceId,
                ) {}

                public function beforeSaleExecution(SyncOperation $operation, PosDevice $device, string $leaseToken): void
                {
                    if ($this->ctrl->failDeviceA && $device->id === $this->targetDeviceId && $operation->sequence_number === 1) {
                        throw new SyncTransientException('Simulated temporary downstream DB hiccup on Device A.');
                    }
                }
            };
        });

        // Queue Device A seq 2 (waiting) and seq 1 (hits transient fault -> retry_wait).
        $this->actingAs($cashier)->postJson('/api/v1/sync/operations', [
            'device_code' => 'POS-A',
            'sequence_number' => 2,
            'client_created_at' => $this->recentIsoTimestamp(110),
            'payload' => ['item_codes' => ['A2'], 'payment_method' => 'cash'],
        ], $headers)->assertStatus(202)->assertJsonPath('data.status', 'waiting');

        $a1Resp = $this->actingAs($cashier)->postJson('/api/v1/sync/operations', [
            'device_code' => 'POS-A',
            'sequence_number' => 1,
            'client_created_at' => $this->recentIsoTimestamp(120),
            'payload' => ['item_codes' => ['A1'], 'payment_method' => 'cash'],
        ], $headers);
        $a1Resp->assertStatus(202)
            ->assertJsonPath('data.status', 'retry_wait')
            ->assertJsonPath('data.device_last_processed_sequence', 0);

        // Device B submits seq 1 -> succeeds immediately even though Device A is in retry_wait!
        $b1Resp = $this->actingAs($cashier)->postJson('/api/v1/sync/operations', [
            'device_code' => 'POS-B',
            'sequence_number' => 1,
            'client_created_at' => $this->recentIsoTimestamp(100),
            'payload' => ['item_codes' => ['B1'], 'payment_method' => 'cash'],
        ], $headers);
        $b1Resp->assertStatus(200)
            ->assertJsonPath('data.status', 'succeeded')
            ->assertJsonPath('data.device_last_processed_sequence', 1);

        // Clear fault and drain via worker -> Device A seq 1 & seq 2 both succeed!
        $faultActive->failDeviceA = false;
        $stats = app(SyncDeviceDrainService::class)->drainPendingDevices(shopId: $shop->id);
        $this->assertSame(2, $stats['succeeded']);
        $this->assertSame(2, (int) $deviceA->fresh()->last_processed_sequence);
        $this->assertSame(3, Invoice::query()->forShop($shop->id)->count());

        // Part 2 (Q5): Inactive recoverable treasury (is_active = false, deleted_at = null) -> RETRY_WAIT -> reactivate -> SUCCEEDED!
        $this->createDirectAvailableGoldItem($shop, $branch1, 'A3', 900_000);
        $this->createDirectAvailableGoldItem($shop, $branch2, 'B2-ITEM', 950_000);
        $deviceBranch2 = $this->registerPosDeviceViaApi($owner, $branch2->id, 'POS-BR2', 'Branch 2 Device');

        $treasury1 = Treasury::query()->forShop($shop->id)->where('branch_id', $branch1->id)->firstOrFail();
        $treasury1->update(['is_active' => false]);

        $a3Resp = $this->actingAs($cashier)->postJson('/api/v1/sync/operations', [
            'device_code' => 'POS-A',
            'sequence_number' => 3,
            'client_created_at' => $this->recentIsoTimestamp(60),
            'payload' => ['item_codes' => ['A3'], 'payment_method' => 'cash'],
        ], $headers);
        $a3Resp->assertStatus(202)
            ->assertJsonPath('data.status', 'retry_wait')
            ->assertJsonPath('data.error_code', 'TREASURY_INACTIVE')
            ->assertJsonPath('data.resolution_type', null);

        // Branch 2 device continues unaffected!
        $this->actingAs($owner)->postJson('/api/v1/sync/operations', [
            'device_code' => $deviceBranch2->device_code,
            'sequence_number' => 1,
            'client_created_at' => $this->recentIsoTimestamp(50),
            'payload' => ['item_codes' => ['B2-ITEM'], 'payment_method' => 'cash'],
        ], ['X-Branch-Id' => (string) $branch2->id])->assertStatus(200)->assertJsonPath('data.status', 'succeeded');

        // Reactivate Branch 1 treasury -> worker automatically commits seq 3!
        $treasury1->update(['is_active' => true]);
        $stats2 = app(SyncDeviceDrainService::class)->drainPendingDevices(shopId: $shop->id);
        $this->assertSame(1, $stats2['succeeded']);
        $this->assertSame(3, (int) $deviceA->fresh()->last_processed_sequence);
    }

    /**
     * T-SYNC-06: Batch submission, partial rejection/conflict isolation, two-tier batch/operation idempotency,
     * live outcome replay, and bounded inline drain truncation handoff to background workers.
     */
    public function test_t_sync_06_batch_partial_failure_two_tier_idempotency_and_inline_drain_cap(): void
    {
        $fx = $this->createBranchedSyncShopFixture('SYNC-T06');
        $shop = $fx['shop'];
        $branch1 = $fx['branch1'];
        $owner = $fx['owner'];
        $cashier = $fx['cashier'];

        $this->createDirectAvailableGoldItem($shop, $branch1, 'P1', 1_000_000);
        $this->createDirectAvailableGoldItem($shop, $branch1, 'P2', 2_000_000);
        $this->createDirectAvailableGoldItem($shop, $branch1, 'P3', 3_000_000);
        $this->createDirectAvailableGoldItem($shop, $branch1, 'P4', 4_000_000);

        $this->registerPosDeviceViaApi($owner, $branch1->id, 'POS-A', 'Batch Device A');
        $headers = ['X-Branch-Id' => (string) $branch1->id];
        $ts1 = $this->recentIsoTimestamp(150);
        $ts2 = $this->recentIsoTimestamp(140);
        $ts3 = $this->recentIsoTimestamp(130);

        $batchPayload = [
            'device_code' => 'POS-A',
            'operations' => [
                ['sequence_number' => 1, 'client_created_at' => $ts1, 'payload' => ['item_codes' => ['P1']]],
                ['sequence_number' => 2, 'client_created_at' => $ts2, 'payload' => ['item_codes' => ['P1']]], // duplicate item -> rejected
                ['sequence_number' => 3, 'client_created_at' => $ts3, 'payload' => ['item_codes' => ['P2']]],
            ],
        ];

        $batch1 = $this->actingAs($cashier)->postJson('/api/v1/sync/batches', $batchPayload, array_merge($headers, [
            'Idempotency-Key' => 'batch-pos-a-001',
        ]));
        $batch1->assertStatus(200)
            ->assertHeader('X-Idempotency-Replayed', 'false')
            ->assertJsonPath('data.device_last_processed_sequence', 3)
            ->assertJsonPath('data.summary.total', 3)
            ->assertJsonPath('data.summary.succeeded', 2)
            ->assertJsonPath('data.summary.rejected', 1)
            ->assertJsonPath('data.results.0.status', 'succeeded')
            ->assertJsonPath('data.results.1.status', 'rejected')
            ->assertJsonPath('data.results.2.status', 'succeeded');

        // Replay exact batch with same Idempotency-Key -> replayed = true, zero new invoices!
        $batch1Replay = $this->actingAs($cashier)->postJson('/api/v1/sync/batches', $batchPayload, array_merge($headers, [
            'Idempotency-Key' => 'batch-pos-a-001',
        ]));
        $batch1Replay->assertStatus(200)
            ->assertHeader('X-Idempotency-Replayed', 'true')
            ->assertJsonPath('data.summary.replayed', 3)
            ->assertJsonPath('data.summary.succeeded', 2)
            ->assertJsonPath('data.summary.rejected', 1);
        $this->assertSame(2, Invoice::query()->forShop($shop->id)->count());

        // Reuse same batch Idempotency-Key with altered operations -> HTTP 409 IDEMPOTENCY_CONFLICT!
        $mutatedBatch = $batchPayload;
        $mutatedBatch['operations'][2]['payload']['item_codes'] = ['P3'];
        $this->actingAs($cashier)->postJson('/api/v1/sync/batches', $mutatedBatch, array_merge($headers, [
            'Idempotency-Key' => 'batch-pos-a-001',
        ]))->assertStatus(409)->assertJsonPath('error_code', 'IDEMPOTENCY_CONFLICT');

        // Partial batch with 1 per-item sequence conflict (seq 1 altered) + 1 valid new seq 4 -> seq 4 commits cleanly!
        $partialBatch = $this->actingAs($cashier)->postJson('/api/v1/sync/batches', [
            'device_code' => 'POS-A',
            'operations' => [
                ['sequence_number' => 1, 'client_created_at' => $ts1, 'payload' => ['item_codes' => ['P3']]], // conflicts with existing seq 1
                ['sequence_number' => 4, 'client_created_at' => $this->recentIsoTimestamp(100), 'payload' => ['item_codes' => ['P3']]],
            ],
        ], $headers);
        $partialBatch->assertStatus(200)
            ->assertJsonPath('data.summary.conflict', 1)
            ->assertJsonPath('data.summary.succeeded', 1)
            ->assertJsonPath('data.results.0.http_status', 409)
            ->assertJsonPath('data.results.0.error_code', 'SYNC_SEQUENCE_CONFLICT')
            ->assertJsonPath('data.results.1.status', 'succeeded')
            ->assertJsonPath('data.device_last_processed_sequence', 4);
        $this->assertSame(3, Invoice::query()->forShop($shop->id)->count());

        // Bounded inline drain cap (Q2): cap = 1 with 2 queued ops -> drains 1 inline, truncates, hands rest to sync:work!
        config()->set('sync.inline_drain_max_operations', 1);
        $this->createDirectAvailableGoldItem($shop, $branch1, 'P5', 1_200_000);
        $cappedBatch = $this->actingAs($cashier)->postJson('/api/v1/sync/batches', [
            'device_code' => 'POS-A',
            'operations' => [
                ['sequence_number' => 5, 'client_created_at' => $this->recentIsoTimestamp(80), 'payload' => ['item_codes' => ['P4']]],
                ['sequence_number' => 6, 'client_created_at' => $this->recentIsoTimestamp(70), 'payload' => ['item_codes' => ['P5']]],
            ],
        ], $headers);
        $cappedBatch->assertStatus(200)
            ->assertJsonPath('data.inline_drain_truncated', true)
            ->assertJsonPath('data.remaining_queued_count', 1)
            ->assertJsonPath('data.device_last_processed_sequence', 5)
            ->assertJsonPath('data.results.0.status', 'succeeded')
            ->assertJsonPath('data.results.1.status', 'waiting');

        // Background worker drains seq 6 cleanly!
        $this->artisan('sync:work', ['--once' => true, '--shop' => $shop->id])->assertExitCode(0);
        $this->assertSame(6, (int) PosDevice::query()->forShop($shop->id)->where('device_code', 'POS-A')->value('last_processed_sequence'));
        $this->assertSame(5, Invoice::query()->forShop($shop->id)->count());
    }

    /**
     * T-SYNC-08: Failure inserting receipt outbox (or post-sale hook) rolls back entire sale transaction atomically;
     * offline item state changes (sold online, in_transit, pending_approval, unpriced) become REJECTED & advance cursor.
     */
    public function test_t_sync_08_receipt_outbox_failure_rolls_back_sale_and_offline_item_state_changes_reject_cleanly(): void
    {
        $fx = $this->createBranchedSyncShopFixture('SYNC-T08');
        $shop = $fx['shop'];
        $branch1 = $fx['branch1'];
        $owner = $fx['owner'];
        $cashier = $fx['cashier'];

        $item1 = $this->createDirectAvailableGoldItem($shop, $branch1, 'R1', 1_000_000);
        $this->createDirectAvailableGoldItem($shop, $branch1, 'R2', 1_200_000);
        $inTransitItem = $this->createDirectAvailableGoldItem($shop, $branch1, 'R3', 1_300_000);
        $inTransitItem->update(['status' => GoldItemStatus::IN_TRANSIT, 'location_type' => InventoryLocationType::IN_TRANSIT]);
        $pendingItem = $this->createDirectAvailableGoldItem($shop, $branch1, 'R4', 1_400_000);
        $pendingItem->update(['status' => GoldItemStatus::PENDING_APPROVAL]);

        $this->registerPosDeviceViaApi($owner, $branch1->id, 'POS-A', 'Rollback Test Device');
        $headers = ['X-Branch-Id' => (string) $branch1->id];

        // Inject failure inside ReceiptOutboxRecorder -> MUST roll back invoice, item status, inventory & treasury movement!
        $failOutbox = new class
        {
            public bool $shouldFail = true;
        };

        $this->app->bind(ReceiptOutboxRecorder::class, static function () use ($failOutbox): ReceiptOutboxRecorder {
            return new class($failOutbox) extends ReceiptOutboxRecorder
            {
                public function __construct(private readonly object $ctrl) {}

                public function enqueueForInvoiceWithinTransaction($lockedShop, $lockedBranch, $invoice, $invoiceItems): ?ReceiptDelivery
                {
                    if ($this->ctrl->shouldFail) {
                        throw new RuntimeException('Simulated receipt outbox insert failure.');
                    }

                    return parent::enqueueForInvoiceWithinTransaction($lockedShop, $lockedBranch, $invoice, $invoiceItems);
                }
            };
        });

        $resp1 = $this->actingAs($cashier)->postJson('/api/v1/sync/operations', [
            'device_code' => 'POS-A',
            'sequence_number' => 1,
            'client_created_at' => $this->recentIsoTimestamp(120),
            'payload' => ['item_codes' => ['R1']],
        ], $headers);
        $resp1->assertStatus(202)->assertJsonPath('data.status', 'retry_wait');

        // Verify complete InnoDB rollback!
        $this->assertSame(0, Invoice::query()->forShop($shop->id)->count());
        $this->assertSame(0, ReceiptDelivery::query()->forShop($shop->id)->count());
        $this->assertSame(GoldItemStatus::AVAILABLE, $item1->fresh()->status);

        // Clear fault and drain -> succeeds with 1 invoice + 1 receipt outbox!
        $failOutbox->shouldFail = false;
        app(SyncDeviceDrainService::class)->drainPendingDevices(shopId: $shop->id);
        $this->assertSame(1, Invoice::query()->forShop($shop->id)->count());
        $this->assertSame(1, ReceiptDelivery::query()->forShop($shop->id)->count());
        $this->assertSame(GoldItemStatus::SOLD, $item1->fresh()->status);

        // Item R2 sold online BEFORE offline sync arrives; R3 in_transit; R4 pending_approval -> all reject & advance cursor!
        $this->actingAs($cashier)->postJson('/api/v1/sales', [
            'item_codes' => ['R2'],
        ], array_merge($headers, ['Idempotency-Key' => 'online-sale-r2']))->assertStatus(201);

        $batch = $this->actingAs($cashier)->postJson('/api/v1/sync/batches', [
            'device_code' => 'POS-A',
            'operations' => [
                ['sequence_number' => 2, 'client_created_at' => $this->recentIsoTimestamp(90), 'payload' => ['item_codes' => ['R2']]],
                ['sequence_number' => 3, 'client_created_at' => $this->recentIsoTimestamp(80), 'payload' => ['item_codes' => ['R3']]],
                ['sequence_number' => 4, 'client_created_at' => $this->recentIsoTimestamp(70), 'payload' => ['item_codes' => ['R4']]],
            ],
        ], $headers);
        $batch->assertStatus(200)
            ->assertJsonPath('data.summary.rejected', 3)
            ->assertJsonPath('data.device_last_processed_sequence', 4);
    }

    /**
     * T-SYNC-11: Branchless shop (Type B) full Device A & B parity with branch_id = NULL and zero branch rows.
     */
    public function test_t_sync_11_branchless_shop_full_offline_sync_and_outbox_parity(): void
    {
        $fx = $this->createBranchlessSyncShopFixture('SYNC-BL');
        $shop = $fx['shop'];
        $owner = $fx['owner'];
        $cashier = $fx['cashier'];

        $this->createDirectAvailableGoldItem($shop, null, 'BL-1', 1_500_000);
        $this->createDirectAvailableGoldItem($shop, null, 'BL-2', 2_000_000);

        $deviceA = $this->registerPosDeviceViaApi($owner, null, 'POS-BL-A', 'Branchless Terminal A');
        $this->assertNull($deviceA->branch_id);

        $this->actingAs($cashier)->postJson('/api/v1/sync/operations', [
            'device_code' => 'POS-BL-A',
            'sequence_number' => 2,
            'client_created_at' => $this->recentIsoTimestamp(100),
            'payload' => ['item_codes' => ['BL-2']],
        ])->assertStatus(202)->assertJsonPath('data.status', 'waiting');

        $resp1 = $this->actingAs($cashier)->postJson('/api/v1/sync/operations', [
            'device_code' => 'POS-BL-A',
            'sequence_number' => 1,
            'client_created_at' => $this->recentIsoTimestamp(110),
            'payload' => ['item_codes' => ['BL-1']],
        ]);
        $resp1->assertStatus(200)
            ->assertJsonPath('data.branch_id', null)
            ->assertJsonPath('data.device_last_processed_sequence', 2);

        $this->assertSame(0, $shop->branches()->count());
        $this->assertSame(2, Invoice::query()->forShop($shop->id)->whereNull('branch_id')->count());
        $this->assertSame(2, ReceiptDelivery::query()->forShop($shop->id)->whereNull('branch_id')->count());
    }

    /**
     * T-SYNC-12: Offline sync sale of consigned merchant GoldItem posts balanced CONSIGNMENT_SALE_PAYABLE journal
     * + receipt outbox atomically; online POST /v1/sales honors shop_settings.receipt_delivery_enabled.
     */
    public function test_t_sync_12_consignment_ledger_integration_and_online_sale_outbox_toggle(): void
    {
        $fx = $this->createBranchedSyncShopFixture('SYNC-T12');
        $shop = $fx['shop'];
        $branch1 = $fx['branch1'];
        $owner = $fx['owner'];
        $cashier = $fx['cashier'];
        $headers = ['X-Branch-Id' => (string) $branch1->id];

        // Open today's business period in shop timezone.
        $today = now($shop->timezone)->toDateString();
        $this->actingAs($owner)->postJson('/api/v1/periods', [
            'business_date' => $today,
        ], ['Idempotency-Key' => 'open-period-t12'])->assertStatus(201);

        $merchantResp = $this->actingAs($owner)->postJson('/api/v1/merchants', [
            'code' => 'MRC-SYNC',
            'name' => 'Consignment Merchant',
        ], ['Idempotency-Key' => 'create-merchant-sync-t12']);
        $merchantResp->assertStatus(201);
        $merchant = Merchant::query()->findOrFail((int) $merchantResp->json('data.id'));

        $consignedItem = $this->createDirectAvailableGoldItem(
            shop: $shop,
            branch: $branch1,
            code: 'CON-1',
            pricePiasters: 3_500_000,
            weightMg: 5_000,
            karat: 21,
            ownership: OwnershipType::CONSIGNMENT,
            merchantId: $merchant->id,
        );

        $this->registerPosDeviceViaApi($owner, $branch1->id, 'POS-CON', 'Consignment POS');

        $syncResp = $this->actingAs($cashier)->postJson('/api/v1/sync/operations', [
            'device_code' => 'POS-CON',
            'sequence_number' => 1,
            'client_created_at' => $this->recentIsoTimestamp(60, $shop->timezone),
            'payload' => ['item_codes' => ['CON-1']],
        ], $headers);
        $syncResp->assertStatus(200)
            ->assertJsonPath('data.status', 'succeeded');

        $this->assertSame('pending_settlement', $consignedItem->fresh()->consignment_settlement_status);
        $this->assertSame(1, JournalEntry::query()->forShop($shop->id)->where('entry_type', 'consignment_sale_payable')->count());
        $this->assertSame(1, ReceiptDelivery::query()->forShop($shop->id)->count());

        // Verify merchant statement reflects exact 5,000 mg gold payable derived from journal_lines!
        $stmt = $this->actingAs($owner)->getJson("/api/v1/merchants/{$merchant->id}/statement");
        $stmt->assertStatus(200)
            ->assertJsonPath('data.balances.gold_payable_mg', 5000);

        // Online POST /v1/sales creates receipt outbox when receipt_delivery_enabled = true.
        $this->createDirectAvailableGoldItem($shop, $branch1, 'ON-1', 1_000_000);
        $this->actingAs($cashier)->postJson('/api/v1/sales', ['item_codes' => ['ON-1']], array_merge($headers, [
            'Idempotency-Key' => 'online-outbox-on',
        ]))->assertStatus(201)->assertJsonPath('data.receipt_delivery.status', 'pending');
        $this->assertSame(2, ReceiptDelivery::query()->forShop($shop->id)->count());

        // Online POST /v1/sales skips receipt outbox when receipt_delivery_enabled = false.
        $shop->settings()->update(['receipt_delivery_enabled' => false]);
        $this->createDirectAvailableGoldItem($shop, $branch1, 'ON-2', 1_000_000);
        $this->actingAs($cashier)->postJson('/api/v1/sales', ['item_codes' => ['ON-2']], array_merge($headers, [
            'Idempotency-Key' => 'online-outbox-off',
        ]))->assertStatus(201);
        $this->assertSame(2, ReceiptDelivery::query()->forShop($shop->id)->count());
    }
}
