<?php

namespace Tests\Unit;

use App\Enums\GoldItemStatus;
use App\Enums\InventoryLocationType;
use App\Enums\InventoryMovementType;
use App\Enums\OperatingScope;
use App\Enums\OwnershipType;
use App\Enums\WastageLimitMode;
use App\Exceptions\InventoryException;
use App\Models\Branch;
use App\Models\GoldItem;
use App\Models\InventoryMovement;
use App\Models\ScrapGoldLot;
use App\Models\Shop;
use App\Models\User;
use App\Services\Inventory\WorkshopService;
use App\Support\Tenancy\OperatingContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LogicException;
use Tests\TestCase;

class GoldItemGuardTest extends TestCase
{
    use RefreshDatabase;

    public function test_pending_approval_and_in_transit_items_are_blocked_from_sale_or_transfer(): void
    {
        $shop = Shop::factory()->branched()->create();
        $branch1 = Branch::factory()->for($shop)->main()->create();
        $branch2 = Branch::factory()->for($shop)->create();
        $creator = User::factory()->forShop($shop)->create();

        $contextB1 = new OperatingContext(
            shopId: $shop->id,
            shop: $shop,
            hasBranches: true,
            scope: OperatingScope::BRANCH,
            branchId: $branch1->id,
            branch: $branch1,
        );

        $contextB2 = new OperatingContext(
            shopId: $shop->id,
            shop: $shop,
            hasBranches: true,
            scope: OperatingScope::BRANCH,
            branchId: $branch2->id,
            branch: $branch2,
        );

        $pendingItem = GoldItem::factory()->create([
            'shop_id' => $shop->id,
            'code' => 'P-PEND',
            'status' => GoldItemStatus::PENDING_APPROVAL,
            'location_type' => InventoryLocationType::PENDING_APPROVAL,
            'branch_id' => $branch1->id,
            'created_by' => $creator->id,
        ]);

        try {
            $pendingItem->assertAvailableForSaleOrTransfer($contextB1);
            $this->fail('Expected pending approval item to fail availability guard.');
        } catch (InventoryException $e) {
            $this->assertSame('ITEM_PENDING_APPROVAL', $e->errorCode);
            $this->assertSame(422, $e->statusCode);
        }

        $transitItem = GoldItem::factory()->create([
            'shop_id' => $shop->id,
            'code' => 'P-TRN',
            'status' => GoldItemStatus::IN_TRANSIT,
            'location_type' => InventoryLocationType::IN_TRANSIT,
            'branch_id' => null,
            'created_by' => $creator->id,
        ]);

        foreach ([$contextB1, $contextB2] as $ctx) {
            try {
                $transitItem->assertAvailableForSaleOrTransfer($ctx);
                $this->fail('Expected in-transit item to fail availability guard.');
            } catch (InventoryException $e) {
                $this->assertSame('ITEM_IN_TRANSIT', $e->errorCode);
                $this->assertSame(422, $e->statusCode);
            }
        }

        $availableB1 = GoldItem::factory()->forBranch($shop->id, $branch1->id)->create([
            'code' => 'P-AVAIL',
            'created_by' => $creator->id,
        ]);

        $availableB1->assertAvailableForSaleOrTransfer($contextB1);
        $this->assertTrue(true);

        try {
            $availableB1->assertAvailableForSaleOrTransfer($contextB2);
            $this->fail('Expected Branch 1 item to fail Branch 2 context check.');
        } catch (InventoryException $e) {
            $this->assertSame('ITEM_NOT_AVAILABLE', $e->errorCode);
        }
    }

    public function test_inventory_movement_is_immutable_and_per_gram_wastage_uses_exact_integer_math(): void
    {
        $shop = Shop::factory()->branchless()->create();
        $shop->settings()->create([
            'default_karat' => 21,
            'allowed_wastage_mg' => 15, // 15 mg per gram
            'wastage_limit_mode' => WastageLimitMode::PER_GRAM_MG,
            'require_owner_approval_above_wastage' => true,
        ]);
        $creator = User::factory()->forShop($shop)->create();

        $lot = ScrapGoldLot::factory()->create([
            'shop_id' => $shop->id,
            'available_weight_mg' => 20_500,
            'initial_weight_mg' => 20_500,
            'created_by' => $creator->id,
        ]);

        $context = new OperatingContext(
            shopId: $shop->id,
            shop: $shop->load('settings'),
            hasBranches: false,
            scope: OperatingScope::SHOP,
            branchId: null,
            branch: null,
        );

        /** @var WorkshopService $workshopService */
        $workshopService = app(WorkshopService::class);
        $order = $workshopService->dispatchToWorkshop($context, $lot, [
            'order_number' => 'WKS-PG-1',
            'workshop_name' => 'Master Bench',
            'sent_weight_mg' => 20_500, // 20,500 * 15 / 1000 = 307.5 -> HALF_UP = 308 mg
        ], $creator);

        $this->assertSame(308, $order->allowed_wastage_mg);

        $movement = InventoryMovement::query()->firstOrFail();

        $this->expectException(LogicException::class);
        $movement->update(['weight_mg' => 999_999]);
    }

    public function test_inventory_movement_cannot_be_deleted(): void
    {
        $shop = Shop::factory()->branchless()->create();
        $creator = User::factory()->forShop($shop)->create();

        $movement = InventoryMovement::query()->create([
            'shop_id' => $shop->id,
            'movement_key' => InventoryMovement::buildMovementKey(
                'test',
                1,
                InventoryMovementType::SCRAP_RECEIVED,
                null,
                $shop->id
            ),
            'movement_type' => InventoryMovementType::SCRAP_RECEIVED,
            'ownership_type' => OwnershipType::SHOP_OWNED,
            'karat' => 21,
            'weight_mg' => 1_000,
            'source_type' => 'test',
            'source_id' => 1,
            'actor_user_id' => $creator->id,
        ]);

        $this->expectException(LogicException::class);
        $movement->delete();
    }
}
