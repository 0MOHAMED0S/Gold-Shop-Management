<?php

namespace Tests\Feature\Recovery;

use App\Contracts\Receipts\ExternalReceiptClient;
use App\Enums\GoldItemStatus;
use App\Enums\JournalEntryType;
use App\Enums\OperatingScope;
use App\Enums\RecoveryRunStatus;
use App\Enums\RecoveryVerdict;
use App\Enums\SyncOperationStatus;
use App\Models\BusinessPeriod;
use App\Models\GoldItem;
use App\Models\IdempotencyKey;
use App\Models\InventoryMovement;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\PosDevice;
use App\Models\ReceiptDelivery;
use App\Models\SyncOperation;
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
use App\Services\Sync\SyncDeviceDrainService;
use App\Support\Tenancy\OperatingContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Support\CreatesRecoveryFixtures;
use Tests\Support\TruncatesDatabaseTables;
use Tests\TestCase;

class DisasterRecoveryBranchlessConsignmentAndRemapTest extends TestCase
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
     * T-REC-08 (DR-Q6, RECOVERY-014): Type B branchless shop recovery across BOTH online shop-owned sale
     * AND offline-synced consigned gold sale (recovering CONSIGNMENT_SALE_PAYABLE journal entry/lines,
     * pending_settlement status, merchant statement, sync_operations cursor, and verified daily closing).
     */
    public function test_t_rec_08_branchless_shop_consignment_online_and_offline_sync_full_recovery(): void
    {
        $this->freezeRecoveryClock('2026-12-15 14:30:00', 'Africa/Cairo');
        $shopB = $this->createRecoveryShopFixture('SHOP_B_CONS', 'Branchless Consignment Shop', hasBranches: false);
        $this->assertSame('2026-12-15', $shopB['business_date']);

        // Register branchless POS device BEFORE backup so device survives restore.
        Sanctum::actingAs($shopB['owner']);
        $devRes = $this->postJson('/api/v1/sync/devices', [
            'device_code' => 'POS-BL-01',
            'name' => 'Branchless POS Counter',
        ])->assertCreated();
        $deviceId = (int) $devRes->json('data.id');

        $manifest = app(ShopBackupService::class)->createBackup((int) $shopB['shop']->id, 'snap_bl_pre');

        // Sale #1 (online): shop-owned item P1
        Sanctum::actingAs($shopB['cashier']);
        $this->postJson('/api/v1/sales', [
            'item_codes' => ['P1'],
            'payment_method' => 'cash',
            'invoice_number' => 'INV-BL-1',
            'operation_number' => 'OP-BL-1',
        ], ['Idempotency-Key' => 'idem-bl-p1'])->assertCreated();

        // Sale #2 (Phase 4 offline sync): merchant-linked CONSIGNED item C1!
        $syncResp = $this->postJson('/api/v1/sync/operations', [
            'device_id' => $deviceId,
            'sequence_number' => 1,
            'operation_type' => 'sale',
            'client_operation_id' => 'cli-bl-c1',
            'client_created_at' => $this->sameBusinessDayClientTimestamp($shopB, minusSeconds: 60),
            'payload' => [
                'item_codes' => ['C1'],
                'payment_method' => 'cash',
                'invoice_number' => 'INV-BL-2',
                'operation_number' => 'OP-BL-2',
            ],
        ])->assertOk();
        $this->assertSame('succeeded', $syncResp->json('data.status'));
        $this->assertSame('2026-12-15', $syncResp->json('data.intended_business_date'));

        app(SyncDeviceDrainService::class)->drainPendingDevices(shopId: (int) $shopB['shop']->id, maxOperationsTotal: 10);
        app(ReceiptDeliveryWorkerService::class)->processBatch(shopId: (int) $shopB['shop']->id, maxJobs: 10);

        // Verify pre-failure consignment payable journal + Day 1 close statement!
        Sanctum::actingAs($shopB['owner']);
        $closePre = $this->postJson('/api/v1/periods/close', [], ['Idempotency-Key' => 'idem-close-bl-1'])->assertOk();
        $preGoldPayableMg = (int) $closePre->json('data.daily_closing.total_merchant_payable_gold_mg');
        $preChecksum = (string) $closePre->json('data.daily_closing.snapshot_checksum');
        $this->assertSame(12000, $preGoldPayableMg);
        $this->assertSame(1, (int) $closePre->json('data.daily_closing.journal_entries_count'));

        // Restore branchless Shop B to pre-sales backup -> run recovery.
        app(ShopRestoreService::class)->restore((int) $shopB['shop']->id, $manifest->snapshotId, (string) $shopB['shop']->code);
        $this->assertSame(0, Invoice::query()->where('shop_id', $shopB['shop']->id)->count());
        $this->assertSame(0, JournalEntry::query()->where('shop_id', $shopB['shop']->id)->count());

        $run = app(ShopRecoveryService::class)->execute((int) $shopB['shop']->id, $manifest->snapshotId, 'rec_bl_cons', $shopB['owner']);
        $report = app(CrossSourceReconciler::class)->reconcile((int) $shopB['shop']->id, $run, persistDiscrepancies: false, recordAudit: false);

        $this->assertSame(RecoveryRunStatus::COMPLETED, $run->status, $report->formatDiffReport());
        $this->assertSame(RecoveryVerdict::MATCHED, $run->verdict, $report->formatDiffReport());
        $this->assertTrue($report->matched, $report->formatDiffReport());

        // Verify branch_id=null preserved, consigned item pending_settlement, CONSIGNMENT_SALE_PAYABLE journal recovered,
        // sync_operations & device cursor restored, and closing statement integrity_verified === true!
        $invC1 = Invoice::query()->where('shop_id', $shopB['shop']->id)->where('operation_number', 'OP-BL-2')->firstOrFail();
        $this->assertNull($invC1->branch_id);

        $itemC1 = GoldItem::query()->where('shop_id', $shopB['shop']->id)->where('code', 'C1')->firstOrFail();
        $this->assertSame(GoldItemStatus::SOLD, $itemC1->status);
        $this->assertSame('pending_settlement', $itemC1->consignment_settlement_status);

        $consignmentJe = JournalEntry::query()
            ->where('shop_id', $shopB['shop']->id)
            ->where('entry_type', JournalEntryType::CONSIGNMENT_SALE_PAYABLE->value)
            ->firstOrFail();
        $this->assertSame(12000, (int) $consignmentJe->total_debit_mg);
        $this->assertSame(12000, (int) $consignmentJe->total_credit_mg);

        $syncOp = SyncOperation::query()->where('shop_id', $shopB['shop']->id)->where('device_id', $deviceId)->where('sequence_number', 1)->firstOrFail();
        $this->assertSame(SyncOperationStatus::SUCCEEDED, $syncOp->status);
        $this->assertSame((int) $invC1->id, (int) $syncOp->result_invoice_id);
        $this->assertSame(1, (int) PosDevice::query()->findOrFail($deviceId)->last_processed_sequence);

        $periodB1 = BusinessPeriod::query()->where('shop_id', $shopB['shop']->id)->where('period_number', 1)->firstOrFail();
        $ctxB = new OperatingContext((int) $shopB['shop']->id, $shopB['shop']->fresh(), false, OperatingScope::SHOP);
        $stmtB = app(BusinessPeriodService::class)->getPeriodStatement($ctxB, $periodB1);
        $this->assertTrue($stmtB['integrity_verified']);
        $this->assertSame($preChecksum, $stmtB['snapshot_checksum']);
        $this->assertSame(12000, (int) $stmtB['summary']['total_merchant_payable_gold_mg']);

        $this->assertTrue(app(InventoryReconciliationService::class)->generate($ctxB, $shopB['owner'])['is_balanced']);
        $this->assertTrue(app(LedgerAccountService::class)->verifyShopTrialBalance((int) $shopB['shop']->id)['is_balanced']);
    }

    /**
     * T-REC-12 (DR-Q3): Occupied original invoices.id & journal_entries.id during replay!
     *
     * Deliberately occupies Shop A's original pre-failure invoices.id AND journal_entries.id with
     * Shop B's valid rows after restore and before replay, proving:
     * 1. Shop B's occupying rows are NEVER overwritten or modified;
     * 2. Shop A replay allocates brand-new PKs, persists old_id -> new_id in checkpoint_json.id_map,
     *    and remaps ALL dependent FKs & polymorphic references cleanly;
     * 3. External receipt matches without resending (received_count === 1), daily_closings.integrity_verified === true,
     *    holistic semantic parity passes (verdict = 'matched'), and cashier HTTP resend returns new invoice.id!
     */
    public function test_t_rec_12_dr_q3_occupied_original_invoice_and_journal_ids_remap_safely_with_holistic_parity(): void
    {
        $this->freezeRecoveryClock('2026-12-15 15:00:00', 'Africa/Cairo');
        $shopA = $this->createRecoveryShopFixture('SHOP_MAP_A', 'Remap Shop A', hasBranches: true);
        $shopB = $this->createRecoveryShopFixture('SHOP_MAP_B', 'Remap Shop B', hasBranches: false);

        $manifestA = app(ShopBackupService::class)->createBackup((int) $shopA['shop']->id, 'snap_remap_a');

        /** @var FakeExternalReceiptClient $fakeExternal */
        $fakeExternal = app(ExternalReceiptClient::class);
        /** @var ReceiptDeliveryWorkerService $worker */
        $worker = app(ReceiptDeliveryWorkerService::class);

        // Shop A sells CONSIGNED item C1 (creates Invoice #origInvId AND CONSIGNMENT_SALE_PAYABLE JournalEntry #origJeId!)
        Sanctum::actingAs($shopA['cashier']);
        $salePayloadA = [
            'item_codes' => ['C1'],
            'payment_method' => 'cash',
            'invoice_number' => 'INV-REMAP-1',
            'operation_number' => 'OP-REMAP-1',
        ];
        $saleARes = $this->postJson('/api/v1/sales', $salePayloadA, [
            'Idempotency-Key' => 'idem-remap-a-1',
            'X-Branch-Id' => (string) $shopA['branch1']->id,
        ])->assertCreated();
        $origInvoiceIdA = (int) $saleARes->json('data.id');

        $origJeA = JournalEntry::query()
            ->where('shop_id', $shopA['shop']->id)
            ->where('entry_type', JournalEntryType::CONSIGNMENT_SALE_PAYABLE->value)
            ->firstOrFail();
        $origJeIdA = (int) $origJeA->id;
        $origJeNumberA = (string) $origJeA->entry_number;

        // Deliver Shop A receipt externally with lost ACK so we also prove deterministic idempotency_key matching after ID remap!
        $rcptKeyA = ReceiptDelivery::buildIdempotencyKey((int) $shopA['shop']->id, 'INV-REMAP-1');
        $fakeExternal->armFault(FakeExternalReceiptClient::FAULT_DROP_ACK_AFTER_PERSIST, $rcptKeyA, 1);
        $worker->processBatch(shopId: (int) $shopA['shop']->id, maxJobs: 1);

        // Close Day 1 on Shop A.
        Sanctum::actingAs($shopA['owner']);
        $this->postJson('/api/v1/periods/close', [], ['Idempotency-Key' => 'idem-close-remap-1'])->assertOk();

        // Restore Shop A to pre-sales state (removes Shop A's origInvoiceIdA & origJeIdA!).
        app(ShopRestoreService::class)->restore((int) $shopA['shop']->id, $manifestA->snapshotId, (string) $shopA['shop']->code);
        $this->assertFalse(DB::table('invoices')->where('id', $origInvoiceIdA)->exists());
        $this->assertFalse(DB::table('journal_entries')->where('id', $origJeIdA)->exists());

        // Now deliberately OCCUPY BOTH $origInvoiceIdA (invoices) AND $origJeIdA (journal_entries) with Shop B's valid rows!
        // Reset InnoDB AUTO_INCREMENT or explicitly create Shop B's consigned sale at those exact PKs via SaleService!
        Sanctum::actingAs($shopB['cashier']);
        $this->postJson('/api/v1/sales', [
            'item_codes' => ['C1'],
            'payment_method' => 'cash',
            'invoice_number' => 'INV-SHOPB-OCCUPY',
            'operation_number' => 'OP-SHOPB-OCCUPY',
        ], ['Idempotency-Key' => 'idem-remap-b-occupy'])->assertCreated();

        // Force-occupy exact $origInvoiceIdA and $origJeIdA on Shop B (simulating ID reuse / occupied PKs from another tenant!).
        $shopBInv = Invoice::query()->where('shop_id', $shopB['shop']->id)->firstOrFail();
        $shopBJe = JournalEntry::query()->where('shop_id', $shopB['shop']->id)->firstOrFail();

        // Clone Shop B's valid rows at the exact original IDs (keeping FKs valid — zero FOREIGN_KEY_CHECKS=0!).
        $shopBInvRow = (array) DB::table('invoices')->where('id', $shopBInv->id)->first();
        $shopBInvRow['id'] = $origInvoiceIdA;
        $shopBInvRow['uuid'] = (string) Str::uuid();
        $shopBInvRow['invoice_number'] = 'INV-SHOPB-AT-ORIG-PK';
        $shopBInvRow['operation_number'] = 'OP-SHOPB-AT-ORIG-PK';
        DB::table('invoices')->insert($shopBInvRow);

        $shopBJeRow = (array) DB::table('journal_entries')->where('id', $shopBJe->id)->first();
        $shopBJeRow['id'] = $origJeIdA;
        $shopBJeRow['uuid'] = (string) Str::uuid();
        $shopBJeRow['entry_number'] = 'JE-SHOPB-AT-ORIG-PK';
        $shopBJeRow['source_type'] = null;
        $shopBJeRow['source_id'] = null;
        DB::table('journal_entries')->insert($shopBJeRow);

        // Execute Shop A recovery!
        $run = app(ShopRecoveryService::class)->execute(
            shopId: (int) $shopA['shop']->id,
            backupSnapshotId: $manifestA->snapshotId,
            runKey: 'rec_id_remap_test',
            actor: $shopA['owner'],
        );

        $report = app(CrossSourceReconciler::class)->reconcile((int) $shopA['shop']->id, $run, persistDiscrepancies: false, recordAudit: false);
        $this->assertSame(RecoveryRunStatus::COMPLETED, $run->status, $report->formatDiffReport());
        $this->assertSame(RecoveryVerdict::MATCHED, $run->verdict, $report->formatDiffReport());
        $this->assertTrue($report->matched, $report->formatDiffReport());

        // 1. Shop B's occupying rows at $origInvoiceIdA & $origJeIdA MUST BE 100% UNTOUCHED!
        $occupyingInv = DB::table('invoices')->where('id', $origInvoiceIdA)->first();
        $this->assertSame((int) $shopB['shop']->id, (int) $occupyingInv->shop_id);
        $this->assertSame('INV-SHOPB-AT-ORIG-PK', $occupyingInv->invoice_number);

        $occupyingJe = DB::table('journal_entries')->where('id', $origJeIdA)->first();
        $this->assertSame((int) $shopB['shop']->id, (int) $occupyingJe->shop_id);
        $this->assertSame('JE-SHOPB-AT-ORIG-PK', $occupyingJe->entry_number);

        // 2. Shop A received brand-new PKs AND persisted explicit old_id -> new_id mappings in checkpoint_json.id_map!
        $newInvA = Invoice::query()->where('shop_id', $shopA['shop']->id)->where('operation_number', 'OP-REMAP-1')->firstOrFail();
        $newJeA = JournalEntry::query()->where('shop_id', $shopA['shop']->id)->where('entry_number', $origJeNumberA)->firstOrFail();
        $this->assertNotSame($origInvoiceIdA, (int) $newInvA->id);
        $this->assertNotSame($origJeIdA, (int) $newJeA->id);

        $checkpoint = $run->decodedCheckpoint();
        $this->assertSame((int) $newInvA->id, (int) ($checkpoint['id_map']['invoices'][(string) $origInvoiceIdA] ?? 0));
        $this->assertSame((int) $newJeA->id, (int) ($checkpoint['id_map']['journal_entries'][(string) $origJeIdA] ?? 0));

        // 3. EVERY dependent FK & polymorphic pointer references $newInvA->id / $newJeA->id cleanly!
        $this->assertSame((int) $newInvA->id, (int) InvoiceItem::query()->where('shop_id', $shopA['shop']->id)->firstOrFail()->invoice_id);
        $this->assertSame(
            (int) $newInvA->id,
            (int) InventoryMovement::query()->where('shop_id', $shopA['shop']->id)->where('source_type', (new Invoice)->getMorphClass())->firstOrFail()->source_id
        );
        $this->assertSame(
            (int) $newInvA->id,
            (int) TreasuryMovement::query()->where('shop_id', $shopA['shop']->id)->firstOrFail()->source_id
        );
        $deliveryA = ReceiptDelivery::query()->where('shop_id', $shopA['shop']->id)->firstOrFail();
        $this->assertSame((int) $newInvA->id, (int) $deliveryA->invoice_id);
        $this->assertSame((int) $newInvA->id, (int) $deliveryA->decodedPayload()['invoice_id']);
        $this->assertSame($rcptKeyA, $deliveryA->idempotency_key);
        $this->assertSame(1, $fakeExternal->findByIdempotencyKey((int) $shopA['shop']->id, $rcptKeyA)->receivedCount);

        $this->assertSame((int) $newInvA->id, (int) ($newJeA->metadata['invoice_id'] ?? 0));
        $this->assertSame(2, JournalLine::query()->where('shop_id', $shopA['shop']->id)->where('journal_entry_id', $newJeA->id)->count());

        $idemA = IdempotencyKey::query()->where('shop_id', $shopA['shop']->id)->where('idempotency_key', 'idem-remap-a-1')->firstOrFail();
        $this->assertSame((int) $newInvA->id, (int) $idemA->resource_id);
        $this->assertSame((int) $newInvA->id, (int) ($idemA->decodedResponseBody()['data']['id'] ?? 0));

        // 4. Holistic semantic parity: daily_closings.integrity_verified === true + balanced inventory & trial balance!
        $periodA1 = BusinessPeriod::query()->where('shop_id', $shopA['shop']->id)->where('period_number', 1)->firstOrFail();
        $ctxA = new OperatingContext((int) $shopA['shop']->id, $shopA['shop']->fresh(), true, OperatingScope::SHOP);
        $stmtA = app(BusinessPeriodService::class)->getPeriodStatement($ctxA, $periodA1);
        $this->assertTrue($stmtA['integrity_verified']);
        $this->assertSame(1, (int) $stmtA['summary']['invoices_count']);
        $this->assertSame(4500000, (int) $stmtA['summary']['invoices_total_piasters']);
        $this->assertSame(12000, (int) $stmtA['summary']['total_merchant_payable_gold_mg']);
        $this->assertTrue(app(InventoryReconciliationService::class)->generate($ctxA, $shopA['owner'])['is_balanced']);
        $this->assertTrue(app(LedgerAccountService::class)->verifyShopTrialBalance((int) $shopA['shop']->id)['is_balanced']);

        // 5. Post-recovery cashier HTTP resend returns X-Idempotency-Replayed: true with REMAPPED invoice ID!
        Sanctum::actingAs($shopA['cashier']);
        $resendA = $this->postJson('/api/v1/sales', $salePayloadA, [
            'Idempotency-Key' => 'idem-remap-a-1',
            'X-Branch-Id' => (string) $shopA['branch1']->id,
        ])->assertCreated();
        $resendA->assertHeader('X-Idempotency-Replayed', 'true');
        $this->assertSame((int) $newInvA->id, (int) $resendA->json('data.id'));
    }

    /**
     * NEW-P5-01 Regression: Verify T-REC-08 branchless consignment recovery remains 100% deterministic
     * when frozen 30 seconds after Africa/Cairo midnight while UTC is still on the previous calendar date.
     */
    public function test_t_rec_08_near_midnight_utc_rollover_recovery_is_deterministic(): void
    {
        // 2026-12-15 00:00:30 Africa/Cairo == 2026-12-14 22:00:30 UTC (different calendar date in UTC vs shop timezone!).
        $this->freezeRecoveryClock('2026-12-15 00:00:30', 'Africa/Cairo');
        $this->assertSame('2026-12-14', now('UTC')->toDateString());
        $this->assertSame('2026-12-15', now('Africa/Cairo')->toDateString());

        $shopB = $this->createRecoveryShopFixture('SHOP_BL_MID', 'Midnight Branchless Shop', hasBranches: false);
        $this->assertSame('2026-12-15', $shopB['business_date']);

        Sanctum::actingAs($shopB['owner']);
        $devRes = $this->postJson('/api/v1/sync/devices', [
            'device_code' => 'POS-BL-MID',
            'name' => 'Midnight POS Counter',
        ])->assertCreated();
        $deviceId = (int) $devRes->json('data.id');

        $manifest = app(ShopBackupService::class)->createBackup((int) $shopB['shop']->id, 'snap_bl_mid_pre');

        // Helper clamps minusSeconds=60 to start-of-day (00:00:00+02:00) so it stays strictly on 2026-12-15.
        $sameDayTs = $this->sameBusinessDayClientTimestamp($shopB, minusSeconds: 60);
        $this->assertSame('2026-12-15T00:00:00+02:00', $sameDayTs);

        Sanctum::actingAs($shopB['cashier']);
        $syncResp = $this->postJson('/api/v1/sync/operations', [
            'device_id' => $deviceId,
            'sequence_number' => 1,
            'operation_type' => 'sale',
            'client_operation_id' => 'cli-bl-mid-c1',
            'client_created_at' => $sameDayTs,
            'payload' => [
                'item_codes' => ['C1'],
                'payment_method' => 'cash',
                'invoice_number' => 'INV-BL-MID-1',
                'operation_number' => 'OP-BL-MID-1',
            ],
        ])->assertOk();
        $this->assertSame('succeeded', $syncResp->json('data.status'));
        $this->assertSame('2026-12-15', $syncResp->json('data.intended_business_date'));

        app(ReceiptDeliveryWorkerService::class)->processBatch(shopId: (int) $shopB['shop']->id, maxJobs: 10);

        Sanctum::actingAs($shopB['owner']);
        $closePre = $this->postJson('/api/v1/periods/close', [], ['Idempotency-Key' => 'idem-close-bl-mid-1'])->assertOk();
        $this->assertSame(12000, (int) $closePre->json('data.daily_closing.total_merchant_payable_gold_mg'));
        $preChecksum = (string) $closePre->json('data.daily_closing.snapshot_checksum');

        app(ShopRestoreService::class)->restore((int) $shopB['shop']->id, $manifest->snapshotId, (string) $shopB['shop']->code);

        $run = app(ShopRecoveryService::class)->execute((int) $shopB['shop']->id, $manifest->snapshotId, 'rec_bl_mid', $shopB['owner']);
        $report = app(CrossSourceReconciler::class)->reconcile((int) $shopB['shop']->id, $run, persistDiscrepancies: false, recordAudit: false);

        $this->assertSame(RecoveryRunStatus::COMPLETED, $run->status, $report->formatDiffReport());
        $this->assertSame(RecoveryVerdict::MATCHED, $run->verdict, $report->formatDiffReport());
        $this->assertTrue($report->matched, $report->formatDiffReport());

        $periodB1 = BusinessPeriod::query()->where('shop_id', $shopB['shop']->id)->where('period_number', 1)->firstOrFail();
        $ctxB = new OperatingContext((int) $shopB['shop']->id, $shopB['shop']->fresh(), false, OperatingScope::SHOP);
        $stmtB = app(BusinessPeriodService::class)->getPeriodStatement($ctxB, $periodB1);
        $this->assertTrue($stmtB['integrity_verified']);
        $this->assertSame($preChecksum, $stmtB['snapshot_checksum']);

        $this->resetRecoveryClock();
        $this->assertFalse(Carbon::hasTestNow());
        $this->assertFalse(CarbonImmutable::hasTestNow());
    }
}
