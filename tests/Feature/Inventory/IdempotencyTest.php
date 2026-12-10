<?php

namespace Tests\Feature\Inventory;

use App\Enums\OperatingScope;
use App\Enums\RoleName;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\GoldItem;
use App\Models\IdempotencyKey;
use App\Models\InventoryMovement;
use App\Models\ScrapGoldLot;
use App\Models\Shop;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Inventory\BranchTransferService;
use App\Services\Inventory\ScrapGoldService;
use App\Services\Inventory\WorkshopService;
use App\Support\Tenancy\OperatingContext;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\Sanctum;
use RuntimeException;
use Tests\Support\TruncatesDatabaseTables;
use Tests\TestCase;

class IdempotencyTest extends TestCase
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

    public function test_missing_idempotency_key_returns_422_and_replay_or_conflict_behave_deterministically(): void
    {
        $shop = Shop::factory()->branchless()->create(['code' => 'IDEM-1']);
        $shop->settings()->create(['default_karat' => 21, 'allowed_wastage_mg' => 200]);
        $owner = User::factory()->forShop($shop)->create();
        $owner->assignRole(RoleName::OWNER->value);

        Sanctum::actingAs($owner);

        // 1) Missing header rejected consistently
        $this->postJson('/api/v1/inventory/scrap-lots', [
            'lot_code' => 'LOT-NOKEY',
            'karat' => 21,
            'weight_mg' => 10_000,
        ])->assertStatus(422)
            ->assertJsonPath('error_code', 'IDEMPOTENCY_KEY_REQUIRED');

        // 2) First execution succeeds (201, X-Idempotency-Replayed: false)
        $first = $this->withHeaders(['Idempotency-Key' => 'idem-scrap-1'])
            ->postJson('/api/v1/inventory/scrap-lots', [
                'lot_code' => 'LOT-IDEM-1',
                'karat' => 21,
                'weight_mg' => 10_000,
            ]);

        $first->assertCreated()
            ->assertHeader('X-Idempotency-Replayed', 'false');

        // 3) Replay with identical key and payload returns exact original body (201, X-Idempotency-Replayed: true)
        $replay = $this->withHeaders(['Idempotency-Key' => 'idem-scrap-1'])
            ->postJson('/api/v1/inventory/scrap-lots', [
                'lot_code' => 'lot-idem-1', // normalized consistently
                'karat' => 21,
                'weight_mg' => 10_000,
            ]);

        $replay->assertCreated()
            ->assertHeader('X-Idempotency-Replayed', 'true')
            ->assertJsonPath('data.id', $first->json('data.id'))
            ->assertJsonPath('data.lot_code', 'LOT-IDEM-1');

        $this->assertSame(1, ScrapGoldLot::query()->forShop($shop->id)->count());
        $this->assertSame(1, InventoryMovement::query()->forShop($shop->id)->count());

        // 4) Same key + different payload returns 409 IDEMPOTENCY_CONFLICT
        $this->withHeaders(['Idempotency-Key' => 'idem-scrap-1'])
            ->postJson('/api/v1/inventory/scrap-lots', [
                'lot_code' => 'LOT-IDEM-1',
                'karat' => 21,
                'weight_mg' => 12_000,
            ])->assertStatus(409)
            ->assertJsonPath('error_code', 'IDEMPOTENCY_CONFLICT');

        // 5) Logical equivalence across reordered item_ids on transfers
        $shopB = Shop::factory()->branched()->create(['code' => 'IDEM-BR']);
        $shopB->settings()->create(['default_karat' => 21, 'allowed_wastage_mg' => 200]);
        $b1 = Branch::factory()->for($shopB)->main()->create(['code' => 'IB1']);
        $b2 = Branch::factory()->for($shopB)->create(['code' => 'IB2']);
        $ownerB = User::factory()->forShop($shopB)->allBranches()->create();
        $ownerB->assignRole(RoleName::OWNER->value);

        $i1 = GoldItem::factory()->forBranch($shopB->id, $b1->id)->create(['code' => 'ORD-1', 'created_by' => $ownerB->id]);
        $i2 = GoldItem::factory()->forBranch($shopB->id, $b1->id)->create(['code' => 'ORD-2', 'created_by' => $ownerB->id]);

        Sanctum::actingAs($ownerB);
        $t1 = $this->withHeaders(['Idempotency-Key' => 'trn-reorder', 'X-Branch-Id' => (string) $b1->id])
            ->postJson('/api/v1/inventory/transfers', [
                'transfer_number' => 'TRN-REORDER',
                'to_branch_id' => $b2->id,
                'item_ids' => [$i1->id, $i2->id],
            ])->assertCreated();

        $t2 = $this->withHeaders(['Idempotency-Key' => 'trn-reorder', 'X-Branch-Id' => (string) $b1->id])
            ->postJson('/api/v1/inventory/transfers', [
                'transfer_number' => 'TRN-REORDER',
                'to_branch_id' => $b2->id,
                'item_ids' => [$i2->id, $i1->id],
            ])->assertCreated()
            ->assertHeader('X-Idempotency-Replayed', 'true');

        $this->assertSame($t1->json('data.id'), $t2->json('data.id'));
    }

    public function test_idempotency_persists_across_simulated_restart_and_rolls_back_on_mid_transaction_failure(): void
    {
        $shop = Shop::factory()->branchless()->create(['code' => 'IDEM-REC']);
        $shop->settings()->create(['default_karat' => 21, 'allowed_wastage_mg' => 200]);
        $owner = User::factory()->forShop($shop)->create();
        $owner->assignRole(RoleName::OWNER->value);

        Sanctum::actingAs($owner);

        // 1) Simulate mid-transaction failure -> MUST roll back BOTH inventory write and idempotency key
        $this->instance(AuditLogger::class, new class extends AuditLogger
        {
            public function log(
                string $action,
                ?Model $auditable = null,
                ?int $shopId = null,
                ?int $branchId = null,
                ?User $actor = null,
                ?array $oldValues = null,
                ?array $newValues = null,
                array $metadata = [],
                ?Request $request = null,
            ): AuditLog {
                throw new RuntimeException('Simulated downstream failure after scrap insert.');
            }
        });

        $this->withHeaders(['Idempotency-Key' => 'fault-retry-key'])
            ->postJson('/api/v1/inventory/scrap-lots', [
                'lot_code' => 'LOT-FAULT',
                'karat' => 21,
                'weight_mg' => 9_000,
            ])->assertStatus(500);

        $this->assertSame(0, ScrapGoldLot::query()->forShop($shop->id)->count());
        $this->assertSame(0, InventoryMovement::query()->forShop($shop->id)->count());
        $this->assertSame(0, IdempotencyKey::query()->forShop($shop->id)->where('idempotency_key', 'fault-retry-key')->count());

        // Restore clean application state (fresh controller/bindings) and retry with the EXACT SAME key -> now succeeds cleanly!
        $this->refreshApplication();
        $this->seed(RoleAndPermissionSeeder::class);
        Sanctum::actingAs(User::findOrFail($owner->id));

        $okRes = $this->withHeaders(['Idempotency-Key' => 'fault-retry-key'])
            ->postJson('/api/v1/inventory/scrap-lots', [
                'lot_code' => 'LOT-FAULT',
                'karat' => 21,
                'weight_mg' => 9_000,
            ]);

        $okRes->assertCreated()
            ->assertHeader('X-Idempotency-Replayed', 'false');

        // 2) Simulate application restart (flush cache, forget resolved singletons/app container state, re-auth)
        Cache::flush();
        $this->refreshApplication();
        $this->seed(RoleAndPermissionSeeder::class);

        $reloadedOwner = User::findOrFail($owner->id);
        Sanctum::actingAs($reloadedOwner);

        $afterRestart = $this->withHeaders(['Idempotency-Key' => 'fault-retry-key'])
            ->postJson('/api/v1/inventory/scrap-lots', [
                'lot_code' => 'LOT-FAULT',
                'karat' => 21,
                'weight_mg' => 9_000,
            ]);

        $afterRestart->assertCreated()
            ->assertHeader('X-Idempotency-Replayed', 'true')
            ->assertJsonPath('data.id', $okRes->json('data.id'));

        $this->assertSame(1, ScrapGoldLot::query()->forShop($shop->id)->count());
    }

    public function test_l1_canonical_payload_replays_reordered_items_and_optional_branch_header_variations(): void
    {
        $shop = Shop::factory()->branched()->create(['code' => 'L1-CANON']);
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
        /** @var BranchTransferService $transferService */
        $transferService = app(BranchTransferService::class);

        $lot = $scrapService->receiveScrap($contextB1, [
            'lot_code' => 'L1-SCRAP',
            'karat' => 21,
            'weight_mg' => 20_000,
        ], $owner);
        $order = $workshopService->dispatchToWorkshop($contextB1, $lot, [
            'order_number' => 'WKS-L1',
            'workshop_name' => 'L1 Bench',
            'sent_weight_mg' => 20_000,
        ], $owner);

        Sanctum::actingAs($owner);

        // 1) Workshop receipt: omit X-Branch-Id on attempt 1 with [P2, P1]
        $wrFirst = $this->withHeaders(['Idempotency-Key' => 'l1-wr-canon'])
            ->postJson("/api/v1/inventory/workshop-orders/{$order->id}/receipts", [
                'receipt_number' => 'WR-L1-01',
                'items' => [
                    ['code' => 'L1-P2', 'name' => 'Second', 'karat' => 21, 'weight_mg' => 9_900],
                    ['code' => 'L1-P1', 'name' => 'First', 'weight_mg' => 10_000],
                ],
            ])->assertCreated()
            ->assertHeader('X-Idempotency-Replayed', 'false');

        // Retry WITH explicit matching X-Branch-Id AND reversed item order [P1, P2] -> MUST replay 201!
        $wrReplay = $this->withHeaders([
            'Idempotency-Key' => 'l1-wr-canon',
            'X-Branch-Id' => (string) $branch1->id,
        ])->postJson("/api/v1/inventory/workshop-orders/{$order->id}/receipts", [
            'receipt_number' => 'wr-l1-01',
            'items' => [
                ['code' => 'l1-p1', 'name' => 'First', 'karat' => 21, 'weight_mg' => 10_000],
                ['code' => 'l1-p2', 'name' => 'Second', 'karat' => 21, 'weight_mg' => 9_900],
            ],
        ])->assertCreated()
            ->assertHeader('X-Idempotency-Replayed', 'true')
            ->assertJsonPath('data.id', $wrFirst->json('data.id'));

        // Retry with wrong X-Branch-Id MUST fail 403, NOT replay
        $this->withHeaders([
            'Idempotency-Key' => 'l1-wr-canon',
            'X-Branch-Id' => (string) $branch2->id,
        ])->postJson("/api/v1/inventory/workshop-orders/{$order->id}/receipts", [
            'receipt_number' => 'wr-l1-01',
            'items' => [
                ['code' => 'l1-p1', 'name' => 'First', 'karat' => 21, 'weight_mg' => 10_000],
                ['code' => 'l1-p2', 'name' => 'Second', 'karat' => 21, 'weight_mg' => 9_900],
            ],
        ])->assertForbidden()
            ->assertJsonPath('error_code', 'INVALID_OPERATING_BRANCH');

        // Same key with genuinely changed item weight -> 409 IDEMPOTENCY_CONFLICT
        $this->flushHeaders();
        $this->withHeaders(['Idempotency-Key' => 'l1-wr-canon'])
            ->postJson("/api/v1/inventory/workshop-orders/{$order->id}/receipts", [
                'receipt_number' => 'WR-L1-01',
                'items' => [
                    ['code' => 'L1-P1', 'name' => 'First', 'karat' => 21, 'weight_mg' => 10_050],
                    ['code' => 'L1-P2', 'name' => 'Second', 'karat' => 21, 'weight_mg' => 9_850],
                ],
            ])->assertStatus(409)
            ->assertJsonPath('error_code', 'IDEMPOTENCY_CONFLICT');

        $this->assertSame($wrFirst->json('data.id'), $wrReplay->json('data.id'));

        // 2) Consignment receipt: reordered items replay cleanly, modified weight returns 409
        $conFirst = $this->withHeaders([
            'Idempotency-Key' => 'l1-con-canon',
            'X-Branch-Id' => (string) $branch1->id,
        ])->postJson('/api/v1/inventory/consignments', [
            'receipt_number' => 'CON-L1-01',
            'merchant_code' => 'MRC-L1',
            'merchant_name' => 'Merchant Canon',
            'items' => [
                ['code' => 'C-B', 'name' => 'Item B', 'karat' => 21, 'weight_mg' => 3_000],
                ['code' => 'C-A', 'name' => 'Item A', 'karat' => 21, 'weight_mg' => 2_000],
            ],
        ])->assertCreated()
            ->assertHeader('X-Idempotency-Replayed', 'false');

        $this->withHeaders([
            'Idempotency-Key' => 'l1-con-canon',
            'X-Branch-Id' => (string) $branch1->id,
        ])->postJson('/api/v1/inventory/consignments', [
            'receipt_number' => 'con-l1-01',
            'merchant_code' => 'mrc-l1',
            'merchant_name' => 'Merchant Canon',
            'items' => [
                ['code' => 'c-a', 'name' => 'Item A', 'karat' => 21, 'weight_mg' => 2_000],
                ['code' => 'c-b', 'name' => 'Item B', 'karat' => 21, 'weight_mg' => 3_000],
            ],
        ])->assertCreated()
            ->assertHeader('X-Idempotency-Replayed', 'true')
            ->assertJsonPath('data.id', $conFirst->json('data.id'));

        $this->withHeaders([
            'Idempotency-Key' => 'l1-con-canon',
            'X-Branch-Id' => (string) $branch1->id,
        ])->postJson('/api/v1/inventory/consignments', [
            'receipt_number' => 'CON-L1-01',
            'merchant_code' => 'MRC-L1',
            'merchant_name' => 'Merchant Canon',
            'items' => [
                ['code' => 'C-A', 'name' => 'Item A', 'karat' => 21, 'weight_mg' => 2_500],
                ['code' => 'C-B', 'name' => 'Item B', 'karat' => 21, 'weight_mg' => 3_000],
            ],
        ])->assertStatus(409)
            ->assertJsonPath('error_code', 'IDEMPOTENCY_CONFLICT');

        // 3) Branch transfer accept & cancel: retries differing only in optional target X-Branch-Id replay cleanly
        $itemAcc = GoldItem::factory()->forBranch($shop->id, $branch1->id)->create(['code' => 'L1-ACC', 'created_by' => $owner->id]);
        $itemCan = GoldItem::factory()->forBranch($shop->id, $branch1->id)->create(['code' => 'L1-CAN', 'created_by' => $owner->id]);

        $trnAcc = $transferService->createTransfer($contextB1, [
            'transfer_number' => 'TRN-L1-ACC',
            'to_branch_id' => $branch2->id,
            'item_ids' => [$itemAcc->id],
        ], $owner);

        $trnCan = $transferService->createTransfer($contextB1, [
            'transfer_number' => 'TRN-L1-CAN',
            'to_branch_id' => $branch2->id,
            'item_ids' => [$itemCan->id],
        ], $owner);

        // Accept first WITH destination X-Branch-Id, retry WITHOUT X-Branch-Id -> replay 200
        $this->withHeaders([
            'Idempotency-Key' => 'l1-acc-canon',
            'X-Branch-Id' => (string) $branch2->id,
        ])->postJson("/api/v1/inventory/transfers/{$trnAcc->id}/accept", [
            'receipt_number' => 'RCP-L1-ACC',
            'item_ids' => [$itemAcc->id],
        ])->assertOk()
            ->assertHeader('X-Idempotency-Replayed', 'false');

        $this->flushHeaders();
        $this->withHeaders(['Idempotency-Key' => 'l1-acc-canon'])
            ->postJson("/api/v1/inventory/transfers/{$trnAcc->id}/accept", [
                'receipt_number' => 'RCP-L1-ACC',
                'item_ids' => [$itemAcc->id],
            ])->assertOk()
            ->assertHeader('X-Idempotency-Replayed', 'true');

        // Cancel first WITHOUT X-Branch-Id, retry WITH source X-Branch-Id -> replay 200
        $this->withHeaders(['Idempotency-Key' => 'l1-can-canon'])
            ->postJson("/api/v1/inventory/transfers/{$trnCan->id}/cancel", [
                'reason' => 'Not needed',
            ])->assertOk()
            ->assertHeader('X-Idempotency-Replayed', 'false');

        $this->withHeaders([
            'Idempotency-Key' => 'l1-can-canon',
            'X-Branch-Id' => (string) $branch1->id,
        ])->postJson("/api/v1/inventory/transfers/{$trnCan->id}/cancel", [
            'reason' => 'Not needed',
        ])->assertOk()
            ->assertHeader('X-Idempotency-Replayed', 'true');

        $this->withHeaders([
            'Idempotency-Key' => 'l1-can-canon',
            'X-Branch-Id' => (string) $branch1->id,
        ])->postJson("/api/v1/inventory/transfers/{$trnCan->id}/cancel", [
            'reason' => 'Different cancellation reason',
        ])->assertStatus(409)
            ->assertJsonPath('error_code', 'IDEMPOTENCY_CONFLICT');
    }
}
