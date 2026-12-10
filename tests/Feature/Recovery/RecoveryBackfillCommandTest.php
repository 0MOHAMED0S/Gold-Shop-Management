<?php

namespace Tests\Feature\Recovery;

use App\Contracts\Recovery\DurableOperationStore;
use App\Enums\OwnershipType;
use App\Enums\RecoveryRunStatus;
use App\Enums\RecoveryVerdict;
use App\Enums\ShopStatus;
use App\Exceptions\RecoveryException;
use App\Models\BranchUser;
use App\Models\Invoice;
use App\Models\RecoveryRun;
use App\Models\Shop;
use App\Services\Receipts\ReceiptDeliveryWorkerService;
use App\Services\Recovery\CrossSourceReconciler;
use App\Services\Recovery\DurableOperationBackfillService;
use App\Services\Recovery\DurableOperationRecorder;
use App\Services\Recovery\ShopBackupService;
use App\Services\Recovery\ShopRecoveryService;
use App\Services\Recovery\ShopRestoreService;
use App\Services\Recovery\SqliteDurableOperationStore;
use App\Support\Recovery\DurableOperationRecord;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use PDO;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\Support\CreatesRecoveryFixtures;
use Tests\Support\TruncatesDatabaseTables;
use Tests\TestCase;

class RecoveryBackfillCommandTest extends TestCase
{
    use CreatesRecoveryFixtures;
    use TruncatesDatabaseTables;

    protected function setUp(): void
    {
        parent::setUp();
        $this->truncateAllTables();
        $this->seedRolesAndPermissionsOnce();
        $this->setUpRecoveryIsolation();
    }

    protected function tearDown(): void
    {
        try {
            $this->tearDownRecoveryIsolation();
        } finally {
            $this->resetRecoveryClock();
            parent::tearDown();
        }
    }

    /**
     * Requirement: Repeated execution, dry-run behavior (nonexistent and partial store),
     * zero financial mutations across all 34 tenant tables, and existing idempotency + recovery parity.
     */
    public function test_dry_run_repeated_execution_no_financial_mutation_and_recovery_idempotency(): void
    {
        $this->freezeRecoveryClock('2026-12-15 11:00:00', 'Africa/Cairo');
        $shopA = $this->createRecoveryShopFixture('SHOP_BF_1', 'Backfill Shop 1', hasBranches: true);
        $shopB = $this->createRecoveryShopFixture('SHOP_BF_2', 'Backfill Shop 2', hasBranches: false);
        $shopAId = (int) $shopA['shop']->id;
        $shopBId = (int) $shopB['shop']->id;

        // Register POS device for Shop A before backup.
        Sanctum::actingAs($shopA['owner']);
        $devResp = $this->postJson('/api/v1/sync/devices', [
            'device_code' => 'POS-BF-1',
            'name' => 'Backfill POS 1',
        ], ['X-Branch-Id' => (string) $shopA['branch1']->id])->assertCreated();
        $deviceId = (int) $devResp->json('data.id');

        $manifestA = app(ShopBackupService::class)->createBackup($shopAId, 'snap_bf_pre');

        // Commit online sale (consigned C1 + shop-owned P1), offline sync sale (P2), and Day 1 close on Shop A.
        Sanctum::actingAs($shopA['cashier']);
        $onlinePayload = [
            'item_codes' => ['P1', 'C1'],
            'payment_method' => 'cash',
            'invoice_number' => 'INV-BF-1',
            'operation_number' => 'OP-BF-1',
        ];
        $this->postJson('/api/v1/sales', $onlinePayload, [
            'Idempotency-Key' => 'idem-bf-online-1',
            'X-Branch-Id' => (string) $shopA['branch1']->id,
        ])->assertCreated();

        $syncPayload = [
            'device_id' => $deviceId,
            'sequence_number' => 1,
            'operation_type' => 'sale',
            'client_operation_id' => 'cli-bf-sync-1',
            'client_created_at' => $this->sameBusinessDayClientTimestamp($shopA, 60),
            'payload' => [
                'item_codes' => ['P2'],
                'payment_method' => 'cash',
                'invoice_number' => 'INV-BF-2',
                'operation_number' => 'OP-BF-2',
            ],
        ];
        $this->postJson('/api/v1/sync/operations', $syncPayload, [
            'X-Branch-Id' => (string) $shopA['branch1']->id,
        ])->assertOk()->assertJsonPath('data.status', 'succeeded');

        app(ReceiptDeliveryWorkerService::class)->processBatch(shopId: $shopAId, maxJobs: 10);

        Sanctum::actingAs($shopA['owner']);
        $this->postJson('/api/v1/periods/close', [
            'notes' => 'Backfill verified closing note',
        ], ['Idempotency-Key' => 'idem-bf-close-1'])->assertOk();

        // Capture full 34-table tenant digests BEFORE removing SQLite file and running backfill!
        $preDigestA = $this->captureTenantStateDigest($shopAId);
        $preDigestB = $this->captureTenantStateDigest($shopBId);

        // Simulate post-commit crash window where SQLite file does not exist at all yet!
        foreach ([$this->durableSqlitePath, $this->durableSqlitePath.'-wal', $this->durableSqlitePath.'-shm'] as $f) {
            if (is_file($f)) {
                unlink($f);
            }
        }
        $this->assertFileDoesNotExist($this->durableSqlitePath);

        // 1. Dry-run when SQLite file does not exist -> detects 2 ops + 1 closing, writes ZERO rows, creates ZERO files!
        [$dryExit1, $dryJson1] = $this->runBackfillCli(['--shop' => 'SHOP_BF_1', '--dry-run' => true]);
        $this->assertSame(0, $dryExit1);
        $this->assertSame('dry_run', $dryJson1['status']);
        $this->assertTrue($dryJson1['dry_run']);
        $this->assertSame(1, $dryJson1['shops_scanned']);
        $this->assertSame(2, $dryJson1['operations_examined']);
        $this->assertSame(1, $dryJson1['closings_examined']);
        $this->assertSame(3, $dryJson1['missing_records_detected']);
        $this->assertSame(0, $dryJson1['records_backfilled']);
        $this->assertSame(0, $dryJson1['records_skipped']);
        $this->assertSame(0, $dryJson1['records_failed']);
        $this->assertFileDoesNotExist($this->durableSqlitePath);

        // 2. Real execution -> backfills 2 ops + 1 closing cleanly!
        [$runExit1, $runJson1] = $this->runBackfillCli(['--shop' => 'SHOP_BF_1']);
        $this->assertSame(0, $runExit1);
        $this->assertSame('ok', $runJson1['status']);
        $this->assertSame(1, $runJson1['shops_scanned']);
        $this->assertSame(2, $runJson1['operations_examined']);
        $this->assertSame(1, $runJson1['closings_examined']);
        $this->assertSame(3, $runJson1['missing_records_detected']);
        $this->assertSame(3, $runJson1['records_backfilled']);
        $this->assertSame(2, $runJson1['operations_backfilled']);
        $this->assertSame(1, $runJson1['closings_backfilled']);
        $this->assertSame(0, $runJson1['records_skipped']);
        $this->assertSame(0, $runJson1['records_failed']);
        $this->assertFileExists($this->durableSqlitePath);

        // 3. Repeated executions (2nd and 3rd runs) -> strictly idempotent (0 backfilled, 3 skipped, 0 failed)!
        foreach ([2, 3] as $attempt) {
            [$repeatExit, $repeatJson] = $this->runBackfillCli(['--shop' => 'SHOP_BF_1']);
            $this->assertSame(0, $repeatExit, "Repeat run #{$attempt} failed");
            $this->assertSame('ok', $repeatJson['status']);
            $this->assertSame(3, $repeatJson['records_examined']);
            $this->assertSame(0, $repeatJson['missing_records_detected']);
            $this->assertSame(0, $repeatJson['records_backfilled']);
            $this->assertSame(3, $repeatJson['records_skipped']);
            $this->assertSame(0, $repeatJson['records_failed']);
        }

        // 4. Dry-run on partial store (delete OP-BF-2 only) leaves SQLite untouched!
        $this->assertSame(1, $this->deleteDurableOperationForTest($shopAId, 'OP-BF-2'));
        $store = app(DurableOperationStore::class);
        $this->assertCount(1, $store->listOperationsForShop($shopAId));

        [$dryExit2, $dryJson2] = $this->runBackfillCli(['--shop' => 'SHOP_BF_1', '--dry-run' => true]);
        $this->assertSame(0, $dryExit2);
        $this->assertSame('dry_run', $dryJson2['status']);
        $this->assertSame(2, $dryJson2['operations_examined']);
        $this->assertSame(1, $dryJson2['operations_missing']);
        $this->assertSame(1, $dryJson2['operations_skipped']);
        $this->assertSame(0, $dryJson2['records_backfilled']);
        $this->assertSame(2, $dryJson2['records_skipped']); // 1 op + 1 closing
        $this->assertCount(1, $store->listOperationsForShop($shopAId)); // Dry-run wrote ZERO rows!

        // Backfill the remaining single missing record cleanly.
        [$runExit2, $runJson2] = $this->runBackfillCli(['--shop' => 'SHOP_BF_1']);
        $this->assertSame(0, $runExit2);
        $this->assertSame(1, $runJson2['operations_backfilled']);
        $this->assertSame(0, $runJson2['closings_backfilled']);
        $this->assertSame(2, $runJson2['records_skipped']);
        $this->assertCount(2, $store->listOperationsForShop($shopAId));
        $this->assertCount(1, $store->listDailyClosingsForShop($shopAId));

        // 5. Proof of ZERO financial / primary DB mutations across all 34 tenant tables for both shops!
        $postDigestA = $this->captureTenantStateDigest($shopAId);
        $postDigestB = $this->captureTenantStateDigest($shopBId);
        $this->assertSame($preDigestA['sha256'], $postDigestA['sha256'], 'Shop A primary DB rows were unexpectedly mutated by backfill.');
        $this->assertSame($preDigestB['sha256'], $postDigestB['sha256'], 'Shop B primary DB rows were unexpectedly mutated by backfill.');

        // 6. Prove backfilled durable records achieve full disaster recovery + post-recovery idempotency parity!
        app(ShopRestoreService::class)->restore($shopAId, $manifestA->snapshotId, (string) $shopA['shop']->code);
        $this->assertSame(0, Invoice::query()->where('shop_id', $shopAId)->count());

        $run = app(ShopRecoveryService::class)->execute($shopAId, $manifestA->snapshotId, 'rec_from_backfill', $shopA['owner']);
        $report = app(CrossSourceReconciler::class)->reconcile($shopAId, $run, persistDiscrepancies: false, recordAudit: false);
        $this->assertSame(RecoveryRunStatus::COMPLETED, $run->status, $report->formatDiffReport());
        $this->assertSame(RecoveryVerdict::MATCHED, $run->verdict, $report->formatDiffReport());
        $this->assertTrue($report->matched, $report->formatDiffReport());

        // Existing online & offline idempotency survives recovery from backfilled durable records!
        Sanctum::actingAs($shopA['cashier']);
        $replayOnline = $this->postJson('/api/v1/sales', $onlinePayload, [
            'Idempotency-Key' => 'idem-bf-online-1',
            'X-Branch-Id' => (string) $shopA['branch1']->id,
        ])->assertCreated();
        $replayOnline->assertHeader('X-Idempotency-Replayed', 'true');

        $replaySync = $this->postJson('/api/v1/sync/operations', $syncPayload, [
            'X-Branch-Id' => (string) $shopA['branch1']->id,
        ])->assertOk();
        $this->assertSame('succeeded', $replaySync->json('data.status'));
        $this->assertSame(2, Invoice::query()->where('shop_id', $shopAId)->count());
    }

    /**
     * Requirement: Multiple shops (--all vs --include-inactive), strict tenant isolation,
     * branch isolation (--branch filtering, cross-shop branch rejection, branchless rejection),
     * and active RecoveryRun skip safety.
     */
    public function test_multiple_shops_tenant_isolation_branch_isolation_and_active_recovery_guard(): void
    {
        $this->freezeRecoveryClock('2026-12-15 13:00:00', 'Africa/Cairo');
        $shopA = $this->createRecoveryShopFixture('SHOP_MULTI_A', 'Multi Shop A', hasBranches: true);
        $shopB = $this->createRecoveryShopFixture('SHOP_MULTI_B', 'Multi Shop B', hasBranches: false);
        $shopC = $this->createRecoveryShopFixture('SHOP_MULTI_C', 'Multi Shop C', hasBranches: true);

        $shopAId = (int) $shopA['shop']->id;
        $shopBId = (int) $shopB['shop']->id;
        $shopCId = (int) $shopC['shop']->id;

        // Assign Shop A's cashier to Branch 2 as well and seed a gold item on Branch 2.
        BranchUser::query()->create([
            'shop_id' => $shopAId,
            'branch_id' => $shopA['branch2']->id,
            'user_id' => $shopA['cashier']->id,
            'is_default' => false,
            'is_active' => true,
            'assigned_by' => $shopA['owner']->id,
        ]);
        $this->seedBalancedGoldItem(
            shop: $shopA['shop'],
            branch: $shopA['branch2'],
            actor: $shopA['owner'],
            code: 'P-BR2',
            name: 'Branch 2 Ring',
            karat: 21,
            weightMg: 6000,
            pricePiasters: 2100000,
            ownership: OwnershipType::SHOP_OWNED,
            merchant: null,
        );

        // Create committed sales on Shop A Branch 1, Shop A Branch 2, Shop B (branchless), and Shop C.
        Sanctum::actingAs($shopA['cashier']);
        $this->postJson('/api/v1/sales', [
            'item_codes' => ['P1'],
            'payment_method' => 'cash',
            'invoice_number' => 'INV-MA-B1',
            'operation_number' => 'OP-MA-B1',
        ], [
            'Idempotency-Key' => 'idem-ma-b1',
            'X-Branch-Id' => (string) $shopA['branch1']->id,
        ])->assertCreated();

        $this->postJson('/api/v1/sales', [
            'item_codes' => ['P-BR2'],
            'payment_method' => 'cash',
            'invoice_number' => 'INV-MA-B2',
            'operation_number' => 'OP-MA-B2',
        ], [
            'Idempotency-Key' => 'idem-ma-b2',
            'X-Branch-Id' => (string) $shopA['branch2']->id,
        ])->assertCreated();

        Sanctum::actingAs($shopA['owner']);
        $this->postJson('/api/v1/periods/close', [], ['Idempotency-Key' => 'idem-ma-close'])->assertOk();

        Sanctum::actingAs($shopB['cashier']);
        $this->postJson('/api/v1/sales', [
            'item_codes' => ['P1'],
            'payment_method' => 'cash',
            'invoice_number' => 'INV-MB-1',
            'operation_number' => 'OP-MB-1',
        ], ['Idempotency-Key' => 'idem-mb-1'])->assertCreated();

        Sanctum::actingAs($shopC['cashier']);
        $this->postJson('/api/v1/sales', [
            'item_codes' => ['P1'],
            'payment_method' => 'cash',
            'invoice_number' => 'INV-MC-1',
            'operation_number' => 'OP-MC-1',
        ], [
            'Idempotency-Key' => 'idem-mc-1',
            'X-Branch-Id' => (string) $shopC['branch1']->id,
        ])->assertCreated();

        // Suspend Shop C so it is excluded from default `--all` (active shops only).
        Shop::query()->whereKey($shopCId)->update(['status' => ShopStatus::SUSPENDED->value]);

        // Clear all rows from SQLite durable store to simulate full catch-up need across all shops/branches.
        $pdo = new PDO('sqlite:'.$this->durableSqlitePath, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec('DELETE FROM durable_cashier_operations');
        $pdo->exec('DELETE FROM durable_daily_closings');
        $pdo = null;

        /** @var DurableOperationStore $store */
        $store = app(DurableOperationStore::class);

        // 1. CLI option validation & branch-scoping security boundaries!
        $this->assertSame(1, Artisan::call('recovery:backfill', [], new BufferedOutput));
        $this->assertSame(1, Artisan::call('recovery:backfill', ['--shop' => 'SHOP_MULTI_A', '--all' => true], new BufferedOutput));
        $this->assertSame(1, Artisan::call('recovery:backfill', ['--all' => true, '--branch' => 'BR-MAIN'], new BufferedOutput));
        $this->assertSame(1, Artisan::call('recovery:backfill', ['--shop' => 'SHOP_MULTI_B', '--branch' => 'BR-MAIN'], new BufferedOutput)); // branchless!
        $this->assertSame(1, Artisan::call('recovery:backfill', ['--shop' => 'SHOP_MULTI_A', '--branch' => (string) $shopC['branch1']->id], new BufferedOutput)); // foreign shop branch!
        $this->assertSame(1, Artisan::call('recovery:backfill', ['--shop' => 'SHOP_MULTI_A', '--lock-timeout' => '-1'], new BufferedOutput));
        $this->assertSame(1, Artisan::call('recovery:backfill', ['--shop' => 'DOES_NOT_EXIST'], new BufferedOutput));

        // 2. Branch-isolated backfill for Shop A Branch 1 ONLY!
        [$br1Exit, $br1Json] = $this->runBackfillCli(['--shop' => 'SHOP_MULTI_A', '--branch' => 'BR-MAIN']);
        $this->assertSame(0, $br1Exit);
        $this->assertSame(1, $br1Json['operations_examined']);
        $this->assertSame(0, $br1Json['closings_examined']); // branch-scoped skips shop-wide closings
        $this->assertSame(1, $br1Json['operations_backfilled']);
        $this->assertSame(0, $br1Json['records_failed']);

        $opsA = $store->listOperationsForShop($shopAId);
        $this->assertCount(1, $opsA);
        $this->assertSame('OP-MA-B1', $opsA[0]['record']->operationNumber);
        $this->assertSame((int) $shopA['branch1']->id, $opsA[0]['record']->branchId);
        $this->assertCount(0, $store->listDailyClosingsForShop($shopAId));
        $this->assertCount(0, $store->listOperationsForShop($shopBId));
        $this->assertCount(0, $store->listOperationsForShop($shopCId));

        // 3. Multi-shop `--all` scans ONLY active eligible shops (Shop A & Shop B; skips suspended Shop C)!
        //    Shop A has Branch 1 already present (skipped=1), Branch 2 missing (backfilled=1), Day 1 closing missing (backfilled=1).
        //    Shop B has 1 branchless sale missing (backfilled=1, branchId=null).
        [$allExit, $allJson] = $this->runBackfillCli(['--all' => true]);
        $this->assertSame(0, $allExit);
        $this->assertSame('ok', $allJson['status']);
        $this->assertSame(2, $allJson['shops_scanned']);
        $this->assertSame(2, $allJson['shops_succeeded']);
        $this->assertSame(3, $allJson['operations_examined']); // 2 in A + 1 in B
        $this->assertSame(1, $allJson['closings_examined']); // 1 in A
        $this->assertSame(3, $allJson['missing_records_detected']); // OP-MA-B2, closing A, OP-MB-1
        $this->assertSame(3, $allJson['records_backfilled']);
        $this->assertSame(1, $allJson['records_skipped']); // OP-MA-B1 already present
        $this->assertSame(0, $allJson['records_failed']);

        $opsAAfter = $store->listOperationsForShop($shopAId);
        $this->assertCount(2, $opsAAfter);
        $byOpA = [];
        foreach ($opsAAfter as $entry) {
            $byOpA[$entry['record']->operationNumber] = $entry['record']->branchId;
        }
        $this->assertSame((int) $shopA['branch1']->id, $byOpA['OP-MA-B1']);
        $this->assertSame((int) $shopA['branch2']->id, $byOpA['OP-MA-B2']);

        $opsBAfter = $store->listOperationsForShop($shopBId);
        $this->assertCount(1, $opsBAfter);
        $this->assertSame('OP-MB-1', $opsBAfter[0]['record']->operationNumber);
        $this->assertNull($opsBAfter[0]['record']->branchId);

        // Suspended Shop C was untouched by default `--all`.
        $this->assertCount(0, $store->listOperationsForShop($shopCId));

        // 4. `--all --include-inactive` scans all 3 shops and backfills suspended Shop C!
        [$incExit, $incJson] = $this->runBackfillCli(['--all' => true, '--include-inactive' => true]);
        $this->assertSame(0, $incExit);
        $this->assertSame(3, $incJson['shops_scanned']);
        $this->assertSame(1, $incJson['records_backfilled']);
        $this->assertSame(4, $incJson['records_skipped']);
        $this->assertCount(1, $store->listOperationsForShop($shopCId));

        // 5. Active RecoveryRun guard: if Shop A has an active RecoveryRun (`active_slot = 1`),
        //    explicit `--shop` skips & exits 1; `--all` skips Shop A cleanly while processing Shop B!
        $activeRun = RecoveryRun::query()->create([
            'shop_id' => $shopAId,
            'run_key' => 'active_run_blocks_backfill',
            'status' => RecoveryRunStatus::REPLAYING_OPS,
            'verdict' => RecoveryVerdict::PENDING,
            'lease_token' => (string) Str::uuid(),
            'leased_until' => now()->addMinutes(5),
            'checkpoint_json' => json_encode(['stage' => 'replaying_ops'], JSON_THROW_ON_ERROR),
            'triggered_by' => $shopA['owner']->id,
            'started_at' => now(),
        ]);

        [$actSingleExit, $actSingleJson] = $this->runBackfillCli(['--shop' => 'SHOP_MULTI_A']);
        $this->assertSame(1, $actSingleExit);
        $this->assertSame('skipped_active_recovery', $actSingleJson['status']);
        $this->assertSame(1, $actSingleJson['shops_skipped_active_recovery']);

        [$actAllExit, $actAllJson] = $this->runBackfillCli(['--all' => true]);
        $this->assertSame(0, $actAllExit);
        $this->assertSame(2, $actAllJson['shops_scanned']);
        $this->assertSame(1, $actAllJson['shops_skipped_active_recovery']);
        $this->assertSame(1, $actAllJson['shops_succeeded']);

        // Confirm RecoveryRun row & lease token were never modified by backfill!
        $this->assertSame($activeRun->lease_token, $activeRun->fresh()->lease_token);
        $this->assertSame(RecoveryRunStatus::REPLAYING_OPS, $activeRun->fresh()->status);
    }

    /**
     * Requirement: Partial failure and retry (transient per-record write failure, tampered existing record,
     * and structural SQLite corruption fail-closed). Never silently swallows failures.
     */
    public function test_partial_failure_retry_tampered_existing_row_and_structural_corruption_fail_closed(): void
    {
        $this->freezeRecoveryClock('2026-12-15 14:00:00', 'Africa/Cairo');
        $shopA = $this->createRecoveryShopFixture('SHOP_PF_A', 'Partial Fail Shop', hasBranches: false);
        $shopAId = (int) $shopA['shop']->id;

        Sanctum::actingAs($shopA['cashier']);
        foreach ([['P1', 'OP-PF-1', 'INV-PF-1'], ['P2', 'OP-PF-2', 'INV-PF-2'], ['C1', 'OP-PF-3', 'INV-PF-3']] as [$code, $op, $inv]) {
            $this->postJson('/api/v1/sales', [
                'item_codes' => [$code],
                'payment_method' => 'cash',
                'invoice_number' => $inv,
                'operation_number' => $op,
            ], ['Idempotency-Key' => 'idem-'.$op])->assertCreated();
        }

        // Delete all 3 durable operations so backfill must process all 3.
        $pdo = new PDO('sqlite:'.$this->durableSqlitePath, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec('DELETE FROM durable_cashier_operations');
        $pdo = null;

        // 1. Inject per-record transient failure ONLY on OP-PF-2!
        $sqlitePath = $this->durableSqlitePath;
        $faultState = new class
        {
            public bool $failOp2 = true;
        };

        $this->app->bind(DurableOperationStore::class, static function () use ($sqlitePath, $faultState): DurableOperationStore {
            return new class($sqlitePath, $faultState) extends SqliteDurableOperationStore
            {
                public function __construct(string $path, private readonly object $fault)
                {
                    parent::__construct($path);
                }

                public function appendOperation(DurableOperationRecord $record): DurableOperationRecord
                {
                    if ($this->fault->failOp2 && $record->operationNumber === 'OP-PF-2') {
                        throw RecoveryException::durableStoreUnavailableOrCorrupted('Simulated transient I/O failure on OP-PF-2');
                    }

                    return parent::appendOperation($record);
                }
            };
        });

        // First attempt: OP-PF-1 & OP-PF-3 succeed, OP-PF-2 fails loudly -> partial_failure & EXIT=1!
        [$pfExit, $pfJson] = $this->runBackfillCli(['--shop' => 'SHOP_PF_A']);
        $this->assertSame(1, $pfExit);
        $this->assertSame('partial_failure', $pfJson['status']);
        $this->assertSame(3, $pfJson['operations_examined']);
        $this->assertSame(3, $pfJson['missing_records_detected']);
        $this->assertSame(2, $pfJson['operations_backfilled']);
        $this->assertSame(1, $pfJson['operations_failed']);
        $this->assertSame(1, $pfJson['records_failed']);
        $this->assertCount(1, $pfJson['failures']);
        $this->assertSame('OP-PF-2', $pfJson['failures'][0]['operation_number']);
        $this->assertStringContainsString('OP-PF-2', $pfJson['failures'][0]['reason']);

        // Clear fault and retry -> OP-PF-1 & OP-PF-3 skipped, OP-PF-2 backfilled -> EXIT=0!
        $faultState->failOp2 = false;
        [$retryExit, $retryJson] = $this->runBackfillCli(['--shop' => 'SHOP_PF_A']);
        $this->assertSame(0, $retryExit);
        $this->assertSame('ok', $retryJson['status']);
        $this->assertSame(3, $retryJson['operations_examined']);
        $this->assertSame(1, $retryJson['operations_missing']);
        $this->assertSame(1, $retryJson['operations_backfilled']);
        $this->assertSame(2, $retryJson['operations_skipped']);
        $this->assertSame(0, $retryJson['records_failed']);

        $store = new SqliteDurableOperationStore($this->durableSqlitePath);
        $this->app->bind(DurableOperationStore::class, fn (): DurableOperationStore => new SqliteDurableOperationStore($this->durableSqlitePath));
        $this->assertTrue($store->verifyIntegrity($shopAId)['healthy']);
        $this->assertCount(3, $store->listOperationsForShop($shopAId));

        // 2. Tamper existing durable row OP-PF-1 AND delete OP-PF-3 -> refuses to overwrite OP-PF-1 (failed=1),
        //    backfills healthy sibling OP-PF-3 (backfilled=1), skips OP-PF-2 (skipped=1), exits 1!
        $pdo2 = new PDO('sqlite:'.$this->durableSqlitePath, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo2->exec("UPDATE durable_cashier_operations SET total_piasters = 999999999 WHERE shop_id = {$shopAId} AND operation_number = 'OP-PF-1'");
        $pdo2->exec("DELETE FROM durable_cashier_operations WHERE shop_id = {$shopAId} AND operation_number = 'OP-PF-3'");
        $pdo2 = null;

        [$tamperExit, $tamperJson] = $this->runBackfillCli(['--shop' => 'SHOP_PF_A']);
        $this->assertSame(1, $tamperExit);
        $this->assertSame('partial_failure', $tamperJson['status']);
        $this->assertSame(1, $tamperJson['operations_failed']);
        $this->assertSame(1, $tamperJson['operations_backfilled']);
        $this->assertSame(1, $tamperJson['operations_skipped']);
        $this->assertSame('OP-PF-1', $tamperJson['failures'][0]['operation_number']);

        // Confirm tampered OP-PF-1 was NOT silently overwritten!
        $op1After = $store->findOperationByNumber($shopAId, 'OP-PF-1');
        $this->assertNotNull($op1After);
        $this->assertFalse($op1After['checksum_valid']);
        $this->assertSame(999999999, $op1After['record']->totalPiasters);

        // 3. Structural SQLite corruption -> BOTH dry-run and real run fail closed (EXIT=1)!
        file_put_contents($this->durableSqlitePath, 'NOT-A-VALID-SQLITE-HEADER-CORRUPTED');
        [$corruptDryExit, $corruptDryJson] = $this->runBackfillCli(['--shop' => 'SHOP_PF_A', '--dry-run' => true]);
        $this->assertSame(1, $corruptDryExit);
        $this->assertSame('failed', $corruptDryJson['status']);
        $this->assertSame(1, $corruptDryJson['shops_failed']);

        [$corruptRunExit, $corruptRunJson] = $this->runBackfillCli(['--shop' => 'SHOP_PF_A']);
        $this->assertSame(1, $corruptRunExit);
        $this->assertSame('failed', $corruptRunJson['status']);
        $this->assertSame(1, $corruptRunJson['shops_failed']);
    }

    /**
     * Requirement: Real multi-process OS concurrent execution (serialized --lock-timeout=10 AND
     * non-blocking --lock-timeout=0 contention) with distinct PIDs, independent DB connections,
     * zero duplicate durable records, zero cross-shop blocking, and zero primary DB mutations.
     */
    public function test_multiprocess_concurrent_backfill_serialized_and_non_blocking_lock_safety(): void
    {
        $shopA = $this->createRecoveryShopFixture('SHOP_CB_A', 'Concurrent Backfill A', hasBranches: true);
        $shopB = $this->createRecoveryShopFixture('SHOP_CB_B', 'Concurrent Backfill B', hasBranches: false);
        $shopAId = (int) $shopA['shop']->id;
        $shopBId = (int) $shopB['shop']->id;

        Sanctum::actingAs($shopA['cashier']);
        foreach ([['P1', 'OP-CBA-1', 'INV-CBA-1'], ['P2', 'OP-CBA-2', 'INV-CBA-2'], ['C1', 'OP-CBA-3', 'INV-CBA-3']] as [$code, $op, $inv]) {
            $this->postJson('/api/v1/sales', [
                'item_codes' => [$code],
                'payment_method' => 'cash',
                'invoice_number' => $inv,
                'operation_number' => $op,
            ], [
                'Idempotency-Key' => 'idem-'.$op,
                'X-Branch-Id' => (string) $shopA['branch1']->id,
            ])->assertCreated();
        }
        Sanctum::actingAs($shopA['owner']);
        $this->postJson('/api/v1/periods/close', [], ['Idempotency-Key' => 'idem-cba-close'])->assertOk();

        Sanctum::actingAs($shopB['cashier']);
        $this->postJson('/api/v1/sales', [
            'item_codes' => ['P1'],
            'payment_method' => 'cash',
            'invoice_number' => 'INV-CBB-1',
            'operation_number' => 'OP-CBB-1',
        ], ['Idempotency-Key' => 'idem-cbb-1'])->assertCreated();

        $preDigestA = $this->captureTenantStateDigest($shopAId);
        $preDigestB = $this->captureTenantStateDigest($shopBId);

        // Clear durable store so both shops need full backfill.
        $pdo = new PDO('sqlite:'.$this->durableSqlitePath, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec('DELETE FROM durable_cashier_operations');
        $pdo->exec('DELETE FROM durable_daily_closings');
        $pdo = null;

        // PART 1: Non-blocking contention (--lock-timeout=0) while an independent OS process holds Shop A's advisory lock!
        $lockNameA = app(DurableOperationBackfillService::class)->advisoryLockNameForShop($shopAId);
        $lockedSignal = $this->recoveryTestTmpDir.DIRECTORY_SEPARATOR.'lock_held.sig';
        $releaseSignal = $this->recoveryTestTmpDir.DIRECTORY_SEPARATOR.'lock_release.sig';

        $holder = $this->spawnBackfillWorker('hold_backfill_advisory_lock', [
            'durable_sqlite_path' => $this->durableSqlitePath,
            'backups_path' => $this->backupsRootPath,
            'receipt_sqlite_path' => $this->receiptSqlitePath,
            'lock_name' => $lockNameA,
            'locked_signal_file' => $lockedSignal,
            'release_signal_file' => $releaseSignal,
        ]);

        // Wait until holder process confirms GET_LOCK is held on its independent OS DB session.
        $waitDeadline = microtime(true) + 15.0;
        while (! file_exists($lockedSignal)) {
            if (microtime(true) > $waitDeadline) {
                file_put_contents($releaseSignal, '1');
                $this->fail('Timed out waiting for holder worker to acquire backfill advisory lock.');
            }
            usleep(5000);
        }

        try {
            // Contending OS process targeting Shop A with --lock-timeout=0 -> fails fast with skipped_locked (EXIT=1)!
            $contenderA = $this->runSingleBackfillWorker([
                'durable_sqlite_path' => $this->durableSqlitePath,
                'backups_path' => $this->backupsRootPath,
                'receipt_sqlite_path' => $this->receiptSqlitePath,
                'artisan_args' => ['--shop' => 'SHOP_CB_A', '--lock-timeout' => '0'],
            ]);

            $this->assertNotSame($holder['pid'], $contenderA['pid']);
            $this->assertSame(1, $contenderA['exit_code']);
            $this->assertSame('skipped_locked', $contenderA['report']['status']);
            $this->assertSame(1, $contenderA['report']['shops_skipped_locked']);
            $this->assertSame(0, $contenderA['report']['records_backfilled']);

            // Simultaneously, another OS process running `--all --lock-timeout=0` skips locked Shop A
            // AND backfills Shop B without blocking (EXIT=0)!
            $contenderAll = $this->runSingleBackfillWorker([
                'durable_sqlite_path' => $this->durableSqlitePath,
                'backups_path' => $this->backupsRootPath,
                'receipt_sqlite_path' => $this->receiptSqlitePath,
                'artisan_args' => ['--all' => true, '--lock-timeout' => '0'],
            ]);

            $this->assertSame(0, $contenderAll['exit_code']);
            $this->assertSame(2, $contenderAll['report']['shops_scanned']);
            $this->assertSame(1, $contenderAll['report']['shops_skipped_locked']);
            $this->assertSame(1, $contenderAll['report']['shops_succeeded']);
            $this->assertSame(1, $contenderAll['report']['records_backfilled']); // Shop B's OP-CBB-1!
        } finally {
            file_put_contents($releaseSignal, '1');
            $holderResult = $this->collectWorker($holder);
            $this->assertSame('ok', $holderResult['status']);
        }

        // PART 2: Two independent OS processes race simultaneously on Shop A (`--lock-timeout=10`) behind a file barrier!
        $raceResults = $this->runBarrierBackfillWorkers([
            [
                'action' => 'backfill_cli',
                'payload' => [
                    'durable_sqlite_path' => $this->durableSqlitePath,
                    'backups_path' => $this->backupsRootPath,
                    'receipt_sqlite_path' => $this->receiptSqlitePath,
                    'artisan_args' => ['--shop' => 'SHOP_CB_A', '--lock-timeout' => '10'],
                ],
            ],
            [
                'action' => 'backfill_cli',
                'payload' => [
                    'durable_sqlite_path' => $this->durableSqlitePath,
                    'backups_path' => $this->backupsRootPath,
                    'receipt_sqlite_path' => $this->receiptSqlitePath,
                    'artisan_args' => ['--shop' => 'SHOP_CB_A', '--lock-timeout' => '10'],
                ],
            ],
        ]);

        $this->assertNotSame($raceResults[0]['pid'], $raceResults[1]['pid']);
        $this->assertSame(0, $raceResults[0]['exit_code']);
        $this->assertSame(0, $raceResults[1]['exit_code']);

        $totalBackfilled = (int) $raceResults[0]['report']['records_backfilled'] + (int) $raceResults[1]['report']['records_backfilled'];
        $totalSkipped = (int) $raceResults[0]['report']['records_skipped'] + (int) $raceResults[1]['report']['records_skipped'];
        $this->assertSame(4, $totalBackfilled); // 3 ops + 1 closing backfilled strictly ONCE across both processes!
        $this->assertSame(4, $totalSkipped); // Second serialized process skipped all 4 cleanly!

        /** @var DurableOperationStore $store */
        $store = app(DurableOperationStore::class);
        $this->assertTrue($store->verifyIntegrity()['healthy']);
        $this->assertCount(3, $store->listOperationsForShop($shopAId));
        $this->assertCount(1, $store->listDailyClosingsForShop($shopAId));
        $this->assertCount(1, $store->listOperationsForShop($shopBId));

        // Zero primary DB mutations across all 34 tenant tables for both shops!
        $this->assertSame($preDigestA['sha256'], $this->captureTenantStateDigest($shopAId)['sha256']);
        $this->assertSame($preDigestB['sha256'], $this->captureTenantStateDigest($shopBId)['sha256']);
    }

    /**
     * Requirement: Verify Laravel scheduler registers `recovery:backfill --all` safely with
     * appropriate cadence (every 5 minutes) and overlap protection (`withoutOverlapping`).
     */
    public function test_scheduler_registers_recovery_backfill_with_overlap_protection(): void
    {
        /** @var Schedule $schedule */
        $schedule = app(Schedule::class);
        $matching = array_values(array_filter(
            $schedule->events(),
            static fn ($event): bool => str_contains((string) $event->command, 'recovery:backfill --all')
        ));

        $this->assertCount(1, $matching, 'Expected exactly one scheduled recovery:backfill --all event.');
        $event = $matching[0];
        $this->assertSame('*/5 * * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);
        $this->assertSame(10, $event->expiresAt);

        // Also confirm legacy DurableOperationRecorder::backfillMissingForShop() return shape stays intact.
        $shop = $this->createRecoveryShopFixture('SHOP_SCHED', 'Scheduler Legacy Shape', hasBranches: false);
        $legacy = app(DurableOperationRecorder::class)->backfillMissingForShop((int) $shop['shop']->id);
        $this->assertSame([
            'operations_backfilled' => 0,
            'operations_already_present' => 0,
            'closings_backfilled' => 0,
            'closings_already_present' => 0,
        ], $legacy);
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function runBackfillCli(array $args): array
    {
        $buf = new BufferedOutput;
        $exit = Artisan::call('recovery:backfill', $args, $buf);
        $raw = trim($buf->fetch());
        $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);

        return [$exit, $decoded];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function runSingleBackfillWorker(array $payload): array
    {
        $results = $this->runBarrierBackfillWorkers([
            ['action' => 'backfill_cli', 'payload' => $payload],
        ]);

        return $results[0];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{proc: resource, pipes: array<int, resource>, readyFile: string, goFile: string, pid: int}
     */
    private function spawnBackfillWorker(string $action, array $payload): array
    {
        $workerScript = base_path('tests/Support/concurrent_recovery_worker.php');
        $phpBinary = PHP_BINARY;
        $runId = Str::lower(Str::random(8));
        $readyFile = $this->recoveryTestTmpDir.DIRECTORY_SEPARATOR."ready_{$runId}.txt";
        $goFile = $this->recoveryTestTmpDir.DIRECTORY_SEPARATOR."go_{$runId}.txt";

        $encoded = base64_encode(json_encode($payload, JSON_THROW_ON_ERROR));
        $cmd = sprintf(
            '"%s" "%s" %s %s "%s" "%s"',
            $phpBinary,
            $workerScript,
            escapeshellarg($action),
            escapeshellarg($encoded),
            $readyFile,
            $goFile
        );

        $env = array_merge($_ENV, [
            'TEST_DB_DATABASE' => (string) config('database.connections.mysql.database', 'goldshopmanagementsystem_test'),
            'PATH' => getenv('PATH') ?: '',
            'SYSTEMROOT' => getenv('SYSTEMROOT') ?: 'C:\\Windows',
            'TEMP' => getenv('TEMP') ?: sys_get_temp_dir(),
            'TMP' => getenv('TMP') ?: sys_get_temp_dir(),
        ]);

        $proc = proc_open($cmd, [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ], $pipes, base_path(), $env);

        if (! is_resource($proc)) {
            $this->fail("Failed to spawn concurrent backfill worker for action '{$action}'.");
        }
        fclose($pipes[0]);

        $deadline = microtime(true) + 15.0;
        while (! file_exists($readyFile)) {
            if (microtime(true) > $deadline) {
                $this->fail("Timed out waiting for worker ready file: {$readyFile}");
            }
            usleep(5000);
        }

        $pid = (int) trim((string) file_get_contents($readyFile));
        file_put_contents($goFile, 'GO');

        return [
            'proc' => $proc,
            'pipes' => $pipes,
            'readyFile' => $readyFile,
            'goFile' => $goFile,
            'pid' => $pid,
        ];
    }

    /**
     * @param  array{proc: resource, pipes: array<int, resource>, readyFile: string, goFile: string, pid: int}  $handle
     * @return array<string, mixed>
     */
    private function collectWorker(array $handle): array
    {
        $stdout = (string) stream_get_contents($handle['pipes'][1]);
        $stderr = (string) stream_get_contents($handle['pipes'][2]);
        fclose($handle['pipes'][1]);
        fclose($handle['pipes'][2]);
        $exit = proc_close($handle['proc']);

        $this->assertSame(0, $exit, "Worker exited with {$exit}. STDERR: {$stderr} STDOUT: {$stdout}");

        return json_decode(trim($stdout), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * @param  list<array{action: string, payload: array<string, mixed>}>  $specs
     * @return list<array<string, mixed>>
     */
    private function runBarrierBackfillWorkers(array $specs): array
    {
        $workerScript = base_path('tests/Support/concurrent_recovery_worker.php');
        $phpBinary = PHP_BINARY;
        $runId = Str::lower(Str::random(8));
        $goFile = $this->recoveryTestTmpDir.DIRECTORY_SEPARATOR."go_batch_{$runId}.txt";

        $env = array_merge($_ENV, [
            'TEST_DB_DATABASE' => (string) config('database.connections.mysql.database', 'goldshopmanagementsystem_test'),
            'PATH' => getenv('PATH') ?: '',
            'SYSTEMROOT' => getenv('SYSTEMROOT') ?: 'C:\\Windows',
            'TEMP' => getenv('TEMP') ?: sys_get_temp_dir(),
            'TMP' => getenv('TMP') ?: sys_get_temp_dir(),
        ]);

        $handles = [];
        foreach ($specs as $idx => $spec) {
            $readyFile = $this->recoveryTestTmpDir.DIRECTORY_SEPARATOR."ready_batch_{$runId}_{$idx}.txt";
            $encoded = base64_encode(json_encode($spec['payload'], JSON_THROW_ON_ERROR));
            $cmd = sprintf(
                '"%s" "%s" %s %s "%s" "%s"',
                $phpBinary,
                $workerScript,
                escapeshellarg($spec['action']),
                escapeshellarg($encoded),
                $readyFile,
                $goFile
            );

            $proc = proc_open($cmd, [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ], $pipes, base_path(), $env);

            if (! is_resource($proc)) {
                $this->fail("Failed to spawn worker #{$idx}.");
            }
            fclose($pipes[0]);

            $handles[] = [
                'proc' => $proc,
                'pipes' => $pipes,
                'readyFile' => $readyFile,
                'goFile' => $goFile,
                'pid' => 0,
            ];
        }

        $deadline = microtime(true) + 20.0;
        foreach ($handles as $i => $h) {
            while (! file_exists($h['readyFile'])) {
                if (microtime(true) > $deadline) {
                    $this->fail("Timed out waiting for barrier worker #{$i}.");
                }
                usleep(5000);
            }
            $handles[$i]['pid'] = (int) trim((string) file_get_contents($h['readyFile']));
        }

        file_put_contents($goFile, 'GO');

        $results = [];
        foreach ($handles as $h) {
            $results[] = $this->collectWorker($h);
        }

        return $results;
    }
}
