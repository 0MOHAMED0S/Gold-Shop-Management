<?php

namespace Tests\Feature\Recovery;

use App\Contracts\Receipts\ExternalReceiptClient;
use App\Contracts\Recovery\DurableOperationStore;
use App\Contracts\Recovery\RecoveryExecutionHook;
use App\Enums\BusinessPeriodStatus;
use App\Enums\RecoveryDiscrepancyCategory;
use App\Enums\RecoveryDiscrepancyType;
use App\Enums\RecoveryRunStatus;
use App\Enums\RecoveryVerdict;
use App\Exceptions\ReceiptDeliveryException;
use App\Exceptions\RecoveryException;
use App\Models\BusinessPeriod;
use App\Models\IdempotencyKey;
use App\Models\Invoice;
use App\Models\ReceiptDelivery;
use App\Models\RecoveryDiscrepancy;
use App\Models\RecoveryRun;
use App\Models\SyncOperation;
use App\Services\Receipts\FakeExternalReceiptClient;
use App\Services\Receipts\ReceiptDeliveryWorkerService;
use App\Services\Recovery\CrossSourceReconciler;
use App\Services\Recovery\DurableOperationRecorder;
use App\Services\Recovery\ShopBackupService;
use App\Services\Recovery\ShopRecoveryService;
use App\Services\Recovery\ShopRestoreService;
use App\Support\Receipts\ExternalReceiptRecord;
use App\Support\Receipts\ExternalReceiptResponse;
use App\Support\Recovery\DurableOperationRecord;
use App\Support\Recovery\IdRemapRegistry;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use PDO;
use RuntimeException;
use Symfony\Component\Yaml\Yaml;
use Tests\Support\CreatesRecoveryFixtures;
use Tests\Support\TruncatesDatabaseTables;
use Tests\TestCase;

class Phase5RemediationBatch2Test extends TestCase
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
        $this->tearDownRecoveryIsolation();
        parent::tearDown();
    }

    /**
     * F-P5-01: POST /api/v1/recovery/reconcile must return 404 NOT_FOUND (never HTTP 500)
     * for nonexistent or cross-tenant recovery_run_id, and 200 for a valid own-shop run.
     */
    public function test_f_p5_01_reconcile_nonexistent_cross_tenant_and_valid_recovery_run_id(): void
    {
        $shopA = $this->createRecoveryShopFixture('SHOP_P501_A', 'Reconcile 404 Shop A', hasBranches: true);
        $shopB = $this->createRecoveryShopFixture('SHOP_P501_B', 'Reconcile 404 Shop B', hasBranches: false);

        $runA = app(ShopRecoveryService::class)->execute(
            shopId: (int) $shopA['shop']->id,
            runKey: 'f_p5_01_run_a',
            actor: $shopA['owner'],
        );
        $runB = app(ShopRecoveryService::class)->execute(
            shopId: (int) $shopB['shop']->id,
            runKey: 'f_p5_01_run_b',
            actor: $shopB['owner'],
        );

        foreach ([$shopA['owner'], $shopA['accountant']] as $actor) {
            Sanctum::actingAs($actor);

            // 1. Nonexistent recovery_run_id -> 404 NOT_FOUND (never HTTP 500).
            $this->postJson('/api/v1/recovery/reconcile', [
                'recovery_run_id' => 999999,
            ])
                ->assertStatus(404)
                ->assertExactJson([
                    'success' => false,
                    'message' => 'Recovery run was not found in your shop.',
                    'error_code' => 'NOT_FOUND',
                ]);

            // 2. Cross-tenant recovery_run_id (Shop B's run) -> 404 NOT_FOUND (fails safely).
            $this->postJson('/api/v1/recovery/reconcile', [
                'recovery_run_id' => (int) $runB->id,
            ])
                ->assertStatus(404)
                ->assertExactJson([
                    'success' => false,
                    'message' => 'Recovery run was not found in your shop.',
                    'error_code' => 'NOT_FOUND',
                ]);

            // 3. Valid own-shop recovery_run_id -> 200 matched report.
            $this->postJson('/api/v1/recovery/reconcile', [
                'recovery_run_id' => (int) $runA->id,
            ])
                ->assertOk()
                ->assertJsonPath('success', true)
                ->assertJsonPath('data.shop_id', (int) $shopA['shop']->id)
                ->assertJsonPath('data.verdict', RecoveryVerdict::MATCHED->value)
                ->assertJsonPath('data.matched', true)
                ->assertJsonPath('data.total_discrepancies', 0);
        }
    }

    /**
     * F-P5-03: Single and multiple tampered durable rows must be classified individually as
     * `durable_log_checksum_invalid` without blocking inspection/replay of valid rows, never replayed
     * as trusted data, while structural SQLite corruption still fails closed as `durable_store_corrupted`.
     */
    public function test_f_p5_03_single_and_multiple_corrupted_rows_mixed_valid_invalid_and_structural_sqlite_corruption(): void
    {
        $shopA = $this->createRecoveryShopFixture('SHOP_P503_A', 'Integrity Split Shop A', hasBranches: true);
        $shopId = (int) $shopA['shop']->id;
        $branch1Id = (int) $shopA['branch1']->id;

        $manifest = app(ShopBackupService::class)->createBackup($shopId, 'snap_f_p5_03_integrity');

        // Record 3 valid sales (P1, P2, C1) + deliver receipts + close Day 1.
        Sanctum::actingAs($shopA['cashier']);
        foreach ([
            ['idem' => 'idem-503-1', 'code' => 'P1', 'inv' => 'INV-503-1', 'op' => 'OP-503-1'],
            ['idem' => 'idem-503-2', 'code' => 'P2', 'inv' => 'INV-503-2', 'op' => 'OP-503-2'],
            ['idem' => 'idem-503-3', 'code' => 'C1', 'inv' => 'INV-503-3', 'op' => 'OP-503-3'],
        ] as $sale) {
            $this->withHeaders([
                'Idempotency-Key' => $sale['idem'],
                'X-Branch-Id' => (string) $branch1Id,
            ])->postJson('/api/v1/sales', [
                'item_codes' => [$sale['code']],
                'payment_method' => 'cash',
                'invoice_number' => $sale['inv'],
                'operation_number' => $sale['op'],
            ])->assertCreated();
        }

        app(ReceiptDeliveryWorkerService::class)->processBatch(shopId: $shopId, maxJobs: 10);

        Sanctum::actingAs($shopA['owner']);
        $this->postJson('/api/v1/periods/close', [
            'notes' => 'Day 1 closed cleanly before disaster',
        ])->assertOk();

        // Restore Shop A to pre-sales state.
        app(ShopRestoreService::class)->restore($shopId, $manifest->snapshotId, (string) $shopA['shop']->code);
        $this->assertSame(0, Invoice::query()->where('shop_id', $shopId)->count());

        // Scenario A: Single tampered row (OP-503-2) alongside 2 valid rows (OP-503-1, OP-503-3).
        $pdo = new PDO('sqlite:'.$this->durableSqlitePath, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->prepare('UPDATE durable_cashier_operations SET total_piasters = total_piasters + 100 WHERE shop_id = :s AND operation_number = :op')
            ->execute([':s' => $shopId, ':op' => 'OP-503-2']);
        $pdo = null;

        /** @var DurableOperationStore $store */
        $store = app(DurableOperationStore::class);
        $healthSingle = $store->verifyIntegrity($shopId);
        $this->assertTrue($healthSingle['structurally_valid']);
        $this->assertFalse($healthSingle['healthy']);
        $this->assertSame('ok', $healthSingle['integrity_check']);
        $this->assertSame(3, $healthSingle['checked_operations']);
        $this->assertCount(1, $healthSingle['corrupted_operations']);
        $this->assertSame('OP-503-2', $healthSingle['corrupted_operations'][0]['operation_number']);

        // Execute recovery: MUST replay OP-503-1 & OP-503-3, NEVER replay tampered OP-503-2,
        // hold Day 1 open, and classify OP-503-2 as DURABLE_LOG_CHECKSUM_INVALID (NOT DURABLE_STORE_CORRUPTED)!
        $runSingle = app(ShopRecoveryService::class)->execute(
            shopId: $shopId,
            backupSnapshotId: $manifest->snapshotId,
            runKey: 'f_p5_03_single_tampered_row',
            actor: $shopA['owner'],
        );

        $this->assertSame(RecoveryRunStatus::COMPLETED_WITH_DISCREPANCIES, $runSingle->status);
        $this->assertSame(RecoveryVerdict::UNVERIFIABLE, $runSingle->verdict);

        // Valid operations replayed; tampered OP-503-2 NEVER trusted or replayed!
        $this->assertTrue(Invoice::query()->where('shop_id', $shopId)->where('operation_number', 'OP-503-1')->exists());
        $this->assertTrue(Invoice::query()->where('shop_id', $shopId)->where('operation_number', 'OP-503-3')->exists());
        $this->assertFalse(Invoice::query()->where('shop_id', $shopId)->where('operation_number', 'OP-503-2')->exists());
        $this->assertSame(2, Invoice::query()->where('shop_id', $shopId)->count());
        $this->assertSame(
            BusinessPeriodStatus::OPEN,
            BusinessPeriod::query()->where('shop_id', $shopId)->where('period_number', 1)->firstOrFail()->status,
            'Period close must be held open when unverifiable discrepancies exist.'
        );

        $runSingleDiscrepancies = RecoveryDiscrepancy::query()
            ->where('shop_id', $shopId)
            ->where('recovery_run_id', $runSingle->id)
            ->get();

        $this->assertTrue(
            $runSingleDiscrepancies->contains(
                static fn (RecoveryDiscrepancy $d): bool => $d->discrepancy_type === RecoveryDiscrepancyType::DURABLE_LOG_CHECKSUM_INVALID
                    && $d->operation_number === 'OP-503-2'
                    && $d->category === RecoveryDiscrepancyCategory::UNVERIFIABLE
            ),
            'Tampered OP-503-2 must be classified as durable_log_checksum_invalid.'
        );
        $this->assertFalse(
            $runSingleDiscrepancies->contains(
                static fn (RecoveryDiscrepancy $d): bool => $d->discrepancy_type === RecoveryDiscrepancyType::DURABLE_STORE_CORRUPTED
            ),
            'Single tampered row must NOT short-circuit into whole-store durable_store_corrupted.'
        );

        // CrossSourceReconciler Reconciliation A inspects valid rows AND reports individual invalid row!
        $reconcileSingle = app(CrossSourceReconciler::class)->reconcile(
            shopId: $shopId,
            persistDiscrepancies: false,
            recordAudit: false,
        );
        $this->assertFalse($reconcileSingle->matched);
        $this->assertSame(RecoveryVerdict::UNVERIFIABLE, $reconcileSingle->verdict);
        $this->assertFalse($reconcileSingle->semanticChecks['durable_store_healthy']);
        $this->assertSame(2, $reconcileSingle->summary['durable_operations_count']);
        $this->assertSame(1, $reconcileSingle->summary['corrupted_durable_operations_count']);
        $this->assertContains(
            'OP-503-2',
            array_column(
                array_filter(
                    $reconcileSingle->discrepancies,
                    static fn (array $d): bool => $d['discrepancy_type'] === RecoveryDiscrepancyType::DURABLE_LOG_CHECKSUM_INVALID->value
                ),
                'operation_number'
            )
        );

        // Scenario B: Multiple corrupted rows (2 operations — including malformed payload_json & invalid operation_type — plus 1 daily closing)
        // alongside 1 valid operation (OP-503-1).
        $pdo = new PDO('sqlite:'.$this->durableSqlitePath, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->prepare("UPDATE durable_cashier_operations SET operation_type = 'corrupted_type', payload_json = '{not-valid-json' WHERE shop_id = :s AND operation_number = :op")
            ->execute([':s' => $shopId, ':op' => 'OP-503-3']);
        $pdo->prepare('UPDATE durable_daily_closings SET invoices_total_piasters = invoices_total_piasters + 500 WHERE shop_id = :s AND period_number = 1')
            ->execute([':s' => $shopId]);
        $pdo = null;

        $healthMultiple = $store->verifyIntegrity($shopId);
        $this->assertTrue($healthMultiple['structurally_valid']);
        $this->assertFalse($healthMultiple['healthy']);
        $this->assertCount(2, $healthMultiple['corrupted_operations']);
        $this->assertCount(1, $healthMultiple['corrupted_closings']);

        $reconcileMultiple = app(CrossSourceReconciler::class)->reconcile(
            shopId: $shopId,
            persistDiscrepancies: false,
            recordAudit: false,
        );
        $this->assertFalse($reconcileMultiple->matched);
        $this->assertSame(RecoveryVerdict::UNVERIFIABLE, $reconcileMultiple->verdict);
        $this->assertSame(1, $reconcileMultiple->summary['durable_operations_count']);
        $this->assertSame(2, $reconcileMultiple->summary['corrupted_durable_operations_count']);
        $this->assertSame(0, $reconcileMultiple->summary['durable_closings_count']);
        $this->assertSame(1, $reconcileMultiple->summary['corrupted_durable_closings_count']);

        $invalidOpsReported = array_values(array_map(
            static fn (array $d): ?string => $d['operation_number'],
            array_filter(
                $reconcileMultiple->discrepancies,
                static fn (array $d): bool => $d['discrepancy_type'] === RecoveryDiscrepancyType::DURABLE_LOG_CHECKSUM_INVALID->value
            )
        ));
        sort($invalidOpsReported);
        $this->assertSame(['OP-503-2', 'OP-503-3', 'PERIOD-1'], $invalidOpsReported);

        // OP-503-1 (valid) MUST NOT be flagged as missing_durable_operation_log or durable_log_checksum_invalid!
        $op1Discrepancies = array_values(array_filter(
            $reconcileMultiple->discrepancies,
            static fn (array $d): bool => $d['operation_number'] === 'OP-503-1'
        ));
        $this->assertSame([], $op1Discrepancies, 'Valid OP-503-1 must reconcile cleanly in Reconciliation A.');

        // Scenario C: Physical/structural SQLite file corruption MUST still fail closed as DURABLE_STORE_CORRUPTED!
        file_put_contents($this->durableSqlitePath, 'THIS-IS-NOT-A-VALID-SQLITE-DATABASE-FILE-BYTES');

        $healthStructural = $store->verifyIntegrity($shopId);
        $this->assertFalse($healthStructural['structurally_valid']);
        $this->assertFalse($healthStructural['healthy']);
        $this->assertNotSame('ok', $healthStructural['integrity_check']);

        $reconcileStructural = app(CrossSourceReconciler::class)->reconcile(
            shopId: $shopId,
            persistDiscrepancies: false,
            recordAudit: false,
        );
        $this->assertSame(RecoveryVerdict::UNVERIFIABLE, $reconcileStructural->verdict);
        $this->assertContains(
            RecoveryDiscrepancyType::DURABLE_STORE_CORRUPTED->value,
            array_column($reconcileStructural->discrepancies, 'discrepancy_type')
        );

        $failedStructuralRun = app(ShopRecoveryService::class)->execute(
            shopId: $shopId,
            backupSnapshotId: $manifest->snapshotId,
            runKey: 'f_p5_03_structural_corrupt',
            actor: $shopA['owner'],
        );
        $this->assertSame(RecoveryRunStatus::FAILED, $failedStructuralRun->status);
        $this->assertSame(RecoveryVerdict::UNVERIFIABLE, $failedStructuralRun->verdict);
        $this->assertSame('DURABLE_STORE_UNAVAILABLE_OR_CORRUPTED', $failedStructuralRun->failure_code);
        $this->assertTrue(
            RecoveryDiscrepancy::query()
                ->where('recovery_run_id', $failedStructuralRun->id)
                ->where('discrepancy_type', RecoveryDiscrepancyType::DURABLE_STORE_CORRUPTED->value)
                ->exists()
        );
    }

    /**
     * F-P5-07: Safe failed-run reclaim via execute(runKey:) and resume(), duplicate active run prevention,
     * strict rejection of incompatible `restore:*` / `selective_restore` run types, and valid resume.
     */
    public function test_f_p5_07_failed_run_reclaim_duplicate_active_prevention_invalid_run_type_and_valid_resume(): void
    {
        $platformAdmin = $this->createPlatformAdminUser();
        $shopA = $this->createRecoveryShopFixture('SHOP_P507_A', 'Reclaim Safety Shop A', hasBranches: false);
        $shopId = (int) $shopA['shop']->id;

        $manifest = app(ShopBackupService::class)->createBackup($shopId, 'snap_f_p5_07');

        Sanctum::actingAs($shopA['cashier']);
        $this->withHeaders(['Idempotency-Key' => 'idem-507-1'])
            ->postJson('/api/v1/sales', [
                'item_codes' => ['P1'],
                'payment_method' => 'cash',
                'invoice_number' => 'INV-507-1',
                'operation_number' => 'OP-507-1',
            ])->assertCreated();

        // Create a real FAILED selective restore run (`restore:*` + `checkpoint.mode = selective_restore`).
        try {
            app(ShopRestoreService::class)->restore(
                shopId: $shopId,
                snapshotId: $manifest->snapshotId,
                confirmShopCode: (string) $shopA['shop']->code,
                restoreKey: 'f_p5_07_restore_failed',
                stepHook: static function (string $phase, string $table): void {
                    if ($phase === 'after_restore_table' && $table === 'invoices') {
                        throw new RuntimeException('Simulated restore failure for F-P5-07 test.');
                    }
                },
            );
            $this->fail('Expected simulated restore crash.');
        } catch (RuntimeException) {
            // expected
        }

        $failedRestoreRun = RecoveryRun::query()
            ->where('shop_id', $shopId)
            ->where('run_key', 'restore:f_p5_07_restore_failed')
            ->firstOrFail();

        $this->assertTrue($failedRestoreRun->isSelectiveRestoreRun());
        $this->assertFalse($failedRestoreRun->isCrossSourceRecoveryRun());

        // 1. Invalid run type: ShopRecoveryService::resume() & HTTP /resume endpoints MUST reject `restore:*` with 422!
        try {
            app(ShopRecoveryService::class)->resume($failedRestoreRun, $shopA['owner']);
            $this->fail('Expected 422 UNSUPPORTED_RECOVERY_RUN_TYPE when resuming a restore:* run.');
        } catch (RecoveryException $e) {
            $this->assertSame('UNSUPPORTED_RECOVERY_RUN_TYPE', $e->errorCode);
            $this->assertSame(422, $e->statusCode);
        }

        Sanctum::actingAs($shopA['owner']);
        $this->postJson("/api/v1/recovery/runs/{$failedRestoreRun->id}/resume")
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'UNSUPPORTED_RECOVERY_RUN_TYPE');

        Sanctum::actingAs($platformAdmin);
        $this->postJson("/api/v1/admin/shops/{$shopId}/recovery/runs/{$failedRestoreRun->id}/resume")
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'UNSUPPORTED_RECOVERY_RUN_TYPE');

        // Also reject `restore:*` run_key passed into execute() / POST /api/v1/recovery/runs!
        Sanctum::actingAs($shopA['owner']);
        $this->postJson('/api/v1/recovery/runs', [
            'run_key' => 'restore:f_p5_07_restore_failed',
        ])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'UNSUPPORTED_RECOVERY_RUN_TYPE');

        // Confirm the failed restore run was NOT altered by rejected resume attempts.
        $this->assertSame(RecoveryRunStatus::FAILED, $failedRestoreRun->fresh()->status);

        // Complete the restore cleanly via ShopRestoreService so Shop A is in pre-sale state.
        app(ShopRestoreService::class)->restore(
            shopId: $shopId,
            snapshotId: $manifest->snapshotId,
            confirmShopCode: (string) $shopA['shop']->code,
            restoreKey: 'f_p5_07_restore_failed',
        );

        // 2. Failed-run reclaim via execute(runKey:) after transient outage + duplicate active run prevention!
        $toggleState = (object) ['outage' => true];
        $realClient = new FakeExternalReceiptClient($this->receiptSqlitePath);
        $this->app->bind(
            ExternalReceiptClient::class,
            static fn (): ExternalReceiptClient => new class($realClient, $toggleState) implements ExternalReceiptClient
            {
                public function __construct(
                    private readonly FakeExternalReceiptClient $inner,
                    private readonly object $state,
                ) {}

                public function deliver(array $receiptPayload, string $idempotencyKey): ExternalReceiptResponse
                {
                    if ($this->state->outage) {
                        throw ReceiptDeliveryException::transient(503, 'Simulated outage');
                    }

                    return $this->inner->deliver($receiptPayload, $idempotencyKey);
                }

                public function findByIdempotencyKey(int $shopId, string $idempotencyKey): ?ExternalReceiptRecord
                {
                    if ($this->state->outage) {
                        throw ReceiptDeliveryException::transient(503, 'Simulated outage');
                    }

                    return $this->inner->findByIdempotencyKey($shopId, $idempotencyKey);
                }

                public function listForShop(int $shopId): array
                {
                    if ($this->state->outage) {
                        throw ReceiptDeliveryException::transient(503, 'Simulated outage');
                    }

                    return $this->inner->listForShop($shopId);
                }
            }
        );

        $failedByOutage = app(ShopRecoveryService::class)->execute(
            shopId: $shopId,
            backupSnapshotId: $manifest->snapshotId,
            runKey: 'f_p5_07_reclaim_same_key',
            actor: $shopA['owner'],
        );

        $this->assertSame(RecoveryRunStatus::FAILED, $failedByOutage->status);
        $this->assertSame(RecoveryVerdict::UNVERIFIABLE, $failedByOutage->verdict);
        $this->assertSame(
            1,
            RecoveryDiscrepancy::query()
                ->where('recovery_run_id', $failedByOutage->id)
                ->where('discrepancy_type', RecoveryDiscrepancyType::EXTERNAL_RECEIPT_SERVICE_UNVERIFIABLE->value)
                ->count()
        );

        // Insert another active run holding active_slot=1 -> reclaiming the failed run via execute(same run_key) OR resume()
        // MUST return 409 RECOVERY_ALREADY_IN_PROGRESS (never duplicate active run or 500!).
        $otherActiveRun = RecoveryRun::query()->create([
            'shop_id' => $shopId,
            'run_key' => 'f_p5_07_other_active_run',
            'status' => RecoveryRunStatus::REPLAYING_OPS,
            'verdict' => RecoveryVerdict::PENDING,
            'lease_token' => (string) Str::uuid(),
            'leased_until' => now()->addMinutes(5),
            'checkpoint_json' => json_encode(['mode' => 'cross_source_recovery', 'stage' => 'replaying_ops'], JSON_THROW_ON_ERROR),
            'started_at' => now(),
        ]);

        $toggleState->outage = false;

        try {
            app(ShopRecoveryService::class)->execute(
                shopId: $shopId,
                backupSnapshotId: $manifest->snapshotId,
                runKey: 'f_p5_07_reclaim_same_key',
                actor: $shopA['owner'],
            );
            $this->fail('Expected 409 RECOVERY_ALREADY_IN_PROGRESS when another run holds active_slot.');
        } catch (RecoveryException $e) {
            $this->assertSame('RECOVERY_ALREADY_IN_PROGRESS', $e->errorCode);
            $this->assertSame(409, $e->statusCode);
        }

        // Release the other active run -> execute(same run_key) cleanly reclaims, clears unreviewed transient outage discrepancy,
        // and converges to COMPLETED / MATCHED!
        $otherActiveRun->update([
            'status' => RecoveryRunStatus::FAILED,
            'verdict' => RecoveryVerdict::UNVERIFIABLE,
            'lease_token' => null,
            'leased_until' => null,
        ]);

        $reclaimedRun = app(ShopRecoveryService::class)->execute(
            shopId: $shopId,
            backupSnapshotId: $manifest->snapshotId,
            runKey: 'f_p5_07_reclaim_same_key',
            actor: $shopA['owner'],
        );

        $this->assertSame((int) $failedByOutage->id, (int) $reclaimedRun->id);
        $this->assertSame(RecoveryRunStatus::COMPLETED, $reclaimedRun->status);
        $this->assertSame(RecoveryVerdict::MATCHED, $reclaimedRun->verdict);
        $this->assertSame(0, RecoveryDiscrepancy::query()->where('recovery_run_id', $reclaimedRun->id)->count());

        // 3. Valid resume() on a failed cross-source recovery run after crash hook + idempotent re-resume.
        app(ShopRestoreService::class)->restore($shopId, $manifest->snapshotId, (string) $shopA['shop']->code);

        $crashHook = new class implements RecoveryExecutionHook
        {
            public function beforeReplayOperation(RecoveryRun $run, DurableOperationRecord $operation): void
            {
                throw new RuntimeException('Simulated crash before replay op.');
            }

            public function afterReplayOperation(RecoveryRun $run, DurableOperationRecord $operation): void {}

            public function afterReceiptReconciliationBeforePendingDelivery(RecoveryRun $run): void {}

            public function beforeClosePeriod(RecoveryRun $run, int $periodNumber): void {}
        };

        try {
            app(ShopRecoveryService::class)->execute(
                shopId: $shopId,
                backupSnapshotId: $manifest->snapshotId,
                runKey: 'f_p5_07_valid_resume_key',
                actor: $shopA['owner'],
                hook: $crashHook,
            );
            $this->fail('Expected simulated crash before replay op.');
        } catch (RuntimeException) {
            // expected
        }

        $crashedRun = RecoveryRun::query()->where('shop_id', $shopId)->where('run_key', 'f_p5_07_valid_resume_key')->firstOrFail();
        $this->assertSame(RecoveryRunStatus::FAILED, $crashedRun->status);
        $this->assertTrue($crashedRun->isCrossSourceRecoveryRun());

        $resumedCleanly = app(ShopRecoveryService::class)->resume($crashedRun, $shopA['owner']);
        $this->assertSame(RecoveryRunStatus::COMPLETED, $resumedCleanly->status);
        $this->assertSame(RecoveryVerdict::MATCHED, $resumedCleanly->verdict);
        $this->assertSame(1, Invoice::query()->where('shop_id', $shopId)->where('operation_number', 'OP-507-1')->count());

        // Re-resuming an already completed run is safely idempotent.
        $resumedAgain = app(ShopRecoveryService::class)->resume($resumedCleanly, $shopA['owner']);
        $this->assertSame((int) $resumedCleanly->id, (int) $resumedAgain->id);
        $this->assertSame(RecoveryRunStatus::COMPLETED, $resumedAgain->status);
    }

    /**
     * F-P5-08: Verify generated OpenAPI (JSON & YAML exact parity) includes `operation_number`
     * everywhere accepted and matches validation, and verify all 49 Phase 5 Postman requests
     * contain meaningful `pm.test` assertions with valid JSON, documented variables, and zero hardcoded secrets.
     */
    public function test_f_p5_08_openapi_operation_number_parity_and_postman_collection_integrity(): void
    {
        $jsonPath = storage_path('api-docs/api-docs.json');
        $yamlPath = storage_path('api-docs/api-docs.yaml');

        $this->assertFileExists($jsonPath);
        $this->assertFileExists($yamlPath);

        $openApiJson = json_decode((string) file_get_contents($jsonPath), true, 512, JSON_THROW_ON_ERROR);
        $openApiYaml = Yaml::parseFile($yamlPath);

        $this->assertSame($openApiJson, $openApiYaml, 'OpenAPI JSON and YAML must match exactly.');
        $this->assertCount(90, $openApiJson['paths'] ?? []);

        // 1. GET /v1/sales documents operation_number query filter.
        $getSalesParams = array_column($openApiJson['paths']['/v1/sales']['get']['parameters'] ?? [], null, 'name');
        $this->assertArrayHasKey('operation_number', $getSalesParams);
        $this->assertSame('query', $getSalesParams['operation_number']['in']);
        $this->assertSame(64, $getSalesParams['operation_number']['schema']['maxLength'] ?? null);

        // 2. POST /v1/sales documents operation_number matching StoreSaleInvoiceRequest rules.
        $postSalesProps = $openApiJson['paths']['/v1/sales']['post']['requestBody']['content']['application/json']['schema']['properties'] ?? [];
        $this->assertArrayHasKey('operation_number', $postSalesProps);
        $this->assertSame('string', $postSalesProps['operation_number']['type']);
        $this->assertSame(64, $postSalesProps['operation_number']['maxLength']);
        $this->assertSame('^[A-Z0-9_-]+$', $postSalesProps['operation_number']['pattern']);
        $this->assertTrue((bool) ($postSalesProps['operation_number']['nullable'] ?? false));

        // 3. POST /v1/sync/operations and POST /v1/sync/batches document payload.operation_number matching FormRequests.
        $syncOpPayloadProps = $openApiJson['paths']['/v1/sync/operations']['post']['requestBody']['content']['application/json']['schema']['properties']['payload']['properties'] ?? [];
        $this->assertArrayHasKey('operation_number', $syncOpPayloadProps);
        $this->assertSame('^[A-Z0-9_-]+$', $syncOpPayloadProps['operation_number']['pattern']);

        $syncBatchPayloadProps = $openApiJson['paths']['/v1/sync/batches']['post']['requestBody']['content']['application/json']['schema']['properties']['operations']['items']['properties']['payload']['properties'] ?? [];
        $this->assertArrayHasKey('operation_number', $syncBatchPayloadProps);
        $this->assertSame('^[A-Z0-9_-]+$', $syncBatchPayloadProps['operation_number']['pattern']);

        // 4. POST /v1/recovery/reconcile documents 404 (F-P5-01) and /resume documents 422 (F-P5-07).
        $this->assertArrayHasKey(404, $openApiJson['paths']['/v1/recovery/reconcile']['post']['responses'] ?? []);
        $this->assertArrayHasKey(422, $openApiJson['paths']['/v1/recovery/runs/{recoveryRun}/resume']['post']['responses'] ?? []);
        $this->assertArrayHasKey(422, $openApiJson['paths']['/v1/admin/shops/{shop}/recovery/runs/{recoveryRun}/resume']['post']['responses'] ?? []);

        // 5. Postman collection & environment integrity (all 49/49 requests have meaningful pm.test assertions!).
        $colRaw = (string) file_get_contents(base_path('docs/postman/GoldShop_Phase5_Disaster_Recovery_API.postman_collection.json'));
        $envRaw = (string) file_get_contents(base_path('docs/postman/GoldShop_Phase5_Local.postman_environment.json'));

        $col = json_decode($colRaw, true, 512, JSON_THROW_ON_ERROR);
        $env = json_decode($envRaw, true, 512, JSON_THROW_ON_ERROR);

        $envKeys = array_map(static fn (array $v): string => (string) $v['key'], $env['values']);
        foreach ($env['values'] as $var) {
            $lowerKey = strtolower((string) $var['key']);
            if (str_contains($lowerKey, 'password') || str_contains($lowerKey, 'token')) {
                $this->assertSame('', (string) ($var['value'] ?? ''), "Sensitive variable '{$var['key']}' must not contain hardcoded credentials.");
            }
        }

        $totalRequests = 0;
        $requestsWithStatusAndFieldTests = 0;
        foreach ($col['item'] as $folder) {
            foreach ($folder['item'] as $req) {
                $totalRequests++;
                $testSrc = '';
                foreach ($req['event'] ?? [] as $ev) {
                    if (($ev['listen'] ?? '') === 'test') {
                        $testSrc .= implode("\n", $ev['script']['exec'] ?? []);
                    }
                }

                $this->assertStringContainsString('pm.test(', $testSrc, "Postman request '{$req['name']}' is missing pm.test assertions.");
                $this->assertStringContainsString('pm.response.to.have.status(', $testSrc, "Postman request '{$req['name']}' must validate HTTP status code.");
                $requestsWithStatusAndFieldTests++;

                if (! empty($req['request']['body']['raw'])) {
                    $normalizedBody = preg_replace('/\{\{[A-Za-z0-9_]+\}\}/', '1', (string) $req['request']['body']['raw']);
                    json_decode((string) $normalizedBody, true, 512, JSON_THROW_ON_ERROR);
                }
            }
        }

        $this->assertSame(49, $totalRequests);
        $this->assertSame(49, $requestsWithStatusAndFieldTests);

        $usedVars = [];
        preg_match_all('/\{\{([A-Za-z0-9_]+)\}\}/', $colRaw, $m1);
        foreach ($m1[1] as $v) {
            $usedVars[$v] = true;
        }
        preg_match_all('/pm\.environment\.(?:get|set)\(\'([A-Za-z0-9_]+)\'/', $colRaw, $m2);
        foreach ($m2[1] as $v) {
            $usedVars[$v] = true;
        }

        $this->assertSame([], array_values(array_diff(array_keys($usedVars), $envKeys)), 'All Postman variables must be documented in the environment file.');
        $this->assertSame([], array_values(array_diff($envKeys, array_keys($usedVars))), 'No unused environment variables should remain.');
    }

    /**
     * F-P5-09 (Part A): Recursive schema-driven JSON remapping across multiple entity types, nested arrays,
     * and polymorphic fields preserves unrelated numeric values, strings, and unknown fields verbatim —
     * verified both directly on IdRemapRegistry and end-to-end through ShopRestoreService PK collision restore.
     */
    public function test_f_p5_09_nested_json_remapping_handles_multiple_entities_arrays_and_preserves_unrelated_numbers(): void
    {
        // Part 1: Direct IdRemapRegistry::remapJsonStructure() proof with colliding raw integer `10` across multiple entities & unrelated numbers!
        $idMap = new IdRemapRegistry([
            'invoices' => [10 => 110],
            'invoice_items' => [20 => 220, 21 => 221],
            'gold_items' => [10 => 310, 11 => 311],
            'treasury_movements' => [10 => 410],
            'treasuries' => [5 => 505],
            'receipt_deliveries' => [10 => 610],
            'branches' => [2 => 202],
            'users' => [10 => 710],
        ]);

        $inputPayload = [
            'success' => true,
            'message' => 'Sale created',
            'unrelated_top_number' => 10,
            'data' => [
                'id' => 10,
                'branch_id' => 2,
                'treasury_id' => 5,
                'sold_by' => 10,
                'total_piasters' => 10,
                'total_weight_mg' => 10,
                'karat' => 21,
                'string_ten' => '10',
                'arbitrary_count' => 10,
                'unknown_nested' => [
                    'id' => 10,
                    'invoice_id' => 10,
                    'custom_tag' => 'keep-me',
                ],
                'items' => [
                    [
                        'id' => 20,
                        'invoice_id' => 10,
                        'gold_item_id' => 10,
                        'weight_mg' => 10,
                        'line_total_piasters' => 20,
                        'gold_item' => ['id' => 10, 'branch_id' => 2, 'karat' => 21],
                    ],
                    [
                        'id' => 21,
                        'invoice_id' => 10,
                        'gold_item_id' => 11,
                        'weight_mg' => 21,
                        'extra_flag' => true,
                    ],
                ],
                'treasury_movements' => [
                    [
                        'id' => 10,
                        'treasury_id' => 5,
                        'branch_id' => 2,
                        'source_type' => (new Invoice)->getMorphClass(),
                        'source_id' => 10,
                        'amount_piasters' => 10,
                    ],
                ],
                'receipt_delivery' => [
                    'id' => 10,
                    'invoice_id' => 10,
                    'branch_id' => 2,
                    'attempt_count' => 10,
                ],
                'item_ids' => [10, 11],
            ],
        ];

        $schema = [
            'data' => [
                'type' => 'object',
                'schema' => [
                    'id' => 'invoices',
                    'branch_id' => 'branches',
                    'treasury_id' => 'treasuries',
                    'sold_by' => 'users',
                    'items' => [
                        'type' => 'list',
                        'item_schema' => [
                            'id' => 'invoice_items',
                            'invoice_id' => 'invoices',
                            'gold_item_id' => 'gold_items',
                            'gold_item' => [
                                'type' => 'object',
                                'schema' => ['id' => 'gold_items', 'branch_id' => 'branches'],
                            ],
                        ],
                    ],
                    'treasury_movements' => [
                        'type' => 'list',
                        'item_schema' => [
                            'id' => 'treasury_movements',
                            'treasury_id' => 'treasuries',
                            'branch_id' => 'branches',
                            'source_id' => ['type' => 'polymorphic', 'type_field' => 'source_type'],
                        ],
                    ],
                    'receipt_delivery' => [
                        'type' => 'object',
                        'schema' => [
                            'id' => 'receipt_deliveries',
                            'invoice_id' => 'invoices',
                            'branch_id' => 'branches',
                        ],
                    ],
                    'item_ids' => ['type' => 'id_list', 'entity' => 'gold_items'],
                ],
            ],
        ];

        $remapped = $idMap->remapJsonStructure($inputPayload, $schema);

        // Schema-defined references across every entity type & nesting level MUST remap accurately:
        $this->assertSame(110, $remapped['data']['id']);
        $this->assertSame(202, $remapped['data']['branch_id']);
        $this->assertSame(505, $remapped['data']['treasury_id']);
        $this->assertSame(710, $remapped['data']['sold_by']);
        $this->assertSame(220, $remapped['data']['items'][0]['id']);
        $this->assertSame(110, $remapped['data']['items'][0]['invoice_id']);
        $this->assertSame(310, $remapped['data']['items'][0]['gold_item_id']);
        $this->assertSame(310, $remapped['data']['items'][0]['gold_item']['id']);
        $this->assertSame(202, $remapped['data']['items'][0]['gold_item']['branch_id']);
        $this->assertSame(221, $remapped['data']['items'][1]['id']);
        $this->assertSame(110, $remapped['data']['items'][1]['invoice_id']);
        $this->assertSame(311, $remapped['data']['items'][1]['gold_item_id']);
        $this->assertSame(410, $remapped['data']['treasury_movements'][0]['id']);
        $this->assertSame(505, $remapped['data']['treasury_movements'][0]['treasury_id']);
        $this->assertSame(202, $remapped['data']['treasury_movements'][0]['branch_id']);
        $this->assertSame(110, $remapped['data']['treasury_movements'][0]['source_id']);
        $this->assertSame(610, $remapped['data']['receipt_delivery']['id']);
        $this->assertSame(110, $remapped['data']['receipt_delivery']['invoice_id']);
        $this->assertSame(202, $remapped['data']['receipt_delivery']['branch_id']);
        $this->assertSame([310, 311], $remapped['data']['item_ids']);

        // Unrelated numeric fields, strings, and unknown nested structures MUST NOT be modified!
        $this->assertSame(10, $remapped['unrelated_top_number']);
        $this->assertSame(10, $remapped['data']['total_piasters']);
        $this->assertSame(10, $remapped['data']['total_weight_mg']);
        $this->assertSame(21, $remapped['data']['karat']);
        $this->assertSame('10', $remapped['data']['string_ten']);
        $this->assertSame(10, $remapped['data']['arbitrary_count']);
        $this->assertSame(['id' => 10, 'invoice_id' => 10, 'custom_tag' => 'keep-me'], $remapped['data']['unknown_nested']);
        $this->assertSame(10, $remapped['data']['items'][0]['weight_mg']);
        $this->assertSame(20, $remapped['data']['items'][0]['line_total_piasters']);
        $this->assertSame(21, $remapped['data']['items'][0]['gold_item']['karat']);
        $this->assertSame(21, $remapped['data']['items'][1]['weight_mg']);
        $this->assertTrue($remapped['data']['items'][1]['extra_flag']);
        $this->assertSame(10, $remapped['data']['treasury_movements'][0]['amount_piasters']);
        $this->assertSame(10, $remapped['data']['receipt_delivery']['attempt_count']);

        // Part 2: End-to-End ShopRestoreService PK collision test proving nested idempotency_keys.response_body
        // and sync_operations.result_payload.receipt_delivery_id are remapped to the new Shop A PKs!
        $this->freezeRecoveryClock('2026-12-08 12:00:00', 'Africa/Cairo');
        $shopA = $this->createRecoveryShopFixture('SHOP_P509_A', 'JSON Remap Shop A', hasBranches: true, businessDate: '2026-12-08');
        $shopB = $this->createRecoveryShopFixture('SHOP_P509_B', 'JSON Remap Shop B', hasBranches: false, businessDate: '2026-12-08');
        $shopAId = (int) $shopA['shop']->id;
        $shopBId = (int) $shopB['shop']->id;

        // Register POS device on Shop A and record 1 online sale (idempotency_keys) + 1 offline sync sale (sync_operations).
        Sanctum::actingAs($shopA['owner']);
        $this->withHeaders(['X-Branch-Id' => (string) $shopA['branch1']->id])
            ->postJson('/api/v1/sync/devices', ['device_code' => 'POS-509-A', 'name' => 'Remap POS'])
            ->assertCreated();

        Sanctum::actingAs($shopA['cashier']);
        $saleAResp = $this->withHeaders([
            'Idempotency-Key' => 'idem-509-nested-remap',
            'X-Branch-Id' => (string) $shopA['branch1']->id,
        ])->postJson('/api/v1/sales', [
            'item_codes' => ['P1'],
            'payment_method' => 'cash',
            'invoice_number' => 'INV-509-A1',
            'operation_number' => 'OP-509-A1',
        ])->assertCreated();

        $origInvoiceAId = (int) $saleAResp->json('data.id');
        $origInvoiceItemAId = (int) $saleAResp->json('data.items.0.id');
        $origMovementAId = (int) $saleAResp->json('data.treasury_movements.0.id');
        $origReceiptAId = (int) $saleAResp->json('data.receipt_delivery.id');

        $syncAResp = $this->withHeaders(['X-Branch-Id' => (string) $shopA['branch1']->id])
            ->postJson('/api/v1/sync/operations', [
                'device_code' => 'POS-509-A',
                'sequence_number' => 1,
                'operation_type' => 'sale',
                'client_created_at' => '2026-12-08T11:00:00+02:00',
                'payload' => [
                    'item_codes' => ['P2'],
                    'payment_method' => 'cash',
                    'invoice_number' => 'INV-509-A2',
                    'operation_number' => 'OP-509-A2',
                ],
            ])->assertSuccessful();
        $this->assertSame('succeeded', $syncAResp->json('data.status'));
        $origSyncInvAId = (int) $syncAResp->json('data.result_invoice_id');
        $origSyncReceiptAId = (int) $syncAResp->json('data.result_payload.receipt_delivery_id');

        // Backup Shop A WITH both sales, idempotency_keys, and sync_operations!
        $manifestWithSales = app(ShopBackupService::class)->createBackup($shopAId, 'snap_f_p5_09_with_sales');

        // Simulate catastrophic deletion of Shop A's sales rows + Shop B occupying Shop A's original PKs!
        DB::table('idempotency_keys')->where('shop_id', $shopAId)->delete();
        DB::table('sync_operations')->where('shop_id', $shopAId)->delete();
        DB::table('receipt_deliveries')->where('shop_id', $shopAId)->delete();
        DB::table('treasury_movements')->where('shop_id', $shopAId)->delete();
        DB::table('inventory_movements')->where('shop_id', $shopAId)->where('source_type', (new Invoice)->getMorphClass())->delete();
        DB::table('invoice_items')->where('shop_id', $shopAId)->delete();
        DB::table('invoices')->where('shop_id', $shopAId)->delete();

        // Create a real Shop B sale and explicitly reassign its invoice/item/movement/receipt PKs onto Shop A's original PKs!
        $this->flushHeaders();
        Sanctum::actingAs($shopB['cashier']);
        $saleBResp = $this->withHeaders(['Idempotency-Key' => 'idem-509-shop-b-occupy'])
            ->postJson('/api/v1/sales', [
                'item_codes' => ['P1'],
                'payment_method' => 'cash',
                'invoice_number' => 'INV-509-B1',
                'operation_number' => 'OP-509-B1',
            ])->assertCreated();
        $shopBInvId = (int) $saleBResp->json('data.id');
        $shopBItemId = (int) $saleBResp->json('data.items.0.id');
        $shopBMovId = (int) $saleBResp->json('data.treasury_movements.0.id');
        $shopBRcptId = (int) $saleBResp->json('data.receipt_delivery.id');

        // Also create a second Shop B sale to occupy Shop A's sync invoice & receipt PKs.
        $saleB2Resp = $this->withHeaders(['Idempotency-Key' => 'idem-509-shop-b-occupy-2'])
            ->postJson('/api/v1/sales', [
                'item_codes' => ['P2'],
                'payment_method' => 'cash',
                'invoice_number' => 'INV-509-B2',
                'operation_number' => 'OP-509-B2',
            ])->assertCreated();
        $shopB2InvId = (int) $saleB2Resp->json('data.id');
        $shopB2RcptId = (int) $saleB2Resp->json('data.receipt_delivery.id');

        // Move Shop B rows directly onto Shop A's freed original PKs so Shop A restore MUST remap every single one!
        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        try {
            DB::table('invoices')->where('id', $shopBInvId)->update(['id' => $origInvoiceAId]);
            DB::table('invoice_items')->where('id', $shopBItemId)->update(['id' => $origInvoiceItemAId, 'invoice_id' => $origInvoiceAId]);
            DB::table('treasury_movements')->where('id', $shopBMovId)->update(['id' => $origMovementAId, 'source_id' => $origInvoiceAId]);
            DB::table('receipt_deliveries')->where('id', $shopBRcptId)->update(['id' => $origReceiptAId, 'invoice_id' => $origInvoiceAId]);
            DB::table('inventory_movements')->where('shop_id', $shopBId)->where('source_id', $shopBInvId)->update(['source_id' => $origInvoiceAId]);

            DB::table('invoices')->where('id', $shopB2InvId)->update(['id' => $origSyncInvAId]);
            DB::table('invoice_items')->where('invoice_id', $shopB2InvId)->update(['invoice_id' => $origSyncInvAId]);
            DB::table('treasury_movements')->where('source_id', $shopB2InvId)->update(['source_id' => $origSyncInvAId]);
            DB::table('receipt_deliveries')->where('id', $shopB2RcptId)->update(['id' => $origSyncReceiptAId, 'invoice_id' => $origSyncInvAId]);
            DB::table('inventory_movements')->where('shop_id', $shopBId)->where('source_id', $shopB2InvId)->update(['source_id' => $origSyncInvAId]);
        } finally {
            DB::statement('SET FOREIGN_KEY_CHECKS=1');
        }

        // Restore Shop A from snapshot -> all occupied PKs MUST allocate fresh IDs AND recursively remap nested JSON!
        $restoreRes = app(ShopRestoreService::class)->restore(
            shopId: $shopAId,
            snapshotId: $manifestWithSales->snapshotId,
            confirmShopCode: (string) $shopA['shop']->code,
            restoreKey: 'f_p5_09_json_remap_restore',
        );

        $this->assertArrayHasKey('invoices', $restoreRes['remapped_ids']);
        $this->assertArrayHasKey('invoice_items', $restoreRes['remapped_ids']);
        $this->assertArrayHasKey('treasury_movements', $restoreRes['remapped_ids']);
        $this->assertArrayHasKey('receipt_deliveries', $restoreRes['remapped_ids']);

        $newInvA = Invoice::query()
            ->with(['items', 'treasuryMovements', 'receiptDelivery'])
            ->where('shop_id', $shopAId)
            ->where('invoice_number', 'INV-509-A1')
            ->firstOrFail();

        $this->assertNotSame($origInvoiceAId, (int) $newInvA->id);

        /** @var IdempotencyKey $restoredIdem */
        $restoredIdem = IdempotencyKey::query()
            ->where('shop_id', $shopAId)
            ->where('idempotency_key', 'idem-509-nested-remap')
            ->firstOrFail();

        $decodedBody = $restoredIdem->decodedResponseBody();
        $this->assertIsArray($decodedBody);
        $this->assertSame((int) $newInvA->id, (int) $decodedBody['data']['id']);
        $this->assertSame((int) $newInvA->items->first()->id, (int) $decodedBody['data']['items'][0]['id']);
        $this->assertSame((int) $newInvA->id, (int) $decodedBody['data']['items'][0]['invoice_id']);
        $this->assertSame((int) $newInvA->items->first()->gold_item_id, (int) $decodedBody['data']['items'][0]['gold_item_id']);
        $this->assertSame((int) $newInvA->treasuryMovements->first()->id, (int) $decodedBody['data']['treasury_movements'][0]['id']);
        $this->assertSame((int) $newInvA->id, (int) $decodedBody['data']['treasury_movements'][0]['source_id']);
        $this->assertSame((int) $newInvA->receiptDelivery->id, (int) $decodedBody['data']['receipt_delivery']['id']);
        $this->assertSame((int) $newInvA->id, (int) $decodedBody['data']['receipt_delivery']['invoice_id']);
        // Financial amounts must remain exact & untouched!
        $this->assertSame((int) $newInvA->total_piasters, (int) $decodedBody['data']['total_piasters']);
        $this->assertSame((int) $newInvA->total_weight_mg, (int) $decodedBody['data']['total_weight_mg']);

        // Also verify sync_operations.result_payload.receipt_delivery_id (late post-restore JSON remap!) points to new receipt PK!
        $newSyncInvA = Invoice::query()
            ->with('receiptDelivery')
            ->where('shop_id', $shopAId)
            ->where('invoice_number', 'INV-509-A2')
            ->firstOrFail();
        $restoredSyncOp = SyncOperation::query()
            ->where('shop_id', $shopAId)
            ->where('sequence_number', 1)
            ->firstOrFail();

        $syncResultPayload = $restoredSyncOp->decodedResultPayload();
        $this->assertIsArray($syncResultPayload);
        $this->assertSame((int) $newSyncInvA->id, (int) $syncResultPayload['invoice_id']);
        $this->assertSame((int) $newSyncInvA->receiptDelivery->id, (int) $syncResultPayload['receipt_delivery_id']);
        $this->assertNotSame($origSyncReceiptAId, (int) $syncResultPayload['receipt_delivery_id']);

        // Confirm Shop B's occupying rows were NEVER overwritten!
        $this->assertSame($shopBId, (int) Invoice::query()->findOrFail($origInvoiceAId)->shop_id);
        $this->assertSame($shopBId, (int) ReceiptDelivery::query()->findOrFail($origSyncReceiptAId)->shop_id);
    }

    /**
     * F-P5-09 (Part B): DurableOperationRecorder captures sale notes AND business period closing notes
     * (both live post-commit and via backfillMissingForShop), and both survive disaster recovery replay!
     */
    public function test_f_p5_09_durable_operation_recorder_captures_and_recovers_sale_and_daily_closing_notes(): void
    {
        $shopA = $this->createRecoveryShopFixture('SHOP_NOTE_A', 'Durable Notes Shop A', hasBranches: false);
        $shopId = (int) $shopA['shop']->id;

        $manifest = app(ShopBackupService::class)->createBackup($shopId, 'snap_f_p5_09_notes');

        $expectedSaleNote = 'VIP customer bracelet gift-box & hallmark certificate note';
        $expectedClosingNote = 'Day 1 closing audited: vault weight and EGP drawer match 100%';

        Sanctum::actingAs($shopA['cashier']);
        $this->withHeaders(['Idempotency-Key' => 'idem-note-sale-1'])
            ->postJson('/api/v1/sales', [
                'item_codes' => ['P1'],
                'payment_method' => 'cash',
                'invoice_number' => 'INV-NOTE-1',
                'operation_number' => 'OP-NOTE-1',
                'notes' => $expectedSaleNote,
            ])->assertCreated();

        app(ReceiptDeliveryWorkerService::class)->processBatch(shopId: $shopId, maxJobs: 10);

        Sanctum::actingAs($shopA['owner']);
        $this->postJson('/api/v1/periods/close', [
            'notes' => $expectedClosingNote,
        ])->assertOk();

        // 1. Live post-commit capture MUST store exact notes (NOT null!) in SQLite durable store.
        /** @var DurableOperationStore $store */
        $store = app(DurableOperationStore::class);
        $ops = $store->listOperationsForShop($shopId);
        $closings = $store->listDailyClosingsForShop($shopId);

        $this->assertCount(1, $ops);
        $this->assertTrue($ops[0]['checksum_valid']);
        $this->assertSame($expectedSaleNote, $ops[0]['record']->payload['sale_input']['notes'] ?? null);

        $this->assertCount(1, $closings);
        $this->assertTrue($closings[0]['checksum_valid']);
        $this->assertSame($expectedClosingNote, $closings[0]['record']->notes);

        // 2. Also verify backfillMissingForShop() preserves notes when re-populating an empty SQLite durable store!
        $pdo = new PDO('sqlite:'.$this->durableSqlitePath, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec("DELETE FROM durable_daily_closings WHERE shop_id = {$shopId}");
        $pdo = null;

        $backfillStats = app(DurableOperationRecorder::class)->backfillMissingForShop($shopId);
        $this->assertSame(1, $backfillStats['closings_backfilled']);

        $backfilledClosings = $store->listDailyClosingsForShop($shopId);
        $this->assertCount(1, $backfilledClosings);
        $this->assertTrue($backfilledClosings[0]['checksum_valid']);
        $this->assertSame($expectedClosingNote, $backfilledClosings[0]['record']->notes);

        // 3. Disaster restore + full recovery -> both sale notes AND closed period notes survive recovery!
        app(ShopRestoreService::class)->restore($shopId, $manifest->snapshotId, (string) $shopA['shop']->code);
        $this->assertNull(BusinessPeriod::query()->where('shop_id', $shopId)->where('period_number', 1)->firstOrFail()->notes);

        $recoveredRun = app(ShopRecoveryService::class)->execute(
            shopId: $shopId,
            backupSnapshotId: $manifest->snapshotId,
            runKey: 'f_p5_09_notes_recovery',
            actor: $shopA['owner'],
        );

        $this->assertSame(RecoveryRunStatus::COMPLETED, $recoveredRun->status);
        $this->assertSame(RecoveryVerdict::MATCHED, $recoveredRun->verdict);

        $recoveredInvoice = Invoice::query()->where('shop_id', $shopId)->where('operation_number', 'OP-NOTE-1')->firstOrFail();
        $recoveredPeriod = BusinessPeriod::query()->where('shop_id', $shopId)->where('period_number', 1)->firstOrFail();

        $this->assertSame($expectedSaleNote, $recoveredInvoice->notes);
        $this->assertSame(BusinessPeriodStatus::CLOSED, $recoveredPeriod->status);
        $this->assertSame($expectedClosingNote, $recoveredPeriod->notes);
    }
}
