<?php

namespace Tests\Feature\Inventory;

use App\Enums\PermissionName;
use App\Enums\RoleName;
use App\Models\Branch;
use App\Models\GoldItem;
use App\Models\ScrapGoldLot;
use App\Models\Shop;
use App\Models\User;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class InventoryIsolationAndRbacTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
    }

    public function test_cross_tenant_inventory_isolation_and_identical_business_codes_across_shops(): void
    {
        $shopA = Shop::factory()->branched()->create(['code' => 'ISO-A']);
        $shopA->settings()->create(['default_karat' => 21, 'allowed_wastage_mg' => 200]);
        $branchA1 = Branch::factory()->for($shopA)->main()->create(['code' => 'BR-01']);

        $shopB = Shop::factory()->branchless()->create(['code' => 'ISO-B']);
        $shopB->settings()->create(['default_karat' => 21, 'allowed_wastage_mg' => 200]);

        $ownerA = User::factory()->forShop($shopA)->allBranches()->create();
        $ownerA->assignRole(RoleName::OWNER->value);

        $ownerB = User::factory()->forShop($shopB)->create();
        $ownerB->assignRole(RoleName::OWNER->value);

        // Both Shop A and Shop B create exact same lot_code, consignment receipt, item code, and idempotency key
        Sanctum::actingAs($ownerA);
        $lotA = $this->withHeaders([
            'Idempotency-Key' => 'shared-key-001',
            'X-Branch-Id' => (string) $branchA1->id,
        ])->postJson('/api/v1/inventory/scrap-lots', [
            'lot_code' => 'SCRAP-SHARED',
            'karat' => 21,
            'weight_mg' => 10_000,
        ])->assertCreated();

        $conA = $this->withHeaders([
            'Idempotency-Key' => 'shared-con-001',
            'X-Branch-Id' => (string) $branchA1->id,
        ])->postJson('/api/v1/inventory/consignments', [
            'receipt_number' => 'CON-SHARED',
            'merchant_code' => 'MRC-1',
            'merchant_name' => 'Merchant A',
            'items' => [
                ['code' => 'P1', 'name' => 'Piece P1', 'karat' => 21, 'weight_mg' => 3_000],
            ],
        ])->assertCreated();

        $this->flushHeaders();
        Sanctum::actingAs($ownerB);
        $lotB = $this->withHeaders(['Idempotency-Key' => 'shared-key-001'])
            ->postJson('/api/v1/inventory/scrap-lots', [
                'lot_code' => 'SCRAP-SHARED',
                'karat' => 21,
                'weight_mg' => 15_000,
            ])->assertCreated();

        $this->withHeaders(['Idempotency-Key' => 'shared-con-001'])
            ->postJson('/api/v1/inventory/consignments', [
                'receipt_number' => 'CON-SHARED',
                'merchant_code' => 'MRC-1',
                'merchant_name' => 'Merchant B',
                'items' => [
                    ['code' => 'P1', 'name' => 'Piece P1', 'karat' => 21, 'weight_mg' => 4_000],
                ],
            ])->assertCreated();

        // Owner B CANNOT view Shop A resources
        $this->getJson('/api/v1/inventory/scrap-lots/'.$lotA->json('data.id'))->assertForbidden();
        $this->getJson('/api/v1/inventory/consignments/'.$conA->json('data.id'))->assertForbidden();

        // Owner B item list contains ONLY Shop B's P1
        $itemsB = $this->getJson('/api/v1/inventory/items')->assertOk()->json('data');
        $this->assertCount(1, $itemsB);
        $this->assertSame(4_000, $itemsB[0]['weight_mg']);
        $this->assertSame($shopB->id, $itemsB[0]['shop_id']);

        // Client-supplied shop_id / branch_id in payload body is completely ignored
        Sanctum::actingAs($ownerB);
        $spoofedRes = $this->withHeaders(['Idempotency-Key' => 'spoof-attempt'])
            ->postJson('/api/v1/inventory/scrap-lots', [
                'shop_id' => $shopA->id,
                'branch_id' => $branchA1->id,
                'lot_code' => 'SCRAP-B-OWN',
                'karat' => 21,
                'weight_mg' => 2_000,
            ])->assertCreated();

        $this->assertSame($shopB->id, $spoofedRes->json('data.shop_id'));
        $this->assertNull($spoofedRes->json('data.branch_id'));
        $this->assertNotEquals($lotA->json('data.id'), $lotB->json('data.id'));
    }

    public function test_branch_restricted_keeper_isolation_and_accountant_reconciliation_access(): void
    {
        $shop = Shop::factory()->branched()->create(['code' => 'BR-ISO']);
        $shop->settings()->create(['default_karat' => 21, 'allowed_wastage_mg' => 200]);
        $branch1 = Branch::factory()->for($shop)->main()->create(['code' => 'BR-01']);
        $branch2 = Branch::factory()->for($shop)->create(['code' => 'BR-02']);

        $owner = User::factory()->forShop($shop)->allBranches()->create();
        $owner->assignRole(RoleName::OWNER->value);

        $keeperB1 = User::factory()->forShop($shop)->create();
        $keeperB1->assignRole(RoleName::WAREHOUSE_KEEPER->value);
        $keeperB1->branches()->attach($branch1->id, ['shop_id' => $shop->id, 'is_default' => true, 'is_active' => true]);

        $accountant = User::factory()->forShop($shop)->allBranches()->create();
        $accountant->assignRole(RoleName::ACCOUNTANT->value);

        $lotB2 = ScrapGoldLot::factory()->create([
            'shop_id' => $shop->id,
            'branch_id' => $branch2->id,
            'lot_code' => 'LOT-B2-ONLY',
            'created_by' => $owner->id,
        ]);

        $itemB2 = GoldItem::factory()->forBranch($shop->id, $branch2->id)->create([
            'code' => 'ITM-B2-ONLY',
            'created_by' => $owner->id,
        ]);

        // Keeper B1 cannot view Branch 2 scrap or item directly or spoof X-Branch-Id
        Sanctum::actingAs($keeperB1);
        $this->getJson("/api/v1/inventory/scrap-lots/{$lotB2->id}")->assertForbidden();
        $this->getJson("/api/v1/inventory/items/{$itemB2->id}")->assertForbidden();
        $this->withHeaders([
            'Idempotency-Key' => 'spoof-b2-hdr',
            'X-Branch-Id' => (string) $branch2->id,
        ])->postJson('/api/v1/inventory/scrap-lots', [
            'lot_code' => 'LOT-DENIED',
            'karat' => 21,
            'weight_mg' => 1_000,
        ])->assertForbidden();

        $this->flushHeaders();
        $this->assertCount(0, $this->getJson('/api/v1/inventory/items')->assertOk()->json('data'));

        // Accountant can view reconciliation but cannot mutate inventory
        Sanctum::actingAs($accountant);
        $this->getJson('/api/v1/inventory/reconciliation')
            ->assertOk()
            ->assertJsonPath('data.shop_id', $shop->id);

        $this->withHeaders([
            'Idempotency-Key' => 'acc-denied',
            'X-Branch-Id' => (string) $branch1->id,
        ])->postJson('/api/v1/inventory/scrap-lots', [
            'lot_code' => 'LOT-ACC-DENY',
            'karat' => 21,
            'weight_mg' => 1_000,
        ])->assertForbidden();

        // Owner creating scrap on branched shop without X-Branch-Id must receive 422 BRANCH_CONTEXT_REQUIRED
        $this->flushHeaders();
        Sanctum::actingAs($owner);
        $this->withHeaders(['Idempotency-Key' => 'missing-branch-hdr'])
            ->postJson('/api/v1/inventory/scrap-lots', [
                'lot_code' => 'LOT-NO-HDR',
                'karat' => 21,
                'weight_mg' => 1_000,
            ])->assertStatus(422)
            ->assertJsonPath('error_code', 'BRANCH_CONTEXT_REQUIRED');
    }

    public function test_l3_custom_role_with_workshop_manage_only_can_dispatch_in_authorized_branch_without_inventory_view(): void
    {
        $shopA = Shop::factory()->branched()->create(['code' => 'L3-SHOP-A']);
        $shopA->settings()->create(['default_karat' => 21, 'allowed_wastage_mg' => 200]);
        $branch1 = Branch::factory()->for($shopA)->main()->create(['code' => 'BR-01']);
        $branch2 = Branch::factory()->for($shopA)->create(['code' => 'BR-02']);

        $shopB = Shop::factory()->branchless()->create(['code' => 'L3-SHOP-B']);
        $shopB->settings()->create(['default_karat' => 21, 'allowed_wastage_mg' => 200]);

        $ownerA = User::factory()->forShop($shopA)->allBranches()->create();
        $ownerB = User::factory()->forShop($shopB)->create();

        $lotB1 = ScrapGoldLot::factory()->create([
            'shop_id' => $shopA->id,
            'branch_id' => $branch1->id,
            'lot_code' => 'L3-LOT-B1',
            'available_weight_mg' => 15_000,
            'created_by' => $ownerA->id,
        ]);
        $lotB2 = ScrapGoldLot::factory()->create([
            'shop_id' => $shopA->id,
            'branch_id' => $branch2->id,
            'lot_code' => 'L3-LOT-B2',
            'available_weight_mg' => 15_000,
            'created_by' => $ownerA->id,
        ]);
        $lotShopB = ScrapGoldLot::factory()->create([
            'shop_id' => $shopB->id,
            'branch_id' => null,
            'lot_code' => 'L3-LOT-SHOPB',
            'available_weight_mg' => 15_000,
            'created_by' => $ownerB->id,
        ]);

        // Custom role with ONLY workshop.manage (no inventory.view)
        $workshopOnlyRole = Role::findOrCreate('workshop_operator_only', 'sanctum');
        $workshopOnlyRole->givePermissionTo([PermissionName::WORKSHOP_MANAGE->value]);

        $operatorB1 = User::factory()->forShop($shopA)->create();
        $operatorB1->assignRole($workshopOnlyRole);
        $operatorB1->branches()->attach($branch1->id, ['shop_id' => $shopA->id, 'is_default' => true, 'is_active' => true]);

        // Viewer-only role with inventory.view (no workshop.manage)
        $viewOnlyRole = Role::findOrCreate('inventory_viewer_only', 'sanctum');
        $viewOnlyRole->givePermissionTo([PermissionName::INVENTORY_VIEW->value]);

        $viewerB1 = User::factory()->forShop($shopA)->create();
        $viewerB1->assignRole($viewOnlyRole);
        $viewerB1->branches()->attach($branch1->id, ['shop_id' => $shopA->id, 'is_default' => true, 'is_active' => true]);

        // 1) workshop.manage + valid Branch 1 succeeds WITHOUT inventory.view
        Sanctum::actingAs($operatorB1);
        $this->withHeaders([
            'Idempotency-Key' => 'l3-ok-b1',
            'X-Branch-Id' => (string) $branch1->id,
        ])->postJson("/api/v1/inventory/scrap-lots/{$lotB1->id}/workshop-orders", [
            'order_number' => 'WKS-L3-OK',
            'workshop_name' => 'Operator Bench',
            'sent_weight_mg' => 5_000,
        ])->assertCreated();

        // 2) Same operator still cannot read inventory.view GET endpoint or touch Branch 2 or Shop B lots
        $this->getJson("/api/v1/inventory/scrap-lots/{$lotB1->id}")->assertForbidden();
        $this->withHeaders([
            'Idempotency-Key' => 'l3-deny-b2',
            'X-Branch-Id' => (string) $branch2->id,
        ])->postJson("/api/v1/inventory/scrap-lots/{$lotB2->id}/workshop-orders", [
            'order_number' => 'WKS-L3-DENY-B2',
            'workshop_name' => 'Operator Bench',
            'sent_weight_mg' => 5_000,
        ])->assertForbidden();
        $this->withHeaders([
            'Idempotency-Key' => 'l3-deny-shopb',
            'X-Branch-Id' => (string) $branch1->id,
        ])->postJson("/api/v1/inventory/scrap-lots/{$lotShopB->id}/workshop-orders", [
            'order_number' => 'WKS-L3-DENY-SB',
            'workshop_name' => 'Operator Bench',
            'sent_weight_mg' => 5_000,
        ])->assertForbidden();

        // 3) Viewer with inventory.view but NO workshop.manage cannot dispatch
        Sanctum::actingAs($viewerB1);
        $this->withHeaders([
            'Idempotency-Key' => 'l3-deny-viewer',
            'X-Branch-Id' => (string) $branch1->id,
        ])->postJson("/api/v1/inventory/scrap-lots/{$lotB1->id}/workshop-orders", [
            'order_number' => 'WKS-L3-VIEWER',
            'workshop_name' => 'Viewer Attempt',
            'sent_weight_mg' => 1_000,
        ])->assertForbidden();
    }
}
