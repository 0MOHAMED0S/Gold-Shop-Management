<?php

namespace Tests\Feature\Concurrency;

use App\Enums\BusinessPeriodStatus;
use App\Enums\GoldItemStatus;
use App\Enums\OwnershipType;
use App\Enums\RecoveryDiscrepancyCategory;
use App\Enums\RecoveryDiscrepancyStatus;
use App\Enums\RecoveryDiscrepancyType;
use App\Enums\RecoveryRunStatus;
use App\Enums\RecoveryStepName;
use App\Enums\RecoveryVerdict;
use App\Models\AuditLog;
use App\Models\BusinessPeriod;
use App\Models\DailyClosing;
use App\Models\GoldItem;
use App\Models\Invoice;
use App\Models\RecoveryDiscrepancy;
use App\Models\RecoveryRun;
use App\Models\RecoveryRunStep;
use App\Models\Treasury;
use App\Models\TreasuryMovement;
use App\Services\Receipts\ReceiptDeliveryWorkerService;
use App\Services\Recovery\CrossSourceReconciler;
use App\Services\Recovery\ShopBackupService;
use App\Services\Recovery\ShopRestoreService;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Support\CreatesRecoveryFixtures;
use Tests\Support\RunsConcurrentWorkers;
use Tests\Support\TruncatesDatabaseTables;
use Tests\TestCase;

class DisasterRecoveryConcurrencyTest extends TestCase
{
    use CreatesRecoveryFixtures;
    use RunsConcurrentWorkers;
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
        $this->tearDownRecoveryIsolation();
        parent::tearDown();
    }

    /**
     * T-REC-04 (CONC-REC-01a): Real multi-process InnoDB concurrency — Shop B executes continuous real sales
     * on an independent OS PHP process / DB connection strictly overlapping with Shop A selective restore.
     */
    public function test_t_rec_04_conc_rec_01a_shop_b_sells_concurrently_during_shop_a_selective_restore(): void
    {
        $shopA = $this->createRecoveryShopFixture('SHOP_CA', 'Concurrent Shop A', hasBranches: true);
        $shopB = $this->createRecoveryShopFixture('SHOP_CB', 'Concurrent Shop B', hasBranches: false);

        // Seed a 3rd available item on Shop B so Shop B executes 3 consecutive sales during Shop A restore.
        $this->seedBalancedGoldItem(
            shop: $shopB['shop'],
            branch: null,
            actor: $shopB['owner'],
            code: 'P3',
            name: '21K Shop B Pendant P3',
            karat: 21,
            weightMg: 4000,
            pricePiasters: 1500000,
            ownership: OwnershipType::SHOP_OWNED,
            merchant: null,
        );

        $manifestA = app(ShopBackupService::class)->createBackup((int) $shopA['shop']->id, 'snap_conc_restore');

        // Shop A post-backup sales that restore will clean up.
        Sanctum::actingAs($shopA['cashier']);
        $this->withHeaders(['Idempotency-Key' => 'idem-ca-1', 'X-Branch-Id' => (string) $shopA['branch1']->id])
            ->postJson('/api/v1/sales', ['item_codes' => ['P1'], 'payment_method' => 'cash', 'invoice_number' => 'INV-CA-1', 'operation_number' => 'OP-CA-1'])
            ->assertCreated();
        $this->withHeaders(['Idempotency-Key' => 'idem-ca-2', 'X-Branch-Id' => (string) $shopA['branch1']->id])
            ->postJson('/api/v1/sales', ['item_codes' => ['P2'], 'payment_method' => 'cash', 'invoice_number' => 'INV-CA-2', 'operation_number' => 'OP-CA-2'])
            ->assertCreated();

        $barrierDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'gsms_conc_rec_'.Str::lower(Str::random(10));
        mkdir($barrierDir, 0775, true);
        $ready1 = $barrierDir.DIRECTORY_SEPARATOR.'ready1';
        $ready2 = $barrierDir.DIRECTORY_SEPARATOR.'ready2';
        $goFile = $barrierDir.DIRECTORY_SEPARATOR.'go';
        $midSignal = $barrierDir.DIRECTORY_SEPARATOR.'shop_a_mid_restore';
        $shopBDoneSignal = $barrierDir.DIRECTORY_SEPARATOR.'shop_b_done';

        $workerScript = base_path('tests/Support/concurrent_recovery_worker.php');

        $payloadA = base64_encode(json_encode([
            'durable_sqlite_path' => $this->durableSqlitePath,
            'receipt_sqlite_path' => $this->receiptSqlitePath,
            'backups_path' => $this->backupsRootPath,
            'shop_id' => (int) $shopA['shop']->id,
            'snapshot_id' => $manifestA->snapshotId,
            'confirm_shop_code' => (string) $shopA['shop']->code,
            'restore_key' => 'conc_restore_a',
            'signal_mid_file' => $midSignal,
            'wait_done_file' => $shopBDoneSignal,
        ], JSON_THROW_ON_ERROR));

        $payloadB = base64_encode(json_encode([
            'durable_sqlite_path' => $this->durableSqlitePath,
            'receipt_sqlite_path' => $this->receiptSqlitePath,
            'backups_path' => $this->backupsRootPath,
            'actor_id' => (int) $shopB['cashier']->id,
            'branch_id' => null,
            'wait_for_signal_file' => $midSignal,
            'done_signal_file' => $shopBDoneSignal,
            'sales' => [
                ['item_codes' => ['P1'], 'payment_method' => 'cash', 'invoice_number' => 'INV-CB-1', 'operation_number' => 'OP-CB-1'],
                ['item_codes' => ['P2'], 'payment_method' => 'cash', 'invoice_number' => 'INV-CB-2', 'operation_number' => 'OP-CB-2'],
                ['item_codes' => ['P3'], 'payment_method' => 'cash', 'invoice_number' => 'INV-CB-3', 'operation_number' => 'OP-CB-3'],
            ],
        ], JSON_THROW_ON_ERROR));

        try {
            $outputs = $this->runBarrierWorkers([
                [$workerScript, 'shop_a_restore_with_overlap', $payloadA, $ready1, $goFile],
                [$workerScript, 'shop_b_continuous_sales', $payloadB, $ready2, $goFile],
            ], [$ready1, $ready2], $goFile);
        } finally {
            $this->removeBarrierDir($barrierDir);
        }

        $this->assertNotSame($outputs[0]['pid'], $outputs[1]['pid'], 'Workers must run in distinct OS processes.');
        $this->assertSame('ok', $outputs[0]['status'], json_encode($outputs[0]));
        $this->assertTrue($outputs[0]['signaled_overlap'], 'Shop A restore must have overlapped with Shop B sales.');
        $this->assertSame('ok', $outputs[1]['status'], json_encode($outputs[1]));
        $this->assertSame(3, (int) $outputs[1]['sales_committed']);

        // Verify Shop A restored to 0 invoices while Shop B committed all 3 sales cleanly with exact treasury balance!
        $this->assertSame(0, Invoice::query()->where('shop_id', $shopA['shop']->id)->count());
        $this->assertSame(3, Invoice::query()->where('shop_id', $shopB['shop']->id)->count());
        $this->assertSame(3, TreasuryMovement::query()->where('shop_id', $shopB['shop']->id)->count());
        $this->assertSame(1850000 + 2960000 + 1500000, (int) Treasury::query()->findOrFail($shopB['treasury']->id)->balance_piasters);
    }

    /**
     * T-REC-04 (CONC-REC-01b): Real multi-process InnoDB concurrency — Shop B executes continuous real sales
     * on an independent OS PHP process strictly overlapping with Shop A cross-source recovery execution!
     */
    public function test_t_rec_04_conc_rec_01b_shop_b_sells_concurrently_during_shop_a_recovery(): void
    {
        $shopA = $this->createRecoveryShopFixture('SHOP_RA', 'Recovery Conc A', hasBranches: true);
        $shopB = $this->createRecoveryShopFixture('SHOP_RB', 'Recovery Conc B', hasBranches: false);

        $manifestA = app(ShopBackupService::class)->createBackup((int) $shopA['shop']->id, 'snap_conc_rec');

        Sanctum::actingAs($shopA['cashier']);
        $this->withHeaders(['Idempotency-Key' => 'idem-ra-1', 'X-Branch-Id' => (string) $shopA['branch1']->id])
            ->postJson('/api/v1/sales', ['item_codes' => ['P1'], 'payment_method' => 'cash', 'invoice_number' => 'INV-RA-1', 'operation_number' => 'OP-RA-1'])
            ->assertCreated();
        $this->withHeaders(['Idempotency-Key' => 'idem-ra-2', 'X-Branch-Id' => (string) $shopA['branch1']->id])
            ->postJson('/api/v1/sales', ['item_codes' => ['P2'], 'payment_method' => 'cash', 'invoice_number' => 'INV-RA-2', 'operation_number' => 'OP-RA-2'])
            ->assertCreated();
        app(ReceiptDeliveryWorkerService::class)->processBatch(shopId: (int) $shopA['shop']->id, maxJobs: 10);

        Sanctum::actingAs($shopA['owner']);
        $this->postJson('/api/v1/periods/close')->assertOk();

        // Restore Shop A to pre-sales state before running concurrent recovery + Shop B sales.
        app(ShopRestoreService::class)->restore((int) $shopA['shop']->id, $manifestA->snapshotId, (string) $shopA['shop']->code);

        $barrierDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'gsms_conc_rec2_'.Str::lower(Str::random(10));
        mkdir($barrierDir, 0775, true);
        $ready1 = $barrierDir.DIRECTORY_SEPARATOR.'ready1';
        $ready2 = $barrierDir.DIRECTORY_SEPARATOR.'ready2';
        $goFile = $barrierDir.DIRECTORY_SEPARATOR.'go';
        $midSignal = $barrierDir.DIRECTORY_SEPARATOR.'shop_a_mid_recovery';
        $shopBDoneSignal = $barrierDir.DIRECTORY_SEPARATOR.'shop_b_done';

        $workerScript = base_path('tests/Support/concurrent_recovery_worker.php');

        $payloadA = base64_encode(json_encode([
            'durable_sqlite_path' => $this->durableSqlitePath,
            'receipt_sqlite_path' => $this->receiptSqlitePath,
            'backups_path' => $this->backupsRootPath,
            'shop_id' => (int) $shopA['shop']->id,
            'backup_snapshot_id' => $manifestA->snapshotId,
            'run_key' => 'conc_recovery_a',
            'signal_mid_file' => $midSignal,
            'wait_done_file' => $shopBDoneSignal,
        ], JSON_THROW_ON_ERROR));

        $payloadB = base64_encode(json_encode([
            'durable_sqlite_path' => $this->durableSqlitePath,
            'receipt_sqlite_path' => $this->receiptSqlitePath,
            'backups_path' => $this->backupsRootPath,
            'actor_id' => (int) $shopB['cashier']->id,
            'branch_id' => null,
            'wait_for_signal_file' => $midSignal,
            'done_signal_file' => $shopBDoneSignal,
            'sales' => [
                ['item_codes' => ['P1'], 'payment_method' => 'cash', 'invoice_number' => 'INV-RB-1', 'operation_number' => 'OP-RA-1'],
                ['item_codes' => ['P2'], 'payment_method' => 'cash', 'invoice_number' => 'INV-RB-2', 'operation_number' => 'OP-RA-2'],
            ],
        ], JSON_THROW_ON_ERROR));

        try {
            $outputs = $this->runBarrierWorkers([
                [$workerScript, 'shop_a_recovery_trigger', $payloadA, $ready1, $goFile],
                [$workerScript, 'shop_b_continuous_sales', $payloadB, $ready2, $goFile],
            ], [$ready1, $ready2], $goFile);
        } finally {
            $this->removeBarrierDir($barrierDir);
        }

        $this->assertNotSame($outputs[0]['pid'], $outputs[1]['pid']);
        $this->assertSame('ok', $outputs[0]['status'], json_encode($outputs[0]));
        $this->assertSame(RecoveryRunStatus::COMPLETED->value, $outputs[0]['run_status']);
        $this->assertSame(RecoveryVerdict::MATCHED->value, $outputs[0]['verdict']);

        $this->assertSame('ok', $outputs[1]['status'], json_encode($outputs[1]));
        $this->assertSame(2, (int) $outputs[1]['sales_committed']);

        // Both Shop A & Shop B reconcile cleanly with identical OP-RA-1/OP-RA-2 operation numbers across tenants!
        $reportA = app(CrossSourceReconciler::class)->reconcile((int) $shopA['shop']->id, persistDiscrepancies: false, recordAudit: false);
        $this->assertTrue($reportA->matched, $reportA->formatDiffReport());

        app(ReceiptDeliveryWorkerService::class)->processBatch(shopId: (int) $shopB['shop']->id, maxJobs: 10);
        $reportB = app(CrossSourceReconciler::class)->reconcile((int) $shopB['shop']->id, persistDiscrepancies: false, recordAudit: false);
        $this->assertTrue($reportB->matched, $reportB->formatDiffReport());
    }

    /**
     * T-REC-04 (CONC-REC-02): Two independent OS processes race behind a barrier to trigger Shop A recovery
     * simultaneously -> strictly 1 succeeds, strictly 1 gets 409 RECOVERY_ALREADY_IN_PROGRESS!
     */
    public function test_t_rec_04_conc_rec_02_dual_recovery_trigger_race_serializes_cleanly(): void
    {
        $shopA = $this->createRecoveryShopFixture('SHOP_DUAL', 'Dual Race Shop A', hasBranches: true);
        $manifestA = app(ShopBackupService::class)->createBackup((int) $shopA['shop']->id, 'snap_dual_race');

        Sanctum::actingAs($shopA['cashier']);
        $this->withHeaders(['Idempotency-Key' => 'idem-dual-1', 'X-Branch-Id' => (string) $shopA['branch1']->id])
            ->postJson('/api/v1/sales', ['item_codes' => ['P1'], 'payment_method' => 'cash', 'invoice_number' => 'INV-D1', 'operation_number' => 'OP-D1'])
            ->assertCreated();
        $this->withHeaders(['Idempotency-Key' => 'idem-dual-2', 'X-Branch-Id' => (string) $shopA['branch1']->id])
            ->postJson('/api/v1/sales', ['item_codes' => ['P2'], 'payment_method' => 'cash', 'invoice_number' => 'INV-D2', 'operation_number' => 'OP-D2'])
            ->assertCreated();
        app(ShopRestoreService::class)->restore((int) $shopA['shop']->id, $manifestA->snapshotId, (string) $shopA['shop']->code);

        $barrierDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'gsms_conc_dual_'.Str::lower(Str::random(10));
        mkdir($barrierDir, 0775, true);
        $ready1 = $barrierDir.DIRECTORY_SEPARATOR.'ready1';
        $ready2 = $barrierDir.DIRECTORY_SEPARATOR.'ready2';
        $goFile = $barrierDir.DIRECTORY_SEPARATOR.'go';

        $workerScript = base_path('tests/Support/concurrent_recovery_worker.php');

        $payload1 = base64_encode(json_encode([
            'durable_sqlite_path' => $this->durableSqlitePath,
            'receipt_sqlite_path' => $this->receiptSqlitePath,
            'backups_path' => $this->backupsRootPath,
            'shop_id' => (int) $shopA['shop']->id,
            'backup_snapshot_id' => $manifestA->snapshotId,
            'run_key' => 'dual_race_worker_1',
            'hold_mid_ms' => 700,
        ], JSON_THROW_ON_ERROR));

        $payload2 = base64_encode(json_encode([
            'durable_sqlite_path' => $this->durableSqlitePath,
            'receipt_sqlite_path' => $this->receiptSqlitePath,
            'backups_path' => $this->backupsRootPath,
            'shop_id' => (int) $shopA['shop']->id,
            'backup_snapshot_id' => $manifestA->snapshotId,
            'run_key' => 'dual_race_worker_2',
            'hold_mid_ms' => 700,
        ], JSON_THROW_ON_ERROR));

        try {
            $outputs = $this->runBarrierWorkers([
                [$workerScript, 'shop_a_recovery_trigger', $payload1, $ready1, $goFile],
                [$workerScript, 'shop_a_recovery_trigger', $payload2, $ready2, $goFile],
            ], [$ready1, $ready2], $goFile);
        } finally {
            $this->removeBarrierDir($barrierDir);
        }

        $this->assertNotSame($outputs[0]['pid'], $outputs[1]['pid']);

        $succeeded = array_values(array_filter($outputs, static fn (array $o): bool => $o['status'] === 'ok'));
        $conflicts = array_values(array_filter(
            $outputs,
            static fn (array $o): bool => $o['status'] === 'domain_exception'
                && ($o['error_code'] ?? '') === 'RECOVERY_ALREADY_IN_PROGRESS'
                && (int) ($o['http_status'] ?? 0) === 409
        ));

        $this->assertCount(1, $succeeded, 'Exactly 1 worker must acquire active_slot and complete recovery: '.json_encode($outputs));
        $this->assertCount(1, $conflicts, 'Exactly 1 worker must receive 409 RECOVERY_ALREADY_IN_PROGRESS: '.json_encode($outputs));
        $this->assertSame(RecoveryRunStatus::COMPLETED->value, $succeeded[0]['run_status']);
        $this->assertSame(RecoveryVerdict::MATCHED->value, $succeeded[0]['verdict']);
        $this->assertSame(2, Invoice::query()->where('shop_id', $shopA['shop']->id)->count());
        $this->assertSame(2, TreasuryMovement::query()->where('shop_id', $shopA['shop']->id)->count());
        $this->assertSame(0, RecoveryRun::query()->where('shop_id', $shopA['shop']->id)->where('active_slot', 1)->count());
    }

    /**
     * T-REC-04 (DR-Q4): Multi-process operation_number collision race:
     * (1) 2 Shop A workers racing with identical OP-500 on distinct items -> strictly 1 commits, 1 gets 409 OPERATION_NUMBER_ALREADY_EXISTS;
     * (2) Simultaneous Shop A + Shop B workers using identical OP-500 -> BOTH commit cleanly!
     */
    public function test_t_rec_04_dr_q4_concurrent_operation_number_same_shop_conflict_and_cross_shop_independence(): void
    {
        $shopA = $this->createRecoveryShopFixture('SHOP_OP_A', 'OpNum Race Shop A', hasBranches: true);
        $shopB = $this->createRecoveryShopFixture('SHOP_OP_B', 'OpNum Race Shop B', hasBranches: false);

        $workerScript = base_path('tests/Support/concurrent_recovery_worker.php');

        // Part 1: Same-shop race (2 OS workers on Shop A racing on OP-500 using distinct items P1 & P2).
        $barrierDir1 = sys_get_temp_dir().DIRECTORY_SEPARATOR.'gsms_conc_op1_'.Str::lower(Str::random(10));
        mkdir($barrierDir1, 0775, true);
        $r1 = $barrierDir1.DIRECTORY_SEPARATOR.'r1';
        $r2 = $barrierDir1.DIRECTORY_SEPARATOR.'r2';
        $go1 = $barrierDir1.DIRECTORY_SEPARATOR.'go';

        $pA1 = base64_encode(json_encode([
            'durable_sqlite_path' => $this->durableSqlitePath,
            'receipt_sqlite_path' => $this->receiptSqlitePath,
            'backups_path' => $this->backupsRootPath,
            'actor_id' => (int) $shopA['cashier']->id,
            'branch_id' => (int) $shopA['branch1']->id,
            'sale' => ['item_codes' => ['P1'], 'payment_method' => 'cash', 'invoice_number' => 'INV-RACE-1', 'operation_number' => 'OP-500'],
        ], JSON_THROW_ON_ERROR));

        $pA2 = base64_encode(json_encode([
            'durable_sqlite_path' => $this->durableSqlitePath,
            'receipt_sqlite_path' => $this->receiptSqlitePath,
            'backups_path' => $this->backupsRootPath,
            'actor_id' => (int) $shopA['cashier']->id,
            'branch_id' => (int) $shopA['branch1']->id,
            'sale' => ['item_codes' => ['P2'], 'payment_method' => 'cash', 'invoice_number' => 'INV-RACE-2', 'operation_number' => 'OP-500'],
        ], JSON_THROW_ON_ERROR));

        try {
            $sameShopOutputs = $this->runBarrierWorkers([
                [$workerScript, 'concurrent_operation_number_sale', $pA1, $r1, $go1],
                [$workerScript, 'concurrent_operation_number_sale', $pA2, $r2, $go1],
            ], [$r1, $r2], $go1);
        } finally {
            $this->removeBarrierDir($barrierDir1);
        }

        $this->assertNotSame($sameShopOutputs[0]['pid'], $sameShopOutputs[1]['pid']);
        $okSame = array_values(array_filter($sameShopOutputs, static fn (array $o): bool => $o['status'] === 'ok'));
        $conflictSame = array_values(array_filter(
            $sameShopOutputs,
            static fn (array $o): bool => $o['status'] === 'domain_exception'
                && ($o['error_code'] ?? '') === 'OPERATION_NUMBER_ALREADY_EXISTS'
                && (int) ($o['http_status'] ?? 0) === 409
        ));
        $this->assertCount(1, $okSame, json_encode($sameShopOutputs));
        $this->assertCount(1, $conflictSame, json_encode($sameShopOutputs));
        $this->assertSame(1, Invoice::query()->where('shop_id', $shopA['shop']->id)->where('operation_number', 'OP-500')->count());

        // Part 2: Cross-shop simultaneous race (Shop A + Shop B BOTH racing on OP-600 simultaneously -> BOTH succeed!).
        $barrierDir2 = sys_get_temp_dir().DIRECTORY_SEPARATOR.'gsms_conc_op2_'.Str::lower(Str::random(10));
        mkdir($barrierDir2, 0775, true);
        $r3 = $barrierDir2.DIRECTORY_SEPARATOR.'r3';
        $r4 = $barrierDir2.DIRECTORY_SEPARATOR.'r4';
        $go2 = $barrierDir2.DIRECTORY_SEPARATOR.'go';

        $remainingShopAItem = Invoice::query()->where('shop_id', $shopA['shop']->id)->where('invoice_number', 'INV-RACE-1')->exists() ? 'P2' : 'P1';

        $pCrossA = base64_encode(json_encode([
            'durable_sqlite_path' => $this->durableSqlitePath,
            'receipt_sqlite_path' => $this->receiptSqlitePath,
            'backups_path' => $this->backupsRootPath,
            'actor_id' => (int) $shopA['cashier']->id,
            'branch_id' => (int) $shopA['branch1']->id,
            'sale' => ['item_codes' => [$remainingShopAItem], 'payment_method' => 'cash', 'invoice_number' => 'INV-CROSS-600', 'operation_number' => 'OP-600'],
        ], JSON_THROW_ON_ERROR));

        $pCrossB = base64_encode(json_encode([
            'durable_sqlite_path' => $this->durableSqlitePath,
            'receipt_sqlite_path' => $this->receiptSqlitePath,
            'backups_path' => $this->backupsRootPath,
            'actor_id' => (int) $shopB['cashier']->id,
            'branch_id' => null,
            'sale' => ['item_codes' => ['P1'], 'payment_method' => 'cash', 'invoice_number' => 'INV-CROSS-600', 'operation_number' => 'OP-600'],
        ], JSON_THROW_ON_ERROR));

        try {
            $crossShopOutputs = $this->runBarrierWorkers([
                [$workerScript, 'concurrent_operation_number_sale', $pCrossA, $r3, $go2],
                [$workerScript, 'concurrent_operation_number_sale', $pCrossB, $r4, $go2],
            ], [$r3, $r4], $go2);
        } finally {
            $this->removeBarrierDir($barrierDir2);
        }

        $this->assertNotSame($crossShopOutputs[0]['pid'], $crossShopOutputs[1]['pid']);
        $this->assertSame('ok', $crossShopOutputs[0]['status'], json_encode($crossShopOutputs[0]));
        $this->assertSame('ok', $crossShopOutputs[1]['status'], json_encode($crossShopOutputs[1]));
        $this->assertSame(1, Invoice::query()->where('shop_id', $shopA['shop']->id)->where('operation_number', 'OP-600')->count());
        $this->assertSame(1, Invoice::query()->where('shop_id', $shopB['shop']->id)->where('operation_number', 'OP-600')->count());
    }

    /**
     * F-P5-04 + F-P5-02 (Multi-Process): Worker 1 starts selective restore with a real short lease (2s)
     * and pauses right after restoring `gold_items`. Worker 2 (distinct OS PID / DB connection) first hits
     * 409 RECOVERY_ALREADY_IN_PROGRESS while the lease is active, then takes over once the lease expires
     * (reclaiming with a new lease_token and completing restore while preserving in_transit_transfer_id).
     * When Worker 1 wakes up, it is strictly fenced out with 409 RECOVERY_LEASE_LOST and zero mutations!
     */
    public function test_f_p5_04_multiprocess_restore_lease_expiration_takeover_and_stale_worker_fencing(): void
    {
        $shopA = $this->createRecoveryShopFixture('SHOP_RLT', 'Restore Lease Takeover A', hasBranches: true);
        $shopId = (int) $shopA['shop']->id;

        // Create an active in-transit transfer BEFORE backup to verify takeover resume also preserves in_transit_transfer_id!
        Sanctum::actingAs($shopA['owner']);
        $transferResp = $this->withHeaders([
            'Idempotency-Key' => 'idem-rlt-trn-1',
            'X-Branch-Id' => (string) $shopA['branch1']->id,
        ])->postJson('/api/v1/inventory/transfers', [
            'transfer_number' => 'TRN-RLT-001',
            'to_branch_id' => (int) $shopA['branch2']->id,
            'item_ids' => [(int) $shopA['items']['P1']->id],
        ])->assertCreated();
        $transferId = (int) $transferResp->json('data.id');

        $manifest = app(ShopBackupService::class)->createBackup($shopId, 'snap_rlt_lease_takeover');

        // Post-backup mutation (sale of P2) so restore genuinely runs cleanup + restore.
        Sanctum::actingAs($shopA['cashier']);
        $this->withHeaders([
            'Idempotency-Key' => 'idem-rlt-sale-1',
            'X-Branch-Id' => (string) $shopA['branch1']->id,
        ])->postJson('/api/v1/sales', [
            'item_codes' => ['P2'],
            'payment_method' => 'cash',
            'invoice_number' => 'INV-RLT-1',
            'operation_number' => 'OP-RLT-1',
        ])->assertCreated();

        $barrierDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'gsms_f_p5_04_rlt_'.Str::lower(Str::random(10));
        mkdir($barrierDir, 0775, true);
        $r1 = $barrierDir.DIRECTORY_SEPARATOR.'r1';
        $r2 = $barrierDir.DIRECTORY_SEPARATOR.'r2';
        $go = $barrierDir.DIRECTORY_SEPARATOR.'go';
        $pausedSignal = $barrierDir.DIRECTORY_SEPARATOR.'worker1_paused';
        $doneSignal = $barrierDir.DIRECTORY_SEPARATOR.'worker2_done';

        $workerScript = base_path('tests/Support/concurrent_recovery_worker.php');

        $payload1 = base64_encode(json_encode([
            'durable_sqlite_path' => $this->durableSqlitePath,
            'receipt_sqlite_path' => $this->receiptSqlitePath,
            'backups_path' => $this->backupsRootPath,
            'lease_seconds' => 2,
            'shop_id' => $shopId,
            'snapshot_id' => $manifest->snapshotId,
            'confirm_shop_code' => (string) $shopA['shop']->code,
            'restore_key' => 'mp_restore_lease_takeover',
            'pause_after_table' => 'gold_items',
            'paused_signal_file' => $pausedSignal,
            'wait_takeover_done_file' => $doneSignal,
        ], JSON_THROW_ON_ERROR));

        $payload2 = base64_encode(json_encode([
            'durable_sqlite_path' => $this->durableSqlitePath,
            'receipt_sqlite_path' => $this->receiptSqlitePath,
            'backups_path' => $this->backupsRootPath,
            'lease_seconds' => 10,
            'shop_id' => $shopId,
            'snapshot_id' => $manifest->snapshotId,
            'confirm_shop_code' => (string) $shopA['shop']->code,
            'restore_key' => 'mp_restore_lease_takeover',
            'wait_paused_signal_file' => $pausedSignal,
            'done_signal_file' => $doneSignal,
        ], JSON_THROW_ON_ERROR));

        try {
            $outputs = $this->runBarrierWorkers([
                [$workerScript, 'f_p5_04_restore_stale_worker', $payload1, $r1, $go],
                [$workerScript, 'f_p5_04_restore_takeover_worker', $payload2, $r2, $go],
            ], [$r1, $r2], $go, 45);
        } finally {
            $this->removeBarrierDir($barrierDir);
        }

        $this->assertNotSame($outputs[0]['pid'], $outputs[1]['pid'], 'Workers must run in distinct OS processes.');

        // Worker 1 (stale owner after lease expiry & takeover) MUST be strictly fenced out with 409 RECOVERY_LEASE_LOST!
        $this->assertSame('domain_exception', $outputs[0]['status'], json_encode($outputs));
        $this->assertSame('RECOVERY_LEASE_LOST', $outputs[0]['error_code'] ?? null, json_encode($outputs[0]));
        $this->assertSame(409, (int) ($outputs[0]['http_status'] ?? 0));

        // Worker 2: first attempt while active blocked by 409 RECOVERY_ALREADY_IN_PROGRESS; second attempt reclaimed & completed!
        $this->assertSame('ok', $outputs[1]['status'], json_encode($outputs));
        $this->assertSame('domain_exception', $outputs[1]['active_attempt']['status'] ?? null, json_encode($outputs[1]));
        $this->assertSame('RECOVERY_ALREADY_IN_PROGRESS', $outputs[1]['active_attempt']['error_code'] ?? null);
        $this->assertSame(409, (int) ($outputs[1]['active_attempt']['http_status'] ?? 0));
        $this->assertNotEmpty($outputs[1]['original_lease_token']);
        $this->assertNotEmpty($outputs[1]['takeover_lease_token']);
        $this->assertNotSame($outputs[1]['original_lease_token'], $outputs[1]['takeover_lease_token']);
        $this->assertTrue((bool) ($outputs[1]['result']['resumed'] ?? false));
        $this->assertSame(0, (int) ($outputs[1]['result']['tables_cleaned'] ?? -1));

        // Final DB state: COMPLETED/MATCHED (stale Worker 1 did NOT clobber run status!), in_transit_transfer_id intact!
        $finalRun = RecoveryRun::query()
            ->where('shop_id', $shopId)
            ->where('run_key', 'restore:mp_restore_lease_takeover')
            ->firstOrFail();

        $this->assertSame(RecoveryRunStatus::COMPLETED, $finalRun->status);
        $this->assertSame(RecoveryVerdict::MATCHED, $finalRun->verdict);
        $this->assertNull($finalRun->lease_token);
        $this->assertSame(0, Invoice::query()->where('shop_id', $shopId)->count());

        $restoredItem = GoldItem::query()->where('shop_id', $shopId)->where('code', 'P1')->firstOrFail();
        $this->assertSame(GoldItemStatus::IN_TRANSIT, $restoredItem->status);
        $this->assertSame($transferId, (int) $restoredItem->in_transit_transfer_id);

        $this->assertSame(
            1,
            (int) RecoveryRunStep::query()
                ->where('recovery_run_id', $finalRun->id)
                ->where('step_name', RecoveryStepName::RESTORE_CLEANUP->value)
                ->where('item_key', '__break_cycles__')
                ->firstOrFail()->attempt_count
        );
    }

    /**
     * F-P5-04 (Multi-Process): Worker 1 replays sale and enters replayDailyClosing(), pausing RIGHT BEFORE
     * BusinessPeriodService::closePeriod() with a real 2s lease. Worker 2 (distinct OS PID / DB connection)
     * first gets 409 RECOVERY_ALREADY_IN_PROGRESS while active, then reclaims the expired lease via
     * ShopRecoveryService::resume(), closes Day 1, and finishes COMPLETED/MATCHED. When Worker 1 wakes up
     * and invokes closePeriod(), beforeCloseGuard strictly fences it out with 409 RECOVERY_LEASE_LOST!
     */
    public function test_f_p5_04_multiprocess_close_period_lease_expiration_takeover_and_stale_worker_fencing(): void
    {
        $shopA = $this->createRecoveryShopFixture('SHOP_CLT', 'Close Lease Takeover A', hasBranches: false);
        $shopId = (int) $shopA['shop']->id;

        $manifest = app(ShopBackupService::class)->createBackup($shopId, 'snap_clt_close_takeover');

        Sanctum::actingAs($shopA['cashier']);
        $this->withHeaders(['Idempotency-Key' => 'idem-clt-sale-1'])
            ->postJson('/api/v1/sales', [
                'item_codes' => ['P1'],
                'payment_method' => 'cash',
                'invoice_number' => 'INV-CLT-1',
                'operation_number' => 'OP-CLT-1',
            ])
            ->assertCreated();
        app(ReceiptDeliveryWorkerService::class)->processBatch(shopId: $shopId, maxJobs: 10);

        Sanctum::actingAs($shopA['owner']);
        $this->postJson('/api/v1/periods/close')->assertOk();

        // Restore Shop A back to pre-sale open Day 1 state.
        app(ShopRestoreService::class)->restore($shopId, $manifest->snapshotId, (string) $shopA['shop']->code);

        $worker1Token = (string) Str::uuid();
        $run = RecoveryRun::query()->create([
            'shop_id' => $shopId,
            'run_key' => 'mp_close_period_takeover',
            'backup_snapshot_id' => $manifest->snapshotId,
            'status' => RecoveryRunStatus::REPLAYING_OPS,
            'verdict' => RecoveryVerdict::PENDING,
            'lease_token' => $worker1Token,
            'leased_until' => now()->addSeconds(30),
            'checkpoint_json' => json_encode(['stage' => 'replaying_ops', 'id_map' => [], 'replayed_operations' => []], JSON_THROW_ON_ERROR),
            'triggered_by' => $shopA['owner']->id,
            'started_at' => now(),
        ]);

        $barrierDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'gsms_f_p5_04_clt_'.Str::lower(Str::random(10));
        mkdir($barrierDir, 0775, true);
        $r1 = $barrierDir.DIRECTORY_SEPARATOR.'r1';
        $r2 = $barrierDir.DIRECTORY_SEPARATOR.'r2';
        $go = $barrierDir.DIRECTORY_SEPARATOR.'go';
        $pausedSignal = $barrierDir.DIRECTORY_SEPARATOR.'worker1_before_close';
        $doneSignal = $barrierDir.DIRECTORY_SEPARATOR.'worker2_done';

        $workerScript = base_path('tests/Support/concurrent_recovery_worker.php');

        $payload1 = base64_encode(json_encode([
            'durable_sqlite_path' => $this->durableSqlitePath,
            'receipt_sqlite_path' => $this->receiptSqlitePath,
            'backups_path' => $this->backupsRootPath,
            'lease_seconds' => 2,
            'shop_id' => $shopId,
            'recovery_run_id' => (int) $run->id,
            'lease_token' => $worker1Token,
            'actor_id' => (int) $shopA['owner']->id,
            'paused_signal_file' => $pausedSignal,
            'wait_takeover_done_file' => $doneSignal,
        ], JSON_THROW_ON_ERROR));

        $payload2 = base64_encode(json_encode([
            'durable_sqlite_path' => $this->durableSqlitePath,
            'receipt_sqlite_path' => $this->receiptSqlitePath,
            'backups_path' => $this->backupsRootPath,
            'lease_seconds' => 15,
            'shop_id' => $shopId,
            'recovery_run_id' => (int) $run->id,
            'actor_id' => (int) $shopA['owner']->id,
            'wait_paused_signal_file' => $pausedSignal,
            'done_signal_file' => $doneSignal,
        ], JSON_THROW_ON_ERROR));

        try {
            $outputs = $this->runBarrierWorkers([
                [$workerScript, 'f_p5_04_close_period_stale_worker', $payload1, $r1, $go],
                [$workerScript, 'f_p5_04_close_period_takeover_worker', $payload2, $r2, $go],
            ], [$r1, $r2], $go, 45);
        } finally {
            $this->removeBarrierDir($barrierDir);
        }

        $this->assertNotSame($outputs[0]['pid'], $outputs[1]['pid'], 'Workers must run in distinct OS processes.');

        // Worker 1 MUST be strictly fenced out inside BusinessPeriodService::closePeriod()'s beforeCloseGuard!
        $this->assertSame('domain_exception', $outputs[0]['status'], json_encode($outputs));
        $this->assertSame('RECOVERY_LEASE_LOST', $outputs[0]['error_code'] ?? null, json_encode($outputs[0]));
        $this->assertSame(409, (int) ($outputs[0]['http_status'] ?? 0));

        // Worker 2: blocked while unexpired (409 RECOVERY_ALREADY_IN_PROGRESS), then reclaimed & completed cleanly!
        $this->assertSame('ok', $outputs[1]['status'], json_encode($outputs));
        $this->assertSame('domain_exception', $outputs[1]['active_attempt']['status'] ?? null, json_encode($outputs[1]));
        $this->assertSame('RECOVERY_ALREADY_IN_PROGRESS', $outputs[1]['active_attempt']['error_code'] ?? null);
        $this->assertSame(409, (int) ($outputs[1]['active_attempt']['http_status'] ?? 0));
        $this->assertSame(RecoveryRunStatus::COMPLETED->value, $outputs[1]['run_status']);
        $this->assertSame(RecoveryVerdict::MATCHED->value, $outputs[1]['verdict']);

        // Final DB assertions: strictly 1 DailyClosing, strictly 1 recovery.period.closed audit, 0 discrepancies!
        $finalRun = $run->fresh();
        $this->assertSame(RecoveryRunStatus::COMPLETED, $finalRun->status);
        $this->assertSame(RecoveryVerdict::MATCHED, $finalRun->verdict);
        $this->assertNull($finalRun->lease_token);
        $this->assertSame(1, Invoice::query()->where('shop_id', $shopId)->count());
        $this->assertSame(1, DailyClosing::query()->where('shop_id', $shopId)->count());
        $this->assertSame(BusinessPeriodStatus::CLOSED, BusinessPeriod::query()->where('shop_id', $shopId)->where('period_number', 1)->firstOrFail()->status);
        $this->assertSame(1, AuditLog::query()->where('shop_id', $shopId)->where('action', 'recovery.period.closed')->count());
        $this->assertSame(0, RecoveryDiscrepancy::query()->where('recovery_run_id', $finalRun->id)->count());
    }

    /**
     * F-P5-07 (Multi-Process): Two independent OS PHP processes race behind a barrier to reclaim the
     * exact same FAILED cross-source recovery run (with an unreviewed transient outage discrepancy) via
     * ShopRecoveryService::execute(runKey:) -> strictly 1 reclaims, clears the transient discrepancy,
     * and converges to COMPLETED/MATCHED; strictly 1 gets 409 RECOVERY_ALREADY_IN_PROGRESS (never 500 or duplicate active runs)!
     */
    public function test_f_p5_07_multiprocess_concurrent_failed_run_reclaim_serializes_cleanly(): void
    {
        $shopA = $this->createRecoveryShopFixture('SHOP_F507', 'Failed Reclaim Race A', hasBranches: false);
        $shopId = (int) $shopA['shop']->id;

        $manifest = app(ShopBackupService::class)->createBackup($shopId, 'snap_f_p5_07_mp_reclaim');

        Sanctum::actingAs($shopA['cashier']);
        $this->withHeaders(['Idempotency-Key' => 'idem-f507-mp-1'])
            ->postJson('/api/v1/sales', [
                'item_codes' => ['P1'],
                'payment_method' => 'cash',
                'invoice_number' => 'INV-F507-1',
                'operation_number' => 'OP-F507-1',
            ])->assertCreated();
        $this->withHeaders(['Idempotency-Key' => 'idem-f507-mp-2'])
            ->postJson('/api/v1/sales', [
                'item_codes' => ['P2'],
                'payment_method' => 'cash',
                'invoice_number' => 'INV-F507-2',
                'operation_number' => 'OP-F507-2',
            ])->assertCreated();

        app(ShopRestoreService::class)->restore($shopId, $manifest->snapshotId, (string) $shopA['shop']->code);

        // Seed a FAILED cross-source recovery run with an unreviewed transient outage discrepancy.
        $failedRun = RecoveryRun::query()->create([
            'shop_id' => $shopId,
            'run_key' => 'mp_failed_reclaim_race',
            'backup_snapshot_id' => $manifest->snapshotId,
            'status' => RecoveryRunStatus::FAILED,
            'verdict' => RecoveryVerdict::UNVERIFIABLE,
            'lease_token' => null,
            'leased_until' => null,
            'checkpoint_json' => json_encode(['mode' => 'cross_source_recovery', 'stage' => 'validating_sources', 'id_map' => [], 'replayed_operations' => []], JSON_THROW_ON_ERROR),
            'failure_code' => 'EXTERNAL_RECEIPT_SERVICE_UNVERIFIABLE',
            'failure_reason' => 'Simulated prior external outage.',
            'triggered_by' => $shopA['owner']->id,
            'started_at' => now()->subMinute(),
            'completed_at' => now()->subSeconds(30),
        ]);

        RecoveryDiscrepancy::query()->create([
            'shop_id' => $shopId,
            'recovery_run_id' => (int) $failedRun->id,
            'branch_id' => null,
            'category' => RecoveryDiscrepancyCategory::UNVERIFIABLE,
            'discrepancy_type' => RecoveryDiscrepancyType::EXTERNAL_RECEIPT_SERVICE_UNVERIFIABLE,
            'status' => RecoveryDiscrepancyStatus::MANUAL_REVIEW_REQUIRED,
            'discrepancy_fingerprint' => RecoveryDiscrepancy::buildFingerprint(
                shopId: $shopId,
                type: RecoveryDiscrepancyType::EXTERNAL_RECEIPT_SERVICE_UNVERIFIABLE,
                operationNumber: null,
                invoiceNumber: null,
                receiptIdempotencyKey: null,
                externalReceiptRef: null,
            ),
            'details_json' => json_encode(['error' => 'Simulated prior outage'], JSON_THROW_ON_ERROR),
        ]);

        $barrierDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'gsms_f_p5_07_reclaim_'.Str::lower(Str::random(10));
        mkdir($barrierDir, 0775, true);
        $r1 = $barrierDir.DIRECTORY_SEPARATOR.'r1';
        $r2 = $barrierDir.DIRECTORY_SEPARATOR.'r2';
        $go = $barrierDir.DIRECTORY_SEPARATOR.'go';

        $workerScript = base_path('tests/Support/concurrent_recovery_worker.php');

        $workerPayload = base64_encode(json_encode([
            'durable_sqlite_path' => $this->durableSqlitePath,
            'receipt_sqlite_path' => $this->receiptSqlitePath,
            'backups_path' => $this->backupsRootPath,
            'shop_id' => $shopId,
            'backup_snapshot_id' => $manifest->snapshotId,
            'run_key' => 'mp_failed_reclaim_race',
            'hold_mid_ms' => 700,
        ], JSON_THROW_ON_ERROR));

        try {
            $outputs = $this->runBarrierWorkers([
                [$workerScript, 'shop_a_recovery_trigger', $workerPayload, $r1, $go],
                [$workerScript, 'shop_a_recovery_trigger', $workerPayload, $r2, $go],
            ], [$r1, $r2], $go, 45);
        } finally {
            $this->removeBarrierDir($barrierDir);
        }

        $this->assertNotSame($outputs[0]['pid'], $outputs[1]['pid']);

        $succeeded = array_values(array_filter($outputs, static fn (array $o): bool => $o['status'] === 'ok'));
        $conflicts = array_values(array_filter(
            $outputs,
            static fn (array $o): bool => $o['status'] === 'domain_exception'
                && ($o['error_code'] ?? '') === 'RECOVERY_ALREADY_IN_PROGRESS'
                && (int) ($o['http_status'] ?? 0) === 409
        ));

        $this->assertCount(1, $succeeded, 'Strictly 1 worker must reclaim the failed run: '.json_encode($outputs));
        $this->assertCount(1, $conflicts, 'Strictly 1 worker must receive 409 RECOVERY_ALREADY_IN_PROGRESS: '.json_encode($outputs));
        $this->assertSame((int) $failedRun->id, (int) $succeeded[0]['recovery_run_id']);
        $this->assertSame(RecoveryRunStatus::COMPLETED->value, $succeeded[0]['run_status']);
        $this->assertSame(RecoveryVerdict::MATCHED->value, $succeeded[0]['verdict']);
        $this->assertSame(0, RecoveryDiscrepancy::query()->where('recovery_run_id', $failedRun->id)->count());
        $this->assertSame(2, Invoice::query()->where('shop_id', $shopId)->count());
        $this->assertSame(2, TreasuryMovement::query()->where('shop_id', $shopId)->count());
        $this->assertSame(0, RecoveryRun::query()->where('shop_id', $shopId)->where('active_slot', 1)->count());
    }
}
