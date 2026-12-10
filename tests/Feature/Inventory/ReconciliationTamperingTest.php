<?php

namespace Tests\Feature\Inventory;

use App\Enums\GoldItemStatus;
use App\Enums\InventoryLocationType;
use App\Enums\InventoryMovementType;
use App\Enums\OwnershipType;
use App\Enums\PermissionName;
use App\Enums\RoleName;
use App\Models\Branch;
use App\Models\ConsignmentReceipt;
use App\Models\GoldItem;
use App\Models\InventoryMovement;
use App\Models\Shop;
use App\Models\User;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ReconciliationTamperingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
    }

    public function test_h1_reconciliation_detects_status_and_ownership_tampering_and_supports_future_outflow_movements(): void
    {
        $shop = Shop::factory()->branchless()->create(['code' => 'H1-SHOP']);
        $shop->settings()->create(['default_karat' => 21, 'allowed_wastage_mg' => 200]);

        $owner = User::factory()->forShop($shop)->create();
        $owner->assignRole(RoleName::OWNER->value);

        Sanctum::actingAs($owner);

        $scrapRes = $this->withHeaders(['Idempotency-Key' => 'h1-scrap'])
            ->postJson('/api/v1/inventory/scrap-lots', [
                'lot_code' => 'H1-LOT',
                'karat' => 21,
                'weight_mg' => 15_000,
            ])->assertCreated();

        $orderRes = $this->withHeaders(['Idempotency-Key' => 'h1-order'])
            ->postJson('/api/v1/inventory/scrap-lots/'.$scrapRes->json('data.id').'/workshop-orders', [
                'order_number' => 'WKS-H1',
                'workshop_name' => 'H1 Workshop',
                'sent_weight_mg' => 15_000,
            ])->assertCreated();

        $receiptRes = $this->withHeaders(['Idempotency-Key' => 'h1-rec'])
            ->postJson('/api/v1/inventory/workshop-orders/'.$orderRes->json('data.id').'/receipts', [
                'receipt_number' => 'WR-H1',
                'items' => [
                    ['code' => 'H1-OWN-1', 'name' => 'Ring', 'karat' => 21, 'weight_mg' => 9_900],
                    ['code' => 'H1-OWN-2', 'name' => 'Bracelet', 'karat' => 21, 'weight_mg' => 5_000],
                ],
            ])->assertCreated();

        $ownedItemId = (int) $receiptRes->json('data.items.0.id');

        $consignRes = $this->withHeaders(['Idempotency-Key' => 'h1-con'])
            ->postJson('/api/v1/inventory/consignments', [
                'receipt_number' => 'CON-H1',
                'merchant_code' => 'MRC-H1',
                'merchant_name' => 'H1 Merchant',
                'items' => [
                    ['code' => 'H1-CON-1', 'name' => 'Consigned Piece', 'karat' => 21, 'weight_mg' => 4_000],
                ],
            ])->assertCreated();

        $consignedItemId = (int) $consignRes->json('data.items.0.id');

        // Baseline clean reconciliation
        $this->getJson('/api/v1/inventory/reconciliation')
            ->assertOk()
            ->assertJsonPath('data.is_balanced', true)
            ->assertJsonPath('data.discrepancies', []);

        // 1) Directly flip owned item status to 'sold' in DB without SALE movement -> MUST detect & NOT auto-repair
        DB::table('gold_items')->where('id', $ownedItemId)->update([
            'status' => GoldItemStatus::SOLD->value,
        ]);

        $soldTamper = $this->getJson('/api/v1/inventory/reconciliation')->assertOk();
        $soldTamper->assertJsonPath('data.is_balanced', false)
            ->assertJsonPath('data.shop_owned.expected_conserved_gold_mg', 14_900)
            ->assertJsonPath('data.shop_owned.actual_conserved_gold_mg', 5_000)
            ->assertJsonPath('data.shop_owned.discrepancy_mg', -9_900);

        $types = collect($soldTamper->json('data.discrepancies'))->pluck('type')->all();
        $this->assertContains('SHOP_OWNED_WEIGHT_MISMATCH', $types);
        $this->assertContains('ITEM_MISSING_OUTFLOW_MOVEMENT', $types);
        // Must NOT silently repair DB status back to available
        $this->assertSame(GoldItemStatus::SOLD->value, GoldItem::findOrFail($ownedItemId)->status->value);

        // 2) Directly flip owned item status to 'melted_scrap' without outflow movement
        DB::table('gold_items')->where('id', $ownedItemId)->update([
            'status' => GoldItemStatus::MELTED_SCRAP->value,
        ]);

        $meltedTamper = $this->getJson('/api/v1/inventory/reconciliation')->assertOk();
        $meltedTamper->assertJsonPath('data.is_balanced', false);
        $this->assertContains(
            'ITEM_MISSING_OUTFLOW_MOVEMENT',
            collect($meltedTamper->json('data.discrepancies'))->pluck('type')->all()
        );

        // 3) Flip item to 'pending_approval' (non-outflow tampering) -> ITEM_STATUS_MISMATCH
        DB::table('gold_items')->where('id', $ownedItemId)->update([
            'status' => GoldItemStatus::PENDING_APPROVAL->value,
        ]);

        $pendingTamper = $this->getJson('/api/v1/inventory/reconciliation')->assertOk();
        $pendingTamper->assertJsonPath('data.is_balanced', false);
        $pendingTypes = collect($pendingTamper->json('data.discrepancies'))->pluck('type')->all();
        $this->assertContains('ITEM_STATUS_MISMATCH', $pendingTypes);
        $this->assertContains('ITEM_STATUS_LOCATION_INCONSISTENCY', $pendingTypes);

        // Restore owned item cleanly
        DB::table('gold_items')->where('id', $ownedItemId)->update([
            'status' => GoldItemStatus::AVAILABLE->value,
        ]);

        // 4) Directly flip consigned item status to 'returned_to_merchant' without CONSIGNMENT_RETURNED movement
        DB::table('gold_items')->where('id', $consignedItemId)->update([
            'status' => GoldItemStatus::RETURNED_TO_MERCHANT->value,
        ]);

        $returnTamper = $this->getJson('/api/v1/inventory/reconciliation')->assertOk();
        $returnTamper->assertJsonPath('data.is_balanced', false)
            ->assertJsonPath('data.consignment.discrepancy_mg', -4_000);
        $returnTypes = collect($returnTamper->json('data.discrepancies'))->pluck('type')->all();
        $this->assertContains('CONSIGNMENT_WEIGHT_MISMATCH', $returnTypes);
        $this->assertContains('ITEM_MISSING_OUTFLOW_MOVEMENT', $returnTypes);

        // 5) Restore status and tamper ownership_type directly on consigned item
        DB::table('gold_items')->where('id', $consignedItemId)->update([
            'status' => GoldItemStatus::AVAILABLE->value,
            'ownership_type' => OwnershipType::SHOP_OWNED->value,
        ]);

        $ownershipTamper = $this->getJson('/api/v1/inventory/reconciliation')->assertOk();
        $ownershipTamper->assertJsonPath('data.is_balanced', false);
        $this->assertContains(
            'ITEM_OWNERSHIP_MISMATCH',
            collect($ownershipTamper->json('data.discrepancies'))->pluck('type')->all()
        );

        // Restore ownership cleanly and verify future Phase 2 SALE outflow readiness
        DB::table('gold_items')->where('id', $consignedItemId)->update([
            'ownership_type' => OwnershipType::CONSIGNMENT->value,
        ]);

        InventoryMovement::query()->create([
            'shop_id' => $shop->id,
            'movement_key' => InventoryMovement::buildMovementKey(GoldItem::class, $ownedItemId, InventoryMovementType::SALE, $ownedItemId),
            'movement_type' => InventoryMovementType::SALE,
            'ownership_type' => OwnershipType::SHOP_OWNED,
            'karat' => 21,
            'weight_mg' => 9_900,
            'gold_item_id' => $ownedItemId,
            'from_location_type' => InventoryLocationType::SHOP,
            'to_location_type' => InventoryLocationType::SOLD,
            'source_type' => GoldItem::class,
            'source_id' => $ownedItemId,
            'actor_user_id' => $owner->id,
        ]);
        DB::table('gold_items')->where('id', $ownedItemId)->update([
            'status' => GoldItemStatus::SOLD->value,
            'location_type' => InventoryLocationType::SOLD->value,
            'branch_id' => null,
        ]);

        $this->getJson('/api/v1/inventory/reconciliation')
            ->assertOk()
            ->assertJsonPath('data.is_balanced', true)
            ->assertJsonPath('data.discrepancies', [])
            ->assertJsonPath('data.shop_owned.sold_mg', 9_900)
            ->assertJsonPath('data.shop_owned.expected_conserved_gold_mg', 5_000)
            ->assertJsonPath('data.shop_owned.actual_conserved_gold_mg', 5_000);
    }

    public function test_h2_branch_scoped_reconciliation_detects_authorized_tampering_and_hides_unauthorized_branches(): void
    {
        $shop = Shop::factory()->branched()->create(['code' => 'H2-SHOP']);
        $shop->settings()->create(['default_karat' => 21, 'allowed_wastage_mg' => 200]);
        $branch1 = Branch::factory()->for($shop)->main()->create(['code' => 'BR-01', 'name' => 'Branch One']);
        $branch2 = Branch::factory()->for($shop)->create(['code' => 'BR-02', 'name' => 'Branch Two']);

        $owner = User::factory()->forShop($shop)->allBranches()->create();
        $owner->assignRole(RoleName::OWNER->value);

        $reconRoleB1 = Role::findOrCreate('branch_recon_viewer', 'sanctum');
        $reconRoleB1->givePermissionTo([
            PermissionName::INVENTORY_VIEW->value,
            PermissionName::RECOVERY_RECONCILE->value,
        ]);

        $managerB1 = User::factory()->forShop($shop)->create();
        $managerB1->assignRole($reconRoleB1);
        $managerB1->branches()->attach($branch1->id, ['shop_id' => $shop->id, 'is_default' => true, 'is_active' => true]);

        Sanctum::actingAs($owner);

        // Branch 1 workflow: Lot -> Order 1 (approved -> item B1-1 + transfer B1->B2) + Order 2 (pending approval item B1-PEND)
        $b1Scrap1 = $this->withHeaders(['Idempotency-Key' => 'b1-s1', 'X-Branch-Id' => (string) $branch1->id])
            ->postJson('/api/v1/inventory/scrap-lots', [
                'lot_code' => 'B1-LOT-1',
                'karat' => 21,
                'weight_mg' => 20_000,
            ])->assertCreated();

        $b1Order1 = $this->withHeaders(['Idempotency-Key' => 'b1-o1', 'X-Branch-Id' => (string) $branch1->id])
            ->postJson('/api/v1/inventory/scrap-lots/'.$b1Scrap1->json('data.id').'/workshop-orders', [
                'order_number' => 'WKS-B1-1',
                'workshop_name' => 'B1 Smith',
                'sent_weight_mg' => 10_000,
            ])->assertCreated();

        $b1Rec1 = $this->withHeaders(['Idempotency-Key' => 'b1-r1'])
            ->postJson('/api/v1/inventory/workshop-orders/'.$b1Order1->json('data.id').'/receipts', [
                'receipt_number' => 'WR-B1-1',
                'items' => [
                    ['code' => 'B1-AVL', 'name' => 'B1 Available', 'karat' => 21, 'weight_mg' => 6_000],
                    ['code' => 'B1-TRN', 'name' => 'B1 Transit', 'karat' => 21, 'weight_mg' => 3_900],
                ],
            ])->assertCreated();

        $b1AvailableId = (int) $b1Rec1->json('data.items.0.id');
        $b1TransitId = (int) $b1Rec1->json('data.items.1.id');

        // Dispatch second half with excess wastage (left pending approval at Branch 1)
        $b1Order2 = $this->withHeaders(['Idempotency-Key' => 'b1-o2', 'X-Branch-Id' => (string) $branch1->id])
            ->postJson('/api/v1/inventory/scrap-lots/'.$b1Scrap1->json('data.id').'/workshop-orders', [
                'order_number' => 'WKS-B1-2',
                'workshop_name' => 'B1 Smith 2',
                'sent_weight_mg' => 10_000,
            ])->assertCreated();

        $this->withHeaders(['Idempotency-Key' => 'b1-r2'])
            ->postJson('/api/v1/inventory/workshop-orders/'.$b1Order2->json('data.id').'/receipts', [
                'receipt_number' => 'WR-B1-2',
                'items' => [
                    ['code' => 'B1-PEND', 'name' => 'B1 Pending', 'karat' => 21, 'weight_mg' => 9_700],
                ],
            ])->assertCreated();

        // Transfer B1-TRN (3,900 mg) to Branch 2 (remains in transit)
        $this->withHeaders(['Idempotency-Key' => 'b1-trn', 'X-Branch-Id' => (string) $branch1->id])
            ->postJson('/api/v1/inventory/transfers', [
                'transfer_number' => 'TRN-B1-B2',
                'to_branch_id' => $branch2->id,
                'item_ids' => [$b1TransitId],
            ])->assertCreated();

        // Independent Branch 2 inventory that Manager B1 must NEVER see
        $b2Con = $this->withHeaders(['Idempotency-Key' => 'b2-con', 'X-Branch-Id' => (string) $branch2->id])
            ->postJson('/api/v1/inventory/consignments', [
                'receipt_number' => 'CON-B2-SECRET',
                'merchant_code' => 'MRC-B2',
                'merchant_name' => 'B2 Secret Merchant',
                'items' => [
                    ['code' => 'B2-SECRET-ITEM', 'name' => 'Secret B2 Item', 'karat' => 21, 'weight_mg' => 8_000],
                ],
            ])->assertCreated();
        $b2ItemId = (int) $b2Con->json('data.items.0.id');

        // Switch to Branch 1 Manager
        $this->flushHeaders();
        Sanctum::actingAs($managerB1);

        $cleanB1 = $this->getJson('/api/v1/inventory/reconciliation')->assertOk();
        $cleanB1->assertJsonPath('data.scope', 'branch_restricted')
            ->assertJsonPath('data.is_balanced', true)
            ->assertJsonPath('data.discrepancies', [])
            ->assertJsonPath('data.pending_approval.items_mg', 9_700)
            ->assertJsonPath('data.pending_approval.wastage_mg', 300)
            ->assertJsonPath('data.in_transit.outgoing_mg', 3_900)
            ->assertJsonPath('data.in_transit.total_mg', 3_900)
            ->assertJsonPath('data.physical_display.available_shop_owned_mg', 6_000);

        $rawCleanJson = json_encode($cleanB1->json(), JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('Branch Two', $rawCleanJson);
        $this->assertStringNotContainsString('8000', $rawCleanJson);
        $this->assertStringNotContainsString('B2-SECRET', $rawCleanJson);

        // Tamper UNAUTHORIZED Branch 2 item in DB -> Manager B1 still sees ZERO Branch 2 data & is_balanced = true
        DB::table('gold_items')->where('id', $b2ItemId)->update([
            'status' => GoldItemStatus::SOLD->value,
        ]);

        $stillCleanB1 = $this->getJson('/api/v1/inventory/reconciliation')->assertOk();
        $stillCleanB1->assertJsonPath('data.is_balanced', true)
            ->assertJsonPath('data.discrepancies', []);

        $rawLeakCheck = json_encode($stillCleanB1->json(), JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('B2-SECRET-ITEM', $rawLeakCheck);

        // Meanwhile Owner immediately sees Branch 2's tampering
        Sanctum::actingAs($owner);
        $ownerRes = $this->getJson('/api/v1/inventory/reconciliation')->assertOk();
        $ownerRes->assertJsonPath('data.is_balanced', false);
        $this->assertContains('B2-SECRET-ITEM', collect($ownerRes->json('data.discrepancies'))->pluck('item_code')->all());

        // Fix Branch 2 back so shop is balanced, then tamper Branch 1 item (location + status + missing movement + transfer mismatch)
        DB::table('gold_items')->where('id', $b2ItemId)->update(['status' => GoldItemStatus::AVAILABLE->value]);

        // Add orphaned Branch 1 item without movement history + tamper B1-AVL status
        $orphanItem = GoldItem::factory()->forBranch($shop->id, $branch1->id)->create([
            'code' => 'B1-ORPHAN',
            'weight_mg' => 1_200,
            'created_by' => $owner->id,
        ]);
        DB::table('gold_items')->where('id', $b1AvailableId)->update([
            'status' => GoldItemStatus::SOLD->value,
        ]);

        Sanctum::actingAs($managerB1);
        $tamperedB1 = $this->getJson('/api/v1/inventory/reconciliation')->assertOk();
        $tamperedB1->assertJsonPath('data.is_balanced', false);
        $b1DiscrepancyTypes = collect($tamperedB1->json('data.discrepancies'))->pluck('type')->all();
        $this->assertContains('ITEM_MISSING_MOVEMENT_HISTORY', $b1DiscrepancyTypes);
        $this->assertContains('ITEM_MISSING_OUTFLOW_MOVEMENT', $b1DiscrepancyTypes);

        // Remove orphan via soft-clean test? Even easier: clean check on B1-TRN status reset while transfer IN_TRANSIT
        DB::table('gold_items')->where('id', $orphanItem->id)->update(['deleted_at' => now()]);
        DB::table('gold_items')->where('id', $b1AvailableId)->update(['status' => GoldItemStatus::AVAILABLE->value]);
        DB::table('gold_items')->where('id', $b1TransitId)->update([
            'status' => GoldItemStatus::AVAILABLE->value,
            'location_type' => InventoryLocationType::BRANCH->value,
            'in_transit_transfer_id' => null,
        ]);

        $transferTamperB1 = $this->getJson('/api/v1/inventory/reconciliation')->assertOk();
        $transferTamperB1->assertJsonPath('data.is_balanced', false);
        $this->assertContains(
            'TRANSFER_ITEM_STATE_MISMATCH',
            collect($transferTamperB1->json('data.discrepancies'))->pluck('type')->all()
        );
    }

    public function test_m1_reconciliation_detects_scrap_workshop_internal_tampering_even_when_sums_appear_constant(): void
    {
        $shop = Shop::factory()->branchless()->create(['code' => 'M1-SHOP']);
        $shop->settings()->create(['default_karat' => 21, 'allowed_wastage_mg' => 200]);
        $owner = User::factory()->forShop($shop)->create();
        $owner->assignRole(RoleName::OWNER->value);

        Sanctum::actingAs($owner);

        $scrapRes = $this->withHeaders(['Idempotency-Key' => 'm1-s1'])
            ->postJson('/api/v1/inventory/scrap-lots', [
                'lot_code' => 'M1-LOT',
                'karat' => 21,
                'weight_mg' => 20_000,
            ])->assertCreated();
        $lotId = (int) $scrapRes->json('data.id');

        // Dispatch 10,000 mg (leaves 10,000 available, 10,000 in workshop)
        $orderRes = $this->withHeaders(['Idempotency-Key' => 'm1-o1'])
            ->postJson("/api/v1/inventory/scrap-lots/{$lotId}/workshop-orders", [
                'order_number' => 'WKS-M1',
                'workshop_name' => 'M1 Workshop',
                'sent_weight_mg' => 10_000,
            ])->assertCreated();
        $orderId = (int) $orderRes->json('data.id');

        // 1) Shift 2,000 mg silently between available_weight_mg and in_workshop_weight_mg (total still 20,000 mg!)
        DB::table('scrap_gold_lots')->where('id', $lotId)->update([
            'available_weight_mg' => 8_000,
            'in_workshop_weight_mg' => 12_000,
        ]);

        $shiftTamper = $this->getJson('/api/v1/inventory/reconciliation')->assertOk();
        $shiftTamper->assertJsonPath('data.is_balanced', false);
        $shiftTypes = collect($shiftTamper->json('data.discrepancies'))->pluck('type')->all();
        $this->assertContains('SCRAP_AVAILABLE_WEIGHT_MISMATCH', $shiftTypes);
        $this->assertContains('SCRAP_IN_WORKSHOP_WEIGHT_MISMATCH', $shiftTypes);

        // Restore lot weights & receive workshop order cleanly
        DB::table('scrap_gold_lots')->where('id', $lotId)->update([
            'available_weight_mg' => 10_000,
            'in_workshop_weight_mg' => 10_000,
        ]);

        $recRes = $this->withHeaders(['Idempotency-Key' => 'm1-r1'])
            ->postJson("/api/v1/inventory/workshop-orders/{$orderId}/receipts", [
                'receipt_number' => 'WR-M1',
                'items' => [
                    ['code' => 'M1-P1', 'name' => 'Pendant', 'karat' => 21, 'weight_mg' => 9_850],
                ],
            ])->assertCreated();
        $receiptId = (int) $recRes->json('data.id');

        // Confirm clean balanced state
        $this->getJson('/api/v1/inventory/reconciliation')
            ->assertOk()
            ->assertJsonPath('data.is_balanced', true);

        // 2) Symmetrically tamper receipt returned_weight_mg & wastage_mg (+100 / -100 so sum still == sent_weight_mg 10,000)
        DB::table('workshop_receipts')->where('id', $receiptId)->update([
            'returned_weight_mg' => 9_950,
            'wastage_mg' => 50,
        ]);

        $receiptTamper = $this->getJson('/api/v1/inventory/reconciliation')->assertOk();
        $receiptTamper->assertJsonPath('data.is_balanced', false);
        $recTypes = collect($receiptTamper->json('data.discrepancies'))->pluck('type')->all();
        $this->assertContains('WORKSHOP_RECEIPT_ITEMS_WEIGHT_MISMATCH', $recTypes);
        $this->assertContains('WORKSHOP_RECEIPT_MOVEMENT_MISMATCH', $recTypes);
        $this->assertContains('WORKSHOP_WASTAGE_MISMATCH', $recTypes);

        // Restore receipt & test tampering scrap initial_weight_mg and workshop_orders.sent_weight_mg
        DB::table('workshop_receipts')->where('id', $receiptId)->update([
            'returned_weight_mg' => 9_850,
            'wastage_mg' => 150,
        ]);
        DB::table('scrap_gold_lots')->where('id', $lotId)->update(['initial_weight_mg' => 25_000]);

        $initTamper = $this->getJson('/api/v1/inventory/reconciliation')->assertOk();
        $initTamper->assertJsonPath('data.is_balanced', false);
        $this->assertContains(
            'SCRAP_LOT_INITIAL_MOVEMENT_MISMATCH',
            collect($initTamper->json('data.discrepancies'))->pluck('type')->all()
        );

        DB::table('scrap_gold_lots')->where('id', $lotId)->update(['initial_weight_mg' => 20_000]);
        DB::table('workshop_orders')->where('id', $orderId)->update(['sent_weight_mg' => 9_500]);

        $orderTamper = $this->getJson('/api/v1/inventory/reconciliation')->assertOk();
        $orderTamper->assertJsonPath('data.is_balanced', false);
        $ordTypes = collect($orderTamper->json('data.discrepancies'))->pluck('type')->all();
        $this->assertContains('WORKSHOP_DISPATCH_MOVEMENT_MISMATCH', $ordTypes);
        $this->assertContains('WORKSHOP_RECEIPT_CONSERVATION_MISMATCH', $ordTypes);
    }

    public function test_l_aud_1_reconciliation_detects_consignment_header_and_scrap_ownership_tampering(): void
    {
        $shop = Shop::factory()->branchless()->create(['code' => 'LAUD1-SHOP']);
        $shop->settings()->create(['default_karat' => 21, 'allowed_wastage_mg' => 200]);
        $owner = User::factory()->forShop($shop)->create();
        $owner->assignRole(RoleName::OWNER->value);

        Sanctum::actingAs($owner);

        // 1) Valid shop-owned scrap (20,000 mg; 10,000 dispatched to workshop, 10,000 available) + valid consignment receipt (5,000 mg)
        $scrapRes = $this->withHeaders(['Idempotency-Key' => 'laud1-scrap'])
            ->postJson('/api/v1/inventory/scrap-lots', [
                'lot_code' => 'LAUD1-LOT',
                'karat' => 21,
                'weight_mg' => 20_000,
            ])->assertCreated();
        $lotId = (int) $scrapRes->json('data.id');

        $this->withHeaders(['Idempotency-Key' => 'laud1-dispatch'])
            ->postJson("/api/v1/inventory/scrap-lots/{$lotId}/workshop-orders", [
                'order_number' => 'WKS-LAUD1',
                'workshop_name' => 'Hardening Bench',
                'sent_weight_mg' => 10_000,
            ])->assertCreated();

        $conRes = $this->withHeaders(['Idempotency-Key' => 'laud1-con'])
            ->postJson('/api/v1/inventory/consignments', [
                'receipt_number' => 'CON-LAUD1',
                'merchant_code' => 'MRC-LAUD1',
                'merchant_name' => 'Consignment Partner',
                'items' => [
                    ['code' => 'CON-L1-A', 'name' => 'Piece A', 'karat' => 21, 'weight_mg' => 3_000],
                    ['code' => 'CON-L1-B', 'name' => 'Piece B', 'karat' => 21, 'weight_mg' => 2_000],
                ],
            ])->assertCreated();
        $conId = (int) $conRes->json('data.id');

        // Baseline passes cleanly
        $this->getJson('/api/v1/inventory/reconciliation')
            ->assertOk()
            ->assertJsonPath('data.is_balanced', true)
            ->assertJsonPath('data.discrepancies', [])
            ->assertJsonPath('data.shop_owned.scrap_available_mg', 10_000)
            ->assertJsonPath('data.shop_owned.in_workshop_mg', 10_000)
            ->assertJsonPath('data.consignment.total_consigned_gold_mg', 5_000);

        // 2) Tamper consignment_receipts.total_weight_mg directly in DB without changing items or movements
        DB::table('consignment_receipts')->where('id', $conId)->update(['total_weight_mg' => 9_000]);

        $conHeaderTamper = $this->getJson('/api/v1/inventory/reconciliation')->assertOk();
        $conHeaderTamper->assertJsonPath('data.is_balanced', false);
        $conHeaderTypes = collect($conHeaderTamper->json('data.discrepancies'))->pluck('type')->all();
        $this->assertContains('CONSIGNMENT_RECEIPT_WEIGHT_MISMATCH', $conHeaderTypes);
        $this->assertContains('CONSIGNMENT_MOVEMENT_MISMATCH', $conHeaderTypes);

        // Restore valid receipt total, then inject an extra duplicate CONSIGNMENT_RECEIVED movement
        DB::table('consignment_receipts')->where('id', $conId)->update(['total_weight_mg' => 5_000]);

        $extraMove = InventoryMovement::query()->create([
            'shop_id' => $shop->id,
            'movement_key' => InventoryMovement::buildMovementKey(ConsignmentReceipt::class, $conId, InventoryMovementType::CONSIGNMENT_RECEIVED, (int) $conRes->json('data.items.0.id'), 999999),
            'movement_type' => InventoryMovementType::CONSIGNMENT_RECEIVED,
            'ownership_type' => OwnershipType::CONSIGNMENT,
            'karat' => 21,
            'weight_mg' => 1_000,
            'gold_item_id' => (int) $conRes->json('data.items.0.id'),
            'source_type' => ConsignmentReceipt::class,
            'source_id' => $conId,
            'actor_user_id' => $owner->id,
        ]);

        $dupConMoveRes = $this->getJson('/api/v1/inventory/reconciliation')->assertOk();
        $dupConMoveRes->assertJsonPath('data.is_balanced', false);
        $this->assertContains(
            'CONSIGNMENT_MOVEMENT_MISMATCH',
            collect($dupConMoveRes->json('data.discrepancies'))->pluck('type')->all()
        );

        // Clean extra movement directly in DB to isolate scrap lot ownership tamper test
        DB::table('inventory_movements')->where('id', $extraMove->id)->delete();

        // 3) Mutate scrap_gold_lots.ownership_type from shop_owned -> consignment
        DB::table('scrap_gold_lots')->where('id', $lotId)->update([
            'ownership_type' => OwnershipType::CONSIGNMENT->value,
        ]);

        $scrapOwnerTamper = $this->getJson('/api/v1/inventory/reconciliation')->assertOk();
        $scrapOwnerTamper->assertJsonPath('data.is_balanced', false)
            // Misclassified scrap must NOT silently remain in shop-owned scrap or physical display totals
            ->assertJsonPath('data.shop_owned.scrap_available_mg', 0)
            ->assertJsonPath('data.shop_owned.in_workshop_mg', 0)
            ->assertJsonPath('data.shop_owned.discrepancy_mg', -20_000);

        $scrapTamperTypes = collect($scrapOwnerTamper->json('data.discrepancies'))->pluck('type')->all();
        $this->assertContains('SCRAP_LOT_OWNERSHIP_MISMATCH', $scrapTamperTypes);
        $this->assertContains('SHOP_OWNED_WEIGHT_MISMATCH', $scrapTamperTypes);

        // Restore scrap lot ownership -> returns cleanly to balanced
        DB::table('scrap_gold_lots')->where('id', $lotId)->update([
            'ownership_type' => OwnershipType::SHOP_OWNED->value,
        ]);

        $this->getJson('/api/v1/inventory/reconciliation')
            ->assertOk()
            ->assertJsonPath('data.is_balanced', true)
            ->assertJsonPath('data.discrepancies', []);
    }

    public function test_l_aud_3_branch_scoped_reconciliation_after_transfer_to_unauthorized_branch_and_weight_tampering(): void
    {
        $shop = Shop::factory()->branched()->create(['code' => 'LAUD3-SHOP']);
        $shop->settings()->create(['default_karat' => 21, 'allowed_wastage_mg' => 200]);
        $branch1 = Branch::factory()->for($shop)->main()->create(['code' => 'BR-01', 'name' => 'Origin Branch One']);
        $branch2 = Branch::factory()->for($shop)->create(['code' => 'BR-02', 'name' => 'Restricted Destination Two']);

        $owner = User::factory()->forShop($shop)->allBranches()->create();
        $owner->assignRole(RoleName::OWNER->value);

        $b1Role = Role::findOrCreate('b1_auditor', 'sanctum');
        $b1Role->givePermissionTo([
            PermissionName::INVENTORY_VIEW->value,
            PermissionName::RECOVERY_RECONCILE->value,
        ]);
        $managerB1 = User::factory()->forShop($shop)->create();
        $managerB1->assignRole($b1Role);
        $managerB1->branches()->attach($branch1->id, ['shop_id' => $shop->id, 'is_default' => true, 'is_active' => true]);

        Sanctum::actingAs($owner);

        // Craft returned piece and receive consigned piece in Branch 1
        $scrapRes = $this->withHeaders(['Idempotency-Key' => 'laud3-scrap', 'X-Branch-Id' => (string) $branch1->id])
            ->postJson('/api/v1/inventory/scrap-lots', [
                'lot_code' => 'LAUD3-LOT',
                'karat' => 21,
                'weight_mg' => 10_000,
            ])->assertCreated();

        $orderRes = $this->withHeaders(['Idempotency-Key' => 'laud3-order', 'X-Branch-Id' => (string) $branch1->id])
            ->postJson('/api/v1/inventory/scrap-lots/'.$scrapRes->json('data.id').'/workshop-orders', [
                'order_number' => 'WKS-LAUD3',
                'workshop_name' => 'Origin Workshop',
                'sent_weight_mg' => 10_000,
            ])->assertCreated();

        $wrRes = $this->withHeaders(['Idempotency-Key' => 'laud3-wr'])
            ->postJson('/api/v1/inventory/workshop-orders/'.$orderRes->json('data.id').'/receipts', [
                'receipt_number' => 'WR-LAUD3-ORIG',
                'items' => [
                    ['code' => 'ITM-MOVED-CONFIDENTIAL', 'name' => 'Moved Piece', 'karat' => 21, 'weight_mg' => 9_900],
                ],
            ])->assertCreated();
        $movedWorkshopItemId = (int) $wrRes->json('data.items.0.id');

        $conB1Res = $this->withHeaders(['Idempotency-Key' => 'laud3-con-b1', 'X-Branch-Id' => (string) $branch1->id])
            ->postJson('/api/v1/inventory/consignments', [
                'receipt_number' => 'CON-LAUD3-ORIG',
                'merchant_code' => 'MRC-LAUD3',
                'merchant_name' => 'B1 Consigner',
                'items' => [
                    ['code' => 'CON-MOVED-ITEM', 'name' => 'Moved Consignment', 'karat' => 21, 'weight_mg' => 3_000],
                ],
            ])->assertCreated();
        $movedConsignItemId = (int) $conB1Res->json('data.items.0.id');

        // Transfer BOTH Branch 1 items to Branch 2 and accept them cleanly
        $transferRes = $this->withHeaders(['Idempotency-Key' => 'laud3-trn', 'X-Branch-Id' => (string) $branch1->id])
            ->postJson('/api/v1/inventory/transfers', [
                'transfer_number' => 'TRN-LAUD3',
                'to_branch_id' => $branch2->id,
                'item_ids' => [$movedWorkshopItemId, $movedConsignItemId],
            ])->assertCreated();

        $this->withHeaders(['Idempotency-Key' => 'laud3-acc', 'X-Branch-Id' => (string) $branch2->id])
            ->postJson('/api/v1/inventory/transfers/'.$transferRes->json('data.id').'/accept', [
                'receipt_number' => 'RCP-LAUD3',
                'item_ids' => [$movedWorkshopItemId, $movedConsignItemId],
            ])->assertOk();

        // Add independent Branch 2 inventory that must never be revealed to Branch 1
        $this->withHeaders(['Idempotency-Key' => 'laud3-b2-con', 'X-Branch-Id' => (string) $branch2->id])
            ->postJson('/api/v1/inventory/consignments', [
                'receipt_number' => 'CON-B2-PRIVATE',
                'merchant_code' => 'MRC-PRIV',
                'merchant_name' => 'Branch2 Private',
                'items' => [
                    ['code' => 'B2-ONLY-PIECE', 'name' => 'Private B2', 'karat' => 21, 'weight_mg' => 6_500],
                ],
            ])->assertCreated();

        // 1) Non-tampered transferred items (including consigned & workshop-returned items) -> B1 sees clean balanced report
        $this->flushHeaders();
        Sanctum::actingAs($managerB1);

        $cleanReport = $this->getJson('/api/v1/inventory/reconciliation')->assertOk();
        $cleanReport->assertJsonPath('data.scope', 'branch_restricted')
            ->assertJsonPath('data.is_balanced', true)
            ->assertJsonPath('data.discrepancies', [])
            ->assertJsonPath('data.in_transit.total_mg', 0);

        $cleanJson = json_encode($cleanReport->json(), JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('Restricted Destination Two', $cleanJson);
        $this->assertStringNotContainsString('B2-ONLY-PIECE', $cleanJson);
        $this->assertStringNotContainsString('ITM-MOVED-CONFIDENTIAL', $cleanJson);

        // 2) Tamper the transferred item's weight_mg in SQL while residing in unauthorized Branch 2
        DB::table('gold_items')->where('id', $movedWorkshopItemId)->update([
            'weight_mg' => 8_900,
        ]);

        // 3) Originating Branch 1 sees redacted originating-receipt discrepancy with ZERO unauthorized branch/item leakage
        $tamperedB1 = $this->getJson('/api/v1/inventory/reconciliation')->assertOk();
        $tamperedB1->assertJsonPath('data.is_balanced', false);

        $b1Types = collect($tamperedB1->json('data.discrepancies'))->pluck('type')->all();
        $this->assertSame(['WORKSHOP_RECEIPT_ITEMS_WEIGHT_MISMATCH'], $b1Types);
        $this->assertSame('WR-LAUD3-ORIG', $tamperedB1->json('data.discrepancies.0.receipt_number'));

        $tamperedB1Json = json_encode($tamperedB1->json(), JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString((string) $branch2->id, $tamperedB1Json);
        $this->assertStringNotContainsString('Restricted Destination Two', $tamperedB1Json);
        $this->assertStringNotContainsString('ITM-MOVED-CONFIDENTIAL', $tamperedB1Json);
        $this->assertStringNotContainsString('B2-ONLY-PIECE', $tamperedB1Json);
        $this->assertArrayNotHasKey('gold_item_id', $tamperedB1->json('data.discrepancies.0'));

        // 4) Shop-wide Owner report detects the complete discrepancy set (conservation + originating receipt + exact moved item weight mismatch)
        Sanctum::actingAs($owner);
        $ownerTamper = $this->getJson('/api/v1/inventory/reconciliation')->assertOk();
        $ownerTamper->assertJsonPath('data.is_balanced', false);
        $ownerTypes = collect($ownerTamper->json('data.discrepancies'))->pluck('type')->all();
        $this->assertContains('SHOP_OWNED_WEIGHT_MISMATCH', $ownerTypes);
        $this->assertContains('WORKSHOP_RECEIPT_ITEMS_WEIGHT_MISMATCH', $ownerTypes);
        $this->assertContains('ITEM_WEIGHT_MISMATCH', $ownerTypes);
    }

    public function test_f_aud_2_reconciliation_detects_scrap_karat_and_branch_lineage_tampering(): void
    {
        $shop = Shop::factory()->branched()->create(['code' => 'FAUD2-BR']);
        $shop->settings()->create(['default_karat' => 21, 'allowed_wastage_mg' => 200]);
        $branch1 = Branch::factory()->for($shop)->main()->create(['code' => 'BR-01', 'name' => 'Scrap Branch One']);
        $branch2 = Branch::factory()->for($shop)->create(['code' => 'BR-02', 'name' => 'Scrap Branch Two']);

        $owner = User::factory()->forShop($shop)->allBranches()->create();
        $owner->assignRole(RoleName::OWNER->value);

        $reconRole = Role::findOrCreate('faud2_branch_viewer', 'sanctum');
        $reconRole->givePermissionTo([
            PermissionName::INVENTORY_VIEW->value,
            PermissionName::RECOVERY_RECONCILE->value,
        ]);

        $managerB1 = User::factory()->forShop($shop)->create();
        $managerB1->assignRole($reconRole);
        $managerB1->branches()->attach($branch1->id, ['shop_id' => $shop->id, 'is_default' => true, 'is_active' => true]);

        $managerB2 = User::factory()->forShop($shop)->create();
        $managerB2->assignRole($reconRole);
        $managerB2->branches()->attach($branch2->id, ['shop_id' => $shop->id, 'is_default' => true, 'is_active' => true]);

        Sanctum::actingAs($owner);

        $scrapRes = $this->withHeaders(['Idempotency-Key' => 'faud2-scrap-b1', 'X-Branch-Id' => (string) $branch1->id])
            ->postJson('/api/v1/inventory/scrap-lots', [
                'lot_code' => 'FAUD2-LOT-B1',
                'karat' => 21,
                'weight_mg' => 15_000,
            ])->assertCreated();
        $lotId = (int) $scrapRes->json('data.id');

        // Valid branched scrap lot -> balanced for Owner, Manager B1, and Manager B2
        $this->flushHeaders();
        $this->getJson('/api/v1/inventory/reconciliation')
            ->assertOk()
            ->assertJsonPath('data.is_balanced', true)
            ->assertJsonPath('data.discrepancies', []);

        Sanctum::actingAs($managerB1);
        $this->getJson('/api/v1/inventory/reconciliation')
            ->assertOk()
            ->assertJsonPath('data.is_balanced', true)
            ->assertJsonPath('data.discrepancies', []);

        // 1) Tamper scrap_gold_lots.karat without changing SCRAP_RECEIVED movement -> SCRAP_LOT_KARAT_MISMATCH
        DB::table('scrap_gold_lots')->where('id', $lotId)->update(['karat' => 18]);

        $b1Karat = $this->getJson('/api/v1/inventory/reconciliation')->assertOk();
        $b1Karat->assertJsonPath('data.is_balanced', false)
            ->assertJsonPath('data.discrepancies.0.type', 'SCRAP_LOT_KARAT_MISMATCH')
            ->assertJsonPath('data.discrepancies.0.lot_karat', 18)
            ->assertJsonPath('data.discrepancies.0.movement_karat', 21);

        Sanctum::actingAs($owner);
        $ownerKarat = $this->getJson('/api/v1/inventory/reconciliation')->assertOk();
        $ownerKarat->assertJsonPath('data.is_balanced', false);
        $this->assertContains('SCRAP_LOT_KARAT_MISMATCH', collect($ownerKarat->json('data.discrepancies'))->pluck('type')->all());

        // 2) Restore karat, tamper scrap_gold_lots.branch_id to Branch 2 -> SCRAP_LOT_BRANCH_MISMATCH with redaction
        DB::table('scrap_gold_lots')->where('id', $lotId)->update([
            'karat' => 21,
            'branch_id' => $branch2->id,
        ]);

        $ownerBranchTamper = $this->getJson('/api/v1/inventory/reconciliation')->assertOk();
        $ownerBranchTamper->assertJsonPath('data.is_balanced', false);
        $branchDisc = collect($ownerBranchTamper->json('data.discrepancies'))->firstWhere('type', 'SCRAP_LOT_BRANCH_MISMATCH');
        $this->assertNotNull($branchDisc);
        $this->assertSame($branch2->id, $branchDisc['lot_branch_id']);
        $this->assertSame($branch1->id, $branchDisc['movement_to_branch_id']);

        // Manager B1 detects missing originating scrap lot WITHOUT seeing Branch 2's ID or name
        Sanctum::actingAs($managerB1);
        $b1BranchTamper = $this->getJson('/api/v1/inventory/reconciliation')->assertOk();
        $b1BranchTamper->assertJsonPath('data.is_balanced', false)
            ->assertJsonPath('data.discrepancies.0.type', 'SCRAP_LOT_BRANCH_MISMATCH')
            ->assertJsonPath('data.discrepancies.0.lot_branch_id', null)
            ->assertJsonPath('data.discrepancies.0.movement_to_branch_id', $branch1->id);
        $this->assertStringNotContainsString('Scrap Branch Two', json_encode($b1BranchTamper->json(), JSON_THROW_ON_ERROR));

        // Manager B2 detects mismatched incoming lot WITHOUT seeing Branch 1's ID or name
        Sanctum::actingAs($managerB2);
        $b2BranchTamper = $this->getJson('/api/v1/inventory/reconciliation')->assertOk();
        $b2BranchTamper->assertJsonPath('data.is_balanced', false)
            ->assertJsonPath('data.discrepancies.0.type', 'SCRAP_LOT_BRANCH_MISMATCH')
            ->assertJsonPath('data.discrepancies.0.lot_branch_id', $branch2->id)
            ->assertJsonPath('data.discrepancies.0.movement_to_branch_id', null);
        $this->assertStringNotContainsString('Scrap Branch One', json_encode($b2BranchTamper->json(), JSON_THROW_ON_ERROR));

        // 3) Set scrap_gold_lots.branch_id = NULL on a branched shop -> SCRAP_LOT_BRANCH_MISMATCH
        DB::table('scrap_gold_lots')->where('id', $lotId)->update(['branch_id' => null]);

        Sanctum::actingAs($owner);
        $ownerNullBranch = $this->getJson('/api/v1/inventory/reconciliation')->assertOk();
        $ownerNullBranch->assertJsonPath('data.is_balanced', false);
        $this->assertContains('SCRAP_LOT_BRANCH_MISMATCH', collect($ownerNullBranch->json('data.discrepancies'))->pluck('type')->all());

        Sanctum::actingAs($managerB1);
        $b1NullBranch = $this->getJson('/api/v1/inventory/reconciliation')->assertOk();
        $b1NullBranch->assertJsonPath('data.is_balanced', false);
        $this->assertContains('SCRAP_LOT_BRANCH_MISMATCH', collect($b1NullBranch->json('data.discrepancies'))->pluck('type')->all());

        // 4) Valid branchless scrap lot remains balanced and detects karat tampering
        $blShop = Shop::factory()->branchless()->create(['code' => 'FAUD2-BL']);
        $blShop->settings()->create(['default_karat' => 21, 'allowed_wastage_mg' => 200]);
        $blOwner = User::factory()->forShop($blShop)->create();
        $blOwner->assignRole(RoleName::OWNER->value);

        Sanctum::actingAs($blOwner);
        $blScrap = $this->withHeaders(['Idempotency-Key' => 'faud2-bl-scrap'])
            ->postJson('/api/v1/inventory/scrap-lots', [
                'lot_code' => 'FAUD2-BL-LOT',
                'karat' => 21,
                'weight_mg' => 12_000,
            ])->assertCreated();

        $this->getJson('/api/v1/inventory/reconciliation')
            ->assertOk()
            ->assertJsonPath('data.is_balanced', true)
            ->assertJsonPath('data.discrepancies', []);

        DB::table('scrap_gold_lots')->where('id', (int) $blScrap->json('data.id'))->update(['karat' => 18]);

        $blKaratTamper = $this->getJson('/api/v1/inventory/reconciliation')->assertOk();
        $blKaratTamper->assertJsonPath('data.is_balanced', false);
        $this->assertContains('SCRAP_LOT_KARAT_MISMATCH', collect($blKaratTamper->json('data.discrepancies'))->pluck('type')->all());
    }

    public function test_f_aud_2_branched_l_aud_1_tampering_and_destination_branch_consignment_reconciliation(): void
    {
        $shop = Shop::factory()->branched()->create(['code' => 'FAUD2-CON']);
        $shop->settings()->create(['default_karat' => 21, 'allowed_wastage_mg' => 200]);
        $branch1 = Branch::factory()->for($shop)->main()->create(['code' => 'BR-01', 'name' => 'Consign Branch One']);
        $branch2 = Branch::factory()->for($shop)->create(['code' => 'BR-02', 'name' => 'Consign Branch Two']);

        $owner = User::factory()->forShop($shop)->allBranches()->create();
        $owner->assignRole(RoleName::OWNER->value);

        $reconRole = Role::findOrCreate('faud2_con_viewer', 'sanctum');
        $reconRole->givePermissionTo([
            PermissionName::INVENTORY_VIEW->value,
            PermissionName::RECOVERY_RECONCILE->value,
        ]);

        $managerB1 = User::factory()->forShop($shop)->create();
        $managerB1->assignRole($reconRole);
        $managerB1->branches()->attach($branch1->id, ['shop_id' => $shop->id, 'is_default' => true, 'is_active' => true]);

        $managerB2 = User::factory()->forShop($shop)->create();
        $managerB2->assignRole($reconRole);
        $managerB2->branches()->attach($branch2->id, ['shop_id' => $shop->id, 'is_default' => true, 'is_active' => true]);

        Sanctum::actingAs($owner);

        $scrapRes = $this->withHeaders(['Idempotency-Key' => 'faud2c-scrap', 'X-Branch-Id' => (string) $branch1->id])
            ->postJson('/api/v1/inventory/scrap-lots', [
                'lot_code' => 'FAUD2C-LOT',
                'karat' => 21,
                'weight_mg' => 10_000,
            ])->assertCreated();
        $lotId = (int) $scrapRes->json('data.id');

        $conRes = $this->withHeaders(['Idempotency-Key' => 'faud2c-con', 'X-Branch-Id' => (string) $branch1->id])
            ->postJson('/api/v1/inventory/consignments', [
                'receipt_number' => 'CON-FAUD2-B1',
                'merchant_code' => 'MRC-F2',
                'merchant_name' => 'Merchant F2',
                'items' => [
                    ['code' => 'F2-CON-STAY', 'name' => 'B1 Consigned', 'karat' => 21, 'weight_mg' => 3_000],
                    ['code' => 'F2-CON-MOVE', 'name' => 'Moved Consigned', 'karat' => 21, 'weight_mg' => 4_000],
                ],
            ])->assertCreated();
        $conId = (int) $conRes->json('data.id');
        $movedConItemId = (int) $conRes->json('data.items.1.id');

        // Transfer one consigned piece Branch 1 -> Branch 2 and accept at Branch 2
        $trnRes = $this->withHeaders(['Idempotency-Key' => 'faud2c-trn', 'X-Branch-Id' => (string) $branch1->id])
            ->postJson('/api/v1/inventory/transfers', [
                'transfer_number' => 'TRN-CON-F2',
                'to_branch_id' => $branch2->id,
                'item_ids' => [$movedConItemId],
            ])->assertCreated();

        $this->withHeaders(['Idempotency-Key' => 'faud2c-acc', 'X-Branch-Id' => (string) $branch2->id])
            ->postJson('/api/v1/inventory/transfers/'.$trnRes->json('data.id').'/accept', [
                'receipt_number' => 'RCP-CON-F2',
                'item_ids' => [$movedConItemId],
            ])->assertOk();

        // 1) Destination Branch 2 reconciliation balances cleanly for inbound transferred consigned item
        $this->flushHeaders();
        Sanctum::actingAs($managerB2);
        $b2Clean = $this->getJson('/api/v1/inventory/reconciliation')->assertOk();
        $b2Clean->assertJsonPath('data.scope', 'branch_restricted')
            ->assertJsonPath('data.is_balanced', true)
            ->assertJsonPath('data.discrepancies', [])
            ->assertJsonPath('data.physical_display.available_consignment_mg', 4_000);
        $this->assertStringNotContainsString('Consign Branch One', json_encode($b2Clean->json(), JSON_THROW_ON_ERROR));

        // Originating Branch 1 also balances cleanly
        Sanctum::actingAs($managerB1);
        $this->getJson('/api/v1/inventory/reconciliation')
            ->assertOk()
            ->assertJsonPath('data.is_balanced', true)
            ->assertJsonPath('data.discrepancies', [])
            ->assertJsonPath('data.physical_display.available_consignment_mg', 3_000)
            ->assertJsonPath('data.physical_display.scrap_available_mg', 10_000);

        // 2) Branched L-AUD-1: Tamper consignment_receipts.total_weight_mg on Branch 1 -> detected in Branch 1 & Owner, isolated from Branch 2
        DB::table('consignment_receipts')->where('id', $conId)->update(['total_weight_mg' => 9_999]);

        $b1ConTamper = $this->getJson('/api/v1/inventory/reconciliation')->assertOk();
        $b1ConTamper->assertJsonPath('data.is_balanced', false);
        $b1ConTypes = collect($b1ConTamper->json('data.discrepancies'))->pluck('type')->all();
        $this->assertContains('CONSIGNMENT_RECEIPT_WEIGHT_MISMATCH', $b1ConTypes);
        $this->assertContains('CONSIGNMENT_MOVEMENT_MISMATCH', $b1ConTypes);

        Sanctum::actingAs($managerB2);
        $this->getJson('/api/v1/inventory/reconciliation')
            ->assertOk()
            ->assertJsonPath('data.is_balanced', true)
            ->assertJsonPath('data.discrepancies', []);

        // 3) Branched L-AUD-1: Restore consignment total, tamper scrap_gold_lots.ownership_type -> excluded from aggregates & flagged in Branch 1 + Owner
        DB::table('consignment_receipts')->where('id', $conId)->update(['total_weight_mg' => 7_000]);
        DB::table('scrap_gold_lots')->where('id', $lotId)->update(['ownership_type' => OwnershipType::CONSIGNMENT->value]);

        Sanctum::actingAs($managerB1);
        $b1ScrapTamper = $this->getJson('/api/v1/inventory/reconciliation')->assertOk();
        $b1ScrapTamper->assertJsonPath('data.is_balanced', false)
            ->assertJsonPath('data.physical_display.scrap_available_mg', 0);
        $this->assertContains('SCRAP_LOT_OWNERSHIP_MISMATCH', collect($b1ScrapTamper->json('data.discrepancies'))->pluck('type')->all());

        Sanctum::actingAs($owner);
        $ownerScrapTamper = $this->getJson('/api/v1/inventory/reconciliation')->assertOk();
        $ownerScrapTamper->assertJsonPath('data.is_balanced', false)
            ->assertJsonPath('data.shop_owned.scrap_available_mg', 0);
        $ownerTypes = collect($ownerScrapTamper->json('data.discrepancies'))->pluck('type')->all();
        $this->assertContains('SCRAP_LOT_OWNERSHIP_MISMATCH', $ownerTypes);
        $this->assertContains('SHOP_OWNED_WEIGHT_MISMATCH', $ownerTypes);
    }
}
