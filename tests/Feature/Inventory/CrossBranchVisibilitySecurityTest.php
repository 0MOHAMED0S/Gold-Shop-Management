<?php

namespace Tests\Feature\Inventory;

use App\Enums\GoldItemStatus;
use App\Enums\InventoryLocationType;
use App\Enums\PermissionName;
use App\Enums\RoleName;
use App\Models\Branch;
use App\Models\Shop;
use App\Models\User;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class CrossBranchVisibilitySecurityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
    }

    public function test_f_aud_1_three_branch_historical_resources_redact_unauthorized_current_item_state(): void
    {
        $shop = Shop::factory()->branched()->create(['code' => 'FAUD1-3BR']);
        $shop->settings()->create(['default_karat' => 21, 'allowed_wastage_mg' => 200]);

        $branch1 = Branch::factory()->for($shop)->main()->create(['code' => 'BR-01', 'name' => 'Alpha Branch One']);
        $branch2 = Branch::factory()->for($shop)->create(['code' => 'BR-02', 'name' => 'Bravo Branch Two']);
        $branch3 = Branch::factory()->for($shop)->create(['code' => 'BR-03', 'name' => 'Gamma Secret Branch Three']);

        $owner = User::factory()->forShop($shop)->allBranches()->create();
        $owner->assignRole(RoleName::OWNER->value);

        $b1Role = Role::findOrCreate('f_aud_1_b1_viewer', 'sanctum');
        $b1Role->givePermissionTo([
            PermissionName::INVENTORY_VIEW->value,
            PermissionName::RECOVERY_RECONCILE->value,
        ]);

        $managerB1 = User::factory()->forShop($shop)->create();
        $managerB1->assignRole($b1Role);
        $managerB1->branches()->attach($branch1->id, ['shop_id' => $shop->id, 'is_default' => true, 'is_active' => true]);

        Sanctum::actingAs($owner);

        // 1) Branch 1 originates a workshop order + receipt and a consignment receipt
        $scrapRes = $this->withHeaders(['Idempotency-Key' => 'faud1-scrap', 'X-Branch-Id' => (string) $branch1->id])
            ->postJson('/api/v1/inventory/scrap-lots', [
                'lot_code' => 'FAUD1-LOT',
                'karat' => 21,
                'weight_mg' => 10_000,
            ])->assertCreated();

        $orderRes = $this->withHeaders(['Idempotency-Key' => 'faud1-order', 'X-Branch-Id' => (string) $branch1->id])
            ->postJson('/api/v1/inventory/scrap-lots/'.$scrapRes->json('data.id').'/workshop-orders', [
                'order_number' => 'WKS-FAUD1',
                'workshop_name' => 'Alpha Bench',
                'sent_weight_mg' => 10_000,
            ])->assertCreated();
        $workshopOrderId = (int) $orderRes->json('data.id');

        $wrRes = $this->withHeaders(['Idempotency-Key' => 'faud1-wr'])
            ->postJson("/api/v1/inventory/workshop-orders/{$workshopOrderId}/receipts", [
                'receipt_number' => 'WR-FAUD1',
                'items' => [
                    ['code' => 'FAUD1-WKS-ITEM', 'name' => 'Workshop Ring', 'karat' => 21, 'weight_mg' => 9_900, 'price_piasters' => 3_500_000],
                ],
            ])->assertCreated();
        $workshopItemId = (int) $wrRes->json('data.items.0.id');

        $conRes = $this->withHeaders(['Idempotency-Key' => 'faud1-con', 'X-Branch-Id' => (string) $branch1->id])
            ->postJson('/api/v1/inventory/consignments', [
                'receipt_number' => 'CON-FAUD1',
                'merchant_code' => 'MRC-FAUD1',
                'merchant_name' => 'Origin Consigner',
                'items' => [
                    ['code' => 'FAUD1-CON-ITEM', 'name' => 'Consigned Bracelet', 'karat' => 21, 'weight_mg' => 4_000, 'price_piasters' => 1_400_000],
                ],
            ])->assertCreated();
        $consignmentReceiptId = (int) $conRes->json('data.id');
        $consignItemId = (int) $conRes->json('data.items.0.id');

        // 2) Move BOTH items Branch 1 -> Branch 2 (Transfer T1) and accept at Branch 2
        $t1Res = $this->withHeaders(['Idempotency-Key' => 'faud1-t1', 'X-Branch-Id' => (string) $branch1->id])
            ->postJson('/api/v1/inventory/transfers', [
                'transfer_number' => 'TRN-B1-B2',
                'to_branch_id' => $branch2->id,
                'item_ids' => [$workshopItemId, $consignItemId],
            ])->assertCreated();
        $transfer1Id = (int) $t1Res->json('data.id');

        $this->withHeaders(['Idempotency-Key' => 'faud1-t1-acc', 'X-Branch-Id' => (string) $branch2->id])
            ->postJson("/api/v1/inventory/transfers/{$transfer1Id}/accept", [
                'receipt_number' => 'RCP-B1-B2',
                'item_ids' => [$workshopItemId, $consignItemId],
            ])->assertOk();

        // 3) Downstream unauthorized activity:
        //    - WorkshopItem moves Branch 2 -> Branch 3 (accepted at Branch 3)
        //    - ConsignItem is dispatched Branch 2 -> Branch 3 (left IN_TRANSIT on Transfer T3)
        $t2Res = $this->withHeaders(['Idempotency-Key' => 'faud1-t2', 'X-Branch-Id' => (string) $branch2->id])
            ->postJson('/api/v1/inventory/transfers', [
                'transfer_number' => 'TRN-B2-B3-DONE',
                'to_branch_id' => $branch3->id,
                'item_ids' => [$workshopItemId],
            ])->assertCreated();
        $transfer2Id = (int) $t2Res->json('data.id');

        $this->withHeaders(['Idempotency-Key' => 'faud1-t2-acc', 'X-Branch-Id' => (string) $branch3->id])
            ->postJson("/api/v1/inventory/transfers/{$transfer2Id}/accept", [
                'receipt_number' => 'RCP-B2-B3',
                'item_ids' => [$workshopItemId],
            ])->assertOk();

        $t3Res = $this->withHeaders(['Idempotency-Key' => 'faud1-t3', 'X-Branch-Id' => (string) $branch2->id])
            ->postJson('/api/v1/inventory/transfers', [
                'transfer_number' => 'TRN-B2-B3-LIVE',
                'to_branch_id' => $branch3->id,
                'item_ids' => [$consignItemId],
            ])->assertCreated();
        $transfer3Id = (int) $t3Res->json('data.id');

        // 4) Switch to Manager restricted strictly to Branch 1
        $this->flushHeaders();
        Sanctum::actingAs($managerB1);

        $sensitiveItemKeys = [
            'branch_id',
            'branch',
            'location_type',
            'status',
            'is_sellable_or_transferable',
            'in_transit_transfer_id',
            'price_piasters',
            'consignment_settlement_status',
            'updated_at',
        ];

        // 4a) Historical workshop order (detail & list)
        $orderShow = $this->getJson("/api/v1/inventory/workshop-orders/{$workshopOrderId}")->assertOk();
        $orderShow->assertJsonPath('data.order_number', 'WKS-FAUD1')
            ->assertJsonPath('data.branch_id', $branch1->id)
            ->assertJsonPath('data.returned_items.0.code', 'FAUD1-WKS-ITEM')
            ->assertJsonPath('data.returned_items.0.weight_mg', 9_900)
            ->assertJsonPath('data.returned_items.0.current_state_redacted', true);

        $orderItem = $orderShow->json('data.returned_items.0');
        foreach ($sensitiveItemKeys as $forbiddenKey) {
            $this->assertArrayNotHasKey($forbiddenKey, $orderItem, "Workshop order detail leaked {$forbiddenKey}.");
        }
        $this->assertStringNotContainsString('Gamma Secret Branch Three', json_encode($orderShow->json(), JSON_THROW_ON_ERROR));

        $orderList = $this->getJson('/api/v1/inventory/workshop-orders')->assertOk();
        $orderListItem = $orderList->json('data.0.returned_items.0');
        $this->assertTrue($orderListItem['current_state_redacted']);
        foreach ($sensitiveItemKeys as $forbiddenKey) {
            $this->assertArrayNotHasKey($forbiddenKey, $orderListItem, "Workshop order list leaked {$forbiddenKey}.");
        }

        // 4b) Historical consignment receipt (detail & list)
        $conShow = $this->getJson("/api/v1/inventory/consignments/{$consignmentReceiptId}")->assertOk();
        $conShow->assertJsonPath('data.receipt_number', 'CON-FAUD1')
            ->assertJsonPath('data.branch_id', $branch1->id)
            ->assertJsonPath('data.items.0.code', 'FAUD1-CON-ITEM')
            ->assertJsonPath('data.items.0.weight_mg', 4_000)
            ->assertJsonPath('data.items.0.current_state_redacted', true);

        $conItem = $conShow->json('data.items.0');
        foreach ($sensitiveItemKeys as $forbiddenKey) {
            $this->assertArrayNotHasKey($forbiddenKey, $conItem, "Consignment detail leaked {$forbiddenKey}.");
        }
        $conRaw = json_encode($conShow->json(), JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('Gamma Secret Branch Three', $conRaw);
        $this->assertStringNotContainsString('TRN-B2-B3-LIVE', $conRaw);

        $conList = $this->getJson('/api/v1/inventory/consignments')->assertOk();
        $conListItem = $conList->json('data.0.items.0');
        $this->assertTrue($conListItem['current_state_redacted']);
        foreach ($sensitiveItemKeys as $forbiddenKey) {
            $this->assertArrayNotHasKey($forbiddenKey, $conListItem, "Consignment list leaked {$forbiddenKey}.");
        }

        // 4c) Historical Transfer T1 (detail & list, including nested items AND nested transfer receipts)
        $trnShow = $this->getJson("/api/v1/inventory/transfers/{$transfer1Id}")->assertOk();
        $trnShow->assertJsonPath('data.transfer_number', 'TRN-B1-B2')
            ->assertJsonPath('data.from_branch_id', $branch1->id)
            ->assertJsonPath('data.to_branch_id', $branch2->id);

        foreach ($trnShow->json('data.items') as $line) {
            $this->assertTrue($line['gold_item']['current_state_redacted']);
            foreach ($sensitiveItemKeys as $forbiddenKey) {
                $this->assertArrayNotHasKey($forbiddenKey, $line['gold_item'], "Transfer item leaked {$forbiddenKey}.");
            }
        }
        foreach ($trnShow->json('data.receipts.0.items') as $receiptLine) {
            $this->assertTrue($receiptLine['gold_item']['current_state_redacted']);
            foreach ($sensitiveItemKeys as $forbiddenKey) {
                $this->assertArrayNotHasKey($forbiddenKey, $receiptLine['gold_item'], "Transfer receipt item leaked {$forbiddenKey}.");
            }
        }
        $trnRaw = json_encode($trnShow->json(), JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('Gamma Secret Branch Three', $trnRaw);
        $this->assertStringNotContainsString('TRN-B2-B3', $trnRaw);

        $trnList = $this->getJson('/api/v1/inventory/transfers')->assertOk();
        $this->assertCount(1, $trnList->json('data'));
        foreach ($trnList->json('data.0.items') as $line) {
            $this->assertTrue($line['gold_item']['current_state_redacted']);
            foreach ($sensitiveItemKeys as $forbiddenKey) {
                $this->assertArrayNotHasKey($forbiddenKey, $line['gold_item']);
            }
        }
        foreach ($trnList->json('data.0.receipts.0.items') as $receiptLine) {
            $this->assertTrue($receiptLine['gold_item']['current_state_redacted']);
            foreach ($sensitiveItemKeys as $forbiddenKey) {
                $this->assertArrayNotHasKey($forbiddenKey, $receiptLine['gold_item']);
            }
        }

        // 4d) Direct item access remains strictly 403 Forbidden
        $this->getJson("/api/v1/inventory/items/{$workshopItemId}")->assertForbidden();
        $this->getJson("/api/v1/inventory/items/{$consignItemId}")->assertForbidden();

        // 5) Shop-wide authorized Owner retains full live visibility across all endpoints
        Sanctum::actingAs($owner);

        $this->getJson("/api/v1/inventory/workshop-orders/{$workshopOrderId}")
            ->assertOk()
            ->assertJsonPath('data.returned_items.0.branch_id', $branch3->id)
            ->assertJsonPath('data.returned_items.0.status', GoldItemStatus::AVAILABLE->value)
            ->assertJsonPath('data.returned_items.0.location_type', InventoryLocationType::BRANCH->value)
            ->assertJsonPath('data.returned_items.0.current_state_redacted', false);

        $this->getJson("/api/v1/inventory/consignments/{$consignmentReceiptId}")
            ->assertOk()
            ->assertJsonPath('data.items.0.status', GoldItemStatus::IN_TRANSIT->value)
            ->assertJsonPath('data.items.0.location_type', InventoryLocationType::IN_TRANSIT->value)
            ->assertJsonPath('data.items.0.in_transit_transfer_id', $transfer3Id)
            ->assertJsonPath('data.items.0.current_state_redacted', false);

        $ownerTrn = $this->getJson("/api/v1/inventory/transfers/{$transfer1Id}")->assertOk();
        $ownerItemById = collect($ownerTrn->json('data.items'))->keyBy('gold_item_id');
        $this->assertSame($branch3->id, $ownerItemById[$workshopItemId]['gold_item']['branch_id']);
        $this->assertSame($transfer3Id, $ownerItemById[$consignItemId]['gold_item']['in_transit_transfer_id']);
        $this->assertFalse($ownerItemById[$workshopItemId]['gold_item']['current_state_redacted']);

        // 6) Branchless shop preserves full unredacted visibility
        $branchlessShop = Shop::factory()->branchless()->create(['code' => 'FAUD1-BL']);
        $branchlessShop->settings()->create(['default_karat' => 21, 'allowed_wastage_mg' => 200]);
        $blOwner = User::factory()->forShop($branchlessShop)->create();
        $blOwner->assignRole(RoleName::OWNER->value);

        Sanctum::actingAs($blOwner);
        $blCon = $this->withHeaders(['Idempotency-Key' => 'faud1-bl-con'])
            ->postJson('/api/v1/inventory/consignments', [
                'receipt_number' => 'CON-BL',
                'merchant_code' => 'MRC-BL',
                'merchant_name' => 'Branchless Merchant',
                'items' => [
                    ['code' => 'BL-ITEM-1', 'name' => 'Ring', 'karat' => 21, 'weight_mg' => 2_500],
                ],
            ])->assertCreated();

        $this->getJson('/api/v1/inventory/consignments/'.$blCon->json('data.id'))
            ->assertOk()
            ->assertJsonPath('data.items.0.status', GoldItemStatus::AVAILABLE->value)
            ->assertJsonPath('data.items.0.location_type', InventoryLocationType::SHOP->value)
            ->assertJsonPath('data.items.0.branch_id', null)
            ->assertJsonPath('data.items.0.current_state_redacted', false);
    }

    public function test_f_aud_1_reconciliation_in_transit_null_branch_redacts_unauthorized_tampering_and_detects_shop_wide(): void
    {
        $shop = Shop::factory()->branched()->create(['code' => 'FAUD1-REC']);
        $shop->settings()->create(['default_karat' => 21, 'allowed_wastage_mg' => 200]);

        $branch1 = Branch::factory()->for($shop)->main()->create(['code' => 'BR-01', 'name' => 'Origin Branch One']);
        $branch2 = Branch::factory()->for($shop)->create(['code' => 'BR-02', 'name' => 'Relay Branch Two']);
        $branch3 = Branch::factory()->for($shop)->create(['code' => 'BR-03', 'name' => 'Vault Branch Three']);

        $owner = User::factory()->forShop($shop)->allBranches()->create();
        $owner->assignRole(RoleName::OWNER->value);

        $reconRole = Role::findOrCreate('f_aud_1_recon', 'sanctum');
        $reconRole->givePermissionTo([
            PermissionName::INVENTORY_VIEW->value,
            PermissionName::RECOVERY_RECONCILE->value,
        ]);

        $managerB1 = User::factory()->forShop($shop)->create();
        $managerB1->assignRole($reconRole);
        $managerB1->branches()->attach($branch1->id, ['shop_id' => $shop->id, 'is_default' => true, 'is_active' => true]);

        Sanctum::actingAs($owner);

        // Originating Branch 1 workshop order returning two pieces:
        //  - MOVED-IN-TRANSIT (moves B1 -> B2 accepted -> B2 -> B3 IN_TRANSIT with branch_id = NULL)
        //  - AUTH-IN-TRANSIT  (dispatched B1 -> B2 left IN_TRANSIT with branch_id = NULL, authorized to B1)
        $b1Scrap = $this->withHeaders(['Idempotency-Key' => 'faud1r-s1', 'X-Branch-Id' => (string) $branch1->id])
            ->postJson('/api/v1/inventory/scrap-lots', [
                'lot_code' => 'LOT-B1-R',
                'karat' => 21,
                'weight_mg' => 15_000,
            ])->assertCreated();

        $b1Order = $this->withHeaders(['Idempotency-Key' => 'faud1r-o1', 'X-Branch-Id' => (string) $branch1->id])
            ->postJson('/api/v1/inventory/scrap-lots/'.$b1Scrap->json('data.id').'/workshop-orders', [
                'order_number' => 'WKS-B1-R',
                'workshop_name' => 'B1 Bench',
                'sent_weight_mg' => 15_000,
            ])->assertCreated();
        $b1OrderId = (int) $b1Order->json('data.id');

        $b1Receipt = $this->withHeaders(['Idempotency-Key' => 'faud1r-wr1'])
            ->postJson("/api/v1/inventory/workshop-orders/{$b1OrderId}/receipts", [
                'receipt_number' => 'WR-B1-ORIGIN',
                'items' => [
                    ['code' => 'ITM-UNAUTH-TRANSIT', 'name' => 'Secret Transit Piece', 'karat' => 21, 'weight_mg' => 9_900],
                    ['code' => 'ITM-AUTH-TRANSIT', 'name' => 'Authorized Transit Piece', 'karat' => 21, 'weight_mg' => 5_000],
                ],
            ])->assertCreated();
        $b1ReceiptId = (int) $b1Receipt->json('data.id');
        $unauthTransitItemId = (int) $b1Receipt->json('data.items.0.id');
        $authTransitItemId = (int) $b1Receipt->json('data.items.1.id');

        // Unrelated Branch 2 workshop order whose item is also IN_TRANSIT B2 -> B3 (branch_id = NULL)
        $b2Scrap = $this->withHeaders(['Idempotency-Key' => 'faud1r-s2', 'X-Branch-Id' => (string) $branch2->id])
            ->postJson('/api/v1/inventory/scrap-lots', [
                'lot_code' => 'LOT-B2-R',
                'karat' => 21,
                'weight_mg' => 8_000,
            ])->assertCreated();
        $b2Order = $this->withHeaders(['Idempotency-Key' => 'faud1r-o2', 'X-Branch-Id' => (string) $branch2->id])
            ->postJson('/api/v1/inventory/scrap-lots/'.$b2Scrap->json('data.id').'/workshop-orders', [
                'order_number' => 'WKS-B2-UNREL',
                'workshop_name' => 'B2 Bench',
                'sent_weight_mg' => 8_000,
            ])->assertCreated();
        $b2OrderId = (int) $b2Order->json('data.id');

        $b2Receipt = $this->withHeaders(['Idempotency-Key' => 'faud1r-wr2'])
            ->postJson("/api/v1/inventory/workshop-orders/{$b2OrderId}/receipts", [
                'receipt_number' => 'WR-B2-UNREL',
                'items' => [
                    ['code' => 'ITM-B2-ONLY-TRN', 'name' => 'B2 Transit Piece', 'karat' => 21, 'weight_mg' => 7_900],
                ],
            ])->assertCreated();
        $b2UnrelatedItemId = (int) $b2Receipt->json('data.items.0.id');

        // Transfer BOTH B1 items B1 -> B2; accept ONLY $unauthTransitItemId at B2, leave $authTransitItemId IN_TRANSIT on T1
        $t1 = $this->withHeaders(['Idempotency-Key' => 'faud1r-t1', 'X-Branch-Id' => (string) $branch1->id])
            ->postJson('/api/v1/inventory/transfers', [
                'transfer_number' => 'TRN-R-B1-B2',
                'to_branch_id' => $branch2->id,
                'item_ids' => [$unauthTransitItemId, $authTransitItemId],
            ])->assertCreated();

        $this->withHeaders(['Idempotency-Key' => 'faud1r-t1-acc', 'X-Branch-Id' => (string) $branch2->id])
            ->postJson('/api/v1/inventory/transfers/'.$t1->json('data.id').'/accept', [
                'receipt_number' => 'RCP-R-B1-B2',
                'item_ids' => [$unauthTransitItemId],
            ])->assertOk();

        // Dispatch $unauthTransitItemId + $b2UnrelatedItemId on unauthorized Transfer T2 (B2 -> B3), leaving both IN_TRANSIT (branch_id = NULL)
        $t2 = $this->withHeaders(['Idempotency-Key' => 'faud1r-t2', 'X-Branch-Id' => (string) $branch2->id])
            ->postJson('/api/v1/inventory/transfers', [
                'transfer_number' => 'TRN-R-B2-B3',
                'to_branch_id' => $branch3->id,
                'item_ids' => [$unauthTransitItemId, $b2UnrelatedItemId],
            ])->assertCreated();
        $t2Id = (int) $t2->json('data.id');

        // Clean baseline: Manager B1 is balanced and sees ONLY authorized in-transit weight (5,000 mg)
        $this->flushHeaders();
        Sanctum::actingAs($managerB1);

        $this->getJson('/api/v1/inventory/reconciliation')
            ->assertOk()
            ->assertJsonPath('data.is_balanced', true)
            ->assertJsonPath('data.discrepancies', [])
            ->assertJsonPath('data.in_transit.outgoing_mg', 5_000)
            ->assertJsonPath('data.in_transit.total_mg', 5_000);

        // 1) Tamper karat on $unauthTransitItemId while IN_TRANSIT on B2 -> B3 (branch_id = NULL)
        DB::table('gold_items')->where('id', $unauthTransitItemId)->update(['karat' => 18]);

        $b1KaratTamper = $this->getJson('/api/v1/inventory/reconciliation')->assertOk();
        $b1KaratTamper->assertJsonPath('data.is_balanced', false)
            ->assertJsonCount(1, 'data.discrepancies')
            ->assertJsonPath('data.discrepancies.0.type', 'WORKSHOP_RECEIPT_ITEM_MISMATCH')
            ->assertJsonPath('data.discrepancies.0.workshop_receipt_id', $b1ReceiptId)
            ->assertJsonPath('data.discrepancies.0.receipt_number', 'WR-B1-ORIGIN')
            ->assertJsonPath('data.discrepancies.0.redacted', true);

        $firstDisc = $b1KaratTamper->json('data.discrepancies.0');
        $this->assertArrayNotHasKey('gold_item_id', $firstDisc);
        $this->assertArrayNotHasKey('item_code', $firstDisc);
        $this->assertArrayNotHasKey('branch_id', $firstDisc);
        $this->assertArrayNotHasKey('in_transit_transfer_id', $firstDisc);

        $b1KaratRaw = json_encode($b1KaratTamper->json(), JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('ITM-UNAUTH-TRANSIT', $b1KaratRaw);
        $this->assertStringNotContainsString('Vault Branch Three', $b1KaratRaw);
        $this->assertStringNotContainsString('TRN-R-B2-B3', $b1KaratRaw);

        // Shop-wide Owner detects complete unredacted tampering
        Sanctum::actingAs($owner);
        $ownerKaratTamper = $this->getJson('/api/v1/inventory/reconciliation')->assertOk();
        $ownerKaratTamper->assertJsonPath('data.is_balanced', false);
        $ownerTypes = collect($ownerKaratTamper->json('data.discrepancies'))->pluck('type')->all();
        $this->assertContains('WORKSHOP_RECEIPT_ITEM_MISMATCH', $ownerTypes);
        $this->assertContains('ITEM_KARAT_MISMATCH', $ownerTypes);
        $this->assertContains('ITM-UNAUTH-TRANSIT', collect($ownerKaratTamper->json('data.discrepancies'))->pluck('item_code')->all());

        // 2) Restore karat and tamper workshop_order_id lineage on $unauthTransitItemId while IN_TRANSIT on B2 -> B3
        DB::table('gold_items')->where('id', $unauthTransitItemId)->update([
            'karat' => 21,
            'workshop_order_id' => $b2OrderId,
        ]);

        Sanctum::actingAs($managerB1);
        $b1LineageTamper = $this->getJson('/api/v1/inventory/reconciliation')->assertOk();
        $b1LineageTamper->assertJsonPath('data.is_balanced', false)
            ->assertJsonCount(1, 'data.discrepancies')
            ->assertJsonPath('data.discrepancies.0.type', 'WORKSHOP_RECEIPT_ITEM_MISMATCH')
            ->assertJsonPath('data.discrepancies.0.redacted', true);
        $this->assertArrayNotHasKey('gold_item_id', $b1LineageTamper->json('data.discrepancies.0'));
        $this->assertArrayNotHasKey('item_code', $b1LineageTamper->json('data.discrepancies.0'));
        $this->assertStringNotContainsString('ITM-UNAUTH-TRANSIT', json_encode($b1LineageTamper->json(), JSON_THROW_ON_ERROR));

        // 3) Restore $unauthTransitItemId and tamper completely unrelated B2 -> B3 in-transit item ($b2UnrelatedItemId)
        DB::table('gold_items')->where('id', $unauthTransitItemId)->update(['workshop_order_id' => $b1OrderId]);
        DB::table('gold_items')->where('id', $b2UnrelatedItemId)->update(['karat' => 18]);

        $b1UnrelatedCheck = $this->getJson('/api/v1/inventory/reconciliation')->assertOk();
        $b1UnrelatedCheck->assertJsonPath('data.is_balanced', true)
            ->assertJsonPath('data.discrepancies', []);
        $this->assertStringNotContainsString('ITM-B2-ONLY-TRN', json_encode($b1UnrelatedCheck->json(), JSON_THROW_ON_ERROR));

        Sanctum::actingAs($owner);
        $ownerUnrelated = $this->getJson('/api/v1/inventory/reconciliation')->assertOk();
        $ownerUnrelated->assertJsonPath('data.is_balanced', false);
        $this->assertContains('ITM-B2-ONLY-TRN', collect($ownerUnrelated->json('data.discrepancies'))->pluck('item_code')->all());

        // 4) Restore $b2UnrelatedItemId and tamper AUTHORIZED in-transit item ($authTransitItemId on B1 -> B2)
        DB::table('gold_items')->where('id', $b2UnrelatedItemId)->update(['karat' => 21]);
        DB::table('gold_items')->where('id', $authTransitItemId)->update(['karat' => 18]);

        Sanctum::actingAs($managerB1);
        $b1AuthTransitTamper = $this->getJson('/api/v1/inventory/reconciliation')->assertOk();
        $b1AuthTransitTamper->assertJsonPath('data.is_balanced', false);
        $authTypes = collect($b1AuthTransitTamper->json('data.discrepancies'))->pluck('type')->all();
        $this->assertContains('WORKSHOP_RECEIPT_ITEM_MISMATCH', $authTypes);
        $this->assertContains('ITEM_KARAT_MISMATCH', $authTypes);
        $this->assertContains('ITM-AUTH-TRANSIT', collect($b1AuthTransitTamper->json('data.discrepancies'))->pluck('item_code')->all());
        $this->assertGreaterThan(0, $t2Id);

        // 5) Branchless shop with branch_id = NULL continues to detect tampering with full visibility
        $blShop = Shop::factory()->branchless()->create(['code' => 'FAUD1-BL-R']);
        $blShop->settings()->create(['default_karat' => 21, 'allowed_wastage_mg' => 200]);
        $blOwner = User::factory()->forShop($blShop)->create();
        $blOwner->assignRole(RoleName::OWNER->value);

        Sanctum::actingAs($blOwner);
        $blScrap = $this->withHeaders(['Idempotency-Key' => 'faud1bl-s'])
            ->postJson('/api/v1/inventory/scrap-lots', ['lot_code' => 'BL-LOT', 'karat' => 21, 'weight_mg' => 5_000])->assertCreated();
        $blOrder = $this->withHeaders(['Idempotency-Key' => 'faud1bl-o'])
            ->postJson('/api/v1/inventory/scrap-lots/'.$blScrap->json('data.id').'/workshop-orders', [
                'order_number' => 'WKS-BL',
                'workshop_name' => 'BL Bench',
                'sent_weight_mg' => 5_000,
            ])->assertCreated();
        $blRec = $this->withHeaders(['Idempotency-Key' => 'faud1bl-r'])
            ->postJson('/api/v1/inventory/workshop-orders/'.$blOrder->json('data.id').'/receipts', [
                'receipt_number' => 'WR-BL',
                'items' => [['code' => 'BL-ITM', 'name' => 'BL Ring', 'karat' => 21, 'weight_mg' => 4_950]],
            ])->assertCreated();

        $this->getJson('/api/v1/inventory/reconciliation')
            ->assertOk()
            ->assertJsonPath('data.is_balanced', true)
            ->assertJsonPath('data.discrepancies', []);

        DB::table('gold_items')->where('id', (int) $blRec->json('data.items.0.id'))->update(['karat' => 18]);

        $blTamper = $this->getJson('/api/v1/inventory/reconciliation')->assertOk();
        $blTamper->assertJsonPath('data.is_balanced', false);
        $blTypes = collect($blTamper->json('data.discrepancies'))->pluck('type')->all();
        $this->assertContains('WORKSHOP_RECEIPT_ITEM_MISMATCH', $blTypes);
        $this->assertContains('ITEM_KARAT_MISMATCH', $blTypes);
    }
}
