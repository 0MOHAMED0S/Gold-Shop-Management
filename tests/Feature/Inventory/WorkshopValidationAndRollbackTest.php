<?php

namespace Tests\Feature\Inventory;

use App\Enums\RoleName;
use App\Enums\ScrapLotStatus;
use App\Enums\WorkshopOrderStatus;
use App\Models\GoldItem;
use App\Models\IdempotencyKey;
use App\Models\InventoryMovement;
use App\Models\ScrapGoldLot;
use App\Models\Shop;
use App\Models\User;
use App\Models\WastageRecord;
use App\Models\WorkshopOrder;
use App\Models\WorkshopReceipt;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class WorkshopValidationAndRollbackTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
    }

    public function test_m2_workshop_receipt_enforces_matching_karat_and_rejects_mismatch(): void
    {
        $shop = Shop::factory()->branchless()->create(['code' => 'M2-SHOP']);
        $shop->settings()->create(['default_karat' => 21, 'allowed_wastage_mg' => 200]);
        $owner = User::factory()->forShop($shop)->create();
        $owner->assignRole(RoleName::OWNER->value);

        Sanctum::actingAs($owner);

        $scrapRes = $this->withHeaders(['Idempotency-Key' => 'm2-scrap'])
            ->postJson('/api/v1/inventory/scrap-lots', [
                'lot_code' => 'M2-LOT-21K',
                'karat' => 21,
                'weight_mg' => 10_000,
            ])->assertCreated();

        $orderRes = $this->withHeaders(['Idempotency-Key' => 'm2-order'])
            ->postJson('/api/v1/inventory/scrap-lots/'.$scrapRes->json('data.id').'/workshop-orders', [
                'order_number' => 'WKS-M2-21K',
                'workshop_name' => 'M2 Smith',
                'sent_weight_mg' => 10_000,
            ])->assertCreated();
        $orderId = (int) $orderRes->json('data.id');

        // 1) Mismatching karat (18k vs 21k dispatched scrap) MUST fail with 422 WORKSHOP_KARAT_MISMATCH and roll back cleanly
        $this->withHeaders(['Idempotency-Key' => 'm2-rec-mismatch'])
            ->postJson("/api/v1/inventory/workshop-orders/{$orderId}/receipts", [
                'receipt_number' => 'WR-M2-BAD',
                'items' => [
                    ['code' => 'M2-GOOD', 'name' => 'Matching Item', 'karat' => 21, 'weight_mg' => 5_000],
                    ['code' => 'M2-BAD', 'name' => 'Wrong Karat Item', 'karat' => 18, 'weight_mg' => 4_900],
                ],
            ])->assertStatus(422)
            ->assertJsonPath('error_code', 'WORKSHOP_KARAT_MISMATCH');

        $this->assertSame(0, WorkshopReceipt::query()->forShop($shop->id)->count());
        $this->assertSame(0, GoldItem::query()->forShop($shop->id)->count());
        $this->assertSame(0, WastageRecord::query()->forShop($shop->id)->count());
        $this->assertSame(0, IdempotencyKey::query()->forShop($shop->id)->where('idempotency_key', 'm2-rec-mismatch')->count());
        $this->assertSame(WorkshopOrderStatus::DISPATCHED, WorkshopOrder::findOrFail($orderId)->status);

        // 2) Matching karat (21k) succeeds cleanly on retry with exact same key
        $this->withHeaders(['Idempotency-Key' => 'm2-rec-mismatch'])
            ->postJson("/api/v1/inventory/workshop-orders/{$orderId}/receipts", [
                'receipt_number' => 'WR-M2-OK',
                'items' => [
                    ['code' => 'M2-GOOD-1', 'name' => 'Ring 21k', 'karat' => 21, 'weight_mg' => 5_000],
                    ['code' => 'M2-GOOD-2', 'name' => 'Pendant 21k', 'karat' => 21, 'weight_mg' => 4_900],
                ],
            ])->assertCreated()
            ->assertJsonPath('data.items.0.karat', 21)
            ->assertJsonPath('data.items.1.karat', 21);

        $this->assertSame(1, WorkshopReceipt::query()->forShop($shop->id)->count());
        $this->assertSame(2, GoldItem::query()->forShop($shop->id)->count());
    }

    public function test_l2_workshop_receipt_aborts_and_rolls_back_when_in_workshop_weight_is_insufficient(): void
    {
        $shop = Shop::factory()->branchless()->create(['code' => 'L2-SHOP']);
        $shop->settings()->create(['default_karat' => 21, 'allowed_wastage_mg' => 200]);
        $owner = User::factory()->forShop($shop)->create();
        $owner->assignRole(RoleName::OWNER->value);

        Sanctum::actingAs($owner);

        $scrapRes = $this->withHeaders(['Idempotency-Key' => 'l2-scrap'])
            ->postJson('/api/v1/inventory/scrap-lots', [
                'lot_code' => 'L2-LOT',
                'karat' => 21,
                'weight_mg' => 10_000,
            ])->assertCreated();
        $lotId = (int) $scrapRes->json('data.id');

        $orderRes = $this->withHeaders(['Idempotency-Key' => 'l2-order'])
            ->postJson("/api/v1/inventory/scrap-lots/{$lotId}/workshop-orders", [
                'order_number' => 'WKS-L2',
                'workshop_name' => 'L2 Smith',
                'sent_weight_mg' => 10_000,
            ])->assertCreated();
        $orderId = (int) $orderRes->json('data.id');

        // Corrupt persisted in_workshop_weight_mg below sent_weight_mg (e.g. external anomaly)
        DB::table('scrap_gold_lots')->where('id', $lotId)->update([
            'in_workshop_weight_mg' => 4_000,
        ]);

        $movementCountBefore = InventoryMovement::query()->forShop($shop->id)->count();

        // Must NOT silently clamp to zero — must fail with 409 INSUFFICIENT_IN_WORKSHOP_WEIGHT and roll back everything
        $this->withHeaders(['Idempotency-Key' => 'l2-rec-fail'])
            ->postJson("/api/v1/inventory/workshop-orders/{$orderId}/receipts", [
                'receipt_number' => 'WR-L2-FAIL',
                'items' => [
                    ['code' => 'L2-ITEM', 'name' => 'Ring', 'karat' => 21, 'weight_mg' => 9_900],
                ],
            ])->assertStatus(409)
            ->assertJsonPath('error_code', 'INSUFFICIENT_IN_WORKSHOP_WEIGHT');

        // Stored lot balance remains untouched at 4,000 mg (not clamped to 0)
        $lot = ScrapGoldLot::findOrFail($lotId);
        $this->assertSame(4_000, $lot->in_workshop_weight_mg);
        $this->assertSame(ScrapLotStatus::IN_WORKSHOP, $lot->status);

        // Zero partial DB records, movements, or completed idempotency keys persisted
        $this->assertSame(WorkshopOrderStatus::DISPATCHED, WorkshopOrder::findOrFail($orderId)->status);
        $this->assertSame(0, WorkshopReceipt::query()->forShop($shop->id)->count());
        $this->assertSame(0, WastageRecord::query()->forShop($shop->id)->count());
        $this->assertSame(0, GoldItem::query()->forShop($shop->id)->count());
        $this->assertSame($movementCountBefore, InventoryMovement::query()->forShop($shop->id)->count());
        $this->assertSame(0, IdempotencyKey::query()->forShop($shop->id)->where('idempotency_key', 'l2-rec-fail')->count());
    }
}
