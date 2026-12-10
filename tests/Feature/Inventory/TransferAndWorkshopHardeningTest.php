<?php

namespace Tests\Feature\Inventory;

use App\Enums\BranchTransferStatus;
use App\Enums\GoldItemStatus;
use App\Enums\InventoryLocationType;
use App\Enums\OperatingScope;
use App\Enums\OwnershipType;
use App\Enums\RoleName;
use App\Enums\ScrapLotStatus;
use App\Enums\WastageStatus;
use App\Enums\WorkshopOrderStatus;
use App\Enums\WorkshopReceiptStatus;
use App\Exceptions\InventoryException;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\BranchTransferReceipt;
use App\Models\ConsignmentReceipt;
use App\Models\GoldItem;
use App\Models\InventoryMovement;
use App\Models\ScrapGoldLot;
use App\Models\Shop;
use App\Models\User;
use App\Models\WastageRecord;
use App\Models\WorkshopOrder;
use App\Models\WorkshopReceipt;
use App\Services\Inventory\BranchTransferService;
use App\Services\Inventory\ConsignmentService;
use App\Services\Inventory\ScrapGoldService;
use App\Services\Inventory\WorkshopService;
use App\Support\Tenancy\OperatingContext;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TransferAndWorkshopHardeningTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
    }

    public function test_l_aud_2_transfer_accept_and_cancel_enforce_post_lock_branch_context_and_reject_stale_models(): void
    {
        $shop = Shop::factory()->branched()->create(['code' => 'LAUD2-TRN']);
        $shop->settings()->create(['default_karat' => 21, 'allowed_wastage_mg' => 200]);
        $branch1 = Branch::factory()->for($shop)->main()->create(['code' => 'B1']);
        $branch2 = Branch::factory()->for($shop)->create(['code' => 'B2']);
        $branch3 = Branch::factory()->for($shop)->create(['code' => 'B3']);

        $owner = User::factory()->forShop($shop)->allBranches()->create();
        $owner->assignRole(RoleName::OWNER->value);

        $item1 = GoldItem::factory()->forBranch($shop->id, $branch1->id)->create(['code' => 'T2-I1', 'created_by' => $owner->id]);
        $item2 = GoldItem::factory()->forBranch($shop->id, $branch1->id)->create(['code' => 'T2-I2', 'created_by' => $owner->id]);

        $contextB1 = new OperatingContext(
            shopId: $shop->id,
            shop: $shop->load('settings'),
            hasBranches: true,
            scope: OperatingScope::BRANCH,
            branchId: $branch1->id,
            branch: $branch1,
        );
        $contextB2 = new OperatingContext(
            shopId: $shop->id,
            shop: $shop->load('settings'),
            hasBranches: true,
            scope: OperatingScope::BRANCH,
            branchId: $branch2->id,
            branch: $branch2,
        );

        /** @var BranchTransferService $transferService */
        $transferService = app(BranchTransferService::class);
        $transfer = $transferService->createTransfer($contextB1, [
            'transfer_number' => 'TRN-LAUD2',
            'to_branch_id' => $branch2->id,
            'item_ids' => [$item1->id, $item2->id],
        ], $owner);

        // 1) Wrong HTTP X-Branch-Id on accept (source Branch 1 or unrelated Branch 3) fails with 403
        Sanctum::actingAs($owner);
        $this->withHeaders([
            'Idempotency-Key' => 'laud2-bad-branch',
            'X-Branch-Id' => (string) $branch3->id,
        ])->postJson("/api/v1/inventory/transfers/{$transfer->id}/accept", [
            'receipt_number' => 'RCP-BAD',
            'item_ids' => [$item1->id],
        ])->assertForbidden()
            ->assertJsonPath('error_code', 'INVALID_OPERATING_BRANCH');

        $this->assertSame(0, BranchTransferReceipt::query()->forShop($shop->id)->count());

        // 2) Stale in-memory $transfer: DB row changed to_branch_id = Branch 3 while caller still passes $transfer with to_branch_id = Branch 2
        $staleTransfer = clone $transfer;
        DB::table('branch_transfers')->where('id', $transfer->id)->update(['to_branch_id' => $branch3->id]);

        try {
            $transferService->acceptItems($contextB2, $staleTransfer, [
                'receipt_number' => 'RCP-STALE-ACC',
                'item_ids' => [$item1->id],
            ], $owner);
            $this->fail('Expected post-lock INVALID_OPERATING_BRANCH when locked transfer destination differs from branch context.');
        } catch (InventoryException $e) {
            $this->assertSame('INVALID_OPERATING_BRANCH', $e->errorCode);
            $this->assertSame(403, $e->statusCode);
        }

        // Restore to_branch_id = Branch 2, then deactivate Branch 2 -> post-lock check inside acceptItems rejects inactive destination
        DB::table('branch_transfers')->where('id', $transfer->id)->update(['to_branch_id' => $branch2->id]);
        DB::table('branches')->where('id', $branch2->id)->update(['is_active' => false]);

        $shopContext = new OperatingContext(
            shopId: $shop->id,
            shop: $shop->fresh('settings'),
            hasBranches: true,
            scope: OperatingScope::SHOP,
            branchId: null,
            branch: null,
        );

        try {
            $transferService->acceptItems($shopContext, $transfer->fresh(), [
                'receipt_number' => 'RCP-INACTIVE-DEST',
                'item_ids' => [$item1->id],
            ], $owner);
            $this->fail('Expected post-lock INVALID_OPERATING_BRANCH when destination branch is inactive.');
        } catch (InventoryException $e) {
            $this->assertSame('INVALID_OPERATING_BRANCH', $e->errorCode);
            $this->assertSame(403, $e->statusCode);
        }

        // Reactivate Branch 2 and verify stale model test for cancelTransfer()
        DB::table('branches')->where('id', $branch2->id)->update(['is_active' => true]);
        $staleForCancel = $transfer->fresh();
        DB::table('branch_transfers')->where('id', $transfer->id)->update(['from_branch_id' => $branch3->id]);

        try {
            $transferService->cancelTransfer($contextB1, $staleForCancel, 'Stale source check', $owner);
            $this->fail('Expected post-lock INVALID_OPERATING_BRANCH when locked transfer source branch differs from operating context.');
        } catch (InventoryException $e) {
            $this->assertSame('INVALID_OPERATING_BRANCH', $e->errorCode);
            $this->assertSame(403, $e->statusCode);
        }

        DB::table('branch_transfers')->where('id', $transfer->id)->update(['from_branch_id' => $branch1->id]);
        $this->assertSame(BranchTransferStatus::IN_TRANSIT, $transfer->fresh()->status);
    }

    public function test_l_aud_2_transfer_cancellation_after_partial_acceptance_fails_cleanly(): void
    {
        $shop = Shop::factory()->branched()->create(['code' => 'LAUD2-PART']);
        $shop->settings()->create(['default_karat' => 21, 'allowed_wastage_mg' => 200]);
        $branch1 = Branch::factory()->for($shop)->main()->create(['code' => 'B1']);
        $branch2 = Branch::factory()->for($shop)->create(['code' => 'B2']);

        $owner = User::factory()->forShop($shop)->allBranches()->create();
        $owner->assignRole(RoleName::OWNER->value);

        $item1 = GoldItem::factory()->forBranch($shop->id, $branch1->id)->create(['code' => 'PA-1', 'created_by' => $owner->id]);
        $item2 = GoldItem::factory()->forBranch($shop->id, $branch1->id)->create(['code' => 'PA-2', 'created_by' => $owner->id]);

        Sanctum::actingAs($owner);
        $trnRes = $this->withHeaders(['Idempotency-Key' => 'pa-create', 'X-Branch-Id' => (string) $branch1->id])
            ->postJson('/api/v1/inventory/transfers', [
                'transfer_number' => 'TRN-PA',
                'to_branch_id' => $branch2->id,
                'item_ids' => [$item1->id, $item2->id],
            ])->assertCreated();
        $transferId = (int) $trnRes->json('data.id');

        // Accept first item only -> transfer becomes partially_accepted
        $this->withHeaders(['Idempotency-Key' => 'pa-acc-1', 'X-Branch-Id' => (string) $branch2->id])
            ->postJson("/api/v1/inventory/transfers/{$transferId}/accept", [
                'receipt_number' => 'RCP-PA-1',
                'item_ids' => [$item1->id],
            ])->assertOk()
            ->assertJsonPath('data.transfer.status', BranchTransferStatus::PARTIALLY_ACCEPTED->value);

        // Full cancellation MUST fail with 409 TRANSFER_ALREADY_PARTIALLY_ACCEPTED and preserve item/receipt states
        $this->withHeaders(['Idempotency-Key' => 'pa-cancel-fail', 'X-Branch-Id' => (string) $branch1->id])
            ->postJson("/api/v1/inventory/transfers/{$transferId}/cancel", [
                'reason' => 'Too late',
            ])->assertStatus(409)
            ->assertJsonPath('error_code', 'TRANSFER_ALREADY_PARTIALLY_ACCEPTED');

        $this->assertSame(GoldItemStatus::AVAILABLE, $item1->fresh()->status);
        $this->assertSame($branch2->id, $item1->fresh()->branch_id);
        $this->assertSame(GoldItemStatus::IN_TRANSIT, $item2->fresh()->status);
    }

    public function test_l_aud_2_workshop_receipt_rejects_inconsistent_locked_relationship_or_context_and_rolls_back(): void
    {
        $shop = Shop::factory()->branched()->create(['code' => 'LAUD2-WKS']);
        $shop->settings()->create(['default_karat' => 21, 'allowed_wastage_mg' => 200]);
        $branch1 = Branch::factory()->for($shop)->main()->create(['code' => 'B1']);
        $branch2 = Branch::factory()->for($shop)->create(['code' => 'B2']);

        $owner = User::factory()->forShop($shop)->allBranches()->create();
        $owner->assignRole(RoleName::OWNER->value);

        $contextB1 = new OperatingContext(
            shopId: $shop->id,
            shop: $shop->load('settings'),
            hasBranches: true,
            scope: OperatingScope::BRANCH,
            branchId: $branch1->id,
            branch: $branch1,
        );

        /** @var ScrapGoldService $scrapService */
        $scrapService = app(ScrapGoldService::class);
        /** @var WorkshopService $workshopService */
        $workshopService = app(WorkshopService::class);

        $lot = $scrapService->receiveScrap($contextB1, [
            'lot_code' => 'LOT-LAUD2',
            'karat' => 21,
            'weight_mg' => 10_000,
        ], $owner);

        $order = $workshopService->dispatchToWorkshop($contextB1, $lot, [
            'order_number' => 'WKS-LAUD2',
            'workshop_name' => 'Smith Bench',
            'sent_weight_mg' => 10_000,
        ], $owner);

        $movementsBefore = InventoryMovement::query()->forShop($shop->id)->count();

        // 1) Stale in-memory $order (DB row moved to Branch 2, while caller passes Branch 1 context and unlocked $order claiming Branch 1)
        $staleOrder = clone $order;
        DB::table('workshop_orders')->where('id', $order->id)->update(['branch_id' => $branch2->id]);

        try {
            $workshopService->receiveFromWorkshop($contextB1, $staleOrder, [
                'receipt_number' => 'WR-STALE-1',
                'items' => [['code' => 'L2-BAD-1', 'name' => 'Ring', 'karat' => 21, 'weight_mg' => 9_900]],
            ], $owner);
            $this->fail('Expected WORKSHOP_LINEAGE_MISMATCH due to lot/order branch mismatch inside lock.');
        } catch (InventoryException $e) {
            $this->assertSame('WORKSHOP_LINEAGE_MISMATCH', $e->errorCode);
            $this->assertSame(409, $e->statusCode);
        }

        // Restore order branch back to Branch 1, then test misclassified lot ownership_type inside lock
        DB::table('workshop_orders')->where('id', $order->id)->update(['branch_id' => $branch1->id]);
        DB::table('scrap_gold_lots')->where('id', $lot->id)->update(['ownership_type' => OwnershipType::CONSIGNMENT->value]);

        try {
            $workshopService->receiveFromWorkshop($contextB1, $order->fresh(), [
                'receipt_number' => 'WR-BAD-OWN',
                'items' => [['code' => 'L2-BAD-2', 'name' => 'Ring', 'karat' => 21, 'weight_mg' => 9_900]],
            ], $owner);
            $this->fail('Expected WORKSHOP_LINEAGE_MISMATCH due to non-shop-owned scrap lot inside lock.');
        } catch (InventoryException $e) {
            $this->assertSame('WORKSHOP_LINEAGE_MISMATCH', $e->errorCode);
            $this->assertSame(409, $e->statusCode);
        }

        // Assert zero partial writes occurred and clean retry after restoring valid ownership succeeds
        $this->assertSame(0, WorkshopReceipt::query()->forShop($shop->id)->count());
        $this->assertSame(0, WastageRecord::query()->forShop($shop->id)->count());
        $this->assertSame(0, GoldItem::query()->forShop($shop->id)->count());
        $this->assertSame($movementsBefore, InventoryMovement::query()->forShop($shop->id)->count());
        $this->assertSame(WorkshopOrderStatus::DISPATCHED, $order->fresh()->status);

        DB::table('scrap_gold_lots')->where('id', $lot->id)->update(['ownership_type' => OwnershipType::SHOP_OWNED->value]);
        $validReceipt = $workshopService->receiveFromWorkshop($contextB1, $order->fresh(), [
            'receipt_number' => 'WR-VALID-OK',
            'items' => [['code' => 'L2-GOOD', 'name' => 'Ring', 'karat' => 21, 'weight_mg' => 9_900]],
        ], $owner);

        $this->assertSame(1, $validReceipt->items->count());
        $this->assertSame(ScrapGoldLot::findOrFail($lot->id)->in_workshop_weight_mg, 0);
    }

    public function test_f_aud_3_approve_wastage_rejects_invalid_ownership_status_lineage_and_item_state_with_full_rollback(): void
    {
        $shop = Shop::factory()->branched()->create(['code' => 'FAUD3-APP']);
        $shop->settings()->create(['default_karat' => 21, 'allowed_wastage_mg' => 200]);
        $branch1 = Branch::factory()->for($shop)->main()->create(['code' => 'B1']);
        $branch2 = Branch::factory()->for($shop)->create(['code' => 'B2']);

        $owner = User::factory()->forShop($shop)->allBranches()->create();
        $owner->assignRole(RoleName::OWNER->value);

        $contextB1 = new OperatingContext(
            shopId: $shop->id,
            shop: $shop->load('settings'),
            hasBranches: true,
            scope: OperatingScope::BRANCH,
            branchId: $branch1->id,
            branch: $branch1,
        );

        /** @var ScrapGoldService $scrapService */
        $scrapService = app(ScrapGoldService::class);
        /** @var WorkshopService $workshopService */
        $workshopService = app(WorkshopService::class);

        $lot = $scrapService->receiveScrap($contextB1, [
            'lot_code' => 'FAUD3-LOT',
            'karat' => 21,
            'weight_mg' => 10_000,
        ], $owner);
        $otherLot = $scrapService->receiveScrap($contextB1, [
            'lot_code' => 'FAUD3-LOT-OTHER',
            'karat' => 21,
            'weight_mg' => 5_000,
        ], $owner);

        $order = $workshopService->dispatchToWorkshop($contextB1, $lot, [
            'order_number' => 'WKS-FAUD3',
            'workshop_name' => 'Approval Bench',
            'sent_weight_mg' => 10_000,
        ], $owner);

        // Return 9,700 mg -> 300 mg wastage > 200 mg threshold -> pending owner approval
        $receipt = $workshopService->receiveFromWorkshop($contextB1, $order, [
            'receipt_number' => 'WR-FAUD3',
            'items' => [
                ['code' => 'F3-P1', 'name' => 'Pending Ring', 'karat' => 21, 'weight_mg' => 9_700],
            ],
        ], $owner);

        $wastage = $receipt->wastageRecord;
        $item = $receipt->items->firstOrFail();

        $movementsBefore = InventoryMovement::query()->forShop($shop->id)->count();
        $auditLogsBefore = AuditLog::query()->forShop($shop->id)->count();

        $assertNoApprovalSideEffects = function () use ($shop, $wastage, $receipt, $order, $movementsBefore, $auditLogsBefore): void {
            $this->assertSame(WastageStatus::PENDING_APPROVAL, $wastage->fresh()->status);
            $this->assertSame($movementsBefore, InventoryMovement::query()->forShop($shop->id)->count());
            $this->assertSame($auditLogsBefore, AuditLog::query()->forShop($shop->id)->count());
            $this->assertNull($wastage->fresh()->approved_at);
            $this->assertSame(0, InventoryMovement::query()->forShop($shop->id)->where('source_type', WastageRecord::class)->count());
            $this->assertNotNull($receipt->fresh());
            $this->assertNotNull($order->fresh());
        };

        // 1) Non-shop-owned scrap lot -> 409 WORKSHOP_LINEAGE_MISMATCH + full rollback
        DB::table('scrap_gold_lots')->where('id', $lot->id)->update(['ownership_type' => OwnershipType::CONSIGNMENT->value]);
        try {
            $workshopService->approveWastage($contextB1, $wastage->fresh(), 'Should fail', $owner);
            $this->fail('Expected WORKSHOP_LINEAGE_MISMATCH for non-shop-owned scrap lot.');
        } catch (InventoryException $e) {
            $this->assertSame('WORKSHOP_LINEAGE_MISMATCH', $e->errorCode);
            $this->assertSame(409, $e->statusCode);
        }
        $assertNoApprovalSideEffects();
        $this->assertSame(GoldItemStatus::PENDING_APPROVAL, $item->fresh()->status);
        DB::table('scrap_gold_lots')->where('id', $lot->id)->update(['ownership_type' => OwnershipType::SHOP_OWNED->value]);

        // 2) Inconsistent locked order/receipt status -> 409 WORKSHOP_LINEAGE_MISMATCH + full rollback
        DB::table('workshop_orders')->where('id', $order->id)->update(['status' => WorkshopOrderStatus::COMPLETED->value]);
        try {
            $workshopService->approveWastage($contextB1, $wastage->fresh(), 'Should fail', $owner);
            $this->fail('Expected WORKSHOP_LINEAGE_MISMATCH for inconsistent order status.');
        } catch (InventoryException $e) {
            $this->assertSame('WORKSHOP_LINEAGE_MISMATCH', $e->errorCode);
            $this->assertSame(409, $e->statusCode);
        }
        $assertNoApprovalSideEffects();
        DB::table('workshop_orders')->where('id', $order->id)->update(['status' => WorkshopOrderStatus::PENDING_OWNER_APPROVAL->value]);

        DB::table('workshop_receipts')->where('id', $receipt->id)->update(['status' => WorkshopReceiptStatus::APPROVED->value]);
        try {
            $workshopService->approveWastage($contextB1, $wastage->fresh(), 'Should fail', $owner);
            $this->fail('Expected WORKSHOP_LINEAGE_MISMATCH for inconsistent receipt status.');
        } catch (InventoryException $e) {
            $this->assertSame('WORKSHOP_LINEAGE_MISMATCH', $e->errorCode);
            $this->assertSame(409, $e->statusCode);
        }
        $assertNoApprovalSideEffects();
        DB::table('workshop_receipts')->where('id', $receipt->id)->update(['status' => WorkshopReceiptStatus::PENDING_OWNER_APPROVAL->value]);

        // 3) Inconsistent receipt/order/scrap lineage (receipt branch moved + item source_scrap_lot_id mismatch)
        DB::table('workshop_receipts')->where('id', $receipt->id)->update(['branch_id' => $branch2->id]);
        try {
            $workshopService->approveWastage($contextB1, $wastage->fresh(), 'Should fail', $owner);
            $this->fail('Expected WORKSHOP_LINEAGE_MISMATCH for receipt branch lineage mismatch.');
        } catch (InventoryException $e) {
            $this->assertSame('WORKSHOP_LINEAGE_MISMATCH', $e->errorCode);
            $this->assertSame(409, $e->statusCode);
        }
        $assertNoApprovalSideEffects();
        DB::table('workshop_receipts')->where('id', $receipt->id)->update(['branch_id' => $branch1->id]);

        DB::table('gold_items')->where('id', $item->id)->update(['source_scrap_lot_id' => $otherLot->id]);
        try {
            $workshopService->approveWastage($contextB1, $wastage->fresh(), 'Should fail', $owner);
            $this->fail('Expected WORKSHOP_LINEAGE_MISMATCH for item scrap lot lineage mismatch.');
        } catch (InventoryException $e) {
            $this->assertSame('WORKSHOP_LINEAGE_MISMATCH', $e->errorCode);
            $this->assertSame(409, $e->statusCode);
        }
        $assertNoApprovalSideEffects();
        DB::table('gold_items')->where('id', $item->id)->update(['source_scrap_lot_id' => $lot->id]);

        // 4) Inconsistent pending item status -> 409 WORKSHOP_LINEAGE_MISMATCH + full rollback
        DB::table('gold_items')->where('id', $item->id)->update([
            'status' => GoldItemStatus::AVAILABLE->value,
            'location_type' => InventoryLocationType::BRANCH->value,
        ]);
        try {
            $workshopService->approveWastage($contextB1, $wastage->fresh(), 'Should fail', $owner);
            $this->fail('Expected WORKSHOP_LINEAGE_MISMATCH for inconsistent item status.');
        } catch (InventoryException $e) {
            $this->assertSame('WORKSHOP_LINEAGE_MISMATCH', $e->errorCode);
            $this->assertSame(409, $e->statusCode);
        }
        $assertNoApprovalSideEffects();

        // Restore clean item state -> approval succeeds atomically
        DB::table('gold_items')->where('id', $item->id)->update([
            'status' => GoldItemStatus::PENDING_APPROVAL->value,
            'location_type' => InventoryLocationType::PENDING_APPROVAL->value,
        ]);

        $approved = $workshopService->approveWastage($contextB1, $wastage->fresh(), 'Clean approval', $owner);
        $this->assertSame(WastageStatus::APPROVED, $approved->status);
        $this->assertSame(GoldItemStatus::AVAILABLE, $item->fresh()->status);
        $this->assertSame(WorkshopOrderStatus::COMPLETED, $order->fresh()->status);
        $this->assertSame(WorkshopReceiptStatus::APPROVED, $receipt->fresh()->status);
    }

    public function test_f_aud_3_dispatch_and_intake_enforce_post_lock_ownership_active_branch_and_branchless_rules(): void
    {
        $shop = Shop::factory()->branched()->create(['code' => 'FAUD3-INT']);
        $shop->settings()->create(['default_karat' => 21, 'allowed_wastage_mg' => 200]);
        $branch1 = Branch::factory()->for($shop)->main()->create(['code' => 'B1', 'is_active' => true]);

        $owner = User::factory()->forShop($shop)->allBranches()->create();
        $owner->assignRole(RoleName::OWNER->value);

        $contextB1 = new OperatingContext(
            shopId: $shop->id,
            shop: $shop->load('settings'),
            hasBranches: true,
            scope: OperatingScope::BRANCH,
            branchId: $branch1->id,
            branch: $branch1,
        );

        /** @var ScrapGoldService $scrapService */
        $scrapService = app(ScrapGoldService::class);
        /** @var ConsignmentService $consignmentService */
        $consignmentService = app(ConsignmentService::class);
        /** @var WorkshopService $workshopService */
        $workshopService = app(WorkshopService::class);

        // 1) Valid active-branch scrap & consignment intake succeed cleanly
        $lot = $scrapService->receiveScrap($contextB1, [
            'lot_code' => 'F3-ACT-LOT',
            'karat' => 21,
            'weight_mg' => 10_000,
        ], $owner);
        $this->assertSame($branch1->id, $lot->branch_id);

        $conReceipt = $consignmentService->receiveConsignment($contextB1, [
            'receipt_number' => 'F3-ACT-CON',
            'merchant_code' => 'MRC-F3',
            'merchant_name' => 'Active Branch Merchant',
            'items' => [
                ['code' => 'F3-CON-1', 'name' => 'Active Consigned Ring', 'karat' => 21, 'weight_mg' => 3_000],
            ],
        ], $owner);
        $this->assertSame($branch1->id, $conReceipt->branch_id);

        // 2) dispatchToWorkshop() with invalid ownership_type -> 409 WORKSHOP_LINEAGE_MISMATCH + rollback
        $movementsBefore = InventoryMovement::query()->forShop($shop->id)->count();
        DB::table('scrap_gold_lots')->where('id', $lot->id)->update(['ownership_type' => OwnershipType::CONSIGNMENT->value]);

        try {
            $workshopService->dispatchToWorkshop($contextB1, $lot->fresh(), [
                'order_number' => 'WKS-BAD-OWN',
                'workshop_name' => 'Rejected Bench',
                'sent_weight_mg' => 5_000,
            ], $owner);
            $this->fail('Expected WORKSHOP_LINEAGE_MISMATCH when dispatching non-shop-owned scrap lot.');
        } catch (InventoryException $e) {
            $this->assertSame('WORKSHOP_LINEAGE_MISMATCH', $e->errorCode);
            $this->assertSame(409, $e->statusCode);
        }

        $this->assertSame(0, WorkshopOrder::query()->forShop($shop->id)->count());
        $this->assertSame(10_000, $lot->fresh()->available_weight_mg);
        $this->assertSame($movementsBefore, InventoryMovement::query()->forShop($shop->id)->count());

        // Restore ownership, corrupt lot status to DEPLETED while available_weight_mg > 0 -> 409 + rollback
        DB::table('scrap_gold_lots')->where('id', $lot->id)->update([
            'ownership_type' => OwnershipType::SHOP_OWNED->value,
            'status' => ScrapLotStatus::DEPLETED->value,
        ]);
        try {
            $workshopService->dispatchToWorkshop($contextB1, $lot->fresh(), [
                'order_number' => 'WKS-BAD-STAT',
                'workshop_name' => 'Rejected Bench',
                'sent_weight_mg' => 5_000,
            ], $owner);
            $this->fail('Expected WORKSHOP_LINEAGE_MISMATCH for depleted lot status.');
        } catch (InventoryException $e) {
            $this->assertSame('WORKSHOP_LINEAGE_MISMATCH', $e->errorCode);
            $this->assertSame(409, $e->statusCode);
        }
        $this->assertSame(0, WorkshopOrder::query()->forShop($shop->id)->count());
        DB::table('scrap_gold_lots')->where('id', $lot->id)->update(['status' => ScrapLotStatus::AVAILABLE->value]);

        // 3) Branch deactivated AFTER pre-lock OperatingContext resolution -> post-lock checks reject scrap & consignment intake
        DB::table('branches')->where('id', $branch1->id)->update(['is_active' => false]);

        $lotsBefore = ScrapGoldLot::query()->forShop($shop->id)->count();
        $consignBefore = ConsignmentReceipt::query()->forShop($shop->id)->count();
        $itemsBefore = GoldItem::query()->forShop($shop->id)->count();
        $movesBeforeDeact = InventoryMovement::query()->forShop($shop->id)->count();

        try {
            $scrapService->receiveScrap($contextB1, [
                'lot_code' => 'F3-INACT-LOT',
                'karat' => 21,
                'weight_mg' => 5_000,
            ], $owner);
            $this->fail('Expected INVALID_OPERATING_BRANCH for scrap intake into deactivated branch.');
        } catch (InventoryException $e) {
            $this->assertSame('INVALID_OPERATING_BRANCH', $e->errorCode);
            $this->assertSame(403, $e->statusCode);
        }

        try {
            $consignmentService->receiveConsignment($contextB1, [
                'receipt_number' => 'F3-INACT-CON',
                'merchant_code' => 'MRC-INACT',
                'merchant_name' => 'Inactive Branch Merchant',
                'items' => [
                    ['code' => 'F3-CON-FAIL', 'name' => 'Rejected Piece', 'karat' => 21, 'weight_mg' => 2_000],
                ],
            ], $owner);
            $this->fail('Expected INVALID_OPERATING_BRANCH for consignment intake into deactivated branch.');
        } catch (InventoryException $e) {
            $this->assertSame('INVALID_OPERATING_BRANCH', $e->errorCode);
            $this->assertSame(403, $e->statusCode);
        }

        $this->assertSame($lotsBefore, ScrapGoldLot::query()->forShop($shop->id)->count());
        $this->assertSame($consignBefore, ConsignmentReceipt::query()->forShop($shop->id)->count());
        $this->assertSame($itemsBefore, GoldItem::query()->forShop($shop->id)->count());
        $this->assertSame($movesBeforeDeact, InventoryMovement::query()->forShop($shop->id)->count());

        // 4) Valid branchless shop intake succeeds cleanly (branch_id = NULL)
        $blShop = Shop::factory()->branchless()->create(['code' => 'FAUD3-BL']);
        $blShop->settings()->create(['default_karat' => 21, 'allowed_wastage_mg' => 200]);
        $blOwner = User::factory()->forShop($blShop)->create();
        $blOwner->assignRole(RoleName::OWNER->value);

        $blContext = new OperatingContext(
            shopId: $blShop->id,
            shop: $blShop->load('settings'),
            hasBranches: false,
            scope: OperatingScope::SHOP,
            branchId: null,
            branch: null,
        );

        $blLot = $scrapService->receiveScrap($blContext, [
            'lot_code' => 'F3-BL-LOT',
            'karat' => 21,
            'weight_mg' => 8_000,
        ], $blOwner);
        $this->assertNull($blLot->branch_id);

        $blCon = $consignmentService->receiveConsignment($blContext, [
            'receipt_number' => 'F3-BL-CON',
            'merchant_code' => 'MRC-BL3',
            'merchant_name' => 'Branchless Partner',
            'items' => [
                ['code' => 'F3-BL-ITEM', 'name' => 'Branchless Ring', 'karat' => 21, 'weight_mg' => 4_000],
            ],
        ], $blOwner);
        $this->assertNull($blCon->branch_id);
        $this->assertCount(1, $blCon->items);
    }
}
