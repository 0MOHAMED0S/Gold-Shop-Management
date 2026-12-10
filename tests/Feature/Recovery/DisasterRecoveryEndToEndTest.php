<?php

namespace Tests\Feature\Recovery;

use App\Contracts\Receipts\ExternalReceiptClient;
use App\Enums\BusinessPeriodStatus;
use App\Enums\GoldItemStatus;
use App\Enums\OperatingScope;
use App\Enums\ReceiptDeliveryStatus;
use App\Enums\RecoveryRunStatus;
use App\Enums\RecoveryVerdict;
use App\Models\AuditLog;
use App\Models\BusinessPeriod;
use App\Models\DailyClosing;
use App\Models\GoldItem;
use App\Models\Invoice;
use App\Models\ReceiptDelivery;
use App\Models\Treasury;
use App\Models\TreasuryMovement;
use App\Services\Inventory\InventoryReconciliationService;
use App\Services\Ledger\BusinessPeriodService;
use App\Services\Ledger\LedgerAccountService;
use App\Services\Receipts\FakeExternalReceiptClient;
use App\Services\Receipts\ReceiptDeliveryWorkerService;
use App\Services\Recovery\CrossSourceReconciler;
use App\Services\Recovery\ShopBackupService;
use App\Services\Recovery\ShopRecoveryService;
use App\Services\Recovery\ShopRestoreService;
use App\Support\Tenancy\OperatingContext;
use Laravel\Sanctum\Sanctum;
use Tests\Support\CreatesRecoveryFixtures;
use Tests\Support\TruncatesDatabaseTables;
use Tests\TestCase;

class DisasterRecoveryEndToEndTest extends TestCase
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
     * T-REC-01: Authoritative 12-Step Ticket 05 Disaster Recovery End-to-End Drill.
     *
     * Drives the entire lifecycle from pre-sales backup through selective Shop A restore,
     * cross-source recovery (lost-ACK Sale #1 + queued Sale #2 + Day 1 closing), repeated recovery,
     * cashier HTTP resend, Shop B bit-for-bit isolation, and structured 3-way reconciliation with diff output.
     */
    public function test_t_rec_01_full_12_step_ticket_05_end_to_end_drill_with_diff_reporting(): void
    {
        // Step 1: Provision Shop A (Type A branched) and Shop B (Type B branchless) with IDENTICAL P1/P2 & OP-501/OP-502.
        $shopA = $this->createRecoveryShopFixture('SHOP_A', 'Al-Noor Gold Shop A', hasBranches: true);
        $shopB = $this->createRecoveryShopFixture('SHOP_B', 'Al-Amal Gold Shop B', hasBranches: false);

        /** @var ShopBackupService $backupService */
        $backupService = app(ShopBackupService::class);
        /** @var ShopRestoreService $restoreService */
        $restoreService = app(ShopRestoreService::class);
        /** @var ShopRecoveryService $recoveryService */
        $recoveryService = app(ShopRecoveryService::class);
        /** @var CrossSourceReconciler $reconciler */
        $reconciler = app(CrossSourceReconciler::class);
        /** @var ReceiptDeliveryWorkerService $receiptWorker */
        $receiptWorker = app(ReceiptDeliveryWorkerService::class);
        /** @var FakeExternalReceiptClient $fakeExternal */
        $fakeExternal = app(ExternalReceiptClient::class);
        /** @var BusinessPeriodService $periodService */
        $periodService = app(BusinessPeriodService::class);

        // Step 2: Capture pre-sales backup snapshot of Shop A ONLY.
        $manifestA = $backupService->createBackup(shopId: (int) $shopA['shop']->id, snapshotId: 'snap_a_pre_sales');
        $this->assertSame((int) $shopA['shop']->id, $manifestA->shopId);
        $this->assertSame([], $manifestA->operationNumbers);

        // Step 3: Shop A Sale #1 (P1, OP-501) — External Receipt Service persists receipt, then drops ACK!
        Sanctum::actingAs($shopA['cashier']);
        $saleA1Payload = [
            'item_codes' => ['P1'],
            'payment_method' => 'cash',
            'invoice_number' => 'INV-501',
            'operation_number' => 'OP-501',
            'customer_name' => 'Shop A Customer 1',
        ];
        $saleA1Res = $this->postJson('/api/v1/sales', $saleA1Payload, [
            'Idempotency-Key' => 'idem-shop-a-op-501',
            'X-Branch-Id' => (string) $shopA['branch1']->id,
        ])->assertCreated();
        $origInvoiceA1Id = (int) $saleA1Res->json('data.id');
        $receiptKeyA1 = ReceiptDelivery::buildIdempotencyKey((int) $shopA['shop']->id, 'INV-501');

        // Arm LOST ACK fault strictly for Sale #1 and run worker ONCE: external persists (received_count=1), local stays pending!
        $fakeExternal->armFault(FakeExternalReceiptClient::FAULT_DROP_ACK_AFTER_PERSIST, $receiptKeyA1, 1);
        $workerStatsA1 = $receiptWorker->processBatch(shopId: (int) $shopA['shop']->id, maxJobs: 1);
        $this->assertSame(1, $workerStatsA1['retried']);

        $extRecordA1Before = $fakeExternal->findByIdempotencyKey((int) $shopA['shop']->id, $receiptKeyA1);
        $this->assertNotNull($extRecordA1Before);
        $this->assertSame(1, $extRecordA1Before->receivedCount);
        $this->assertSame(
            ReceiptDeliveryStatus::PENDING,
            ReceiptDelivery::query()->where('idempotency_key', $receiptKeyA1)->firstOrFail()->status
        );

        // Step 4: Shop A Sale #2 (P2, OP-502) — Receipt remains queued in outbox (NOT sent externally yet).
        $saleA2Payload = [
            'item_codes' => ['P2'],
            'payment_method' => 'card',
            'invoice_number' => 'INV-502',
            'operation_number' => 'OP-502',
            'customer_name' => 'Shop A Customer 2',
        ];
        $saleA2Res = $this->postJson('/api/v1/sales', $saleA2Payload, [
            'Idempotency-Key' => 'idem-shop-a-op-502',
            'X-Branch-Id' => (string) $shopA['branch1']->id,
        ])->assertCreated();
        $origInvoiceA2Id = (int) $saleA2Res->json('data.id');
        $receiptKeyA2 = ReceiptDelivery::buildIdempotencyKey((int) $shopA['shop']->id, 'INV-502');
        $this->assertNull($fakeExternal->findByIdempotencyKey((int) $shopA['shop']->id, $receiptKeyA2));

        // Step 5: Shop A closes Day 1 and captures exact pre-failure immutable closed-day statement.
        Sanctum::actingAs($shopA['owner']);
        $closeARes = $this->postJson('/api/v1/periods/close', ['notes' => 'Pre-failure Day 1 close'], ['Idempotency-Key' => 'idem-close-a-day1'])->assertOk();
        $preFailureClosingChecksumA = (string) $closeARes->json('data.daily_closing.snapshot_checksum');
        $preFailureInvoicesTotalA = (int) $closeARes->json('data.daily_closing.invoices_total_piasters');
        $this->assertSame(1850000 + 2960000, $preFailureInvoicesTotalA);
        $this->assertSame(2, (int) $closeARes->json('data.daily_closing.invoices_count'));

        // Step 6: Shop B operates concurrently with IDENTICAL item codes (P1, P2) & operation numbers (OP-501, OP-502) + Day 1 close.
        Sanctum::actingAs($shopB['cashier']);
        $this->postJson('/api/v1/sales', [
            'item_codes' => ['P1'],
            'payment_method' => 'cash',
            'invoice_number' => 'INV-501',
            'operation_number' => 'OP-501',
            'customer_name' => 'Shop B Customer 1',
        ], ['Idempotency-Key' => 'idem-shop-b-op-501'])->assertCreated();

        $this->postJson('/api/v1/sales', [
            'item_codes' => ['P2'],
            'payment_method' => 'cash',
            'invoice_number' => 'INV-502',
            'operation_number' => 'OP-502',
            'customer_name' => 'Shop B Customer 2',
        ], ['Idempotency-Key' => 'idem-shop-b-op-502'])->assertCreated();

        $receiptWorker->processBatch(shopId: (int) $shopB['shop']->id, maxJobs: 10);

        Sanctum::actingAs($shopB['owner']);
        $closeBRes = $this->postJson('/api/v1/periods/close', ['notes' => 'Shop B Day 1 close'], ['Idempotency-Key' => 'idem-close-b-day1'])->assertOk();
        $shopBChecksumBefore = (string) $closeBRes->json('data.daily_closing.snapshot_checksum');

        $shopBDigestBefore = $this->captureTenantStateDigest((int) $shopB['shop']->id);
        $this->assertSame(2, $shopBDigestBefore['counts']['invoices']);
        $this->assertSame(2, $shopBDigestBefore['counts']['treasury_movements']);
        $this->assertSame(1, $shopBDigestBefore['counts']['daily_closings']);

        // Step 7: Partial DB Loss (Shop A ONLY) — restore Shop A from old pre-sales backup without altering ANY Shop B data!
        $restoreResult = $restoreService->restore(
            shopId: (int) $shopA['shop']->id,
            snapshotId: $manifestA->snapshotId,
            confirmShopCode: (string) $shopA['shop']->code,
        );
        $this->assertFalse($restoreResult['replayed']);

        // Verify Shop A reverted cleanly to pre-sales state, while Shop B is 100% bit-for-bit untouched.
        $this->assertSame(0, Invoice::query()->where('shop_id', $shopA['shop']->id)->count());
        $this->assertSame(0, TreasuryMovement::query()->where('shop_id', $shopA['shop']->id)->count());
        $this->assertSame(0, DailyClosing::query()->where('shop_id', $shopA['shop']->id)->count());
        $this->assertSame(0, (int) Treasury::query()->findOrFail($shopA['treasury']->id)->balance_piasters);
        $this->assertSame(GoldItemStatus::AVAILABLE, GoldItem::query()->where('shop_id', $shopA['shop']->id)->where('code', 'P1')->firstOrFail()->status);
        $this->assertSame(GoldItemStatus::AVAILABLE, GoldItem::query()->where('shop_id', $shopA['shop']->id)->where('code', 'P2')->firstOrFail()->status);
        $this->assertSame(BusinessPeriodStatus::OPEN, BusinessPeriod::query()->where('shop_id', $shopA['shop']->id)->where('period_number', 1)->firstOrFail()->status);

        $shopBDigestAfterRestore = $this->captureTenantStateDigest((int) $shopB['shop']->id);
        $this->assertSame($shopBDigestBefore['sha256'], $shopBDigestAfterRestore['sha256'], 'Shop B state MUST remain bit-for-bit untouched during Shop A selective restore.');

        // Step 8: Execute Shop A cross-source recovery from SQLite WAL Durable Store + External Receipt Service.
        $run1 = $recoveryService->execute(
            shopId: (int) $shopA['shop']->id,
            backupSnapshotId: $manifestA->snapshotId,
            runKey: 'e2e_run_1',
            actor: $shopA['owner'],
        );

        $reportAfterRun1 = $reconciler->reconcile(shopId: (int) $shopA['shop']->id, run: $run1, persistDiscrepancies: false, recordAudit: false);
        $this->assertSame(RecoveryRunStatus::COMPLETED, $run1->status, $reportAfterRun1->formatDiffReport());
        $this->assertSame(RecoveryVerdict::MATCHED, $run1->verdict, $reportAfterRun1->formatDiffReport());
        $this->assertTrue($reportAfterRun1->matched, $reportAfterRun1->formatDiffReport());

        // Verify reconstructed Shop A business state: 2 invoices, 2 treasury movements, P1 & P2 sold, exact Day 1 closing.
        $this->assertSame(2, Invoice::query()->where('shop_id', $shopA['shop']->id)->count());
        $this->assertSame(2, TreasuryMovement::query()->where('shop_id', $shopA['shop']->id)->count());
        $this->assertSame(1850000 + 2960000, (int) Treasury::query()->findOrFail($shopA['treasury']->id)->balance_piasters);
        $this->assertSame(GoldItemStatus::SOLD, GoldItem::query()->where('shop_id', $shopA['shop']->id)->where('code', 'P1')->firstOrFail()->status);
        $this->assertSame(GoldItemStatus::SOLD, GoldItem::query()->where('shop_id', $shopA['shop']->id)->where('code', 'P2')->firstOrFail()->status);

        // Verify Sale #1 lost-ACK reconciled WITHOUT resending (received_count === 1) & Sale #2 delivered ONCE (received_count === 1).
        $extA1After = $fakeExternal->findByIdempotencyKey((int) $shopA['shop']->id, $receiptKeyA1);
        $extA2After = $fakeExternal->findByIdempotencyKey((int) $shopA['shop']->id, $receiptKeyA2);
        $this->assertNotNull($extA1After);
        $this->assertNotNull($extA2After);
        $this->assertSame(1, $extA1After->receivedCount, 'Sale #1 lost-ACK receipt must NOT be resent externally.');
        $this->assertSame(1, $extA2After->receivedCount, 'Sale #2 queued receipt must be delivered externally strictly once.');
        $this->assertSame(2, $fakeExternal->countReceiptsForShop((int) $shopA['shop']->id));
        $this->assertSame(ReceiptDeliveryStatus::DELIVERED, ReceiptDelivery::query()->where('idempotency_key', $receiptKeyA1)->firstOrFail()->status);
        $this->assertSame(ReceiptDeliveryStatus::DELIVERED, ReceiptDelivery::query()->where('idempotency_key', $receiptKeyA2)->firstOrFail()->status);

        // Verify recovered Day 1 closed-day statement matches pre-failure result with integrity_verified === true.
        $periodA1 = BusinessPeriod::query()->where('shop_id', $shopA['shop']->id)->where('period_number', 1)->firstOrFail();
        $this->assertSame(BusinessPeriodStatus::CLOSED, $periodA1->status);
        $shopAContext = new OperatingContext((int) $shopA['shop']->id, $shopA['shop']->fresh(), true, OperatingScope::SHOP);
        $recoveredStatementA = $periodService->getPeriodStatement($shopAContext, $periodA1);
        $this->assertTrue($recoveredStatementA['integrity_verified']);
        $this->assertSame($preFailureClosingChecksumA, $recoveredStatementA['snapshot_checksum']);
        $this->assertSame(2, (int) $recoveredStatementA['summary']['invoices_count']);
        $this->assertSame($preFailureInvoicesTotalA, (int) $recoveredStatementA['summary']['invoices_total_piasters']);

        // Verify balanced inventory conservation and dual-unit ledger trial balance.
        $invReconA = app(InventoryReconciliationService::class)->generate($shopAContext, $shopA['owner']);
        $this->assertTrue($invReconA['is_balanced']);
        $tbA = app(LedgerAccountService::class)->verifyShopTrialBalance((int) $shopA['shop']->id);
        $this->assertTrue($tbA['is_balanced']);

        // Step 9: Repeat recovery TWICE (same run_key + brand-new run_key) -> zero duplicates!
        $run1Replay = $recoveryService->execute(
            shopId: (int) $shopA['shop']->id,
            backupSnapshotId: $manifestA->snapshotId,
            runKey: 'e2e_run_1',
            actor: $shopA['owner'],
        );
        $this->assertSame((int) $run1->id, (int) $run1Replay->id);

        $run2 = $recoveryService->execute(
            shopId: (int) $shopA['shop']->id,
            backupSnapshotId: $manifestA->snapshotId,
            runKey: 'e2e_run_2',
            actor: $shopA['owner'],
        );
        $this->assertSame(RecoveryRunStatus::COMPLETED, $run2->status);
        $this->assertSame(RecoveryVerdict::MATCHED, $run2->verdict);
        $this->assertSame(2, Invoice::query()->where('shop_id', $shopA['shop']->id)->count());
        $this->assertSame(2, TreasuryMovement::query()->where('shop_id', $shopA['shop']->id)->count());
        $this->assertSame(1, $fakeExternal->findByIdempotencyKey((int) $shopA['shop']->id, $receiptKeyA1)->receivedCount);
        $this->assertSame(1, $fakeExternal->findByIdempotencyKey((int) $shopA['shop']->id, $receiptKeyA2)->receivedCount);

        // Step 10: Re-send original cashier HTTP sales after recovery -> X-Idempotency-Replayed: true, zero duplicates!
        Sanctum::actingAs($shopA['cashier']);
        $resendA1 = $this->postJson('/api/v1/sales', $saleA1Payload, [
            'Idempotency-Key' => 'idem-shop-a-op-501',
            'X-Branch-Id' => (string) $shopA['branch1']->id,
        ])->assertCreated();
        $resendA1->assertHeader('X-Idempotency-Replayed', 'true');
        $this->assertSame($origInvoiceA1Id, (int) $resendA1->json('data.id'));

        $resendA2 = $this->postJson('/api/v1/sales', $saleA2Payload, [
            'Idempotency-Key' => 'idem-shop-a-op-502',
            'X-Branch-Id' => (string) $shopA['branch1']->id,
        ])->assertCreated();
        $resendA2->assertHeader('X-Idempotency-Replayed', 'true');
        $this->assertSame($origInvoiceA2Id, (int) $resendA2->json('data.id'));

        $this->assertSame(2, Invoice::query()->where('shop_id', $shopA['shop']->id)->count());
        $this->assertSame(2, TreasuryMovement::query()->where('shop_id', $shopA['shop']->id)->count());
        $this->assertSame(2, $fakeExternal->countReceiptsForShop((int) $shopA['shop']->id));

        // Step 11: Final structured 3-way reconciliation report & Shop B bit-for-bit preservation check!
        $finalReport = $reconciler->reconcile(shopId: (int) $shopA['shop']->id, run: $run2, persistDiscrepancies: false, recordAudit: true);
        $this->assertTrue($finalReport->matched, $finalReport->formatDiffReport());
        $this->assertSame(RecoveryVerdict::MATCHED, $finalReport->verdict, $finalReport->formatDiffReport());
        $this->assertSame(['missing' => 0, 'duplicated' => 0, 'conflicting' => 0, 'unverifiable' => 0], $finalReport->countsByCategory);
        foreach ($finalReport->semanticChecks as $checkName => $passed) {
            $this->assertTrue($passed, "Holistic semantic check '{$checkName}' failed.\n".$finalReport->formatDiffReport());
        }

        $shopBDigestFinal = $this->captureTenantStateDigest((int) $shopB['shop']->id);
        $this->assertSame($shopBDigestBefore['sha256'], $shopBDigestFinal['sha256'], 'Shop B state MUST be bit-for-bit identical after full Shop A recovery.');
        $shopBPeriod1 = BusinessPeriod::query()->where('shop_id', $shopB['shop']->id)->where('period_number', 1)->firstOrFail();
        $shopBContext = new OperatingContext((int) $shopB['shop']->id, $shopB['shop']->fresh(), false, OperatingScope::SHOP);
        $shopBStatement = $periodService->getPeriodStatement($shopBContext, $shopBPeriod1);
        $this->assertTrue($shopBStatement['integrity_verified']);
        $this->assertSame($shopBChecksumBefore, $shopBStatement['snapshot_checksum']);

        // Step 12: Verify complete immutable audit trail across backup, restore, replay, reconciliation, delivery, closing, and completion.
        $auditActions = AuditLog::query()
            ->where('shop_id', $shopA['shop']->id)
            ->pluck('action')
            ->unique()
            ->all();

        foreach ([
            'recovery.backup.created',
            'recovery.restore.completed',
            'recovery.run.started',
            'recovery.operation.replayed',
            'recovery.receipt.reconciled_external',
            'recovery.receipts.pending_delivered',
            'recovery.period.closed',
            'recovery.reconciliation.completed',
            'recovery.run.completed',
        ] as $expectedAction) {
            $this->assertContains($expectedAction, $auditActions, "Missing required immutable audit log action: {$expectedAction}");
        }
    }
}
