<?php

namespace Tests\Feature\Sales;

use App\Enums\GoldItemStatus;
use App\Enums\InventoryLocationType;
use App\Enums\InventoryMovementType;
use App\Enums\OperatingScope;
use App\Enums\OwnershipType;
use App\Enums\RoleName;
use App\Enums\TreasuryMovementDirection;
use App\Enums\TreasuryMovementType;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\BranchUser;
use App\Models\GoldItem;
use App\Models\IdempotencyKey;
use App\Models\InventoryMovement;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Shop;
use App\Models\Treasury;
use App\Models\TreasuryMovement;
use App\Models\User;
use App\Services\Inventory\InventoryReconciliationService;
use App\Services\Treasury\TreasuryMovementRecorder;
use App\Support\Tenancy\OperatingContext;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use LogicException;
use RuntimeException;
use Tests\Support\TruncatesDatabaseTables;
use Tests\TestCase;

class SalesLifecycleAndIdempotencyTest extends TestCase
{
    use DatabaseTruncation;
    use TruncatesDatabaseTables;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
    }

    protected function tearDown(): void
    {
        try {
            $this->truncateAllTables();
        } finally {
            parent::tearDown();
        }
    }

    public function test_successful_multi_item_sale_in_branched_and_branchless_shops_with_reconciliation_and_immutability(): void
    {
        [$shopA, $branchA1, , $ownerA, $cashierA] = $this->createBranchedShopFixture('SHOP-A');
        [$shopB, $ownerB, $cashierB] = $this->createBranchlessShopFixture('SHOP-B');

        // Seed P1 (12,000 EGP) and P2 (18,000 EGP) via proper Phase 1 workshop intake so reconciliation is balanced.
        $this->seedCraftedItemsViaApi($ownerA, $branchA1->id, 'LOT-A', 'WO-A', 'WR-A', [
            ['code' => 'P1', 'name' => 'Ring P1', 'karat' => 21, 'weight_mg' => 10_000, 'price_piasters' => 1_200_000],
            ['code' => 'P2', 'name' => 'Necklace P2', 'karat' => 21, 'weight_mg' => 15_000, 'price_piasters' => 1_800_000],
        ]);
        $this->seedCraftedItemsViaApi($ownerB, null, 'LOT-B', 'WO-B', 'WR-B', [
            ['code' => 'P1', 'name' => 'Ring P1', 'karat' => 21, 'weight_mg' => 10_000, 'price_piasters' => 1_200_000],
            ['code' => 'P2', 'name' => 'Necklace P2', 'karat' => 21, 'weight_mg' => 15_000, 'price_piasters' => 1_800_000],
        ]);

        // Cashier A attempts to pass a forged shop_id for Shop B -> must be completely ignored (resolved from auth user).
        $responseA = $this->actingAs($cashierA)->postJson('/api/v1/sales', [
            'shop_id' => $shopB->id,
            'item_codes' => ['P1', 'P2'],
            'payment_method' => 'cash',
            'customer_name' => 'Tarek Adel',
            'customer_phone' => '+201099999999',
            'notes' => 'Ticket 01 sale in Shop A',
        ], [
            'Idempotency-Key' => 'sale-shop-a-001',
            'X-Branch-Id' => (string) $branchA1->id,
        ]);

        $responseA->assertStatus(201)
            ->assertHeader('X-Idempotency-Replayed', 'false')
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.shop_id', $shopA->id)
            ->assertJsonPath('data.branch_id', $branchA1->id)
            ->assertJsonPath('data.invoice_number', 'INV-000001')
            ->assertJsonPath('data.currency_code', 'EGP')
            ->assertJsonPath('data.subtotal_piasters', 3_000_000)
            ->assertJsonPath('data.total_piasters', 3_000_000)
            ->assertJsonPath('data.total_weight_mg', 25_000)
            ->assertJsonPath('data.payment_method', 'cash')
            ->assertJsonCount(2, 'data.items')
            ->assertJsonCount(1, 'data.treasury_movements')
            ->assertJsonPath('data.treasury.balance_piasters', 3_000_000);

        $invoiceAId = (int) $responseA->json('data.id');

        // Verify DB integrity for Shop A
        $this->assertSame(1, Invoice::query()->forShop($shopA->id)->count());
        $this->assertSame(2, InvoiceItem::query()->forShop($shopA->id)->where('invoice_id', $invoiceAId)->count());
        $this->assertSame(2, GoldItem::query()->forShop($shopA->id)
            ->whereIn('code', ['P1', 'P2'])
            ->where('status', GoldItemStatus::SOLD)
            ->where('location_type', InventoryLocationType::SOLD)
            ->whereNull('branch_id')
            ->count());
        $this->assertSame(2, InventoryMovement::query()->forShop($shopA->id)
            ->where('movement_type', InventoryMovementType::SALE)
            ->where('source_type', Invoice::class)
            ->where('source_id', $invoiceAId)
            ->where('from_location_type', InventoryLocationType::BRANCH)
            ->where('from_branch_id', $branchA1->id)
            ->where('to_location_type', InventoryLocationType::SOLD)
            ->whereNull('to_branch_id')
            ->count());

        $treasuryA = Treasury::query()->forShop($shopA->id)->where('branch_id', $branchA1->id)->firstOrFail();
        $this->assertSame(3_000_000, $treasuryA->balance_piasters);

        $tmA = TreasuryMovement::query()->forShop($shopA->id)->where('source_id', $invoiceAId)->firstOrFail();
        $this->assertSame(TreasuryMovementType::SALE_INFLOW, $tmA->movement_type);
        $this->assertSame(TreasuryMovementDirection::IN, $tmA->direction);
        $this->assertSame(3_000_000, $tmA->amount_piasters);
        $this->assertSame(0, $tmA->balance_before_piasters);
        $this->assertSame(3_000_000, $tmA->balance_after_piasters);

        $this->assertSame(1, AuditLog::query()
            ->where('shop_id', $shopA->id)
            ->where('action', 'sales.invoice.created')
            ->where('auditable_id', $invoiceAId)
            ->count());

        // Shop B items must be completely unaffected by Shop A's sale!
        $this->assertSame(2, GoldItem::query()->forShop($shopB->id)
            ->whereIn('code', ['P1', 'P2'])
            ->where('status', GoldItemStatus::AVAILABLE)
            ->count());

        // Verify InventoryReconciliationService remains 100% balanced after sales (full shop AND branch-restricted).
        /** @var InventoryReconciliationService $reconciliation */
        $reconciliation = app(InventoryReconciliationService::class);
        $fullReportA = $reconciliation->generate(new OperatingContext($shopA->id, $shopA, true, OperatingScope::SHOP), $ownerA);
        $this->assertTrue($fullReportA['is_balanced']);
        $this->assertSame([], $fullReportA['discrepancies']);
        $this->assertSame(25_000, $fullReportA['shop_owned']['sold_mg']);
        $this->assertSame(0, $fullReportA['shop_owned']['available_in_locations_mg']);

        // Execute sale in Branchless Shop B with same item codes and same idempotency key -> completely independent!
        $responseB = $this->actingAs($cashierB)->postJson('/api/v1/sales', [
            'item_codes' => ['P1', 'P2'],
        ], [
            'Idempotency-Key' => 'sale-shop-a-001',
        ]);

        $responseB->assertStatus(201)
            ->assertHeader('X-Idempotency-Replayed', 'false')
            ->assertJsonPath('data.shop_id', $shopB->id)
            ->assertJsonPath('data.branch_id', null)
            ->assertJsonPath('data.invoice_number', 'INV-000001')
            ->assertJsonPath('data.total_piasters', 3_000_000)
            ->assertJsonPath('data.treasury.balance_piasters', 3_000_000);

        $fullReportB = $reconciliation->generate(new OperatingContext($shopB->id, $shopB, false, OperatingScope::SHOP), $ownerB);
        $this->assertTrue($fullReportB['is_balanced']);
        $this->assertSame([], $fullReportB['discrepancies']);
        $this->assertSame(25_000, $fullReportB['shop_owned']['sold_mg']);

        // Immutability check on TreasuryMovement and InvoiceItem
        try {
            $tmA->update(['amount_piasters' => 1]);
            $this->fail('Expected LogicException when updating TreasuryMovement.');
        } catch (LogicException) {
            $this->assertTrue(true);
        }

        $invoiceItem = InvoiceItem::query()->where('invoice_id', $invoiceAId)->firstOrFail();
        try {
            $invoiceItem->delete();
            $this->fail('Expected LogicException when deleting InvoiceItem.');
        } catch (LogicException) {
            $this->assertTrue(true);
        }
    }

    public function test_consignment_item_sale_marks_pending_settlement_and_preserves_reconciliation_balance(): void
    {
        [$shopB, $ownerB, $cashierB] = $this->createBranchlessShopFixture('CON-SHOP');

        $this->actingAs($ownerB)->postJson('/api/v1/inventory/consignments', [
            'receipt_number' => 'CON-001',
            'merchant_code' => 'MRC-01',
            'merchant_name' => 'Al-Fatah Merchant',
            'items' => [
                [
                    'code' => 'CP1',
                    'name' => 'Consigned Bracelet',
                    'karat' => 21,
                    'weight_mg' => 12_000,
                    'price_piasters' => 1_500_000,
                ],
            ],
        ], ['Idempotency-Key' => 'con-recv-1'])->assertStatus(201);

        $item = GoldItem::query()->forShop($shopB->id)->where('code', 'CP1')->firstOrFail();

        // Sell using item_ids
        $this->actingAs($cashierB)->postJson('/api/v1/sales', [
            'item_ids' => [$item->id],
            'payment_method' => 'card',
        ], ['Idempotency-Key' => 'con-sale-1'])
            ->assertStatus(201)
            ->assertJsonPath('data.total_piasters', 1_500_000)
            ->assertJsonPath('data.items.0.ownership_type', OwnershipType::CONSIGNMENT->value);

        $item->refresh();
        $this->assertSame(GoldItemStatus::SOLD, $item->status);
        $this->assertSame(InventoryLocationType::SOLD, $item->location_type);
        $this->assertSame('pending_settlement', $item->consignment_settlement_status);

        /** @var InventoryReconciliationService $reconciliation */
        $reconciliation = app(InventoryReconciliationService::class);
        $report = $reconciliation->generate(new OperatingContext($shopB->id, $shopB, false, OperatingScope::SHOP), $ownerB);
        $this->assertTrue($report['is_balanced']);
        $this->assertSame(12_000, $report['consignment']['sold_mg']);
        $this->assertSame(0, $report['consignment']['total_consigned_gold_mg']);
        $this->assertSame(0, $report['shop_owned']['total_shop_owned_gold_mg']);
    }

    public function test_idempotency_replay_canonical_item_order_409_conflict_and_cross_shop_key_independence(): void
    {
        [$shopA, $branchA1, , , $cashierA] = $this->createBranchedShopFixture('IDEM-A');
        [$shopB, , $cashierB] = $this->createBranchlessShopFixture('IDEM-B');

        $itemA1 = GoldItem::factory()->forBranch($shopA->id, $branchA1->id)->create(['code' => 'P1', 'price_piasters' => 1_200_000]);
        $itemA2 = GoldItem::factory()->forBranch($shopA->id, $branchA1->id)->create(['code' => 'P2', 'price_piasters' => 1_800_000]);
        $itemA3 = GoldItem::factory()->forBranch($shopA->id, $branchA1->id)->create(['code' => 'P3', 'price_piasters' => 900_000]);

        GoldItem::factory()->create(['shop_id' => $shopB->id, 'code' => 'P1', 'price_piasters' => 1_200_000]);
        GoldItem::factory()->create(['shop_id' => $shopB->id, 'code' => 'P2', 'price_piasters' => 1_800_000]);

        $headersA = ['Idempotency-Key' => 'KEY-CANON-01', 'X-Branch-Id' => (string) $branchA1->id];

        // 1. Original request with ['P1', 'P2']
        $first = $this->actingAs($cashierA)->postJson('/api/v1/sales', ['item_codes' => ['P1', 'P2']], $headersA);

        $first->assertStatus(201)
            ->assertHeader('X-Idempotency-Replayed', 'false')
            ->assertJsonPath('data.total_piasters', 3_000_000);

        $invoiceId = $first->json('data.id');
        $invoiceNumber = $first->json('data.invoice_number');

        // 2. Exact duplicate replay
        $duplicate = $this->actingAs($cashierA)->postJson('/api/v1/sales', ['item_codes' => ['P1', 'P2']], $headersA);

        $duplicate->assertStatus(201)
            ->assertHeader('X-Idempotency-Replayed', 'true')
            ->assertJsonPath('data.id', $invoiceId)
            ->assertJsonPath('data.invoice_number', $invoiceNumber);

        // 3. Reversed canonical item ordering ['P2', 'P1'] (and whitespace/lowercase [' p2 ', 'p1'])
        $reversed = $this->actingAs($cashierA)->postJson('/api/v1/sales', ['item_codes' => [' p2 ', 'p1']], $headersA);

        $reversed->assertStatus(201)
            ->assertHeader('X-Idempotency-Replayed', 'true')
            ->assertJsonPath('data.id', $invoiceId)
            ->assertJsonPath('data.invoice_number', $invoiceNumber);

        $this->assertSame(1, Invoice::query()->forShop($shopA->id)->count());
        $this->assertSame(1, TreasuryMovement::query()->forShop($shopA->id)->count());

        // 4. Same key with different item set -> HTTP 409 IDEMPOTENCY_CONFLICT
        $this->actingAs($cashierA)->postJson('/api/v1/sales', ['item_codes' => ['P1']], $headersA)
            ->assertStatus(409)
            ->assertJsonPath('error_code', 'IDEMPOTENCY_CONFLICT');

        $this->actingAs($cashierA)->postJson('/api/v1/sales', ['item_codes' => ['P1', 'P3']], $headersA)
            ->assertStatus(409)
            ->assertJsonPath('error_code', 'IDEMPOTENCY_CONFLICT');

        // Same key with different payment method -> HTTP 409 IDEMPOTENCY_CONFLICT
        $this->actingAs($cashierA)->postJson('/api/v1/sales', ['item_codes' => ['P1', 'P2'], 'payment_method' => 'card'], $headersA)
            ->assertStatus(409)
            ->assertJsonPath('error_code', 'IDEMPOTENCY_CONFLICT');

        // 5. Same key in Shop B succeeds independently!
        $shopBResponse = $this->actingAs($cashierB)->postJson('/api/v1/sales', ['item_codes' => ['P2', 'P1']], [
            'Idempotency-Key' => 'KEY-CANON-01',
        ]);

        $shopBResponse->assertStatus(201)
            ->assertHeader('X-Idempotency-Replayed', 'false')
            ->assertJsonPath('data.shop_id', $shopB->id)
            ->assertJsonPath('data.total_piasters', 3_000_000);

        $this->assertSame(2, IdempotencyKey::query()->where('idempotency_key', 'KEY-CANON-01')->count());

        // 6. Canonical ordering for item_ids ([id2, id1] === [id1, id2])
        $itemA4 = GoldItem::factory()->forBranch($shopA->id, $branchA1->id)->create(['code' => 'P4', 'price_piasters' => 500_000]);
        $idsHeaders = ['Idempotency-Key' => 'KEY-IDS-ORDER', 'X-Branch-Id' => (string) $branchA1->id];

        $firstByIds = $this->actingAs($cashierA)->postJson('/api/v1/sales', ['item_ids' => [$itemA4->id, $itemA3->id]], $idsHeaders);
        $firstByIds->assertStatus(201)->assertHeader('X-Idempotency-Replayed', 'false');

        $this->actingAs($cashierA)->postJson('/api/v1/sales', ['item_ids' => [$itemA3->id, $itemA4->id]], $idsHeaders)
            ->assertStatus(201)
            ->assertHeader('X-Idempotency-Replayed', 'true')
            ->assertJsonPath('data.id', $firstByIds->json('data.id'));

        $this->assertSame(GoldItemStatus::SOLD, $itemA1->fresh()->status);
        $this->assertSame(GoldItemStatus::SOLD, $itemA2->fresh()->status);
    }

    public function test_rejects_invalid_foreign_pending_approval_in_transit_unpriced_and_invalid_branch_context(): void
    {
        [$shopA, $branchA1, $branchA2, $ownerA, $cashierA] = $this->createBranchedShopFixture('VAL-A');
        [$shopB, , $cashierB] = $this->createBranchlessShopFixture('VAL-B');

        $availableB1 = GoldItem::factory()->forBranch($shopA->id, $branchA1->id)->create(['code' => 'AVAIL-1', 'price_piasters' => 1_000_000]);
        $availableB2 = GoldItem::factory()->forBranch($shopA->id, $branchA2->id)->create(['code' => 'BR2-ITEM', 'price_piasters' => 1_000_000]);
        $unpriced = GoldItem::factory()->forBranch($shopA->id, $branchA1->id)->create(['code' => 'NO-PRICE', 'price_piasters' => null]);
        $pendingItem = GoldItem::factory()->forBranch($shopA->id, $branchA1->id)->create([
            'code' => 'PEND-1',
            'status' => GoldItemStatus::PENDING_APPROVAL,
            'location_type' => InventoryLocationType::PENDING_APPROVAL,
            'branch_id' => $branchA1->id,
            'price_piasters' => 1_200_000,
        ]);
        $inTransitItem = GoldItem::factory()->create([
            'shop_id' => $shopA->id,
            'code' => 'TRN-1',
            'status' => GoldItemStatus::IN_TRANSIT,
            'location_type' => InventoryLocationType::IN_TRANSIT,
            'branch_id' => null,
            'price_piasters' => 1_200_000,
        ]);
        $foreignItem = GoldItem::factory()->create([
            'shop_id' => $shopB->id,
            'code' => 'SHOP-B-ONLY',
            'price_piasters' => 1_500_000,
        ]);

        // 1. Missing Idempotency-Key
        $this->actingAs($cashierA)->postJson('/api/v1/sales', ['item_codes' => ['AVAIL-1']], [
            'X-Branch-Id' => (string) $branchA1->id,
        ])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'IDEMPOTENCY_KEY_REQUIRED');

        // 2. Non-existent item code
        $this->actingAs($cashierA)->postJson('/api/v1/sales', ['item_codes' => ['AVAIL-1', 'DOES-NOT-EXIST']], [
            'Idempotency-Key' => 'err-missing',
            'X-Branch-Id' => (string) $branchA1->id,
        ])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'SALE_ITEM_NOT_FOUND');

        // 3. Item belonging to another shop (by code AND by id)
        $this->actingAs($cashierA)->postJson('/api/v1/sales', ['item_codes' => ['SHOP-B-ONLY']], [
            'Idempotency-Key' => 'err-foreign-code',
            'X-Branch-Id' => (string) $branchA1->id,
        ])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'SALE_ITEM_NOT_FOUND');

        $this->actingAs($cashierA)->postJson('/api/v1/sales', ['item_ids' => [$foreignItem->id]], [
            'Idempotency-Key' => 'err-foreign-id',
            'X-Branch-Id' => (string) $branchA1->id,
        ])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'SALE_ITEM_NOT_FOUND');

        $this->assertSame(GoldItemStatus::AVAILABLE, $foreignItem->fresh()->status);

        // 4. Pending-approval item rejection
        $this->actingAs($cashierA)->postJson('/api/v1/sales', ['item_codes' => ['AVAIL-1', 'PEND-1']], [
            'Idempotency-Key' => 'err-pending',
            'X-Branch-Id' => (string) $branchA1->id,
        ])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'ITEM_PENDING_APPROVAL');

        $this->assertSame(GoldItemStatus::AVAILABLE, $availableB1->fresh()->status);
        $this->assertSame(GoldItemStatus::PENDING_APPROVAL, $pendingItem->fresh()->status);

        // 5. In-transit item rejection
        $this->actingAs($cashierA)->postJson('/api/v1/sales', ['item_codes' => ['AVAIL-1', 'TRN-1']], [
            'Idempotency-Key' => 'err-transit',
            'X-Branch-Id' => (string) $branchA1->id,
        ])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'ITEM_IN_TRANSIT');

        $this->assertSame(GoldItemStatus::AVAILABLE, $availableB1->fresh()->status);
        $this->assertSame(GoldItemStatus::IN_TRANSIT, $inTransitItem->fresh()->status);

        // 6. Unpriced item rejection
        $this->actingAs($cashierA)->postJson('/api/v1/sales', ['item_codes' => [$unpriced->code]], [
            'Idempotency-Key' => 'err-unpriced',
            'X-Branch-Id' => (string) $branchA1->id,
        ])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'ITEM_PRICE_NOT_SET');

        // 7. Duplicate codes & mixed item_codes/item_ids validation errors
        $this->actingAs($cashierA)->postJson('/api/v1/sales', ['item_codes' => ['AVAIL-1', 'avail-1']], [
            'Idempotency-Key' => 'err-dup',
            'X-Branch-Id' => (string) $branchA1->id,
        ])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'VALIDATION_ERROR');

        $this->actingAs($cashierA)->postJson('/api/v1/sales', ['item_codes' => ['AVAIL-1'], 'item_ids' => [$availableB1->id]], [
            'Idempotency-Key' => 'err-mixed',
            'X-Branch-Id' => (string) $branchA1->id,
        ])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'VALIDATION_ERROR');

        // 8. Branch context validations
        // 8a. Owner of branched shop without X-Branch-Id -> 422 BRANCH_SELECTION_REQUIRED
        $this->actingAs($ownerA)->postJson('/api/v1/sales', ['item_codes' => ['AVAIL-1']], [
            'Idempotency-Key' => 'err-no-branch',
        ])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'BRANCH_CONTEXT_REQUIRED');

        // 8b. Cashier A (assigned only to Branch 1) sending X-Branch-Id of Branch 2 -> 403
        $this->actingAs($cashierA)->postJson('/api/v1/sales', ['item_codes' => ['BR2-ITEM']], [
            'Idempotency-Key' => 'err-unauth-branch',
            'X-Branch-Id' => (string) $branchA2->id,
        ])
            ->assertStatus(403);

        // 8c. Cashier A in Branch 1 trying to sell an item sitting in Branch 2 -> 422 ITEM_NOT_AVAILABLE (wrong_location)
        $this->actingAs($cashierA)->postJson('/api/v1/sales', ['item_codes' => [$availableB2->code]], [
            'Idempotency-Key' => 'err-wrong-loc',
            'X-Branch-Id' => (string) $branchA1->id,
        ])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'ITEM_NOT_AVAILABLE');

        // 8d. Branchless shop user sending X-Branch-Id -> 422 BRANCH_HEADER_NOT_ALLOWED
        $this->actingAs($cashierB)->postJson('/api/v1/sales', ['item_codes' => ['SHOP-B-ONLY']], [
            'Idempotency-Key' => 'err-branchless-hdr',
            'X-Branch-Id' => (string) $branchA1->id,
        ])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'BRANCH_NOT_SUPPORTED');

        // 8e. Inactive treasury blocks sale
        Treasury::query()->create([
            'shop_id' => $shopA->id,
            'branch_id' => $branchA1->id,
            'code' => 'TRS-INACTIVE',
            'name' => 'Suspended Treasury',
            'currency_code' => 'EGP',
            'balance_piasters' => 0,
            'is_active' => false,
        ]);

        $this->actingAs($cashierA)->postJson('/api/v1/sales', ['item_codes' => ['AVAIL-1']], [
            'Idempotency-Key' => 'err-inactive-trs',
            'X-Branch-Id' => (string) $branchA1->id,
        ])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'TREASURY_INACTIVE');

        // Confirm zero partial invoices, treasury movements, or failed idempotency keys were left behind.
        $this->assertSame(0, Invoice::query()->count());
        $this->assertSame(0, InvoiceItem::query()->count());
        $this->assertSame(0, TreasuryMovement::query()->count());
        $this->assertSame(0, IdempotencyKey::query()->count());
    }

    public function test_treasury_write_failure_rolls_back_entire_transaction_and_same_key_retry_succeeds(): void
    {
        [$shopA, $branchA1, , , $cashierA] = $this->createBranchedShopFixture('ROLLBACK-A');

        $p1 = GoldItem::factory()->forBranch($shopA->id, $branchA1->id)->create(['code' => 'P1', 'price_piasters' => 1_200_000]);
        $p2 = GoldItem::factory()->forBranch($shopA->id, $branchA1->id)->create(['code' => 'P2', 'price_piasters' => 1_800_000]);

        $treasury = Treasury::factory()->forBranch($shopA->id, $branchA1->id, 'TRS-RB-1')->create([
            'balance_piasters' => 500_000,
        ]);

        $faultControl = new class
        {
            public bool $shouldFail = true;

            public bool $invoiceExisted = false;

            public int $invoiceItemsCount = 0;

            public int $soldItemsCount = 0;

            public int $saleMovementsCount = 0;
        };

        // Inject a controlled test-only fault during treasury movement recording (after invoice & items are written).
        $this->app->bind(TreasuryMovementRecorder::class, static function () use ($faultControl): TreasuryMovementRecorder {
            return new class($faultControl) extends TreasuryMovementRecorder
            {
                public function __construct(private readonly object $control) {}

                public function recordSaleInflow(
                    Treasury $lockedTreasury,
                    Invoice $invoice,
                    User $actor,
                    array $metadata = [],
                ): TreasuryMovement {
                    if ($this->control->shouldFail) {
                        // Verify prior transaction writes actually occurred before failure injection!
                        $this->control->invoiceExisted = Invoice::query()->whereKey($invoice->id)->exists();
                        $this->control->invoiceItemsCount = InvoiceItem::query()->where('invoice_id', $invoice->id)->count();
                        $this->control->soldItemsCount = GoldItem::query()
                            ->where('shop_id', $invoice->shop_id)
                            ->where('status', GoldItemStatus::SOLD)
                            ->count();
                        $this->control->saleMovementsCount = InventoryMovement::query()
                            ->where('source_type', Invoice::class)
                            ->where('source_id', $invoice->id)
                            ->count();

                        throw new RuntimeException('Simulated treasury write failure prior to commit.');
                    }

                    return parent::recordSaleInflow($lockedTreasury, $invoice, $actor, $metadata);
                }
            };
        });

        $headers = ['Idempotency-Key' => 'KEY-ROLLBACK-001', 'X-Branch-Id' => (string) $branchA1->id];

        // 1. Trigger failing sale with Idempotency-Key
        $this->actingAs($cashierA)->postJson('/api/v1/sales', ['item_codes' => ['P1', 'P2']], $headers)
            ->assertStatus(500);

        // Confirm fault fired strictly AFTER invoice, invoice_items, gold_items updates, and inventory movements were written
        $this->assertTrue($faultControl->invoiceExisted);
        $this->assertSame(2, $faultControl->invoiceItemsCount);
        $this->assertSame(2, $faultControl->soldItemsCount);
        $this->assertSame(2, $faultControl->saleMovementsCount);

        // Confirm COMPLETE rollback across every single table!
        $this->assertSame(0, Invoice::query()->forShop($shopA->id)->count());
        $this->assertSame(0, InvoiceItem::query()->forShop($shopA->id)->count());
        $this->assertSame(0, InventoryMovement::query()->forShop($shopA->id)->where('movement_type', InventoryMovementType::SALE)->count());
        $this->assertSame(0, TreasuryMovement::query()->forShop($shopA->id)->count());
        $this->assertSame(0, IdempotencyKey::query()->forShop($shopA->id)->where('idempotency_key', 'KEY-ROLLBACK-001')->count());
        $this->assertSame(0, AuditLog::query()->where('shop_id', $shopA->id)->where('action', 'sales.invoice.created')->count());

        $p1->refresh();
        $p2->refresh();
        $treasury->refresh();
        $this->assertSame(GoldItemStatus::AVAILABLE, $p1->status);
        $this->assertSame($branchA1->id, $p1->branch_id);
        $this->assertSame(GoldItemStatus::AVAILABLE, $p2->status);
        $this->assertSame($branchA1->id, $p2->branch_id);
        $this->assertSame(500_000, $treasury->balance_piasters);

        // 2. Clear injected fault and retry with the EXACT SAME Idempotency-Key
        $faultControl->shouldFail = false;

        $retryResponse = $this->actingAs($cashierA)->postJson('/api/v1/sales', ['item_codes' => ['P1', 'P2']], $headers);

        $retryResponse->assertStatus(201)
            ->assertHeader('X-Idempotency-Replayed', 'false')
            ->assertJsonPath('data.total_piasters', 3_000_000)
            ->assertJsonPath('data.treasury.balance_piasters', 3_500_000);

        $this->assertSame(1, Invoice::query()->forShop($shopA->id)->count());
        $this->assertSame(2, InvoiceItem::query()->forShop($shopA->id)->count());
        $this->assertSame(1, TreasuryMovement::query()->forShop($shopA->id)->count());
        $this->assertSame(1, IdempotencyKey::query()->forShop($shopA->id)->where('idempotency_key', 'KEY-ROLLBACK-001')->where('status', 'completed')->count());
        $this->assertSame(3_500_000, $treasury->fresh()->balance_piasters);

        // 3. Replaying same key after successful retry returns exact original invoice
        $this->actingAs($cashierA)->postJson('/api/v1/sales', ['item_codes' => ['P2', 'P1']], $headers)
            ->assertStatus(201)
            ->assertHeader('X-Idempotency-Replayed', 'true')
            ->assertJsonPath('data.id', $retryResponse->json('data.id'))
            ->assertJsonPath('data.invoice_number', $retryResponse->json('data.invoice_number'));
    }

    public function test_tenant_isolation_and_branch_and_role_authorization_on_sales_and_treasury_endpoints(): void
    {
        [$shopA, $branchA1, $branchA2, $ownerA, $cashierA1] = $this->createBranchedShopFixture('ISO-A');
        [$shopB, $ownerB, $cashierB] = $this->createBranchlessShopFixture('ISO-B');

        $accountantA = User::factory()->forShop($shopA)->allBranches()->create();
        $accountantA->assignRole(RoleName::ACCOUNTANT->value);

        $warehouseKeeperA = User::factory()->forShop($shopA)->create();
        $warehouseKeeperA->assignRole(RoleName::WAREHOUSE_KEEPER->value);
        BranchUser::query()->create([
            'shop_id' => $shopA->id,
            'branch_id' => $branchA1->id,
            'user_id' => $warehouseKeeperA->id,
            'is_default' => true,
            'is_active' => true,
        ]);

        $superAdmin = User::factory()->platformAdmin()->create();
        $superAdmin->assignRole(RoleName::SUPER_ADMIN->value);

        GoldItem::factory()->forBranch($shopA->id, $branchA1->id)->create(['code' => 'A1-P1', 'price_piasters' => 1_200_000]);
        GoldItem::factory()->forBranch($shopA->id, $branchA2->id)->create(['code' => 'A2-P1', 'price_piasters' => 1_800_000]);
        GoldItem::factory()->create(['shop_id' => $shopB->id, 'code' => 'B-P1', 'price_piasters' => 2_000_000]);

        // Create invoice in Shop A Branch 1
        $invA1Id = (int) $this->actingAs($cashierA1)->postJson('/api/v1/sales', ['item_codes' => ['A1-P1']], [
            'Idempotency-Key' => 'iso-a1',
            'X-Branch-Id' => (string) $branchA1->id,
        ])
            ->assertStatus(201)
            ->json('data.id');

        // Create invoice in Shop A Branch 2 (by Owner A)
        $invA2Id = (int) $this->actingAs($ownerA)->postJson('/api/v1/sales', ['item_codes' => ['A2-P1']], [
            'Idempotency-Key' => 'iso-a2',
            'X-Branch-Id' => (string) $branchA2->id,
        ])
            ->assertStatus(201)
            ->json('data.id');

        // Create invoice in Shop B
        $invBId = (int) $this->actingAs($cashierB)->postJson('/api/v1/sales', ['item_codes' => ['B-P1']], [
            'Idempotency-Key' => 'iso-b1',
        ])
            ->assertStatus(201)
            ->json('data.id');

        // 1. Cross-tenant isolation: Shop A cannot view Shop B invoice, Shop B cannot view Shop A invoices
        $this->actingAs($ownerA)->getJson("/api/v1/sales/{$invBId}")->assertStatus(403);
        $this->actingAs($cashierA1)->getJson("/api/v1/sales/{$invBId}")->assertStatus(403);
        $this->actingAs($ownerB)->getJson("/api/v1/sales/{$invA1Id}")->assertStatus(403);
        $this->actingAs($cashierB)->getJson("/api/v1/sales/{$invA1Id}")->assertStatus(403);

        // 2. Branch-restricted Cashier A1 listing sees ONLY Branch 1 invoice & treasury; detail on Branch 2 returns 403
        $listA1 = $this->actingAs($cashierA1)->getJson('/api/v1/sales')->assertStatus(200);
        $this->assertSame([$invA1Id], collect($listA1->json('data'))->pluck('id')->all());
        $this->actingAs($cashierA1)->getJson("/api/v1/sales/{$invA1Id}")->assertStatus(200);
        $this->actingAs($cashierA1)->getJson("/api/v1/sales/{$invA2Id}")->assertStatus(403);

        $treasuriesA1 = $this->actingAs($cashierA1)->getJson('/api/v1/treasuries')->assertStatus(200);
        $this->assertSame([$branchA1->id], collect($treasuriesA1->json('data'))->pluck('branch_id')->all());

        $movementsA1 = $this->actingAs($cashierA1)->getJson('/api/v1/treasuries/movements')->assertStatus(200);
        $this->assertSame([$branchA1->id], collect($movementsA1->json('data'))->pluck('branch_id')->all());

        // 3. All-branch Owner A sees both Branch 1 & Branch 2 (and can filter with X-Branch-Id) — never Shop B!
        $ownerListAll = $this->actingAs($ownerA)->getJson('/api/v1/sales')->assertStatus(200);
        $ownerIds = collect($ownerListAll->json('data'))->pluck('id')->all();
        sort($ownerIds);
        $this->assertSame([$invA1Id, $invA2Id], $ownerIds);

        $ownerListB2 = $this->actingAs($ownerA)->getJson('/api/v1/sales', [
            'X-Branch-Id' => (string) $branchA2->id,
        ])->assertStatus(200);
        $this->assertSame([$invA2Id], collect($ownerListB2->json('data'))->pluck('id')->all());

        // 4. Shop B list contains ONLY Shop B invoice
        $listB = $this->actingAs($ownerB)->getJson('/api/v1/sales')->assertStatus(200);
        $this->assertSame([$invBId], collect($listB->json('data'))->pluck('id')->all());

        // 5. Role-based authorization: Accountant can view sales & treasuries, cannot create sales
        $this->actingAs($accountantA)->getJson('/api/v1/sales')->assertStatus(200);
        $this->actingAs($accountantA)->getJson("/api/v1/sales/{$invA2Id}")->assertStatus(200);
        $this->actingAs($accountantA)->getJson('/api/v1/treasuries')->assertStatus(200);
        $this->actingAs($accountantA)->getJson('/api/v1/treasuries/movements')->assertStatus(200);
        $this->actingAs($accountantA)->postJson('/api/v1/sales', ['item_codes' => ['A1-P1']], [
            'Idempotency-Key' => 'acc-forbidden',
            'X-Branch-Id' => (string) $branchA1->id,
        ])->assertStatus(403);

        // 6. Warehouse Keeper has neither sales.* nor treasury.view -> 403 on all sales/treasury endpoints
        $this->actingAs($warehouseKeeperA)->getJson('/api/v1/sales')->assertStatus(403);
        $this->actingAs($warehouseKeeperA)->getJson("/api/v1/sales/{$invA1Id}")->assertStatus(403);
        $this->actingAs($warehouseKeeperA)->getJson('/api/v1/treasuries')->assertStatus(403);
        $this->actingAs($warehouseKeeperA)->getJson('/api/v1/treasuries/movements')->assertStatus(403);
        $this->actingAs($warehouseKeeperA)->postJson('/api/v1/sales', ['item_codes' => ['A1-P1']], [
            'Idempotency-Key' => 'wh-forbidden',
            'X-Branch-Id' => (string) $branchA1->id,
        ])->assertStatus(403);

        // 7. Super Admin without tenant employee context -> 403
        $this->actingAs($superAdmin)->getJson('/api/v1/sales')->assertStatus(403);
        $this->actingAs($superAdmin)->postJson('/api/v1/sales', ['item_codes' => ['A1-P1']], [
            'Idempotency-Key' => 'sa-forbidden',
        ])->assertStatus(403);
    }

    public function test_end_to_end_phase1_to_phase2_lifecycle_guards_and_custom_invoice_numbers(): void
    {
        [$shopA, $branchA1, $branchA2, $ownerA, $cashierA1] = $this->createBranchedShopFixture('E2E-A');
        [$shopB, , $cashierB] = $this->createBranchlessShopFixture('E2E-B');

        // 1. Scrap -> Workshop with excess wastage (> 200 mg) produces pending_approval item -> blocked until owner approves
        $lotId = (int) $this->actingAs($ownerA)->postJson('/api/v1/inventory/scrap-lots', [
            'lot_code' => 'E2E-LOT-1',
            'karat' => 21,
            'weight_mg' => 20_000,
        ], ['Idempotency-Key' => 'e2e-lot-1', 'X-Branch-Id' => (string) $branchA1->id])
            ->assertStatus(201)
            ->json('data.id');

        $orderId = (int) $this->actingAs($ownerA)->postJson("/api/v1/inventory/scrap-lots/{$lotId}/workshop-orders", [
            'order_number' => 'E2E-WO-1',
            'workshop_name' => 'E2E Workshop',
            'sent_weight_mg' => 20_000,
        ], ['Idempotency-Key' => 'e2e-wo-1', 'X-Branch-Id' => (string) $branchA1->id])
            ->assertStatus(201)
            ->json('data.id');

        $receiptRes = $this->actingAs($ownerA)->postJson("/api/v1/inventory/workshop-orders/{$orderId}/receipts", [
            'receipt_number' => 'E2E-WR-1',
            'items' => [
                ['code' => 'E2E-P1', 'name' => 'Crafted Ring', 'karat' => 21, 'weight_mg' => 19_500, 'price_piasters' => 2_500_000],
            ],
        ], ['Idempotency-Key' => 'e2e-wr-1', 'X-Branch-Id' => (string) $branchA1->id])
            ->assertStatus(201);

        $wastageId = (int) $receiptRes->json('data.wastage_record.id');

        // Pending approval -> sale MUST fail with 422 ITEM_PENDING_APPROVAL
        $this->actingAs($cashierA1)->postJson('/api/v1/sales', ['item_codes' => ['E2E-P1']], [
            'Idempotency-Key' => 'e2e-sale-pending',
            'X-Branch-Id' => (string) $branchA1->id,
        ])->assertStatus(422)->assertJsonPath('error_code', 'ITEM_PENDING_APPROVAL');

        // Owner approves wastage -> item becomes available
        $this->actingAs($ownerA)->postJson("/api/v1/inventory/wastages/{$wastageId}/approve", [
            'notes' => 'Approved excess wastage for E2E test',
        ], ['Idempotency-Key' => 'e2e-approve-1'])->assertStatus(200);

        $item = GoldItem::query()->forShop($shopA->id)->where('code', 'E2E-P1')->firstOrFail();

        // 2. Dispatch transfer from Branch 1 -> Branch 2 -> item becomes in_transit -> sale blocked in both branches!
        $transferId = (int) $this->actingAs($ownerA)->postJson('/api/v1/inventory/transfers', [
            'transfer_number' => 'E2E-TRN-1',
            'to_branch_id' => $branchA2->id,
            'item_ids' => [$item->id],
        ], ['Idempotency-Key' => 'e2e-trn-1', 'X-Branch-Id' => (string) $branchA1->id])
            ->assertStatus(201)
            ->json('data.id');

        $this->actingAs($cashierA1)->postJson('/api/v1/sales', ['item_codes' => ['E2E-P1']], [
            'Idempotency-Key' => 'e2e-sale-transit',
            'X-Branch-Id' => (string) $branchA1->id,
        ])->assertStatus(422)->assertJsonPath('error_code', 'ITEM_IN_TRANSIT');

        // Accept transfer in Branch 2 -> now sellable in Branch 2 with custom invoice_number!
        $this->actingAs($ownerA)->postJson("/api/v1/inventory/transfers/{$transferId}/accept", [
            'receipt_number' => 'E2E-TR-REC-1',
            'item_ids' => [$item->id],
        ], ['Idempotency-Key' => 'e2e-trn-acc-1', 'X-Branch-Id' => (string) $branchA2->id])
            ->assertStatus(200);

        $this->actingAs($ownerA)->postJson('/api/v1/sales', [
            'item_codes' => ['E2E-P1'],
            'invoice_number' => 'INV-CUSTOM-01',
        ], ['Idempotency-Key' => 'e2e-sale-final', 'X-Branch-Id' => (string) $branchA2->id])
            ->assertStatus(201)
            ->assertJsonPath('data.invoice_number', 'INV-CUSTOM-01')
            ->assertJsonPath('data.branch_id', $branchA2->id)
            ->assertJsonPath('data.total_piasters', 2_500_000);

        // Duplicate custom invoice_number in same shop -> 409 INVOICE_NUMBER_ALREADY_EXISTS
        GoldItem::factory()->forBranch($shopA->id, $branchA2->id)->create(['code' => 'E2E-P2', 'price_piasters' => 500_000]);
        $this->actingAs($ownerA)->postJson('/api/v1/sales', [
            'item_codes' => ['E2E-P2'],
            'invoice_number' => 'INV-CUSTOM-01',
        ], ['Idempotency-Key' => 'e2e-sale-dup-inv', 'X-Branch-Id' => (string) $branchA2->id])
            ->assertStatus(409)
            ->assertJsonPath('error_code', 'INVOICE_NUMBER_ALREADY_EXISTS');

        // Same custom invoice_number in Shop B -> succeeds cleanly (tenant-scoped uniqueness!)
        GoldItem::factory()->create(['shop_id' => $shopB->id, 'code' => 'E2E-B1', 'price_piasters' => 1_000_000]);
        $this->actingAs($cashierB)->postJson('/api/v1/sales', [
            'item_codes' => ['E2E-B1'],
            'invoice_number' => 'INV-CUSTOM-01',
        ], ['Idempotency-Key' => 'e2e-sale-shop-b'])
            ->assertStatus(201)
            ->assertJsonPath('data.invoice_number', 'INV-CUSTOM-01');

        // Verify full-shop reconciliation remains 100% balanced after full Scrap -> Workshop -> Approve -> Transfer -> Sale!
        GoldItem::query()->forShop($shopA->id)->where('code', 'E2E-P2')->forceDelete();
        /** @var InventoryReconciliationService $reconciliation */
        $reconciliation = app(InventoryReconciliationService::class);
        $report = $reconciliation->generate(new OperatingContext($shopA->id, $shopA, true, OperatingScope::SHOP), $ownerA);
        $this->assertTrue($report['is_balanced']);
        $this->assertSame([], $report['discrepancies']);
        $this->assertSame(19_500, $report['shop_owned']['sold_mg']);
        $this->assertSame(500, $report['shop_owned']['approved_wastage_mg']);
    }

    public function test_aud_p2_02_04_05_primary_key_item_locking_soft_deleted_treasury_and_explicit_sold_at_immutability(): void
    {
        [$shopA, $branchA1, , , $cashierA] = $this->createBranchedShopFixture('REM-A');

        // Seed 60 items including inverted code vs ID ordering to verify AUD-P2-02 PRIMARY-key lock plan
        $itemLowIdHighCode = GoldItem::factory()->forBranch($shopA->id, $branchA1->id)->create([
            'code' => 'ZZ-LOW-ID',
            'price_piasters' => 1_200_000,
        ]);
        $itemHighIdLowCode = GoldItem::factory()->forBranch($shopA->id, $branchA1->id)->create([
            'code' => 'AA-HIGH-ID',
            'price_piasters' => 1_800_000,
        ]);
        for ($i = 1; $i <= 60; $i++) {
            GoldItem::factory()->forBranch($shopA->id, $branchA1->id)->create([
                'code' => sprintf('PAD-%03d', $i),
                'price_piasters' => 500_000,
            ]);
        }
        DB::select('ANALYZE TABLE gold_items');

        // 1. AUD-P2-02: Verify item_codes sale executes gold_items FOR UPDATE strictly via PRIMARY key (id ASC) without filesort
        DB::flushQueryLog();
        DB::enableQueryLog();

        $saleRes = $this->actingAs($cashierA)->postJson('/api/v1/sales', [
            'item_codes' => ['AA-HIGH-ID', 'ZZ-LOW-ID'],
        ], [
            'Idempotency-Key' => 'rem-pk-lock-001',
            'X-Branch-Id' => (string) $branchA1->id,
        ]);

        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $saleRes->assertStatus(201)
            ->assertJsonPath('data.total_piasters', 3_000_000);

        $goldItemLockQueries = array_values(array_filter(
            $queries,
            static fn (array $q): bool => str_contains($q['query'], 'from `gold_items`') && str_contains($q['query'], 'for update')
        ));
        $this->assertCount(1, $goldItemLockQueries);
        $this->assertStringContainsString('`id` in (?, ?)', $goldItemLockQueries[0]['query']);
        $this->assertStringNotContainsString('`code` in', $goldItemLockQueries[0]['query']);
        $this->assertSame([$itemLowIdHighCode->id, $itemHighIdLowCode->id], array_slice($goldItemLockQueries[0]['bindings'], 0, 2));

        $explain = DB::select(
            'EXPLAIN SELECT * FROM gold_items WHERE id IN (?, ?) AND shop_id = ? AND deleted_at IS NULL ORDER BY id ASC FOR UPDATE',
            [$itemLowIdHighCode->id, $itemHighIdLowCode->id, $shopA->id]
        );
        $this->assertSame('PRIMARY', $explain[0]->key);
        $this->assertStringNotContainsString('Using filesort', (string) ($explain[0]->Extra ?? ''));

        // 2. AUD-P2-05: Verify invoices.sold_at has NO implicit ON UPDATE current_timestamp() mutation on subsequent UPDATE
        $invoiceId = (int) $saleRes->json('data.id');
        $pinnedSoldAt = '2026-01-15 12:34:56';
        DB::table('invoices')
            ->where('id', $invoiceId)
            ->update(['sold_at' => $pinnedSoldAt]);

        DB::table('invoices')
            ->where('id', $invoiceId)
            ->update(['notes' => 'Post-sale audit note', 'updated_at' => now()->addHour()]);

        $actualSoldAt = DB::table('invoices')
            ->where('id', $invoiceId)
            ->value('sold_at');
        $this->assertSame($pinnedSoldAt, $actualSoldAt, 'Updating invoices must never implicitly overwrite sold_at.');

        // 3. AUD-P2-04: Soft-deleted treasury must return clean 422 TREASURY_INACTIVE (never 409 / 1062 or silent recreation)
        $treasury = Treasury::query()->forShop($shopA->id)->where('branch_id', $branchA1->id)->firstOrFail();
        $treasury->delete();

        $freshItem = GoldItem::factory()->forBranch($shopA->id, $branchA1->id)->create([
            'code' => 'POST-SOFTDEL-1',
            'price_piasters' => 900_000,
        ]);

        $this->actingAs($cashierA)->postJson('/api/v1/sales', [
            'item_codes' => ['POST-SOFTDEL-1'],
        ], [
            'Idempotency-Key' => 'rem-softdel-trs-001',
            'X-Branch-Id' => (string) $branchA1->id,
        ])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'TREASURY_INACTIVE');

        $this->assertSame(1, Treasury::withTrashed()->forShop($shopA->id)->where('branch_id', $branchA1->id)->count());
        $this->assertSame(0, Treasury::query()->forShop($shopA->id)->where('branch_id', $branchA1->id)->count());
        $this->assertSame(GoldItemStatus::AVAILABLE, $freshItem->fresh()->status);
        $this->assertSame(1, Invoice::query()->forShop($shopA->id)->count());
        $this->assertSame(0, IdempotencyKey::query()->forShop($shopA->id)->where('idempotency_key', 'rem-softdel-trs-001')->count());
    }

    /**
     * @return array{0: Shop, 1: Branch, 2: Branch, 3: User, 4: User}
     */
    private function createBranchedShopFixture(string $code): array
    {
        $shop = Shop::factory()->branched()->create(['code' => $code]);
        $shop->settings()->create(['default_karat' => 21, 'allowed_wastage_mg' => 200]);

        $branch1 = Branch::factory()->main()->create(['shop_id' => $shop->id, 'code' => 'BR-01', 'name' => 'Branch 1']);
        $branch2 = Branch::factory()->create(['shop_id' => $shop->id, 'code' => 'BR-02', 'name' => 'Branch 2']);

        $owner = User::factory()->forShop($shop)->allBranches()->create();
        $owner->assignRole(RoleName::OWNER->value);
        $shop->update(['owner_user_id' => $owner->id]);

        $cashier = User::factory()->forShop($shop)->create();
        $cashier->assignRole(RoleName::CASHIER->value);
        BranchUser::query()->create([
            'shop_id' => $shop->id,
            'branch_id' => $branch1->id,
            'user_id' => $cashier->id,
            'is_default' => true,
            'is_active' => true,
            'assigned_by' => $owner->id,
        ]);

        return [$shop, $branch1, $branch2, $owner, $cashier];
    }

    /**
     * @return array{0: Shop, 1: User, 2: User}
     */
    private function createBranchlessShopFixture(string $code): array
    {
        $shop = Shop::factory()->branchless()->create(['code' => $code]);
        $shop->settings()->create(['default_karat' => 21, 'allowed_wastage_mg' => 200]);

        $owner = User::factory()->forShop($shop)->create();
        $owner->assignRole(RoleName::OWNER->value);
        $shop->update(['owner_user_id' => $owner->id]);

        $cashier = User::factory()->forShop($shop)->create();
        $cashier->assignRole(RoleName::CASHIER->value);

        return [$shop, $owner, $cashier];
    }

    /**
     * @param  list<array<string, mixed>>  $items
     */
    private function seedCraftedItemsViaApi(
        User $owner,
        ?int $branchId,
        string $lotCode,
        string $orderNumber,
        string $receiptNumber,
        array $items,
    ): void {
        $totalWeightMg = array_sum(array_column($items, 'weight_mg'));
        $headers = $branchId !== null ? ['X-Branch-Id' => (string) $branchId] : [];

        $lotId = (int) $this->actingAs($owner)->postJson('/api/v1/inventory/scrap-lots', [
            'lot_code' => $lotCode,
            'karat' => 21,
            'weight_mg' => $totalWeightMg,
        ], array_merge($headers, ['Idempotency-Key' => 'seed-lot-'.$lotCode]))
            ->assertStatus(201)
            ->json('data.id');

        $orderId = (int) $this->actingAs($owner)->postJson("/api/v1/inventory/scrap-lots/{$lotId}/workshop-orders", [
            'order_number' => $orderNumber,
            'workshop_name' => 'Seed Workshop',
            'sent_weight_mg' => $totalWeightMg,
        ], array_merge($headers, ['Idempotency-Key' => 'seed-order-'.$orderNumber]))
            ->assertStatus(201)
            ->json('data.id');

        $this->actingAs($owner)->postJson("/api/v1/inventory/workshop-orders/{$orderId}/receipts", [
            'receipt_number' => $receiptNumber,
            'items' => $items,
        ], array_merge($headers, ['Idempotency-Key' => 'seed-receipt-'.$receiptNumber]))
            ->assertStatus(201);
    }
}
