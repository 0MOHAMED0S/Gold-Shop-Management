<?php

namespace Tests\Feature\Recovery;

use App\Contracts\Recovery\DurableOperationStore;
use App\Contracts\Sync\SyncExecutionHook;
use App\Enums\OwnershipType;
use App\Exceptions\RecoveryException;
use App\Models\GoldItem;
use App\Models\Invoice;
use App\Models\Merchant;
use App\Models\ReceiptDelivery;
use App\Models\SyncOperation;
use App\Models\Treasury;
use App\Models\TreasuryMovement;
use App\Models\User;
use App\Services\Recovery\DurableOperationRecorder;
use App\Services\Recovery\SqliteDurableOperationStore;
use App\Services\Sync\NullSyncExecutionHook;
use App\Services\Treasury\TreasuryMovementRecorder;
use App\Support\Recovery\DurableClosingRecord;
use App\Support\Recovery\DurableOperationRecord;
use Carbon\CarbonImmutable;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Support\CreatesSyncFixtures;
use Tests\Support\TruncatesDatabaseTables;
use Tests\TestCase;

class Phase5Step2DurableCaptureAndOperationNumberTest extends TestCase
{
    use CreatesSyncFixtures;
    use DatabaseTruncation;
    use TruncatesDatabaseTables;

    private string $durableDir;

    private string $durableSqlitePath;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
        $this->initIsolatedFakeReceiptStore();

        $this->durableDir = storage_path('framework/testing/durable_step2_'.Str::uuid());
        mkdir($this->durableDir, 0775, true);
        $this->durableSqlitePath = $this->durableDir.DIRECTORY_SEPARATOR.'durable_operations.sqlite';

        config()->set('recovery.durable.capture_enabled', true);
        config()->set('recovery.durable.sqlite_path', $this->durableSqlitePath);
        config()->set('recovery.durable.hmac_key', 'step2-test-hmac');
        config()->set('sync.inline_drain_enabled', true);

        // Freeze test clock to a deterministic mid-day shop timestamp so tests never depend on wall-clock time.
        $this->freezeSyncClock('2026-12-15 12:00:00', 'Africa/Cairo');
    }

    protected function tearDown(): void
    {
        try {
            $this->cleanupIsolatedFakeReceiptStore();
            $this->removeDirectory($this->durableDir);
            $this->truncateAllTables();
        } finally {
            $this->resetSyncClock();
            parent::tearDown();
        }
    }

    public function test_durable_capture_records_only_after_commit_and_writes_zero_rows_on_rollback(): void
    {
        $fx = $this->createBranchedSyncShopFixture('STEP2-CAP');
        $shop = $fx['shop'];
        $branch1 = $fx['branch1'];
        $owner = $fx['owner'];
        $cashier = $fx['cashier'];
        $headers = ['X-Branch-Id' => (string) $branch1->id];

        $this->createDirectAvailableGoldItem($shop, $branch1, 'P1', 1_200_000, 10_000);
        $this->createDirectAvailableGoldItem($shop, $branch1, 'P2', 1_800_000, 15_000);
        $this->createDirectAvailableGoldItem($shop, $branch1, 'P3', 900_000, 8_000);

        $store = app(DurableOperationStore::class);
        $store->initialize();

        // 1. Inject toggleable failure INSIDE SaleService transaction (TreasuryMovementRecorder throws -> InnoDB rolls back).
        $faultCtrl = new class
        {
            public bool $failNext = true;
        };

        $this->app->bind(TreasuryMovementRecorder::class, static function () use ($faultCtrl): TreasuryMovementRecorder {
            return new class($faultCtrl) extends TreasuryMovementRecorder
            {
                public function __construct(private readonly object $ctrl) {}

                public function recordSaleInflow(Treasury $lockedTreasury, Invoice $invoice, User $actor, array $metadata = []): TreasuryMovement
                {
                    if ($this->ctrl->failNext) {
                        $this->ctrl->failNext = false;
                        throw new RuntimeException('Simulated treasury write failure before commit');
                    }

                    return parent::recordSaleInflow($lockedTreasury, $invoice, $actor, $metadata);
                }
            };
        });

        $this->actingAs($cashier)->postJson('/api/v1/sales', [
            'item_codes' => ['P1'],
            'operation_number' => 'OP-ROLLBACK-1',
        ], array_merge($headers, ['Idempotency-Key' => 'step2-rb-1']))->assertStatus(500);

        // STRICT INVARIANT: Rolled-back sale writes ZERO rows to MySQL AND ZERO rows to SQLite durable store!
        $this->assertSame(0, Invoice::query()->forShop($shop->id)->count());
        $this->assertCount(0, $store->listOperationsForShop($shop->id));

        // 2. Open business period + create consigned item linked to a merchant -> verify online sale & consigned journal capture!
        $today = now($shop->timezone)->toDateString();
        $pResp = $this->actingAs($owner)->postJson('/api/v1/periods', ['business_date' => $today], ['Idempotency-Key' => 'step2-open-p1']);
        $pResp->assertStatus(201);
        $periodId = (int) $pResp->json('data.id');

        $merchant = Merchant::query()->create([
            'shop_id' => $shop->id,
            'code' => 'MRC-01',
            'name' => 'Al-Gold Merchant',
            'is_active' => true,
            'created_by' => $owner->id,
        ]);

        GoldItem::query()->where('shop_id', $shop->id)->where('code', 'P2')->update([
            'ownership_type' => OwnershipType::CONSIGNMENT->value,
            'merchant_id' => $merchant->id,
            'consignment_settlement_status' => 'unsettled',
        ]);

        // Committed online sale with explicit operation_number 'OP-501' (consigned item P2 + shop-owned P1).
        $sale1 = $this->actingAs($cashier)->postJson('/api/v1/sales', [
            'item_codes' => ['P1', 'P2'],
            'operation_number' => 'op-501',
        ], array_merge($headers, ['Idempotency-Key' => 'step2-sale-1']));

        $sale1->assertStatus(201)
            ->assertJsonPath('data.operation_number', 'OP-501')
            ->assertJsonPath('data.invoice_number', 'INV-000001');

        // Verify ReceiptDelivery payload embeds operation_number 'OP-501'!
        $rcpt1 = ReceiptDelivery::query()->where('shop_id', $shop->id)->where('invoice_id', (int) $sale1->json('data.id'))->firstOrFail();
        $this->assertSame('OP-501', $rcpt1->decodedPayload()['operation_number']);

        // 3. Committed offline sync sale with payload.operation_number 'OP-502'!
        $this->registerPosDeviceViaApi($owner, $branch1->id, 'POS-STEP2', 'Step 2 POS');
        $syncResp = $this->actingAs($cashier)->postJson('/api/v1/sync/operations', [
            'device_code' => 'POS-STEP2',
            'sequence_number' => 1,
            'client_created_at' => $this->sameDayIsoTimestamp($today, 60, $shop->timezone),
            'payload' => [
                'item_codes' => ['P3'],
                'operation_number' => 'OP-502',
            ],
        ], $headers);
        $syncResp->assertStatus(200)
            ->assertJsonPath('data.status', 'succeeded')
            ->assertJsonPath('data.intended_business_date', $today)
            ->assertJsonPath('data.result_payload.operation_number', 'OP-502');

        // 4. Close business period -> verify durable daily closing captured!
        $this->actingAs($owner)->postJson("/api/v1/periods/{$periodId}/close", [
            'notes' => 'Step 2 close',
        ], ['Idempotency-Key' => 'step2-close-p1'])->assertStatus(200);

        // Inspect SQLite WAL durable store!
        $ops = $store->listOperationsForShop($shop->id);
        $closings = $store->listDailyClosingsForShop($shop->id);

        $this->assertCount(2, $ops);
        $this->assertTrue($ops[0]['checksum_valid']);
        $this->assertTrue($ops[0]['hmac_valid']);
        $this->assertSame('OP-501', $ops[0]['record']->operationNumber);
        $this->assertSame('online_sale', $ops[0]['record']->sourceChannel);
        $this->assertSame('step2-sale-1', $ops[0]['record']->idempotencyKey);
        $this->assertNotEmpty($ops[0]['record']->payload['idempotency']);
        $this->assertCount(1, $ops[0]['record']->payload['consignment_journals']);

        $this->assertTrue($ops[1]['checksum_valid']);
        $this->assertTrue($ops[1]['hmac_valid']);
        $this->assertSame('OP-502', $ops[1]['record']->operationNumber);
        $this->assertSame('offline_sync', $ops[1]['record']->sourceChannel);
        $this->assertNotEmpty($ops[1]['record']->payload['offline_sync']);
        $this->assertSame('POS-STEP2', $ops[1]['record']->payload['offline_sync']['device_code']);

        $this->assertCount(1, $closings);
        $this->assertTrue($closings[0]['checksum_valid']);
        $this->assertTrue($closings[0]['hmac_valid']);
        $this->assertSame(2, $closings[0]['record']->invoicesCount);
        $this->assertSame(3_900_000, $closings[0]['record']->invoicesTotalPiasters);
    }

    public function test_offline_sync_rollback_writes_zero_durable_rows(): void
    {
        $fx = $this->createBranchedSyncShopFixture('STEP2-SRB');
        $shop = $fx['shop'];
        $branch1 = $fx['branch1'];
        $owner = $fx['owner'];
        $cashier = $fx['cashier'];
        $headers = ['X-Branch-Id' => (string) $branch1->id];

        $this->createDirectAvailableGoldItem($shop, $branch1, 'SRB-1', 1_000_000);
        $this->registerPosDeviceViaApi($owner, $branch1->id, 'POS-SRB', 'Rollback POS');

        $store = app(DurableOperationStore::class);
        $store->initialize();

        $this->app->bind(SyncExecutionHook::class, static function (): SyncExecutionHook {
            return new class extends NullSyncExecutionHook
            {
                public function afterSaleBeforeSyncCommit(SyncOperation $operation, Invoice $invoice): void
                {
                    throw new RuntimeException('Simulated crash right before TX #2 commit');
                }
            };
        });

        $resp = $this->actingAs($cashier)->postJson('/api/v1/sync/operations', [
            'device_code' => 'POS-SRB',
            'sequence_number' => 1,
            'client_created_at' => $this->recentIsoTimestamp(60),
            'payload' => ['item_codes' => ['SRB-1'], 'operation_number' => 'OP-SRB-1'],
        ], $headers);
        $resp->assertStatus(202)->assertJsonPath('data.status', 'retry_wait');

        $this->assertSame(0, Invoice::query()->forShop($shop->id)->count());
        $this->assertCount(0, $store->listOperationsForShop($shop->id));
    }

    public function test_non_xa_post_commit_crash_window_and_idempotent_backfill_recovery(): void
    {
        $fx = $this->createBranchedSyncShopFixture('STEP2-WIN');
        $shop = $fx['shop'];
        $branch1 = $fx['branch1'];
        $owner = $fx['owner'];
        $cashier = $fx['cashier'];
        $headers = ['X-Branch-Id' => (string) $branch1->id];

        $this->createDirectAvailableGoldItem($shop, $branch1, 'WIN-1', 1_200_000);
        $today = now($shop->timezone)->toDateString();
        $p = $this->actingAs($owner)->postJson('/api/v1/periods', ['business_date' => $today], ['Idempotency-Key' => 'win-open']);
        $periodId = (int) $p->json('data.id');

        // Simulate transient SQLite failure right in the post-commit window after MySQL commits!
        $this->app->bind(DurableOperationStore::class, static function (): DurableOperationStore {
            return new class extends SqliteDurableOperationStore
            {
                public function appendOperation(DurableOperationRecord $record): DurableOperationRecord
                {
                    throw RecoveryException::durableStoreUnavailableOrCorrupted('Simulated post-commit SQLite volume disconnect');
                }

                public function appendDailyClosing(DurableClosingRecord $record): DurableClosingRecord
                {
                    throw RecoveryException::durableStoreUnavailableOrCorrupted('Simulated post-commit SQLite volume disconnect');
                }
            };
        });

        // MySQL financial transaction still commits cleanly (non-XA honesty: never falsely rollback committed money!).
        $this->actingAs($cashier)->postJson('/api/v1/sales', [
            'item_codes' => ['WIN-1'],
            'operation_number' => 'OP-WIN-1',
        ], array_merge($headers, ['Idempotency-Key' => 'win-sale-1']))->assertStatus(201);

        $this->actingAs($owner)->postJson("/api/v1/periods/{$periodId}/close", [], ['Idempotency-Key' => 'win-close'])->assertStatus(200);

        // Restore healthy SQLite store -> currently empty because post-commit writes failed!
        $healthyStore = new SqliteDurableOperationStore($this->durableSqlitePath, 5000, 'step2-test-hmac');
        $healthyStore->initialize();
        $this->app->instance(DurableOperationStore::class, $healthyStore);
        $this->assertCount(0, $healthyStore->listOperationsForShop($shop->id));
        $this->assertCount(0, $healthyStore->listDailyClosingsForShop($shop->id));

        // Explicit catch-up backfill reconstructs the missing durable records idempotently!
        $recorder = new DurableOperationRecorder($healthyStore);
        $first = $recorder->backfillMissingForShop($shop->id);
        $this->assertSame(1, $first['operations_backfilled']);
        $this->assertSame(1, $first['closings_backfilled']);

        // Second backfill is strictly idempotent (zero duplicates!).
        $second = $recorder->backfillMissingForShop($shop->id);
        $this->assertSame(0, $second['operations_backfilled']);
        $this->assertSame(1, $second['operations_already_present']);
        $this->assertSame(0, $second['closings_backfilled']);
        $this->assertSame(1, $second['closings_already_present']);

        $ops = $healthyStore->listOperationsForShop($shop->id);
        $this->assertCount(1, $ops);
        $this->assertSame('OP-WIN-1', $ops[0]['record']->operationNumber);
        $this->assertSame('win-sale-1', $ops[0]['record']->idempotencyKey);
    }

    public function test_dr_q4_operation_number_default_conflict_and_cross_shop_independence(): void
    {
        $fxA = $this->createBranchedSyncShopFixture('OPN-A');
        $fxB = $this->createBranchedSyncShopFixture('OPN-B');

        $this->createDirectAvailableGoldItem($fxA['shop'], $fxA['branch1'], 'P1', 1_200_000);
        $this->createDirectAvailableGoldItem($fxA['shop'], $fxA['branch1'], 'P2', 1_800_000);
        $this->createDirectAvailableGoldItem($fxA['shop'], $fxA['branch1'], 'P3', 900_000);
        $this->createDirectAvailableGoldItem($fxB['shop'], $fxB['branch1'], 'P1', 1_500_000);

        $headersA = ['X-Branch-Id' => (string) $fxA['branch1']->id];
        $headersB = ['X-Branch-Id' => (string) $fxB['branch1']->id];

        // 1. Omitting operation_number defaults cleanly to invoice_number ('INV-000001').
        $defaultResp = $this->actingAs($fxA['cashier'])->postJson('/api/v1/sales', [
            'item_codes' => ['P1'],
        ], array_merge($headersA, ['Idempotency-Key' => 'opn-default']));
        $defaultResp->assertStatus(201)
            ->assertJsonPath('data.invoice_number', 'INV-000001')
            ->assertJsonPath('data.operation_number', 'INV-000001');

        // 2. Explicit operation_number 'OP-500' in Shop A AND identical 'OP-500' in Shop B both succeed!
        $a500 = $this->actingAs($fxA['cashier'])->postJson('/api/v1/sales', [
            'item_codes' => ['P2'],
            'operation_number' => 'OP-500',
        ], array_merge($headersA, ['Idempotency-Key' => 'opn-500']));
        $a500->assertStatus(201)->assertJsonPath('data.operation_number', 'OP-500');

        $b500 = $this->actingAs($fxB['cashier'])->postJson('/api/v1/sales', [
            'item_codes' => ['P1'],
            'operation_number' => 'OP-500',
        ], array_merge($headersB, ['Idempotency-Key' => 'opn-500']));
        $b500->assertStatus(201)->assertJsonPath('data.operation_number', 'OP-500');

        // 3. Same Idempotency-Key + altered operation_number -> 409 IDEMPOTENCY_CONFLICT!
        $this->actingAs($fxA['cashier'])->postJson('/api/v1/sales', [
            'item_codes' => ['P2'],
            'operation_number' => 'OP-501',
        ], array_merge($headersA, ['Idempotency-Key' => 'opn-500']))
            ->assertStatus(409)
            ->assertJsonPath('error_code', 'IDEMPOTENCY_CONFLICT');

        // 4. Different Idempotency-Key + duplicate operation_number in SAME shop -> 409 OPERATION_NUMBER_ALREADY_EXISTS!
        $this->actingAs($fxA['cashier'])->postJson('/api/v1/sales', [
            'item_codes' => ['P3'],
            'operation_number' => 'OP-500',
        ], array_merge($headersA, ['Idempotency-Key' => 'opn-500-dup']))
            ->assertStatus(409)
            ->assertJsonPath('error_code', 'OPERATION_NUMBER_ALREADY_EXISTS');

        // 5. Filtering GET /api/v1/sales?operation_number=OP-500 returns strictly own shop's invoice!
        $listA = $this->actingAs($fxA['cashier'])->getJson('/api/v1/sales?operation_number=OP-500', $headersA);
        $listA->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', (int) $a500->json('data.id'))
            ->assertJsonPath('data.0.shop_id', $fxA['shop']->id);
    }

    /**
     * NEW-P5-01 Regression: Explicitly verify midnight-boundary and UTC-vs-shop-timezone rollover behavior
     * under deterministic frozen clocks rather than depending on real wall-clock execution time.
     *
     * Proves:
     * 1. At 00:00:30 Africa/Cairo (22:00:30Z previous UTC date), subtracting 60s produces a prior-day
     *    business date (2026-12-14) which SyncPeriodGuard legitimately holds as awaiting_resolution
     *    (ORIGINAL_BUSINESS_PERIOD_CLOSED) with ZERO invoices and ZERO durable SQLite rows.
     * 2. A UTC timestamp representing 00:00:10 Africa/Cairo on the open day (2026-12-14T22:00:10Z) AND
     *    sameDayIsoTimestamp() both stay strictly on 2026-12-15, post cleanly (200 succeeded), and write
     *    a valid checksum/HMAC durable record for 2026-12-15.
     * 3. Advancing across the next midnight to 2026-12-16 00:00:30 Africa/Cairo while only 2026-12-15 is open
     *    deterministically yields retry_wait (TARGET_BUSINESS_PERIOD_NOT_OPEN) with ZERO extra invoices/durable rows.
     * 4. Resetting the frozen clock clears both Carbon and CarbonImmutable test clocks cleanly.
     */
    public function test_midnight_boundary_and_timezone_rollover_enforce_period_guard_and_durable_capture(): void
    {
        // Freeze 30 seconds after Africa/Cairo midnight while UTC is still on the previous calendar date!
        $this->freezeSyncClock('2026-12-15 00:00:30', 'Africa/Cairo');
        $this->assertSame('2026-12-14', now('UTC')->toDateString());
        $this->assertSame('2026-12-15', now('Africa/Cairo')->toDateString());

        $fx = $this->createBranchedSyncShopFixture('STEP2-MID', 'Africa/Cairo');
        $shop = $fx['shop'];
        $branch1 = $fx['branch1'];
        $owner = $fx['owner'];
        $cashier = $fx['cashier'];
        $headers = ['X-Branch-Id' => (string) $branch1->id];

        $this->createDirectAvailableGoldItem($shop, $branch1, 'MID-PREV', 1_000_000, 10_000);
        $this->createDirectAvailableGoldItem($shop, $branch1, 'MID-SAME', 1_100_000, 11_000);
        $this->createDirectAvailableGoldItem($shop, $branch1, 'MID-NEXT', 1_200_000, 12_000);

        $store = app(DurableOperationStore::class);
        $store->initialize();

        $openBusinessDate = now($shop->timezone)->toDateString();
        $this->assertSame('2026-12-15', $openBusinessDate);

        $this->actingAs($owner)->postJson('/api/v1/periods', [
            'business_date' => $openBusinessDate,
        ], ['Idempotency-Key' => 'mid-open-2026-12-15'])->assertStatus(201);

        $this->registerPosDeviceViaApi($owner, $branch1->id, 'POS-MID-1', 'Midnight Prior-Day POS');
        $this->registerPosDeviceViaApi($owner, $branch1->id, 'POS-MID-2', 'Midnight Same-Day POS');
        $this->registerPosDeviceViaApi($owner, $branch1->id, 'POS-MID-3', 'Midnight Next-Day POS');

        // 1. Subtracting 60s at 00:00:30 crosses midnight backward to 2026-12-14 23:59:30+02:00 -> MUST hold (202)!
        $crossedBackTs = $this->recentIsoTimestamp(60, $shop->timezone);
        $this->assertSame('2026-12-14T23:59:30+02:00', $crossedBackTs);

        $priorDayResp = $this->actingAs($cashier)->postJson('/api/v1/sync/operations', [
            'device_code' => 'POS-MID-1',
            'sequence_number' => 1,
            'client_created_at' => $crossedBackTs,
            'payload' => [
                'item_codes' => ['MID-PREV'],
                'operation_number' => 'OP-MID-PREV',
            ],
        ], $headers);
        $priorDayResp->assertStatus(202)
            ->assertJsonPath('data.status', 'awaiting_resolution')
            ->assertJsonPath('data.resolution_type', 'closed_period')
            ->assertJsonPath('data.error_code', 'ORIGINAL_BUSINESS_PERIOD_CLOSED')
            ->assertJsonPath('data.intended_business_date', '2026-12-14');

        $this->assertSame(0, Invoice::query()->forShop($shop->id)->count());
        $this->assertCount(0, $store->listOperationsForShop($shop->id));

        // 2. Verify sameDayIsoTimestamp clamps cleanly to 00:00:00+02:00 AND UTC timestamp 2026-12-14T22:00:10Z
        //    maps to Africa/Cairo 2026-12-15 -> posts cleanly (200 succeeded) and writes durable SQLite record!
        $this->assertSame('2026-12-15T00:00:00+02:00', $this->sameDayIsoTimestamp($openBusinessDate, 60, $shop->timezone));

        $sameDayResp = $this->actingAs($cashier)->postJson('/api/v1/sync/operations', [
            'device_code' => 'POS-MID-2',
            'sequence_number' => 1,
            'client_created_at' => '2026-12-14T22:00:10Z',
            'payload' => [
                'item_codes' => ['MID-SAME'],
                'operation_number' => 'OP-MID-SAME',
            ],
        ], $headers);
        $sameDayResp->assertStatus(200)
            ->assertJsonPath('data.status', 'succeeded')
            ->assertJsonPath('data.intended_business_date', '2026-12-15')
            ->assertJsonPath('data.result_payload.operation_number', 'OP-MID-SAME');

        $this->assertSame(1, Invoice::query()->forShop($shop->id)->count());
        $ops = $store->listOperationsForShop($shop->id);
        $this->assertCount(1, $ops);
        $this->assertTrue($ops[0]['checksum_valid']);
        $this->assertTrue($ops[0]['hmac_valid']);
        $this->assertSame('OP-MID-SAME', $ops[0]['record']->operationNumber);
        $this->assertSame('2026-12-15', $ops[0]['record']->businessDate);

        // 3. Advance clock across next midnight (2026-12-16 00:00:30 Africa/Cairo) while only 2026-12-15 is open
        //    -> SyncPeriodGuard deterministically defers as retry_wait (TARGET_BUSINESS_PERIOD_NOT_OPEN)!
        $this->freezeSyncClock('2026-12-16 00:00:30', 'Africa/Cairo');
        $nextDayResp = $this->actingAs($cashier)->postJson('/api/v1/sync/operations', [
            'device_code' => 'POS-MID-3',
            'sequence_number' => 1,
            'client_created_at' => '2026-12-16T00:00:10+02:00',
            'payload' => [
                'item_codes' => ['MID-NEXT'],
                'operation_number' => 'OP-MID-NEXT',
            ],
        ], $headers);
        $nextDayResp->assertStatus(202)
            ->assertJsonPath('data.status', 'retry_wait')
            ->assertJsonPath('data.error_code', 'TARGET_BUSINESS_PERIOD_NOT_OPEN')
            ->assertJsonPath('data.intended_business_date', '2026-12-16');

        // Still strictly 1 invoice and 1 durable operation!
        $this->assertSame(1, Invoice::query()->forShop($shop->id)->count());
        $this->assertCount(1, $store->listOperationsForShop($shop->id));

        // 4. Restoring frozen clock leaves zero test-clock leakage on Carbon or CarbonImmutable.
        $this->resetSyncClock();
        $this->assertFalse(Carbon::hasTestNow());
        $this->assertFalse(CarbonImmutable::hasTestNow());
    }

    private function removeDirectory(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir.DIRECTORY_SEPARATOR.$entry;
            if (is_dir($path)) {
                $this->removeDirectory($path);
            } elseif (is_file($path)) {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }
}
