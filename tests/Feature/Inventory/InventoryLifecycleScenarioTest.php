<?php

namespace Tests\Feature\Inventory;

use App\Enums\BranchTransferStatus;
use App\Enums\GoldItemStatus;
use App\Enums\InventoryLocationType;
use App\Enums\InventoryMovementType;
use App\Enums\OwnershipType;
use App\Enums\RoleName;
use App\Enums\ScrapLotStatus;
use App\Enums\WastageLimitMode;
use App\Enums\WastageStatus;
use App\Enums\WorkshopOrderStatus;
use App\Models\Branch;
use App\Models\GoldItem;
use App\Models\InventoryMovement;
use App\Models\Shop;
use App\Models\User;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class InventoryLifecycleScenarioTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
    }

    public function test_ticket_04_complete_branched_shop_scenarios_a_through_f(): void
    {
        // Setup Shop A (Type A with Branch 1 & Branch 2)
        $shopA = Shop::factory()->branched()->create(['code' => 'SHOP-T04-A']);
        $shopA->settings()->create([
            'default_karat' => 21,
            'allowed_wastage_mg' => 200,
            'wastage_limit_mode' => WastageLimitMode::FIXED_MG,
            'require_owner_approval_above_wastage' => true,
        ]);

        $branch1 = Branch::factory()->for($shopA)->main()->create(['code' => 'BR-1', 'name' => 'Branch 1']);
        $branch2 = Branch::factory()->for($shopA)->create(['code' => 'BR-2', 'name' => 'Branch 2']);

        $owner = User::factory()->forShop($shopA)->allBranches()->create();
        $owner->assignRole(RoleName::OWNER->value);
        $shopA->update(['owner_user_id' => $owner->id]);

        $workshopMgrB1 = User::factory()->forShop($shopA)->create();
        $workshopMgrB1->assignRole(RoleName::WORKSHOP_MANAGER->value);
        $workshopMgrB1->branches()->attach($branch1->id, [
            'shop_id' => $shopA->id,
            'is_default' => true,
            'is_active' => true,
        ]);

        $keeperB1 = User::factory()->forShop($shopA)->create();
        $keeperB1->assignRole(RoleName::WAREHOUSE_KEEPER->value);
        $keeperB1->branches()->attach($branch1->id, [
            'shop_id' => $shopA->id,
            'is_default' => true,
            'is_active' => true,
        ]);

        $keeperB2 = User::factory()->forShop($shopA)->create();
        $keeperB2->assignRole(RoleName::WAREHOUSE_KEEPER->value);
        $keeperB2->branches()->attach($branch2->id, [
            'shop_id' => $shopA->id,
            'is_default' => true,
            'is_active' => true,
        ]);

        // ------------------------------------------------------------------
        // SCENARIO A: Receive 20g (20,000 mg) scrap at Branch 1 & send to workshop
        // ------------------------------------------------------------------
        Sanctum::actingAs($keeperB1);
        $scrapRes = $this->withHeaders([
            'Idempotency-Key' => 't04-scrap-1',
            'X-Branch-Id' => (string) $branch1->id,
        ])->postJson('/api/v1/inventory/scrap-lots', [
            'lot_code' => 'SCRAP-20G',
            'karat' => 21,
            'weight_mg' => 20_000,
        ]);

        $scrapRes->assertCreated()
            ->assertJsonPath('data.available_weight_mg', 20_000)
            ->assertJsonPath('data.branch_id', $branch1->id)
            ->assertJsonPath('data.status', ScrapLotStatus::AVAILABLE->value);

        $scrapLotId = (int) $scrapRes->json('data.id');

        Sanctum::actingAs($workshopMgrB1);
        $dispatchRes = $this->withHeaders([
            'Idempotency-Key' => 't04-wks-dispatch-1',
            'X-Branch-Id' => (string) $branch1->id,
        ])->postJson("/api/v1/inventory/scrap-lots/{$scrapLotId}/workshop-orders", [
            'order_number' => 'WKS-001',
            'workshop_name' => 'Al-Haramain Workshop',
            'sent_weight_mg' => 20_000,
        ]);

        $dispatchRes->assertCreated()
            ->assertJsonPath('data.sent_weight_mg', 20_000)
            ->assertJsonPath('data.allowed_wastage_mg', 200)
            ->assertJsonPath('data.status', WorkshopOrderStatus::DISPATCHED->value);

        $orderId = (int) $dispatchRes->json('data.id');

        // Return 12g (12,000 mg) + 7.75g (7,750 mg) = 19,750 mg -> 250 mg wastage > 200 mg threshold
        $receiveRes = $this->withHeaders([
            'Idempotency-Key' => 't04-wks-receive-1',
            'X-Branch-Id' => (string) $branch1->id,
        ])->postJson("/api/v1/inventory/workshop-orders/{$orderId}/receipts", [
            'receipt_number' => 'WR-001',
            'items' => [
                ['code' => 'P1-12G', 'name' => '21k Necklace', 'karat' => 21, 'weight_mg' => 12_000, 'price_piasters' => 4_200_000],
                ['code' => 'P2-7750', 'name' => '21k Bracelet', 'karat' => 21, 'weight_mg' => 7_750, 'price_piasters' => 2_712_500],
            ],
        ]);

        $receiveRes->assertCreated()
            ->assertJsonPath('data.returned_weight_mg', 19_750)
            ->assertJsonPath('data.wastage_mg', 250)
            ->assertJsonPath('data.status', 'pending_owner_approval')
            ->assertJsonPath('data.wastage_record.status', WastageStatus::PENDING_APPROVAL->value)
            ->assertJsonPath('data.items.0.status', GoldItemStatus::PENDING_APPROVAL->value)
            ->assertJsonPath('data.items.0.is_sellable_or_transferable', false)
            ->assertJsonPath('data.items.1.status', GoldItemStatus::PENDING_APPROVAL->value)
            ->assertJsonPath('data.items.1.is_sellable_or_transferable', false);

        $wastageId = (int) $receiveRes->json('data.wastage_record.id');
        $item1Id = (int) $receiveRes->json('data.items.0.id');
        $item2Id = (int) $receiveRes->json('data.items.1.id');

        // Pending items CANNOT be transferred or sold
        Sanctum::actingAs($keeperB1);
        $this->withHeaders([
            'Idempotency-Key' => 't04-blocked-transfer',
            'X-Branch-Id' => (string) $branch1->id,
        ])->postJson('/api/v1/inventory/transfers', [
            'transfer_number' => 'TRN-BLOCKED',
            'to_branch_id' => $branch2->id,
            'item_ids' => [$item1Id, $item2Id],
        ])->assertStatus(422)
            ->assertJsonPath('error_code', 'ITEM_PENDING_APPROVAL');

        // Non-owner CANNOT approve excess wastage
        $this->withHeaders(['Idempotency-Key' => 't04-approve-unauth'])
            ->postJson("/api/v1/inventory/wastages/{$wastageId}/approve")
            ->assertForbidden();

        // Owner approves wastage once
        Sanctum::actingAs($owner);
        $approveRes = $this->withHeaders(['Idempotency-Key' => 't04-approve-1'])
            ->postJson("/api/v1/inventory/wastages/{$wastageId}/approve", [
                'notes' => 'Verified workshop finishing loss',
            ]);

        $approveRes->assertOk()
            ->assertJsonPath('data.status', WastageStatus::APPROVED->value)
            ->assertJsonPath('data.wastage_mg', 250);

        // Second approval with different idempotency key fails with 409 Conflict
        $this->withHeaders(['Idempotency-Key' => 't04-approve-2'])
            ->postJson("/api/v1/inventory/wastages/{$wastageId}/approve")
            ->assertStatus(409)
            ->assertJsonPath('error_code', 'WASTAGE_ALREADY_APPROVED');

        $this->assertSame(
            1,
            InventoryMovement::query()
                ->where('shop_id', $shopA->id)
                ->where('movement_type', InventoryMovementType::WORKSHOP_WASTAGE)
                ->count()
        );

        foreach ([$item1Id, $item2Id] as $itemId) {
            /** @var GoldItem $item */
            $item = GoldItem::findOrFail($itemId);
            $this->assertSame(GoldItemStatus::AVAILABLE, $item->status);
            $this->assertSame(InventoryLocationType::BRANCH, $item->location_type);
            $this->assertSame($branch1->id, $item->branch_id);
        }

        // ------------------------------------------------------------------
        // SCENARIO B: Transfer both items Branch 1 -> Branch 2, partial accept 12g only
        // ------------------------------------------------------------------
        Sanctum::actingAs($keeperB1);
        $transferRes = $this->withHeaders([
            'Idempotency-Key' => 't04-transfer-1',
            'X-Branch-Id' => (string) $branch1->id,
        ])->postJson('/api/v1/inventory/transfers', [
            'transfer_number' => 'TRN-001',
            'to_branch_id' => $branch2->id,
            'item_ids' => [$item1Id, $item2Id],
        ]);

        $transferRes->assertCreated()
            ->assertJsonPath('data.status', BranchTransferStatus::IN_TRANSIT->value)
            ->assertJsonPath('data.from_branch_id', $branch1->id)
            ->assertJsonPath('data.to_branch_id', $branch2->id);

        $transferId = (int) $transferRes->json('data.id');

        // Both pieces in transit cannot be transferred again or marked sellable in either branch
        foreach ([$item1Id, $item2Id] as $itemId) {
            $item = GoldItem::findOrFail($itemId);
            $this->assertSame(GoldItemStatus::IN_TRANSIT, $item->status);
            $this->assertSame(InventoryLocationType::IN_TRANSIT, $item->location_type);
            $this->assertNull($item->branch_id);
        }

        $this->withHeaders([
            'Idempotency-Key' => 't04-double-transfer',
            'X-Branch-Id' => (string) $branch1->id,
        ])->postJson('/api/v1/inventory/transfers', [
            'transfer_number' => 'TRN-DOUBLE',
            'to_branch_id' => $branch2->id,
            'item_ids' => [$item1Id],
        ])->assertStatus(422)
            ->assertJsonPath('error_code', 'ITEM_IN_TRANSIT');

        // Branch 1 keeper cannot accept incoming transfer destined for Branch 2
        $this->withHeaders([
            'Idempotency-Key' => 't04-accept-wrong-branch',
            'X-Branch-Id' => (string) $branch1->id,
        ])->postJson("/api/v1/inventory/transfers/{$transferId}/accept", [
            'receipt_number' => 'TR-B1-DENY',
            'item_ids' => [$item1Id],
        ])->assertForbidden();

        // Branch 2 keeper accepts 12g item only
        Sanctum::actingAs($keeperB2);
        $acceptRes = $this->withHeaders([
            'Idempotency-Key' => 't04-accept-12g',
            'X-Branch-Id' => (string) $branch2->id,
        ])->postJson("/api/v1/inventory/transfers/{$transferId}/accept", [
            'receipt_number' => 'TR-001',
            'item_ids' => [$item1Id],
        ]);

        $acceptRes->assertOk()
            ->assertJsonPath('data.receipt_number', 'TR-001')
            ->assertJsonPath('data.transfer.status', BranchTransferStatus::PARTIALLY_ACCEPTED->value);

        $acceptedItem = GoldItem::findOrFail($item1Id);
        $stillInTransitItem = GoldItem::findOrFail($item2Id);

        $this->assertSame(GoldItemStatus::AVAILABLE, $acceptedItem->status);
        $this->assertSame(InventoryLocationType::BRANCH, $acceptedItem->location_type);
        $this->assertSame($branch2->id, $acceptedItem->branch_id);

        $this->assertSame(GoldItemStatus::IN_TRANSIT, $stillInTransitItem->status);
        $this->assertSame(InventoryLocationType::IN_TRANSIT, $stillInTransitItem->location_type);
        $this->assertNull($stillInTransitItem->branch_id);

        // SCENARIO C: Once partially accepted, full cancellation must fail with 409 Conflict
        Sanctum::actingAs($keeperB1);
        $this->withHeaders([
            'Idempotency-Key' => 't04-cancel-after-partial',
            'X-Branch-Id' => (string) $branch1->id,
        ])->postJson("/api/v1/inventory/transfers/{$transferId}/cancel", [
            'reason' => 'Too late cancel attempt',
        ])->assertStatus(409)
            ->assertJsonPath('error_code', 'TRANSFER_ALREADY_PARTIALLY_ACCEPTED');

        // ------------------------------------------------------------------
        // SCENARIO E: Receive 5g (5,000 mg) consigned piece at Branch 2
        // ------------------------------------------------------------------
        Sanctum::actingAs($keeperB2);
        $consignRes = $this->withHeaders([
            'Idempotency-Key' => 't04-consignment-1',
            'X-Branch-Id' => (string) $branch2->id,
        ])->postJson('/api/v1/inventory/consignments', [
            'receipt_number' => 'CON-001',
            'merchant_code' => 'MRC-900',
            'merchant_name' => 'Cairo Bullion Traders',
            'items' => [
                [
                    'code' => 'CON-5G',
                    'name' => 'Consigned 21k Ring',
                    'karat' => 21,
                    'weight_mg' => 5_000,
                    'price_piasters' => 1_750_000,
                ],
            ],
        ]);

        $consignRes->assertCreated()
            ->assertJsonPath('data.total_weight_mg', 5_000)
            ->assertJsonPath('data.items.0.ownership_type', OwnershipType::CONSIGNMENT->value)
            ->assertJsonPath('data.items.0.status', GoldItemStatus::AVAILABLE->value)
            ->assertJsonPath('data.items.0.consignment_settlement_status', 'unsettled')
            ->assertJsonPath('data.items.0.is_sellable_or_transferable', true);

        // ------------------------------------------------------------------
        // SCENARIO F: Reconciliation Report proves 0 discrepancy & strict ownership separation
        // ------------------------------------------------------------------
        Sanctum::actingAs($owner);
        $reconcileRes = $this->getJson('/api/v1/inventory/reconciliation');

        $reconcileRes->assertOk()
            ->assertJsonPath('data.is_balanced', true)
            ->assertJsonPath('data.discrepancies', [])
            ->assertJsonPath('data.shop_owned.initial_scrap_received_mg', 20_000)
            ->assertJsonPath('data.shop_owned.scrap_available_mg', 0)
            ->assertJsonPath('data.shop_owned.in_workshop_mg', 0)
            ->assertJsonPath('data.shop_owned.available_in_locations_mg', 12_000)
            ->assertJsonPath('data.shop_owned.in_transit_mg', 7_750)
            ->assertJsonPath('data.shop_owned.pending_approval_items_mg', 0)
            ->assertJsonPath('data.shop_owned.approved_wastage_mg', 250)
            ->assertJsonPath('data.shop_owned.total_shop_owned_gold_mg', 19_750)
            ->assertJsonPath('data.shop_owned.expected_conserved_gold_mg', 19_750)
            ->assertJsonPath('data.consignment.available_in_locations_mg', 5_000)
            ->assertJsonPath('data.consignment.total_consigned_gold_mg', 5_000)
            ->assertJsonPath('data.physical_display.total_available_display_mg', 17_000);

        // Inject DB weight discrepancy directly and confirm reconciliation detects it explicitly
        DB::table('gold_items')->where('id', $item1Id)->update(['weight_mg' => 11_500]);

        $tamperedRes = $this->getJson('/api/v1/inventory/reconciliation');
        $tamperedRes->assertOk()
            ->assertJsonPath('data.is_balanced', false);
        $this->assertNotEmpty($tamperedRes->json('data.discrepancies'));
    }

    public function test_unaccepted_transfer_can_be_cancelled_and_returns_items_to_source_branch(): void
    {
        $shop = Shop::factory()->branched()->create();
        $shop->settings()->create(['default_karat' => 21, 'allowed_wastage_mg' => 200]);
        $branch1 = Branch::factory()->for($shop)->main()->create(['code' => 'BR-C1']);
        $branch2 = Branch::factory()->for($shop)->create(['code' => 'BR-C2']);
        $owner = User::factory()->forShop($shop)->allBranches()->create();
        $owner->assignRole(RoleName::OWNER->value);

        $item = GoldItem::factory()->forBranch($shop->id, $branch1->id)->create([
            'code' => 'ITM-CANCEL-1',
            'weight_mg' => 8_500,
            'created_by' => $owner->id,
        ]);

        Sanctum::actingAs($owner);
        $createRes = $this->withHeaders([
            'Idempotency-Key' => 'cancel-flow-dispatch',
            'X-Branch-Id' => (string) $branch1->id,
        ])->postJson('/api/v1/inventory/transfers', [
            'transfer_number' => 'TRN-CANCEL-1',
            'to_branch_id' => $branch2->id,
            'item_ids' => [$item->id],
        ]);
        $createRes->assertCreated();
        $transferId = (int) $createRes->json('data.id');

        $cancelRes = $this->withHeaders([
            'Idempotency-Key' => 'cancel-flow-cancel',
            'X-Branch-Id' => (string) $branch1->id,
        ])->postJson("/api/v1/inventory/transfers/{$transferId}/cancel", [
            'reason' => 'Dispatcher entered wrong destination',
        ]);

        $cancelRes->assertOk()
            ->assertJsonPath('data.status', BranchTransferStatus::CANCELLED->value);

        $item->refresh();
        $this->assertSame(GoldItemStatus::AVAILABLE, $item->status);
        $this->assertSame(InventoryLocationType::BRANCH, $item->location_type);
        $this->assertSame($branch1->id, $item->branch_id);
        $this->assertNull($item->in_transit_transfer_id);

        // Cannot accept a cancelled transfer
        $this->withHeaders([
            'Idempotency-Key' => 'cancel-flow-accept-after',
            'X-Branch-Id' => (string) $branch2->id,
        ])->postJson("/api/v1/inventory/transfers/{$transferId}/accept", [
            'receipt_number' => 'TR-LATE',
            'item_ids' => [$item->id],
        ])->assertStatus(409)
            ->assertJsonPath('error_code', 'TRANSFER_ALREADY_FINALIZED');
    }

    public function test_wastage_within_threshold_auto_approves_items_immediately(): void
    {
        $shop = Shop::factory()->branchless()->create();
        $shop->settings()->create(['default_karat' => 21, 'allowed_wastage_mg' => 200]);
        $owner = User::factory()->forShop($shop)->create();
        $owner->assignRole(RoleName::OWNER->value);

        Sanctum::actingAs($owner);

        $scrapRes = $this->withHeaders(['Idempotency-Key' => 'auto-scrap'])
            ->postJson('/api/v1/inventory/scrap-lots', [
                'lot_code' => 'LOT-AUTO',
                'karat' => 21,
                'weight_mg' => 10_000,
            ])->assertCreated();

        $orderRes = $this->withHeaders(['Idempotency-Key' => 'auto-dispatch'])
            ->postJson('/api/v1/inventory/scrap-lots/'.$scrapRes->json('data.id').'/workshop-orders', [
                'order_number' => 'WKS-AUTO',
                'workshop_name' => 'Fast Workshop',
                'sent_weight_mg' => 10_000,
            ])->assertCreated();

        // 150 mg wastage <= 200 mg threshold -> auto approved immediately!
        $receiptRes = $this->withHeaders(['Idempotency-Key' => 'auto-receive'])
            ->postJson('/api/v1/inventory/workshop-orders/'.$orderRes->json('data.id').'/receipts', [
                'receipt_number' => 'WR-AUTO',
                'items' => [
                    ['code' => 'ITM-AUTO', 'name' => '21k Coin', 'karat' => 21, 'weight_mg' => 9_850],
                ],
            ]);

        $receiptRes->assertCreated()
            ->assertJsonPath('data.status', 'approved')
            ->assertJsonPath('data.wastage_mg', 150)
            ->assertJsonPath('data.wastage_record.status', WastageStatus::AUTO_APPROVED->value)
            ->assertJsonPath('data.items.0.status', GoldItemStatus::AVAILABLE->value)
            ->assertJsonPath('data.items.0.location_type', InventoryLocationType::SHOP->value)
            ->assertJsonPath('data.items.0.branch_id', null);

        $this->getJson('/api/v1/inventory/reconciliation')
            ->assertOk()
            ->assertJsonPath('data.is_balanced', true)
            ->assertJsonPath('data.shop_owned.total_shop_owned_gold_mg', 9_850)
            ->assertJsonPath('data.shop_owned.approved_wastage_mg', 150);
    }

    public function test_branchless_shop_b_runs_identical_inventory_lifecycle_without_synthetic_branches(): void
    {
        $shopB = Shop::factory()->branchless()->create(['code' => 'SHOP-B-INV']);
        $shopB->settings()->create(['default_karat' => 21, 'allowed_wastage_mg' => 200]);

        $ownerB = User::factory()->forShop($shopB)->create();
        $ownerB->assignRole(RoleName::OWNER->value);
        $shopB->update(['owner_user_id' => $ownerB->id]);

        Sanctum::actingAs($ownerB);

        // No X-Branch-Id required for branchless shop
        $scrapRes = $this->withHeaders(['Idempotency-Key' => 'b-scrap-1'])
            ->postJson('/api/v1/inventory/scrap-lots', [
                'lot_code' => 'SCRAP-B1',
                'karat' => 21,
                'weight_mg' => 20_000,
            ])->assertCreated()
            ->assertJsonPath('data.branch_id', null);

        $orderRes = $this->withHeaders(['Idempotency-Key' => 'b-order-1'])
            ->postJson('/api/v1/inventory/scrap-lots/'.$scrapRes->json('data.id').'/workshop-orders', [
                'order_number' => 'WKS-B1',
                'workshop_name' => 'Independent Smith',
                'sent_weight_mg' => 20_000,
            ])->assertCreated();

        $receiptRes = $this->withHeaders(['Idempotency-Key' => 'b-rec-1'])
            ->postJson('/api/v1/inventory/workshop-orders/'.$orderRes->json('data.id').'/receipts', [
                'receipt_number' => 'WR-B1',
                'items' => [
                    ['code' => 'P1', 'name' => 'Ring', 'weight_mg' => 12_000],
                    ['code' => 'P2', 'name' => 'Pendant', 'weight_mg' => 7_750],
                ],
            ])->assertCreated();

        $wastageId = (int) $receiptRes->json('data.wastage_record.id');
        $item1Id = (int) $receiptRes->json('data.items.0.id');

        $this->withHeaders(['Idempotency-Key' => 'b-approve-1'])
            ->postJson("/api/v1/inventory/wastages/{$wastageId}/approve")
            ->assertOk();

        // Consignment without branches
        $this->withHeaders(['Idempotency-Key' => 'b-con-1'])
            ->postJson('/api/v1/inventory/consignments', [
                'receipt_number' => 'CON-B1',
                'merchant_code' => 'MRC-B1',
                'merchant_name' => 'B Consigner',
                'items' => [
                    ['code' => 'CON-P1', 'name' => 'Consigned Necklace', 'karat' => 21, 'weight_mg' => 5_000],
                ],
            ])->assertCreated()
            ->assertJsonPath('data.branch_id', null);

        // Inter-branch transfer rejected cleanly on branchless shop
        $this->withHeaders(['Idempotency-Key' => 'b-transfer-deny'])
            ->postJson('/api/v1/inventory/transfers', [
                'transfer_number' => 'TRN-B-FAIL',
                'to_branch_id' => 1,
                'item_ids' => [$item1Id],
            ])->assertStatus(422)
            ->assertJsonPath('error_code', 'BRANCH_TRANSFER_NOT_SUPPORTED');

        // Confirm zero artificial branches created
        $this->assertSame(0, Branch::query()->where('shop_id', $shopB->id)->count());

        $this->getJson('/api/v1/inventory/reconciliation')
            ->assertOk()
            ->assertJsonPath('data.is_balanced', true)
            ->assertJsonPath('data.has_branches', false)
            ->assertJsonPath('data.shop_owned.total_shop_owned_gold_mg', 19_750)
            ->assertJsonPath('data.consignment.total_consigned_gold_mg', 5_000)
            ->assertJsonPath('data.physical_display.total_available_display_mg', 24_750);
    }
}
