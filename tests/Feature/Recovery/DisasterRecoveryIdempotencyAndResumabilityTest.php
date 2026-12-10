<?php

namespace Tests\Feature\Recovery;

use App\Contracts\Receipts\ExternalReceiptClient;
use App\Contracts\Recovery\RecoveryExecutionHook;
use App\Enums\ReceiptDeliveryStatus;
use App\Enums\RecoveryRunStatus;
use App\Enums\RecoveryStepName;
use App\Enums\RecoveryStepStatus;
use App\Enums\RecoveryVerdict;
use App\Exceptions\RecoveryException;
use App\Models\BusinessPeriod;
use App\Models\Invoice;
use App\Models\PosDevice;
use App\Models\ReceiptDelivery;
use App\Models\RecoveryRun;
use App\Models\RecoveryRunStep;
use App\Models\SyncOperation;
use App\Models\TreasuryMovement;
use App\Services\Receipts\FakeExternalReceiptClient;
use App\Services\Receipts\ReceiptDeliveryWorkerService;
use App\Services\Recovery\ShopBackupService;
use App\Services\Recovery\ShopRecoveryService;
use App\Services\Recovery\ShopRestoreService;
use App\Services\Sync\SyncDeviceDrainService;
use App\Support\Recovery\DurableOperationRecord;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use RuntimeException;
use Tests\Support\CreatesRecoveryFixtures;
use Tests\Support\TruncatesDatabaseTables;
use Tests\TestCase;

class DisasterRecoveryIdempotencyAndResumabilityTest extends TestCase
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
     * T-REC-03a: Simulated crash strictly AFTER Sale #1 commits and BEFORE Sale #2 starts,
     * followed by clean resume producing strictly 2 invoices, 2 treasury movements, 1 receipt/sale, and closed period.
     */
    public function test_t_rec_03a_mid_run_crash_after_sale_1_resumes_cleanly_without_duplicates(): void
    {
        $fixture = $this->prepareRestoredShopAWithTwoSalesAndClosing();

        /** @var ShopRecoveryService $recoveryService */
        $recoveryService = app(ShopRecoveryService::class);
        /** @var FakeExternalReceiptClient $fakeExternal */
        $fakeExternal = app(ExternalReceiptClient::class);

        $crashHook = new class implements RecoveryExecutionHook
        {
            public function beforeReplayOperation(RecoveryRun $run, DurableOperationRecord $operation): void {}

            public function afterReplayOperation(RecoveryRun $run, DurableOperationRecord $operation): void
            {
                if ($operation->operationNumber === 'OP-501') {
                    throw new RuntimeException('Simulated process crash immediately after OP-501 commit.');
                }
            }

            public function afterReceiptReconciliationBeforePendingDelivery(RecoveryRun $run): void {}

            public function beforeClosePeriod(RecoveryRun $run, int $periodNumber): void {}
        };

        try {
            $recoveryService->execute(
                shopId: (int) $fixture['shop']->id,
                backupSnapshotId: $fixture['snapshot_id'],
                runKey: 'crash_after_sale_1',
                actor: $fixture['owner'],
                hook: $crashHook,
            );
            $this->fail('Expected simulated crash exception after OP-501.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('OP-501', $e->getMessage());
        }

        /** @var RecoveryRun $crashedRun */
        $crashedRun = RecoveryRun::query()->where('run_key', 'crash_after_sale_1')->firstOrFail();
        $this->assertSame(RecoveryRunStatus::FAILED, $crashedRun->status);
        $this->assertSame(RecoveryVerdict::UNVERIFIABLE, $crashedRun->verdict);
        $this->assertSame('RECOVERY_INTERRUPTED', $crashedRun->failure_code);

        // Exactly 1 sale committed before crash; step OP-501 completed, OP-502 not yet created.
        $this->assertSame(1, Invoice::query()->where('shop_id', $fixture['shop']->id)->count());
        $this->assertSame(1, TreasuryMovement::query()->where('shop_id', $fixture['shop']->id)->count());
        $this->assertSame(
            RecoveryStepStatus::COMPLETED,
            RecoveryRunStep::query()
                ->where('recovery_run_id', $crashedRun->id)
                ->where('step_name', RecoveryStepName::REPLAY_OP->value)
                ->where('item_key', 'OP-501')
                ->firstOrFail()
                ->status
        );
        $this->assertFalse(
            RecoveryRunStep::query()
                ->where('recovery_run_id', $crashedRun->id)
                ->where('step_name', RecoveryStepName::REPLAY_OP->value)
                ->where('item_key', 'OP-502')
                ->exists()
        );

        // Resume cleanly with no crash hook!
        $resumed = $recoveryService->resume($crashedRun, $fixture['owner']);

        $this->assertSame(RecoveryRunStatus::COMPLETED, $resumed->status);
        $this->assertSame(RecoveryVerdict::MATCHED, $resumed->verdict);
        $this->assertSame(2, Invoice::query()->where('shop_id', $fixture['shop']->id)->count());
        $this->assertSame(2, TreasuryMovement::query()->where('shop_id', $fixture['shop']->id)->count());
        $this->assertSame(1, $fakeExternal->findByIdempotencyKey((int) $fixture['shop']->id, $fixture['receipt_key_1'])->receivedCount);
        $this->assertSame(1, $fakeExternal->findByIdempotencyKey((int) $fixture['shop']->id, $fixture['receipt_key_2'])->receivedCount);
        $this->assertTrue(BusinessPeriod::query()->where('shop_id', $fixture['shop']->id)->where('period_number', 1)->firstOrFail()->isClosed());
    }

    /**
     * T-REC-03b: Simulated crash strictly AFTER Sale #1 external receipt reconciliation and BEFORE Sale #2 pending delivery.
     */
    public function test_t_rec_03b_crash_after_receipt_reconciliation_before_pending_delivery_resumes_cleanly(): void
    {
        $fixture = $this->prepareRestoredShopAWithTwoSalesAndClosing();

        /** @var ShopRecoveryService $recoveryService */
        $recoveryService = app(ShopRecoveryService::class);
        /** @var FakeExternalReceiptClient $fakeExternal */
        $fakeExternal = app(ExternalReceiptClient::class);

        $crashHook = new class implements RecoveryExecutionHook
        {
            public function beforeReplayOperation(RecoveryRun $run, DurableOperationRecord $operation): void {}

            public function afterReplayOperation(RecoveryRun $run, DurableOperationRecord $operation): void {}

            public function afterReceiptReconciliationBeforePendingDelivery(RecoveryRun $run): void
            {
                throw new RuntimeException('Simulated crash after Sale #1 receipt reconciliation before Sale #2 delivery.');
            }

            public function beforeClosePeriod(RecoveryRun $run, int $periodNumber): void {}
        };

        try {
            $recoveryService->execute(
                shopId: (int) $fixture['shop']->id,
                backupSnapshotId: $fixture['snapshot_id'],
                runKey: 'crash_between_receipts',
                actor: $fixture['owner'],
                hook: $crashHook,
            );
            $this->fail('Expected simulated crash between receipt reconciliation and pending delivery.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('receipt reconciliation', $e->getMessage());
        }

        /** @var RecoveryRun $crashedRun */
        $crashedRun = RecoveryRun::query()->where('run_key', 'crash_between_receipts')->firstOrFail();
        $this->assertSame(RecoveryRunStatus::FAILED, $crashedRun->status);

        // Sale #1 already reconciled externally (received_count=1); Sale #2 still pending & NOT yet sent!
        $this->assertSame(ReceiptDeliveryStatus::DELIVERED, ReceiptDelivery::query()->where('idempotency_key', $fixture['receipt_key_1'])->firstOrFail()->status);
        $this->assertSame(ReceiptDeliveryStatus::PENDING, ReceiptDelivery::query()->where('idempotency_key', $fixture['receipt_key_2'])->firstOrFail()->status);
        $this->assertNull($fakeExternal->findByIdempotencyKey((int) $fixture['shop']->id, $fixture['receipt_key_2']));

        // Resume finishes Sale #2 delivery once & closes Day 1 cleanly.
        $resumed = $recoveryService->resume($crashedRun, $fixture['owner']);
        $this->assertSame(RecoveryRunStatus::COMPLETED, $resumed->status);
        $this->assertSame(RecoveryVerdict::MATCHED, $resumed->verdict);
        $this->assertSame(1, $fakeExternal->findByIdempotencyKey((int) $fixture['shop']->id, $fixture['receipt_key_1'])->receivedCount);
        $this->assertSame(1, $fakeExternal->findByIdempotencyKey((int) $fixture['shop']->id, $fixture['receipt_key_2'])->receivedCount);
        $this->assertSame(2, Invoice::query()->where('shop_id', $fixture['shop']->id)->count());
    }

    /**
     * T-REC-03c: Active unexpired lease blocks concurrent resume (409 RECOVERY_ALREADY_IN_PROGRESS),
     * while an expired lease (simulating SIGKILL zombie worker) is cleanly taken over and completed.
     */
    public function test_t_rec_03c_active_lease_blocks_takeover_and_expired_lease_resumes_cleanly(): void
    {
        $this->freezeRecoveryClock('2026-12-15 12:00:00', 'Africa/Cairo');
        $fixture = $this->prepareRestoredShopAWithTwoSalesAndClosing();

        /** @var ShopRecoveryService $recoveryService */
        $recoveryService = app(ShopRecoveryService::class);

        // Simulate a zombie worker stuck in REPLAYING_OPS with an active unexpired lease.
        $zombieRun = RecoveryRun::query()->create([
            'shop_id' => $fixture['shop']->id,
            'run_key' => 'zombie_sigkill_run',
            'backup_snapshot_id' => $fixture['snapshot_id'],
            'status' => RecoveryRunStatus::REPLAYING_OPS,
            'verdict' => RecoveryVerdict::PENDING,
            'lease_token' => '00000000-0000-4000-8000-000000000001',
            'leased_until' => now()->addMinutes(5),
            'checkpoint_json' => json_encode(['stage' => 'replaying_ops', 'id_map' => []], JSON_THROW_ON_ERROR),
            'triggered_by' => $fixture['owner']->id,
            'started_at' => now()->subMinute(),
        ]);

        // Unexpired lease MUST block resume with 409 RECOVERY_ALREADY_IN_PROGRESS!
        try {
            $recoveryService->resume($zombieRun, $fixture['owner']);
            $this->fail('Expected 409 RECOVERY_ALREADY_IN_PROGRESS on active unexpired lease.');
        } catch (RecoveryException $e) {
            $this->assertSame('RECOVERY_ALREADY_IN_PROGRESS', $e->errorCode);
            $this->assertSame(409, $e->statusCode);
        }

        // Expire the lease (simulating TTL expiry after hard SIGKILL) -> resume takes over cleanly!
        DB::table('recovery_runs')->where('id', $zombieRun->id)->update([
            'leased_until' => now()->subSeconds(5),
        ]);

        $recovered = $recoveryService->resume($zombieRun->fresh(), $fixture['owner']);
        $this->assertSame(RecoveryRunStatus::COMPLETED, $recovered->status);
        $this->assertSame(RecoveryVerdict::MATCHED, $recovered->verdict);
        $this->assertSame(2, Invoice::query()->where('shop_id', $fixture['shop']->id)->count());
    }

    /**
     * T-REC-02: Post-recovery cashier resend parity (online HTTP + altered-payload 409 IDEMPOTENCY_CONFLICT
     * + duplicate operation_number 409 OPERATION_NUMBER_ALREADY_EXISTS + offline-sync device resend).
     */
    public function test_t_rec_02_post_recovery_online_and_offline_cashier_resends_prevent_duplicates(): void
    {
        $this->freezeRecoveryClock('2026-12-15 11:45:00', 'Africa/Cairo');
        $shopA = $this->createRecoveryShopFixture('SHOP_R2', 'Shop Resend Test', hasBranches: true);
        $this->assertSame('2026-12-15', $shopA['business_date']);

        // Register POS device for offline sync sale BEFORE backup so device survives restore.
        Sanctum::actingAs($shopA['owner']);
        $deviceRes = $this->postJson('/api/v1/sync/devices', [
            'device_code' => 'POS-REC-01',
            'name' => 'Recovery POS Terminal',
        ], ['X-Branch-Id' => (string) $shopA['branch1']->id])->assertCreated();
        $deviceId = (int) $deviceRes->json('data.id');

        /** @var ShopBackupService $backupService */
        $backupService = app(ShopBackupService::class);
        $manifest = $backupService->createBackup((int) $shopA['shop']->id, 'snap_r2_pre');

        // Sale #1 via Online HTTP POST /v1/sales
        Sanctum::actingAs($shopA['cashier']);
        $onlinePayload = [
            'item_codes' => ['P1'],
            'payment_method' => 'cash',
            'invoice_number' => 'INV-R2-1',
            'operation_number' => 'OP-R2-1',
        ];
        $onlineRes = $this->postJson('/api/v1/sales', $onlinePayload, [
            'Idempotency-Key' => 'idem-r2-online-1',
            'X-Branch-Id' => (string) $shopA['branch1']->id,
        ])->assertCreated();
        $origOnlineId = (int) $onlineRes->json('data.id');

        // Sale #2 via Phase 4 Offline Sync
        $syncPayload = [
            'device_id' => $deviceId,
            'sequence_number' => 1,
            'operation_type' => 'sale',
            'client_operation_id' => 'client-r2-sync-1',
            'client_created_at' => $this->sameBusinessDayClientTimestamp($shopA, minusSeconds: 60),
            'payload' => [
                'item_codes' => ['P2'],
                'payment_method' => 'cash',
                'invoice_number' => 'INV-R2-2',
                'operation_number' => 'OP-R2-2',
            ],
        ];
        $initialSync = $this->postJson('/api/v1/sync/operations', $syncPayload, ['X-Branch-Id' => (string) $shopA['branch1']->id])
            ->assertOk();
        $this->assertSame('succeeded', $initialSync->json('data.status'));
        $this->assertSame('2026-12-15', $initialSync->json('data.intended_business_date'));
        app(SyncDeviceDrainService::class)->drainPendingDevices(shopId: (int) $shopA['shop']->id, maxOperationsTotal: 10);
        app(ReceiptDeliveryWorkerService::class)->processBatch(shopId: (int) $shopA['shop']->id, maxJobs: 10);

        // Restore Shop A & recover.
        app(ShopRestoreService::class)->restore((int) $shopA['shop']->id, $manifest->snapshotId, (string) $shopA['shop']->code);
        $run = app(ShopRecoveryService::class)->execute((int) $shopA['shop']->id, $manifest->snapshotId, 'rec_r2', $shopA['owner']);
        $this->assertSame(RecoveryRunStatus::COMPLETED, $run->status);
        $this->assertSame(RecoveryVerdict::MATCHED, $run->verdict);

        // 1. Exact online resend -> X-Idempotency-Replayed: true, exact invoice returned, zero duplicates.
        Sanctum::actingAs($shopA['cashier']);
        $replay = $this->postJson('/api/v1/sales', $onlinePayload, [
            'Idempotency-Key' => 'idem-r2-online-1',
            'X-Branch-Id' => (string) $shopA['branch1']->id,
        ])->assertCreated();
        $replay->assertHeader('X-Idempotency-Replayed', 'true');
        $this->assertSame($origOnlineId, (int) $replay->json('data.id'));

        // 2. Altered payload with same Idempotency-Key -> 409 IDEMPOTENCY_CONFLICT.
        $this->postJson('/api/v1/sales', array_merge($onlinePayload, ['operation_number' => 'OP-R2-ALTERED']), [
            'Idempotency-Key' => 'idem-r2-online-1',
            'X-Branch-Id' => (string) $shopA['branch1']->id,
        ])
            ->assertStatus(409)
            ->assertJsonPath('error_code', 'IDEMPOTENCY_CONFLICT');

        // 3. New Idempotency-Key reusing already-recovered operation_number on a fresh item -> 409 OPERATION_NUMBER_ALREADY_EXISTS.
        $this->postJson('/api/v1/sales', [
            'item_codes' => ['C1'],
            'payment_method' => 'cash',
            'invoice_number' => 'INV-R2-NEW',
            'operation_number' => 'OP-R2-1',
        ], [
            'Idempotency-Key' => 'idem-r2-brand-new-key',
            'X-Branch-Id' => (string) $shopA['branch1']->id,
        ])->assertStatus(409)->assertJsonPath('error_code', 'OPERATION_NUMBER_ALREADY_EXISTS');

        // 4. Offline POS resend of sequence #1 after recovery -> idempotent replay returning existing SUCCEEDED SyncOperation!
        $syncResend = $this->postJson('/api/v1/sync/operations', $syncPayload, ['X-Branch-Id' => (string) $shopA['branch1']->id])
            ->assertOk();
        $this->assertSame('succeeded', $syncResend->json('data.status'));
        $this->assertSame(1, SyncOperation::query()->where('shop_id', $shopA['shop']->id)->where('device_id', $deviceId)->count());
        $this->assertSame(1, (int) PosDevice::query()->findOrFail($deviceId)->last_processed_sequence);
        $this->assertSame(2, Invoice::query()->where('shop_id', $shopA['shop']->id)->count());
    }

    /**
     * NEW-P5-01 Regression: Verify T-REC-02 post-recovery offline POS resend remains deterministic across
     * the Africa/Cairo midnight / UTC date-rollover boundary (2026-12-15 00:00:30+02:00 == 2026-12-14 22:00:30Z).
     */
    public function test_t_rec_02_near_midnight_offline_resend_after_recovery_is_deterministic(): void
    {
        $this->freezeRecoveryClock('2026-12-15 00:00:30', 'Africa/Cairo');
        $this->assertSame('2026-12-14', now('UTC')->toDateString());
        $this->assertSame('2026-12-15', now('Africa/Cairo')->toDateString());

        $shopA = $this->createRecoveryShopFixture('SHOP_R2_MID', 'Midnight Resend Shop', hasBranches: true);
        $this->assertSame('2026-12-15', $shopA['business_date']);

        Sanctum::actingAs($shopA['owner']);
        $deviceRes = $this->postJson('/api/v1/sync/devices', [
            'device_code' => 'POS-REC-MID',
            'name' => 'Midnight Recovery POS',
        ], ['X-Branch-Id' => (string) $shopA['branch1']->id])->assertCreated();
        $deviceId = (int) $deviceRes->json('data.id');

        $manifest = app(ShopBackupService::class)->createBackup((int) $shopA['shop']->id, 'snap_r2_mid_pre');

        // Submit offline sale using UTC-offset timestamp falling on 2026-12-15 00:00:10+02:00!
        Sanctum::actingAs($shopA['cashier']);
        $syncPayload = [
            'device_id' => $deviceId,
            'sequence_number' => 1,
            'operation_type' => 'sale',
            'client_operation_id' => 'client-r2-mid-1',
            'client_created_at' => '2026-12-14T22:00:10Z',
            'payload' => [
                'item_codes' => ['P2'],
                'payment_method' => 'cash',
                'invoice_number' => 'INV-R2-MID-1',
                'operation_number' => 'OP-R2-MID-1',
            ],
        ];
        $initialSync = $this->postJson('/api/v1/sync/operations', $syncPayload, ['X-Branch-Id' => (string) $shopA['branch1']->id])
            ->assertOk();
        $this->assertSame('succeeded', $initialSync->json('data.status'));
        $this->assertSame('2026-12-15', $initialSync->json('data.intended_business_date'));
        app(ReceiptDeliveryWorkerService::class)->processBatch(shopId: (int) $shopA['shop']->id, maxJobs: 10);

        app(ShopRestoreService::class)->restore((int) $shopA['shop']->id, $manifest->snapshotId, (string) $shopA['shop']->code);
        $run = app(ShopRecoveryService::class)->execute((int) $shopA['shop']->id, $manifest->snapshotId, 'rec_r2_mid', $shopA['owner']);
        $this->assertSame(RecoveryRunStatus::COMPLETED, $run->status);
        $this->assertSame(RecoveryVerdict::MATCHED, $run->verdict);

        // Resend identical offline sync operation after recovery -> deterministic 200 idempotent replay!
        Sanctum::actingAs($shopA['cashier']);
        $syncResend = $this->postJson('/api/v1/sync/operations', $syncPayload, ['X-Branch-Id' => (string) $shopA['branch1']->id])
            ->assertOk();
        $this->assertSame('succeeded', $syncResend->json('data.status'));
        $this->assertSame('2026-12-15', $syncResend->json('data.intended_business_date'));
        $this->assertSame(1, SyncOperation::query()->where('shop_id', $shopA['shop']->id)->where('device_id', $deviceId)->count());
        $this->assertSame(1, Invoice::query()->where('shop_id', $shopA['shop']->id)->count());

        $this->resetRecoveryClock();
        $this->assertFalse(Carbon::hasTestNow());
        $this->assertFalse(CarbonImmutable::hasTestNow());
    }

    /**
     * @return array<string, mixed>
     */
    private function prepareRestoredShopAWithTwoSalesAndClosing(): array
    {
        $shopA = $this->createRecoveryShopFixture('SHOP_RES', 'Shop Resumability A', hasBranches: true);
        $manifest = app(ShopBackupService::class)->createBackup((int) $shopA['shop']->id, 'snap_res_pre');

        /** @var FakeExternalReceiptClient $fakeExternal */
        $fakeExternal = app(ExternalReceiptClient::class);
        /** @var ReceiptDeliveryWorkerService $worker */
        $worker = app(ReceiptDeliveryWorkerService::class);

        Sanctum::actingAs($shopA['cashier']);
        $this->withHeaders([
            'Idempotency-Key' => 'idem-res-1',
            'X-Branch-Id' => (string) $shopA['branch1']->id,
        ])->postJson('/api/v1/sales', [
            'item_codes' => ['P1'],
            'payment_method' => 'cash',
            'invoice_number' => 'INV-501',
            'operation_number' => 'OP-501',
        ])->assertCreated();

        $rcptKey1 = ReceiptDelivery::buildIdempotencyKey((int) $shopA['shop']->id, 'INV-501');
        $fakeExternal->armFault(FakeExternalReceiptClient::FAULT_DROP_ACK_AFTER_PERSIST, $rcptKey1, 1);
        $worker->processBatch(shopId: (int) $shopA['shop']->id, maxJobs: 1);

        $this->withHeaders([
            'Idempotency-Key' => 'idem-res-2',
            'X-Branch-Id' => (string) $shopA['branch1']->id,
        ])->postJson('/api/v1/sales', [
            'item_codes' => ['P2'],
            'payment_method' => 'cash',
            'invoice_number' => 'INV-502',
            'operation_number' => 'OP-502',
        ])->assertCreated();
        $rcptKey2 = ReceiptDelivery::buildIdempotencyKey((int) $shopA['shop']->id, 'INV-502');

        Sanctum::actingAs($shopA['owner']);
        $this->postJson('/api/v1/periods/close')->assertOk();

        app(ShopRestoreService::class)->restore((int) $shopA['shop']->id, $manifest->snapshotId, (string) $shopA['shop']->code);

        return array_merge($shopA, [
            'snapshot_id' => $manifest->snapshotId,
            'receipt_key_1' => $rcptKey1,
            'receipt_key_2' => $rcptKey2,
        ]);
    }
}
