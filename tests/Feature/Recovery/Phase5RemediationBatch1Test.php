<?php

namespace Tests\Feature\Recovery;

use App\Contracts\Recovery\DurableOperationStore;
use App\Enums\BranchTransferStatus;
use App\Enums\BusinessPeriodStatus;
use App\Enums\GoldItemStatus;
use App\Enums\RecoveryRunStatus;
use App\Enums\RecoveryStepName;
use App\Enums\RecoveryStepStatus;
use App\Enums\RecoveryVerdict;
use App\Enums\SyncOperationStatus;
use App\Enums\SyncResolutionType;
use App\Exceptions\RecoveryException;
use App\Models\AuditLog;
use App\Models\BranchTransfer;
use App\Models\BranchTransferItem;
use App\Models\BusinessPeriod;
use App\Models\DailyClosing;
use App\Models\GoldItem;
use App\Models\Invoice;
use App\Models\PosDevice;
use App\Models\RecoveryDiscrepancy;
use App\Models\RecoveryRun;
use App\Models\RecoveryRunStep;
use App\Models\SyncOperation;
use App\Models\Treasury;
use App\Models\TreasuryMovement;
use App\Services\Receipts\ReceiptDeliveryWorkerService;
use App\Services\Recovery\CrossSourceReconciler;
use App\Services\Recovery\DurableOperationReplayService;
use App\Services\Recovery\DurableStoreMaintenanceService;
use App\Services\Recovery\ShopBackupService;
use App\Services\Recovery\ShopRecoveryService;
use App\Services\Recovery\ShopRestoreService;
use App\Services\Sync\SyncOperationExecutor;
use App\Support\Recovery\IdRemapRegistry;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use RuntimeException;
use Tests\Support\CreatesRecoveryFixtures;
use Tests\Support\TruncatesDatabaseTables;
use Tests\TestCase;

class Phase5RemediationBatch1Test extends TestCase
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
     * F-P5-02: Resuming a crashed selective restore AFTER gold_items was restored MUST NOT re-run
     * breakPreCleanupCyclesForShop(), preserving gold_items.in_transit_transfer_id and all transfer
     * relationships cleanly without repeating completed cleanup or table steps.
     */
    public function test_f_p5_02_restore_resume_after_gold_items_preserves_in_transit_transfer_and_never_repeats_cycle_breaking(): void
    {
        $shopA = $this->createRecoveryShopFixture('SHOP_TRN_A', 'Transfer Restore Shop A', hasBranches: true);
        $shopB = $this->createRecoveryShopFixture('SHOP_TRN_B', 'Transfer Restore Shop B', hasBranches: false);

        /** @var GoldItem $itemP1 */
        $itemP1 = $shopA['items']['P1'];

        // Dispatch an active inter-branch transfer on Shop A BEFORE backup so gold_items.in_transit_transfer_id is non-null.
        Sanctum::actingAs($shopA['owner']);
        $dispatchResponse = $this->withHeaders([
            'Idempotency-Key' => 'idem-trn-dispatch-1',
            'X-Branch-Id' => (string) $shopA['branch1']->id,
        ])->postJson('/api/v1/inventory/transfers', [
            'transfer_number' => 'TRN-F-P5-02-001',
            'to_branch_id' => (int) $shopA['branch2']->id,
            'item_ids' => [(int) $itemP1->id],
            'notes' => 'Pre-backup in-transit item',
        ])->assertCreated();

        $transferId = (int) $dispatchResponse->json('data.id');
        $this->assertGreaterThan(0, $transferId);

        $itemP1->refresh();
        $this->assertSame(GoldItemStatus::IN_TRANSIT, $itemP1->status);
        $this->assertSame($transferId, (int) $itemP1->in_transit_transfer_id);

        // Capture Shop A backup WITH active in-transit transfer & Shop B baseline fingerprint.
        $manifest = app(ShopBackupService::class)->createBackup((int) $shopA['shop']->id, 'snap_f_p5_02_in_transit');
        $shopBFingerprintBefore = $this->captureTenantStateDigest((int) $shopB['shop']->id)['sha256'];

        // Post-backup mutations on Shop A: accept transfer on Branch 2 + sell P2 on Branch 1.
        $this->withHeaders([
            'Idempotency-Key' => 'idem-trn-accept-post-backup',
            'X-Branch-Id' => (string) $shopA['branch2']->id,
        ])->postJson("/api/v1/inventory/transfers/{$transferId}/accept", [
            'receipt_number' => 'TR-POST-BACKUP-1',
            'item_ids' => [(int) $itemP1->id],
        ])->assertOk();

        Sanctum::actingAs($shopA['cashier']);
        $this->withHeaders([
            'Idempotency-Key' => 'idem-sale-p2-post-backup',
            'X-Branch-Id' => (string) $shopA['branch1']->id,
        ])->postJson('/api/v1/sales', [
            'item_codes' => ['P2'],
            'payment_method' => 'cash',
            'invoice_number' => 'INV-POST-TRN-1',
            'operation_number' => 'OP-POST-TRN-1',
        ])->assertCreated();

        // Confirm post-backup mutation cleared in_transit_transfer_id before restore.
        $itemP1->refresh();
        $this->assertSame(GoldItemStatus::AVAILABLE, $itemP1->status);
        $this->assertNull($itemP1->in_transit_transfer_id);

        /** @var ShopRestoreService $restoreService */
        $restoreService = app(ShopRestoreService::class);

        // Attempt 1: Simulate crash RIGHT AFTER `gold_items` is restored (before branch_transfer_items & finalize).
        try {
            $restoreService->restore(
                shopId: (int) $shopA['shop']->id,
                snapshotId: $manifest->snapshotId,
                confirmShopCode: (string) $shopA['shop']->code,
                restoreKey: 'f_p5_02_resume_key',
                stepHook: static function (string $phase, string $table): void {
                    if ($phase === 'after_restore_table' && $table === 'gold_items') {
                        throw new RuntimeException('Simulated crash immediately after gold_items table restore.');
                    }
                },
            );
            $this->fail('Expected simulated crash after gold_items restore.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('gold_items', $e->getMessage());
        }

        $failedRun = RecoveryRun::query()
            ->where('shop_id', $shopA['shop']->id)
            ->where('run_key', 'restore:f_p5_02_resume_key')
            ->firstOrFail();

        $this->assertSame(RecoveryRunStatus::FAILED, $failedRun->status);
        $this->assertSame(
            RecoveryStepStatus::COMPLETED,
            RecoveryRunStep::query()
                ->where('recovery_run_id', $failedRun->id)
                ->where('step_name', RecoveryStepName::RESTORE_CLEANUP->value)
                ->where('item_key', '__break_cycles__')
                ->firstOrFail()->status
        );
        $this->assertSame(
            RecoveryStepStatus::COMPLETED,
            RecoveryRunStep::query()
                ->where('recovery_run_id', $failedRun->id)
                ->where('step_name', RecoveryStepName::RESTORE_TABLE->value)
                ->where('item_key', 'gold_items')
                ->firstOrFail()->status
        );
        $this->assertNull(
            RecoveryRunStep::query()
                ->where('recovery_run_id', $failedRun->id)
                ->where('step_name', RecoveryStepName::RESTORE_TABLE->value)
                ->where('item_key', 'branch_transfer_items')
                ->first()
        );

        // Attempt 2: Resume and crash again right before finalize (verifies repeated resumes never wipe in_transit_transfer_id).
        try {
            $restoreService->restore(
                shopId: (int) $shopA['shop']->id,
                snapshotId: $manifest->snapshotId,
                confirmShopCode: (string) $shopA['shop']->code,
                restoreKey: 'f_p5_02_resume_key',
                stepHook: static function (string $phase, string $table): void {
                    if ($phase === 'before_finalize' && $table === '__step__') {
                        throw new RuntimeException('Simulated second crash right before finalize.');
                    }
                },
            );
            $this->fail('Expected simulated crash before finalize.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('before finalize', $e->getMessage());
        }

        // Attempt 3: Final resume completes cleanly.
        $resumedResult = $restoreService->restore(
            shopId: (int) $shopA['shop']->id,
            snapshotId: $manifest->snapshotId,
            confirmShopCode: (string) $shopA['shop']->code,
            restoreKey: 'f_p5_02_resume_key',
        );

        $this->assertFalse($resumedResult['replayed']);
        $this->assertTrue($resumedResult['resumed']);
        $this->assertSame(0, $resumedResult['tables_cleaned'], 'Resumed restore after Phase B began MUST NOT repeat Phase A cleanup.');

        // Verify gold_items.in_transit_transfer_id and all transfer references are 100% preserved!
        $restoredItem = GoldItem::query()->where('shop_id', $shopA['shop']->id)->where('code', 'P1')->firstOrFail();
        $restoredTransfer = BranchTransfer::query()->where('shop_id', $shopA['shop']->id)->findOrFail($transferId);
        $restoredTransferItem = BranchTransferItem::query()
            ->where('shop_id', $shopA['shop']->id)
            ->where('branch_transfer_id', $transferId)
            ->firstOrFail();

        $this->assertSame(GoldItemStatus::IN_TRANSIT, $restoredItem->status);
        $this->assertSame($transferId, (int) $restoredItem->in_transit_transfer_id);
        $this->assertNull($restoredItem->branch_id, 'In-transit gold items have branch_id = null until accepted.');
        $this->assertSame(BranchTransferStatus::IN_TRANSIT, $restoredTransfer->status);
        $this->assertSame((int) $restoredItem->id, (int) $restoredTransferItem->gold_item_id);
        $this->assertSame(0, Invoice::query()->where('shop_id', $shopA['shop']->id)->count());

        // Confirm cycle-breaking and gold_items restoration ran strictly ONCE (attempt_count === 1).
        $this->assertSame(
            1,
            (int) RecoveryRunStep::query()
                ->where('recovery_run_id', $failedRun->id)
                ->where('step_name', RecoveryStepName::RESTORE_CLEANUP->value)
                ->where('item_key', '__break_cycles__')
                ->firstOrFail()->attempt_count
        );
        $this->assertSame(
            1,
            (int) RecoveryRunStep::query()
                ->where('recovery_run_id', $failedRun->id)
                ->where('step_name', RecoveryStepName::RESTORE_TABLE->value)
                ->where('item_key', 'gold_items')
                ->firstOrFail()->attempt_count
        );

        // Verify the restored in-transit transfer still behaves properly end-to-end by accepting it on Branch 2!
        Sanctum::actingAs($shopA['owner']);
        $this->withHeaders([
            'Idempotency-Key' => 'idem-trn-accept-post-restore',
            'X-Branch-Id' => (string) $shopA['branch2']->id,
        ])->postJson("/api/v1/inventory/transfers/{$transferId}/accept", [
            'receipt_number' => 'TR-POST-RESTORE-OK',
            'item_ids' => [(int) $restoredItem->id],
        ])->assertOk();

        $restoredItem->refresh();
        $this->assertSame(GoldItemStatus::AVAILABLE, $restoredItem->status);
        $this->assertSame((int) $shopA['branch2']->id, (int) $restoredItem->branch_id);
        $this->assertNull($restoredItem->in_transit_transfer_id);

        // Shop B must remain bit-for-bit untouched.
        $this->assertSame($shopBFingerprintBefore, $this->captureTenantStateDigest((int) $shopB['shop']->id)['sha256']);
    }

    /**
     * F-P5-04: Active unexpired lease_token is strictly enforced across replayOperation() and replayDailyClosing(),
     * including right inside BusinessPeriodService::closePeriod() (beforeCloseGuard + afterCloseWithinTransaction).
     */
    public function test_f_p5_04_stale_and_expired_lease_tokens_are_rejected_across_replay_and_close_period(): void
    {
        $shopA = $this->createRecoveryShopFixture('SHOP_LS_A', 'Lease Fence Shop A', hasBranches: false);
        $shopId = (int) $shopA['shop']->id;

        $manifest = app(ShopBackupService::class)->createBackup($shopId, 'snap_f_p5_04_lease');

        Sanctum::actingAs($shopA['cashier']);
        $this->withHeaders(['Idempotency-Key' => 'idem-lease-op-1'])
            ->postJson('/api/v1/sales', [
                'item_codes' => ['P1'],
                'payment_method' => 'cash',
                'invoice_number' => 'INV-LEASE-1',
                'operation_number' => 'OP-LEASE-1',
            ])
            ->assertCreated();

        Sanctum::actingAs($shopA['owner']);
        $this->postJson('/api/v1/periods/close')->assertOk();

        // Restore Shop A back to pre-sale open Day 1 state.
        app(ShopRestoreService::class)->restore($shopId, $manifest->snapshotId, (string) $shopA['shop']->code);

        /** @var DurableOperationStore $store */
        $store = app(DurableOperationStore::class);
        $durableOps = $store->listOperationsForShop($shopId);
        $durableClosings = $store->listDailyClosingsForShop($shopId);
        $this->assertCount(1, $durableOps);
        $this->assertCount(1, $durableClosings);

        $operation = $durableOps[0]['record'];
        $closingRecord = $durableClosings[0]['record'];

        $validToken = (string) Str::uuid();
        $run = RecoveryRun::query()->create([
            'shop_id' => $shopId,
            'run_key' => 'f_p5_04_unit_fence_run',
            'backup_snapshot_id' => $manifest->snapshotId,
            'status' => RecoveryRunStatus::REPLAYING_OPS,
            'verdict' => RecoveryVerdict::PENDING,
            'lease_token' => $validToken,
            'leased_until' => now()->addSeconds(60),
            'checkpoint_json' => json_encode(['stage' => 'replaying_ops', 'id_map' => []], JSON_THROW_ON_ERROR),
            'triggered_by' => $shopA['owner']->id,
            'started_at' => now(),
        ]);

        /** @var DurableOperationReplayService $replayService */
        $replayService = app(DurableOperationReplayService::class);
        $idMap = new IdRemapRegistry;

        // 1. Stale lease_token rejected on replayOperation() with 409 RECOVERY_LEASE_LOST and ZERO mutations.
        try {
            $replayService->replayOperation($run, 'wrong-stale-token', $operation, $idMap, $shopA['owner']);
            $this->fail('Expected 409 RECOVERY_LEASE_LOST for stale lease token on replayOperation.');
        } catch (RecoveryException $e) {
            $this->assertSame('RECOVERY_LEASE_LOST', $e->errorCode);
            $this->assertSame(409, $e->statusCode);
        }
        $this->assertSame(0, Invoice::query()->where('shop_id', $shopId)->count());
        $this->assertSame(0, RecoveryRunStep::query()->where('recovery_run_id', $run->id)->count());

        // 2. Expired leased_until (with matching token!) rejected on replayOperation() with ZERO mutations.
        $run->update(['leased_until' => now()->subSeconds(5)]);
        try {
            $replayService->replayOperation($run->fresh(), $validToken, $operation, $idMap, $shopA['owner']);
            $this->fail('Expected 409 RECOVERY_LEASE_LOST for expired lease on replayOperation.');
        } catch (RecoveryException $e) {
            $this->assertSame('RECOVERY_LEASE_LOST', $e->errorCode);
            $this->assertSame(409, $e->statusCode);
        }
        $this->assertSame(0, Invoice::query()->where('shop_id', $shopId)->count());

        // 3. Renew valid lease -> replayOperation() succeeds cleanly and extends leased_until!
        $beforeRenew = now()->addSeconds(2);
        $run->update(['leased_until' => $beforeRenew]);
        config(['recovery.lease_seconds' => 45]);

        $replayed = $replayService->replayOperation($run->fresh(), $validToken, $operation, $idMap, $shopA['owner']);
        $this->assertSame('replayed', $replayed['action']);
        $this->assertSame(1, Invoice::query()->where('shop_id', $shopId)->count());
        $this->assertTrue($run->fresh()->leased_until->gt($beforeRenew), 'Successful replay checkpoint must renew leased_until.');

        // 4. Stale token rejected on replayDailyClosing() with ZERO mutations.
        $run->update(['status' => RecoveryRunStatus::CLOSING_PERIOD]);
        try {
            $replayService->replayDailyClosing($run->fresh(), 'wrong-stale-token', $closingRecord, $idMap, false, $shopA['owner']);
            $this->fail('Expected 409 RECOVERY_LEASE_LOST for stale token on replayDailyClosing.');
        } catch (RecoveryException $e) {
            $this->assertSame('RECOVERY_LEASE_LOST', $e->errorCode);
            $this->assertSame(409, $e->statusCode);
        }
        $this->assertSame(0, DailyClosing::query()->where('shop_id', $shopId)->count());
        $this->assertSame(BusinessPeriodStatus::OPEN, BusinessPeriod::query()->where('shop_id', $shopId)->where('period_number', 1)->firstOrFail()->status);

        // 5. Expired leased_until rejected on replayDailyClosing() pre-flight with ZERO mutations.
        $run->update(['leased_until' => now()->subSeconds(5)]);
        try {
            $replayService->replayDailyClosing($run->fresh(), $validToken, $closingRecord, $idMap, false, $shopA['owner']);
            $this->fail('Expected 409 RECOVERY_LEASE_LOST for expired lease on replayDailyClosing.');
        } catch (RecoveryException $e) {
            $this->assertSame('RECOVERY_LEASE_LOST', $e->errorCode);
            $this->assertSame(409, $e->statusCode);
        }
        $this->assertSame(0, DailyClosing::query()->where('shop_id', $shopId)->count());

        // 6. Lease expires AFTER read-only parity check and RIGHT BEFORE BusinessPeriodService::closePeriod()!
        // Proves beforeCloseGuard inside closePeriod()'s DB::transaction strictly fences out the stale worker.
        $run->update(['leased_until' => now()->addSeconds(30)]);
        try {
            $replayService->replayDailyClosing(
                run: $run->fresh(),
                leaseToken: $validToken,
                closingRecord: $closingRecord,
                idMap: $idMap,
                hasBlockingDiscrepancies: false,
                recoveryActor: $shopA['owner'],
                beforeClosePeriodHook: static function (RecoveryRun $activeRun): void {
                    RecoveryRun::query()->whereKey($activeRun->id)->update([
                        'leased_until' => now()->subSeconds(2),
                    ]);
                },
            );
            $this->fail('Expected 409 RECOVERY_LEASE_LOST inside closePeriod() beforeCloseGuard when lease expired mid-flight.');
        } catch (RecoveryException $e) {
            $this->assertSame('RECOVERY_LEASE_LOST', $e->errorCode);
            $this->assertSame(409, $e->statusCode);
        }

        // ZERO side effects from fenced closePeriod() attempt!
        $this->assertSame(0, DailyClosing::query()->where('shop_id', $shopId)->count());
        $this->assertSame(BusinessPeriodStatus::OPEN, BusinessPeriod::query()->where('shop_id', $shopId)->where('period_number', 1)->firstOrFail()->status);
        $this->assertSame(0, RecoveryDiscrepancy::query()->where('recovery_run_id', $run->id)->count());
        $this->assertNull(
            RecoveryRunStep::query()
                ->where('recovery_run_id', $run->id)
                ->where('step_name', RecoveryStepName::CLOSE_PERIOD->value)
                ->first()
        );
        $this->assertSame(0, AuditLog::query()->where('shop_id', $shopId)->where('action', 'recovery.period.closed')->count());

        // 7. Renew valid lease -> replayDailyClosing() commits closePeriod + CLOSE_PERIOD step + audit log atomically!
        RecoveryRun::query()->whereKey($run->id)->update(['leased_until' => now()->addSeconds(30)]);
        $closeResult = $replayService->replayDailyClosing($run->fresh(), $validToken, $closingRecord, $idMap, false, $shopA['owner']);

        $this->assertSame('closed', $closeResult['action']);
        $this->assertSame(1, DailyClosing::query()->where('shop_id', $shopId)->count());
        $this->assertSame(BusinessPeriodStatus::CLOSED, BusinessPeriod::query()->where('shop_id', $shopId)->where('period_number', 1)->firstOrFail()->status);
        $this->assertSame(
            RecoveryStepStatus::COMPLETED,
            RecoveryRunStep::query()
                ->where('recovery_run_id', $run->id)
                ->where('step_name', RecoveryStepName::CLOSE_PERIOD->value)
                ->where('item_key', 'period:1')
                ->firstOrFail()->status
        );
        $this->assertSame(1, AuditLog::query()->where('shop_id', $shopId)->where('action', 'recovery.period.closed')->count());
    }

    /**
     * F-P5-05: Strict path traversal, nested traversal, URL-encoded traversal, non-existent root safety,
     * symlink/Windows NTFS junction containment, and zero absolute path disclosure in API/domain errors.
     */
    public function test_f_p5_05_path_traversal_encoded_traversal_nonexistent_dirs_and_symlink_junction_escapes_blocked(): void
    {
        $platformAdmin = $this->createPlatformAdminUser();
        $shopA = $this->createRecoveryShopFixture('SHOP_PATH_A', 'Path Guard Shop A', hasBranches: false);
        $shopId = (int) $shopA['shop']->id;

        $maliciousIds = [
            '.',
            '..',
            '../escape',
            'a/../b',
            '..\\escape',
            'nested/dir',
            'nested\\dir',
            '%2e%2e',
            '%2e%2e%2fescape',
            '.hidden',
            '-leading-dash',
            'trailing-dot.',
            'CON',
            "null\0byte",
        ];

        /** @var ShopBackupService $backupService */
        $backupService = app(ShopBackupService::class);
        /** @var DurableStoreMaintenanceService $maintenanceService */
        $maintenanceService = app(DurableStoreMaintenanceService::class);

        foreach ($maliciousIds as $badId) {
            // 1. HTTP CreateShopBackupRequest rejects with 422 and NEVER leaks absolute paths.
            Sanctum::actingAs($platformAdmin);
            $backupHttp = $this->postJson("/api/v1/admin/shops/{$shopId}/recovery/backups", [
                'snapshot_id' => $badId,
            ]);
            $backupHttp->assertStatus(422);
            $this->assertNoFilesystemPathExposed((string) $backupHttp->getContent());

            // 2. HTTP RunRecoveryRequest rejects backup_snapshot_id with 422 and NEVER leaks absolute paths.
            Sanctum::actingAs($shopA['owner']);
            $runHttp = $this->postJson('/api/v1/recovery/runs', [
                'backup_snapshot_id' => $badId,
                'run_key' => 'bad_snap_test_'.Str::lower(Str::random(6)),
            ]);
            $runHttp->assertStatus(422);
            $this->assertNoFilesystemPathExposed((string) $runHttp->getContent());

            // 3. Direct service calls reject with 422 INVALID_BACKUP_IDENTIFIER and zero paths.
            try {
                $backupService->createBackup($shopId, $badId);
                $this->fail("Expected createBackup() to reject unsafe identifier: {$badId}");
            } catch (RecoveryException $e) {
                $this->assertSame('INVALID_BACKUP_IDENTIFIER', $e->errorCode);
                $this->assertSame(422, $e->statusCode);
                $this->assertNoFilesystemPathExposed($e->getMessage());
            }

            try {
                $backupService->loadVerifiedSnapshot($shopId, $badId);
                $this->fail("Expected loadVerifiedSnapshot() to reject unsafe identifier: {$badId}");
            } catch (RecoveryException $e) {
                $this->assertSame('INVALID_BACKUP_IDENTIFIER', $e->errorCode);
                $this->assertSame(422, $e->statusCode);
                $this->assertNoFilesystemPathExposed($e->getMessage());
            }

            try {
                $maintenanceService->backup($badId);
                $this->fail("Expected DurableStoreMaintenanceService::backup() to reject unsafe identifier: {$badId}");
            } catch (RecoveryException $e) {
                $this->assertSame('INVALID_BACKUP_IDENTIFIER', $e->errorCode);
                $this->assertSame(422, $e->statusCode);
                $this->assertNoFilesystemPathExposed($e->getMessage());
            }
        }

        // 4. Non-existent root/subdirectories must be handled safely on read without creating directories on disk.
        $nonExistentRoot = $this->recoveryTestTmpDir.DIRECTORY_SEPARATOR.'does_not_exist_root';
        config(['recovery.backups.path' => $nonExistentRoot]);

        try {
            $backupService->loadVerifiedSnapshot($shopId, 'valid_missing_snap');
            $this->fail('Expected 404 BACKUP_SNAPSHOT_NOT_FOUND for missing snapshot.');
        } catch (RecoveryException $e) {
            $this->assertSame('BACKUP_SNAPSHOT_NOT_FOUND', $e->errorCode);
            $this->assertSame(404, $e->statusCode);
            $this->assertNoFilesystemPathExposed($e->getMessage());
        }
        $this->assertFalse(is_dir($nonExistentRoot), 'Read operation MUST NOT create non-existent backup root directory.');

        $this->assertSame([], $backupService->listBackupsForShop($shopId));
        $this->assertFalse(is_dir($nonExistentRoot), 'listBackupsForShop MUST NOT create non-existent backup root directory.');

        $missingCheck = $maintenanceService->verifyBackup($nonExistentRoot.DIRECTORY_SEPARATOR.'durable-store'.DIRECTORY_SEPARATOR.'missing_id');
        $this->assertFalse($missingCheck['valid']);
        $this->assertSame('missing_files', $missingCheck['integrity_check']);
        $this->assertFalse(is_dir($nonExistentRoot), 'verifyBackup MUST NOT create non-existent backup root directory.');

        // Restore valid configured root and verify traversal / outside-root attempts in verifyBackup().
        config(['recovery.backups.path' => $this->backupsRootPath]);

        $outsideDir = $this->recoveryTestTmpDir.DIRECTORY_SEPARATOR.'outside_secret_dir';
        mkdir($outsideDir, 0775, true);
        file_put_contents($outsideDir.DIRECTORY_SEPARATOR.'manifest.json', json_encode(['shop_id' => $shopId, 'sha256' => 'deadbeef']));
        file_put_contents($outsideDir.DIRECTORY_SEPARATOR.'snapshot.json', json_encode(['shop' => ['id' => $shopId]]));
        file_put_contents($outsideDir.DIRECTORY_SEPARATOR.'durable_operations.sqlite', 'not-a-valid-backup');

        foreach ([
            $outsideDir,
            $this->backupsRootPath.DIRECTORY_SEPARATOR.'durable-store'.DIRECTORY_SEPARATOR.'..'.DIRECTORY_SEPARATOR.'..'.DIRECTORY_SEPARATOR.'outside_secret_dir',
            'durable-store/../../outside_secret_dir',
            'durable-store/%2e%2e/%2e%2e/outside_secret_dir',
        ] as $traversalDir) {
            try {
                $maintenanceService->verifyBackup($traversalDir);
                $this->fail("Expected verifyBackup() to reject traversal/outside path: {$traversalDir}");
            } catch (RecoveryException $e) {
                $this->assertSame('INVALID_BACKUP_PATH', $e->errorCode);
                $this->assertSame(422, $e->statusCode);
                $this->assertNoFilesystemPathExposed($e->getMessage());
            }
        }

        // 5. Real OS symlink / Windows NTFS directory junction escape inside configured root MUST be rejected!
        $shopBackupsDir = $this->backupsRootPath.DIRECTORY_SEPARATOR.'shop_'.$shopId;
        $durableBackupsDir = $this->backupsRootPath.DIRECTORY_SEPARATOR.'durable-store';
        mkdir($shopBackupsDir, 0775, true);
        mkdir($durableBackupsDir, 0775, true);

        $shopEscapeLink = $shopBackupsDir.DIRECTORY_SEPARATOR.'escaped_snap';
        $durableEscapeLink = $durableBackupsDir.DIRECTORY_SEPARATOR.'escaped_durable';

        $this->createDirectoryLink($outsideDir, $shopEscapeLink);
        $this->createDirectoryLink($outsideDir, $durableEscapeLink);

        try {
            // ShopBackupService::loadVerifiedSnapshot() MUST reject symlink/junction escape.
            try {
                $backupService->loadVerifiedSnapshot($shopId, 'escaped_snap');
                $this->fail('Expected loadVerifiedSnapshot() to reject symlink/junction escaping root.');
            } catch (RecoveryException $e) {
                $this->assertSame('INVALID_BACKUP_PATH', $e->errorCode);
                $this->assertSame(422, $e->statusCode);
                $this->assertNoFilesystemPathExposed($e->getMessage());
            }

            // ShopBackupService::createBackup() MUST reject symlink/junction escape without writing outside root.
            $outsideManifestBefore = (string) file_get_contents($outsideDir.DIRECTORY_SEPARATOR.'manifest.json');
            try {
                $backupService->createBackup($shopId, 'escaped_snap');
                $this->fail('Expected createBackup() to reject symlink/junction escaping root.');
            } catch (RecoveryException $e) {
                $this->assertSame('INVALID_BACKUP_PATH', $e->errorCode);
                $this->assertSame(422, $e->statusCode);
                $this->assertNoFilesystemPathExposed($e->getMessage());
            }
            $this->assertSame($outsideManifestBefore, (string) file_get_contents($outsideDir.DIRECTORY_SEPARATOR.'manifest.json'));

            // ShopBackupService::listBackupsForShop() MUST ignore symlink/junction escape entries cleanly.
            $this->assertSame([], $backupService->listBackupsForShop($shopId));

            // DurableStoreMaintenanceService::backup() MUST reject symlink/junction escape without overwriting outside files.
            $outsideSqliteBefore = (string) file_get_contents($outsideDir.DIRECTORY_SEPARATOR.'durable_operations.sqlite');
            try {
                $maintenanceService->backup('escaped_durable');
                $this->fail('Expected DurableStoreMaintenanceService::backup() to reject symlink/junction escaping root.');
            } catch (RecoveryException $e) {
                $this->assertSame('INVALID_BACKUP_PATH', $e->errorCode);
                $this->assertSame(422, $e->statusCode);
                $this->assertNoFilesystemPathExposed($e->getMessage());
            }
            $this->assertSame($outsideSqliteBefore, (string) file_get_contents($outsideDir.DIRECTORY_SEPARATOR.'durable_operations.sqlite'));

            // DurableStoreMaintenanceService::verifyBackup() MUST reject symlink/junction escape.
            try {
                $maintenanceService->verifyBackup($durableEscapeLink);
                $this->fail('Expected verifyBackup() to reject symlink/junction escaping root.');
            } catch (RecoveryException $e) {
                $this->assertSame('INVALID_BACKUP_PATH', $e->errorCode);
                $this->assertSame(422, $e->statusCode);
                $this->assertNoFilesystemPathExposed($e->getMessage());
            }
        } finally {
            $this->removeDirectoryLink($shopEscapeLink);
            $this->removeDirectoryLink($durableEscapeLink);
        }
    }

    /**
     * F-P5-06: Offline sync operation replay uses strictly real sync_operations & pos_devices columns,
     * achieves full semantic round-trip parity (including result_payload, posted_business_period_id,
     * resolution metadata, clearing stale processing_lease_token on existing rows, and PosDevice.last_synced_at),
     * and stays 100% idempotent when replayed multiple times.
     */
    public function test_f_p5_06_sync_operation_replay_schema_parity_existing_processing_cleanup_and_idempotency(): void
    {
        $this->freezeRecoveryClock('2026-12-08 12:00:00', 'Africa/Cairo');
        $shopA = $this->createRecoveryShopFixture('SHOP_SYN_A', 'Sync Replay Shop A', hasBranches: true, businessDate: '2026-12-08');
        $shopId = (int) $shopA['shop']->id;
        $branchId = (int) $shopA['branch1']->id;

        // Register a POS device on Branch 1 BEFORE backup.
        Sanctum::actingAs($shopA['owner']);
        $deviceResp = $this->withHeaders(['X-Branch-Id' => (string) $branchId])
            ->postJson('/api/v1/sync/devices', [
                'device_code' => 'POS-F-P5-06-01',
                'name' => 'Branch 1 Counter POS',
            ])
            ->assertCreated();
        $deviceId = (int) $deviceResp->json('data.id');

        // Create a second active replacement treasury for Branch 1? Wait: Branch 1 can only have 1 active treasury,
        // so we'll take the backup now, submit seq=1 (standard offline sync), then retire Branch 1 treasury,
        // submit seq=2 (blocked awaiting_resolution), create a replacement Branch 1 treasury? Actually, if the
        // replacement treasury isn't in the pre-sales backup, wait: if we create an inactive spare treasury OR test
        // a shop-level central treasury (branch_id=null) already present BEFORE backup, BOTH treasuries exist in backup!
        $centralTreasury = Treasury::query()->create([
            'shop_id' => $shopId,
            'branch_id' => null,
            'code' => 'TRS-CENTRAL-BACKUP',
            'name' => 'Central Reserve Treasury',
            'currency_code' => 'EGP',
            'balance_piasters' => 0,
            'is_active' => true,
        ]);

        // Capture pre-sales backup snapshot (includes PosDevice + Branch 1 Treasury + Central Treasury + P1 + P2).
        $manifest = app(ShopBackupService::class)->createBackup($shopId, 'snap_f_p5_06_sync');

        // Offline Sync Sale #1 (standard inline succeeded sync operation on seq=1).
        Sanctum::actingAs($shopA['cashier']);
        $sync1Payload = [
            'device_code' => 'POS-F-P5-06-01',
            'sequence_number' => 1,
            'operation_type' => 'sale',
            'client_operation_id' => 'cli-f-p5-06-seq-1',
            'client_created_at' => '2026-12-08T10:15:00+02:00',
            'payload' => [
                'item_codes' => ['P1'],
                'payment_method' => 'cash',
                'invoice_number' => 'INV-F-P5-06-1',
                'operation_number' => 'OP-F-P5-06-1',
            ],
        ];
        $sync1Resp = $this->withHeaders(['X-Branch-Id' => (string) $branchId])
            ->postJson('/api/v1/sync/operations', $sync1Payload)
            ->assertSuccessful();
        $this->assertSame('succeeded', $sync1Resp->json('data.status'));

        // Retire (soft-delete) Branch 1 primary treasury so Offline Sync Sale #2 hits treasury_retired -> resolve via central treasury!
        /** @var Treasury $branch1Treasury */
        $branch1Treasury = $shopA['treasury'];
        $branch1Treasury->delete();

        $sync2Payload = [
            'device_code' => 'POS-F-P5-06-01',
            'sequence_number' => 2,
            'operation_type' => 'sale',
            'client_operation_id' => 'cli-f-p5-06-seq-2',
            'client_created_at' => '2026-12-08T10:25:00+02:00',
            'payload' => [
                'item_codes' => ['P2'],
                'payment_method' => 'cash',
                'invoice_number' => 'INV-F-P5-06-2',
                'operation_number' => 'OP-F-P5-06-2',
            ],
        ];
        $sync2Resp = $this->withHeaders(['X-Branch-Id' => (string) $branchId])
            ->postJson('/api/v1/sync/operations', $sync2Payload)
            ->assertSuccessful();
        $this->assertSame('awaiting_resolution', $sync2Resp->json('data.status'));
        $this->assertSame('treasury_retired', $sync2Resp->json('data.resolution_type'));
        $sync2Id = (int) $sync2Resp->json('data.id');

        Sanctum::actingAs($shopA['owner']);
        $this->withHeaders([
            'Idempotency-Key' => 'idem-f-p5-06-resolve-treasury',
            'X-Branch-Id' => (string) $branchId,
        ])
            ->postJson("/api/v1/sync/operations/{$sync2Id}/resolve-treasury", [
                'action' => 'post_with_treasury',
                'target_treasury_id' => (int) $centralTreasury->id,
                'reason' => 'Primary branch treasury retired; posting offline sale to central reserve treasury.',
            ])
            ->assertOk();

        // Deliver receipts before disaster so external receipt service has both receipts.
        app(ReceiptDeliveryWorkerService::class)->processBatch(shopId: $shopId, maxJobs: 10);

        // Capture original SyncOperation rows and PosDevice state BEFORE disaster.
        $origSync1 = SyncOperation::query()->where('shop_id', $shopId)->where('sequence_number', 1)->firstOrFail();
        $origSync2 = SyncOperation::query()->where('shop_id', $shopId)->where('sequence_number', 2)->firstOrFail();
        $origDevice = PosDevice::query()->findOrFail($deviceId);

        $this->assertSame(SyncOperationStatus::SUCCEEDED, $origSync1->status);
        $this->assertSame(SyncOperationStatus::SUCCEEDED, $origSync2->status);
        $this->assertSame(2, (int) $origDevice->last_processed_sequence);
        $this->assertNotNull($origDevice->last_synced_at);

        // Disaster: Restore Shop A to pre-sales backup (wipes invoices & sync_operations, resets device cursor to 0).
        app(ShopRestoreService::class)->restore($shopId, $manifest->snapshotId, (string) $shopA['shop']->code);
        $this->assertSame(0, Invoice::query()->where('shop_id', $shopId)->count());
        $this->assertSame(0, SyncOperation::query()->where('shop_id', $shopId)->count());
        $this->assertSame(0, (int) PosDevice::query()->findOrFail($deviceId)->last_processed_sequence);

        // Seed a stale PROCESSING row for seq=1 to explicitly exercise BOTH update (existingSync !== null)
        // and create (existingSync === null for seq=2) branches of restoreSyncOperation()!
        SyncOperation::query()->create([
            'shop_id' => $shopId,
            'branch_id' => $branchId,
            'device_id' => $deviceId,
            'submitted_by_user_id' => (int) $shopA['cashier']->id,
            'sequence_number' => 1,
            'operation_type' => 'sale',
            'client_operation_id' => $origSync1->client_operation_id,
            'client_created_at' => $origSync1->client_created_at,
            'intended_business_date' => $origSync1->intended_business_date,
            'received_at' => $origSync1->received_at,
            'payload_json' => $origSync1->payload_json,
            'payload_hash' => $origSync1->payload_hash,
            'status' => SyncOperationStatus::PROCESSING,
            'processing_lease_token' => 'stale-crash-lease-token',
            'processing_started_at' => now()->subMinutes(5),
            'next_retry_at' => now()->addMinutes(1),
            'attempt_count' => 1,
            'error_code' => 'TRANSIENT_FAILURE',
            'error_message' => 'Simulated interrupted processing state',
        ]);

        // Execute Recovery Run #1!
        /** @var ShopRecoveryService $recoveryService */
        $recoveryService = app(ShopRecoveryService::class);
        $run1 = $recoveryService->execute(
            shopId: $shopId,
            backupSnapshotId: $manifest->snapshotId,
            runKey: 'f_p5_06_recovery_1',
            actor: $shopA['owner'],
        );

        $this->assertSame(RecoveryRunStatus::COMPLETED, $run1->status);
        $this->assertSame(RecoveryVerdict::MATCHED, $run1->verdict);

        // Verify recovered SyncOperation #1 (updated from stale PROCESSING row) & #2 (created fresh) schema parity!
        $recSync1 = SyncOperation::query()->where('shop_id', $shopId)->where('sequence_number', 1)->firstOrFail();
        $recSync2 = SyncOperation::query()->where('shop_id', $shopId)->where('sequence_number', 2)->firstOrFail();
        $recInv1 = Invoice::query()->where('shop_id', $shopId)->where('operation_number', 'OP-F-P5-06-1')->with('receiptDelivery')->firstOrFail();
        $recInv2 = Invoice::query()->where('shop_id', $shopId)->where('operation_number', 'OP-F-P5-06-2')->with('receiptDelivery')->firstOrFail();
        $recDevice = PosDevice::query()->findOrFail($deviceId);

        foreach ([[$origSync1, $recSync1, $recInv1], [$origSync2, $recSync2, $recInv2]] as [$orig, $rec, $inv]) {
            $this->assertSame(SyncOperationStatus::SUCCEEDED, $rec->status);
            $this->assertNull($rec->processing_lease_token, 'processing_lease_token MUST be cleared.');
            $this->assertNull($rec->processing_started_at, 'processing_started_at MUST be cleared.');
            $this->assertNull($rec->next_retry_at);
            $this->assertNull($rec->error_code);
            $this->assertNull($rec->error_message);
            $this->assertSame((int) $inv->id, (int) $rec->result_invoice_id);
            $this->assertSame((int) $inv->business_period_id, (int) $rec->posted_business_period_id);
            $this->assertSame((string) $orig->payload_hash, (string) $rec->payload_hash);
            $this->assertSame((string) $orig->payload_json, (string) $rec->payload_json);
            $this->assertSame($orig->client_operation_id, $rec->client_operation_id);
            $this->assertSame($orig->intended_business_date->toDateString(), $rec->intended_business_date->toDateString());
            $this->assertNotNull($rec->processed_at);

            $decodedResult = $rec->decodedResultPayload();
            $this->assertIsArray($decodedResult);
            $expectedBase = SyncOperationExecutor::buildSucceededResultPayload($inv);
            foreach (['invoice_id', 'invoice_uuid', 'invoice_number', 'operation_number', 'business_period_id', 'treasury_id', 'total_piasters', 'total_weight_mg', 'currency_code'] as $key) {
                $this->assertSame($expectedBase[$key], $decodedResult[$key], "Mismatch in result_payload.{$key}");
            }
        }

        // Verify resolution metadata preserved on SyncOperation #2!
        $this->assertSame(SyncResolutionType::TREASURY_RETIRED, $recSync2->resolution_type);
        $this->assertSame((int) $branch1Treasury->id, (int) $recSync2->blocked_treasury_id);
        $this->assertSame((int) $centralTreasury->id, (int) $recSync2->selected_treasury_id);
        $this->assertSame('post_with_treasury', $recSync2->resolution_action);
        $this->assertSame((int) $shopA['owner']->id, (int) $recSync2->resolved_by_user_id);
        $this->assertNotNull($recSync2->resolved_at);
        $this->assertTrue((bool) ($recSync2->decodedResultPayload()['treasury_override'] ?? false));
        $this->assertSame((int) $centralTreasury->id, (int) ($recSync2->decodedResultPayload()['selected_treasury_id'] ?? 0));

        // Verify PosDevice cursor & last_synced_at restored cleanly!
        $this->assertSame(2, (int) $recDevice->last_processed_sequence);
        $this->assertNotNull($recDevice->last_synced_at);

        // Verify API inspection and post-recovery cashier resend idempotency!
        Sanctum::actingAs($shopA['cashier']);
        $this->withHeaders(['X-Branch-Id' => (string) $branchId])
            ->getJson("/api/v1/sync/operations/{$recSync1->id}")
            ->assertOk()
            ->assertJsonPath('data.status', 'succeeded')
            ->assertJsonPath('data.result_invoice_id', (int) $recInv1->id)
            ->assertJsonPath('data.result_payload.invoice_number', 'INV-F-P5-06-1');

        $resend1 = $this->withHeaders(['X-Branch-Id' => (string) $branchId])
            ->postJson('/api/v1/sync/operations', $sync1Payload)
            ->assertOk();
        $this->assertTrue((bool) $resend1->json('data.replayed'));
        $this->assertSame((int) $recInv1->id, (int) $resend1->json('data.result_invoice_id'));

        $resend2 = $this->withHeaders(['X-Branch-Id' => (string) $branchId])
            ->postJson('/api/v1/sync/operations', $sync2Payload)
            ->assertOk();
        $this->assertTrue((bool) $resend2->json('data.replayed'));
        $this->assertSame((int) $recInv2->id, (int) $resend2->json('data.result_invoice_id'));

        // Execute Recovery Run #2 (replay twice!) -> MUST remain 100% idempotent with ZERO duplicate rows or side effects!
        $sync1SnapshotBeforeRun2 = $recSync1->fresh()->only([
            'id', 'status', 'result_invoice_id', 'posted_business_period_id', 'result_payload', 'payload_hash', 'attempt_count',
        ]);
        $sync2SnapshotBeforeRun2 = $recSync2->fresh()->only([
            'id', 'status', 'result_invoice_id', 'posted_business_period_id', 'result_payload', 'payload_hash', 'attempt_count',
            'resolution_type', 'blocked_treasury_id', 'selected_treasury_id', 'resolution_action',
        ]);

        $run2 = $recoveryService->execute(
            shopId: $shopId,
            backupSnapshotId: $manifest->snapshotId,
            runKey: 'f_p5_06_recovery_2',
            actor: $shopA['owner'],
        );

        $this->assertSame(RecoveryRunStatus::COMPLETED, $run2->status);
        $this->assertSame(RecoveryVerdict::MATCHED, $run2->verdict);
        $this->assertSame(2, SyncOperation::query()->where('shop_id', $shopId)->count());
        $this->assertSame(2, Invoice::query()->where('shop_id', $shopId)->count());
        $this->assertSame(2, TreasuryMovement::query()->where('shop_id', $shopId)->count());
        $this->assertSame(
            $sync1SnapshotBeforeRun2,
            $recSync1->fresh()->only(['id', 'status', 'result_invoice_id', 'posted_business_period_id', 'result_payload', 'payload_hash', 'attempt_count'])
        );
        $this->assertSame(
            $sync2SnapshotBeforeRun2,
            $recSync2->fresh()->only([
                'id', 'status', 'result_invoice_id', 'posted_business_period_id', 'result_payload', 'payload_hash', 'attempt_count',
                'resolution_type', 'blocked_treasury_id', 'selected_treasury_id', 'resolution_action',
            ])
        );

        $report = app(CrossSourceReconciler::class)->reconcile($shopId, persistDiscrepancies: false, recordAudit: false);
        $this->assertTrue($report->matched, $report->formatDiffReport());
    }

    private function assertNoFilesystemPathExposed(string $text): void
    {
        $this->assertStringNotContainsString($this->backupsRootPath, $text, 'Response/error must not expose backupsRootPath.');
        $this->assertStringNotContainsString($this->recoveryTestTmpDir, $text, 'Response/error must not expose temp directory path.');
        $this->assertStringNotContainsString(storage_path(), $text, 'Response/error must not expose storage_path().');
        $this->assertStringNotContainsString(base_path(), $text, 'Response/error must not expose base_path().');
        $this->assertDoesNotMatchRegularExpression('/[A-Za-z]:\\\\/', $text, 'Response/error must not expose Windows drive paths.');
    }

    /**
     * Create a real OS directory symlink (or Windows NTFS directory junction when symlink privileges are absent).
     */
    private function createDirectoryLink(string $target, string $link): void
    {
        if (@symlink($target, $link)) {
            return;
        }

        if (DIRECTORY_SEPARATOR === '\\') {
            $cmd = 'cmd /c mklink /J '.escapeshellarg($link).' '.escapeshellarg($target).' > NUL 2>&1';
            exec($cmd, $output, $exitCode);
            if ($exitCode === 0 && is_dir($link)) {
                return;
            }
        }

        $this->fail("Failed to create OS symlink or NTFS junction from {$link} -> {$target}");
    }

    private function removeDirectoryLink(string $link): void
    {
        if (! is_link($link) && ! file_exists($link)) {
            return;
        }

        if (DIRECTORY_SEPARATOR === '\\' && is_dir($link)) {
            @rmdir($link);

            return;
        }

        @unlink($link);
    }
}
