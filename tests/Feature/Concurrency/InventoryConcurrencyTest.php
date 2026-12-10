<?php

namespace Tests\Feature\Concurrency;

use App\Enums\BranchTransferItemStatus;
use App\Enums\BranchTransferStatus;
use App\Enums\GoldItemStatus;
use App\Enums\InventoryLocationType;
use App\Enums\InventoryMovementType;
use App\Enums\OperatingScope;
use App\Enums\RoleName;
use App\Enums\ScrapLotStatus;
use App\Enums\WastageStatus;
use App\Enums\WorkshopOrderStatus;
use App\Models\Branch;
use App\Models\BranchTransferItem;
use App\Models\BranchTransferReceiptItem;
use App\Models\ConsignmentReceipt;
use App\Models\GoldItem;
use App\Models\IdempotencyKey;
use App\Models\InventoryMovement;
use App\Models\ScrapGoldLot;
use App\Models\Shop;
use App\Models\User;
use App\Models\WastageRecord;
use App\Models\WorkshopOrder;
use App\Models\WorkshopReceipt;
use App\Services\Inventory\BranchTransferService;
use App\Services\Inventory\ScrapGoldService;
use App\Services\Inventory\WorkshopService;
use App\Support\Tenancy\OperatingContext;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Tests\Support\RunsConcurrentWorkers;
use Tests\Support\TruncatesDatabaseTables;
use Tests\TestCase;

class InventoryConcurrencyTest extends TestCase
{
    use DatabaseTruncation;
    use RunsConcurrentWorkers;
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

    public function test_concurrent_same_key_identical_and_conflicting_requests_plus_cross_shop_isolation(): void
    {
        $shopA = Shop::factory()->branchless()->create(['code' => 'CNC-A']);
        $shopA->settings()->create(['default_karat' => 21, 'allowed_wastage_mg' => 200]);
        $ownerA = User::factory()->forShop($shopA)->create();
        $ownerA->assignRole(RoleName::OWNER->value);

        $shopB = Shop::factory()->branchless()->create(['code' => 'CNC-B']);
        $shopB->settings()->create(['default_karat' => 21, 'allowed_wastage_mg' => 200]);
        $ownerB = User::factory()->forShop($shopB)->create();
        $ownerB->assignRole(RoleName::OWNER->value);

        $barrierDir = storage_path('framework/testing/inv_barrier_'.uniqid('', true));
        mkdir($barrierDir, 0777, true);
        $workerScript = base_path('tests/Support/concurrent_inventory_worker.php');

        try {
            // 1) Simultaneous identical requests with same idempotency key -> exactly 1 committed record
            $go1 = $barrierDir.'/go1';
            $payloadIdentical = base64_encode(json_encode([
                'actor_id' => $ownerA->id,
                'idempotency_key' => 'cnc-same-key-1',
                'scrap' => ['lot_code' => 'LOT-SAME', 'karat' => 21, 'weight_mg' => 15_000],
            ], JSON_THROW_ON_ERROR));

            $results1 = $this->runBarrierWorkers([
                [$workerScript, 'idempotent_scrap', $payloadIdentical, $barrierDir.'/r1', $go1],
                [$workerScript, 'idempotent_scrap', $payloadIdentical, $barrierDir.'/r2', $go1],
            ], [$barrierDir.'/r1', $barrierDir.'/r2'], $go1);

            $this->assertTrue($results1[0]['ok']);
            $this->assertTrue($results1[1]['ok']);
            $this->assertSame(
                $results1[0]['result']['body']['id'],
                $results1[1]['result']['body']['id'],
                'Both simultaneous identical requests must resolve to the single created scrap lot.'
            );
            $replayedFlags = [
                (bool) $results1[0]['result']['replayed'],
                (bool) $results1[1]['result']['replayed'],
            ];
            sort($replayedFlags);
            $this->assertSame([false, true], $replayedFlags, 'One worker executes and the second replays cleanly.');
            $this->assertSame(1, ScrapGoldLot::query()->forShop($shopA->id)->where('lot_code', 'LOT-SAME')->count());

            // 2) Simultaneous conflicting payloads with same idempotency key -> 1 succeeds, 1 returns 409 IDEMPOTENCY_CONFLICT
            $go2 = $barrierDir.'/go2';
            $payloadConflictA = base64_encode(json_encode([
                'actor_id' => $ownerA->id,
                'idempotency_key' => 'cnc-conflict-key',
                'scrap' => ['lot_code' => 'LOT-CONF', 'karat' => 21, 'weight_mg' => 10_000],
            ], JSON_THROW_ON_ERROR));
            $payloadConflictB = base64_encode(json_encode([
                'actor_id' => $ownerA->id,
                'idempotency_key' => 'cnc-conflict-key',
                'scrap' => ['lot_code' => 'LOT-CONF', 'karat' => 21, 'weight_mg' => 99_000],
            ], JSON_THROW_ON_ERROR));

            $results2 = $this->runBarrierWorkers([
                [$workerScript, 'idempotent_scrap', $payloadConflictA, $barrierDir.'/r3', $go2],
                [$workerScript, 'idempotent_scrap', $payloadConflictB, $barrierDir.'/r4', $go2],
            ], [$barrierDir.'/r3', $barrierDir.'/r4'], $go2);

            $ok2 = array_values(array_filter($results2, static fn (array $r): bool => $r['ok'] === true));
            $fail2 = array_values(array_filter($results2, static fn (array $r): bool => $r['ok'] === false));
            $this->assertCount(1, $ok2);
            $this->assertCount(1, $fail2);
            $this->assertSame('IDEMPOTENCY_CONFLICT', $fail2[0]['error_code']);
            $this->assertSame(409, $fail2[0]['status']);
            $this->assertSame(1, ScrapGoldLot::query()->forShop($shopA->id)->where('lot_code', 'LOT-CONF')->count());

            // 3) Independent shops racing simultaneously with exact same lot_code & idempotency_key -> both commit cleanly
            $go3 = $barrierDir.'/go3';
            $payloadShopA = base64_encode(json_encode([
                'actor_id' => $ownerA->id,
                'idempotency_key' => 'shared-cross-shop-key',
                'scrap' => ['lot_code' => 'SHARED-LOT', 'karat' => 21, 'weight_mg' => 5_000],
            ], JSON_THROW_ON_ERROR));
            $payloadShopB = base64_encode(json_encode([
                'actor_id' => $ownerB->id,
                'idempotency_key' => 'shared-cross-shop-key',
                'scrap' => ['lot_code' => 'SHARED-LOT', 'karat' => 21, 'weight_mg' => 7_000],
            ], JSON_THROW_ON_ERROR));

            $results3 = $this->runBarrierWorkers([
                [$workerScript, 'idempotent_scrap', $payloadShopA, $barrierDir.'/r5', $go3],
                [$workerScript, 'idempotent_scrap', $payloadShopB, $barrierDir.'/r6', $go3],
            ], [$barrierDir.'/r5', $barrierDir.'/r6'], $go3);

            $this->assertTrue($results3[0]['ok']);
            $this->assertTrue($results3[1]['ok']);
            $this->assertSame(1, ScrapGoldLot::query()->forShop($shopA->id)->where('lot_code', 'SHARED-LOT')->count());
            $this->assertSame(1, ScrapGoldLot::query()->forShop($shopB->id)->where('lot_code', 'SHARED-LOT')->count());
            $this->assertSame(2, IdempotencyKey::query()->where('idempotency_key', 'shared-cross-shop-key')->count());
        } finally {
            $this->removeBarrierDir($barrierDir);
        }
    }

    public function test_concurrent_owner_wastage_approvals_with_different_keys_execute_strictly_once(): void
    {
        $shop = Shop::factory()->branched()->create(['code' => 'WST-CNC']);
        $shop->settings()->create(['default_karat' => 21, 'allowed_wastage_mg' => 200]);
        $branch1 = Branch::factory()->for($shop)->main()->create(['code' => 'B1']);
        $owner = User::factory()->forShop($shop)->allBranches()->create();
        $owner->assignRole(RoleName::OWNER->value);

        $context = new OperatingContext(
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

        $lot = $scrapService->receiveScrap($context, ['lot_code' => 'LOT-WST', 'karat' => 21, 'weight_mg' => 20_000], $owner);
        $order = $workshopService->dispatchToWorkshop($context, $lot, [
            'order_number' => 'WKS-CNC',
            'workshop_name' => 'Concurrent Bench',
            'sent_weight_mg' => 20_000,
        ], $owner);
        $receipt = $workshopService->receiveFromWorkshop($context, $order, [
            'receipt_number' => 'WR-CNC',
            'items' => [
                ['code' => 'W-P1', 'name' => 'Piece 1', 'weight_mg' => 12_000],
                ['code' => 'W-P2', 'name' => 'Piece 2', 'weight_mg' => 7_750],
            ],
        ], $owner);

        $wastageId = $receipt->wastageRecord->id;

        $barrierDir = storage_path('framework/testing/wst_barrier_'.uniqid('', true));
        mkdir($barrierDir, 0777, true);
        $go = $barrierDir.'/go';
        $workerScript = base_path('tests/Support/concurrent_inventory_worker.php');

        try {
            $p1 = base64_encode(json_encode([
                'actor_id' => $owner->id,
                'idempotency_key' => 'approve-key-1',
                'wastage_id' => $wastageId,
                'notes' => 'Approval attempt 1',
            ], JSON_THROW_ON_ERROR));

            $p2 = base64_encode(json_encode([
                'actor_id' => $owner->id,
                'idempotency_key' => 'approve-key-2',
                'wastage_id' => $wastageId,
                'notes' => 'Approval attempt 2',
            ], JSON_THROW_ON_ERROR));

            $results = $this->runBarrierWorkers([
                [$workerScript, 'approve_wastage', $p1, $barrierDir.'/r1', $go],
                [$workerScript, 'approve_wastage', $p2, $barrierDir.'/r2', $go],
            ], [$barrierDir.'/r1', $barrierDir.'/r2'], $go);

            $successes = array_values(array_filter($results, static fn (array $r): bool => $r['ok'] === true));
            $failures = array_values(array_filter($results, static fn (array $r): bool => $r['ok'] === false));

            $this->assertCount(1, $successes, 'Exactly one concurrent wastage approval may succeed.');
            $this->assertCount(1, $failures, 'Second concurrent wastage approval with a different key must fail with 409.');
            $this->assertSame('WASTAGE_ALREADY_APPROVED', $failures[0]['error_code']);
            $this->assertSame(409, $failures[0]['status']);

            // Wastage recorded ONCE, pieces activated ONCE
            $this->assertSame(WastageStatus::APPROVED, $receipt->wastageRecord->fresh()->status);
            $this->assertSame(
                1,
                InventoryMovement::query()
                    ->forShop($shop->id)
                    ->where('movement_type', InventoryMovementType::WORKSHOP_WASTAGE)
                    ->count()
            );
            $this->assertSame(
                2,
                InventoryMovement::query()
                    ->forShop($shop->id)
                    ->where('movement_type', InventoryMovementType::WORKSHOP_RETURN_APPROVED)
                    ->count()
            );
            $this->assertSame(2, GoldItem::query()->forShop($shop->id)->where('status', GoldItemStatus::AVAILABLE)->count());
        } finally {
            $this->removeBarrierDir($barrierDir);
        }
    }

    public function test_concurrent_partial_accept_vs_cancel_overlapping_accepts_and_double_item_dispatch(): void
    {
        $shop = Shop::factory()->branched()->create(['code' => 'TRN-CNC']);
        $shop->settings()->create(['default_karat' => 21, 'allowed_wastage_mg' => 200]);
        $branch1 = Branch::factory()->for($shop)->main()->create(['code' => 'BR-1']);
        $branch2 = Branch::factory()->for($shop)->create(['code' => 'BR-2']);
        $branch3 = Branch::factory()->for($shop)->create(['code' => 'BR-3']);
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

        /** @var BranchTransferService $transferService */
        $transferService = app(BranchTransferService::class);

        $i1 = GoldItem::factory()->forBranch($shop->id, $branch1->id)->create(['code' => 'TC-1', 'weight_mg' => 12_000, 'created_by' => $owner->id]);
        $i2 = GoldItem::factory()->forBranch($shop->id, $branch1->id)->create(['code' => 'TC-2', 'weight_mg' => 7_750, 'created_by' => $owner->id]);

        $transfer1 = $transferService->createTransfer($contextB1, [
            'transfer_number' => 'TRN-RACE-1',
            'to_branch_id' => $branch2->id,
            'item_ids' => [$i1->id, $i2->id],
        ], $owner);

        $barrierDir = storage_path('framework/testing/trn_barrier_'.uniqid('', true));
        mkdir($barrierDir, 0777, true);
        $workerScript = base_path('tests/Support/concurrent_inventory_worker.php');

        try {
            // 1) Concurrent partial accept vs full cancellation -> mutually exclusive consistent final state
            $go1 = $barrierDir.'/go1';
            $acceptPayload = base64_encode(json_encode([
                'actor_id' => $owner->id,
                'branch_id' => $branch2->id,
                'idempotency_key' => 'race-accept-1',
                'transfer_id' => $transfer1->id,
                'accept' => ['receipt_number' => 'RCP-RACE-1', 'item_ids' => [$i1->id]],
            ], JSON_THROW_ON_ERROR));

            $cancelPayload = base64_encode(json_encode([
                'actor_id' => $owner->id,
                'branch_id' => $branch1->id,
                'idempotency_key' => 'race-cancel-1',
                'transfer_id' => $transfer1->id,
            ], JSON_THROW_ON_ERROR));

            $resultsRace = $this->runBarrierWorkers([
                [$workerScript, 'accept_transfer', $acceptPayload, $barrierDir.'/r1', $go1],
                [$workerScript, 'cancel_transfer', $cancelPayload, $barrierDir.'/r2', $go1],
            ], [$barrierDir.'/r1', $barrierDir.'/r2'], $go1);

            $acceptResult = $resultsRace[0];
            $cancelResult = $resultsRace[1];

            $this->assertNotSame(
                $acceptResult['ok'],
                $cancelResult['ok'],
                'Partial acceptance and full cancellation must never both succeed concurrently.'
            );

            $transfer1->refresh();
            $i1->refresh();
            $i2->refresh();

            if ($acceptResult['ok']) {
                $this->assertFalse($cancelResult['ok']);
                $this->assertSame('TRANSFER_ALREADY_PARTIALLY_ACCEPTED', $cancelResult['error_code']);
                $this->assertSame(409, $cancelResult['status']);
                $this->assertSame(BranchTransferStatus::PARTIALLY_ACCEPTED, $transfer1->status);
                $this->assertSame(GoldItemStatus::AVAILABLE, $i1->status);
                $this->assertSame($branch2->id, $i1->branch_id);
                $this->assertSame(GoldItemStatus::IN_TRANSIT, $i2->status);
            } else {
                $this->assertTrue($cancelResult['ok']);
                $this->assertSame('TRANSFER_ALREADY_FINALIZED', $acceptResult['error_code']);
                $this->assertSame(409, $acceptResult['status']);
                $this->assertSame(BranchTransferStatus::CANCELLED, $transfer1->status);
                $this->assertSame(GoldItemStatus::AVAILABLE, $i1->status);
                $this->assertSame($branch1->id, $i1->branch_id);
                $this->assertSame(GoldItemStatus::AVAILABLE, $i2->status);
                $this->assertSame($branch1->id, $i2->branch_id);
            }

            // 2) Concurrent overlapping accept attempts for the same in-transit items
            $i3 = GoldItem::factory()->forBranch($shop->id, $branch1->id)->create(['code' => 'OV-1', 'weight_mg' => 6_000, 'created_by' => $owner->id]);
            $transfer2 = $transferService->createTransfer($contextB1, [
                'transfer_number' => 'TRN-OVERLAP',
                'to_branch_id' => $branch2->id,
                'item_ids' => [$i3->id],
            ], $owner);

            $go2 = $barrierDir.'/go2';
            $ovA = base64_encode(json_encode([
                'actor_id' => $owner->id,
                'branch_id' => $branch2->id,
                'idempotency_key' => 'overlap-key-a',
                'transfer_id' => $transfer2->id,
                'accept' => ['receipt_number' => 'RCP-OV-A', 'item_ids' => [$i3->id]],
            ], JSON_THROW_ON_ERROR));
            $ovB = base64_encode(json_encode([
                'actor_id' => $owner->id,
                'branch_id' => $branch2->id,
                'idempotency_key' => 'overlap-key-b',
                'transfer_id' => $transfer2->id,
                'accept' => ['receipt_number' => 'RCP-OV-B', 'item_ids' => [$i3->id]],
            ], JSON_THROW_ON_ERROR));

            $resultsOverlap = $this->runBarrierWorkers([
                [$workerScript, 'accept_transfer', $ovA, $barrierDir.'/r3', $go2],
                [$workerScript, 'accept_transfer', $ovB, $barrierDir.'/r4', $go2],
            ], [$barrierDir.'/r3', $barrierDir.'/r4'], $go2);

            $okOv = array_values(array_filter($resultsOverlap, static fn (array $r): bool => $r['ok'] === true));
            $failOv = array_values(array_filter($resultsOverlap, static fn (array $r): bool => $r['ok'] === false));
            $this->assertCount(1, $okOv);
            $this->assertCount(1, $failOv);
            $this->assertSame(409, $failOv[0]['status']);
            $this->assertSame(1, BranchTransferReceiptItem::query()->where('gold_item_id', $i3->id)->count());
            $this->assertSame(
                BranchTransferItemStatus::ACCEPTED,
                BranchTransferItem::query()->where('branch_transfer_id', $transfer2->id)->firstOrFail()->status
            );

            // 3) Concurrent transfer of the SAME item to two different branches (Branch 2 vs Branch 3)
            $i4 = GoldItem::factory()->forBranch($shop->id, $branch1->id)->create(['code' => 'DUP-DEST', 'weight_mg' => 9_000, 'created_by' => $owner->id]);
            $go3 = $barrierDir.'/go3';
            $destB2 = base64_encode(json_encode([
                'actor_id' => $owner->id,
                'branch_id' => $branch1->id,
                'idempotency_key' => 'dup-dest-b2',
                'transfer' => ['transfer_number' => 'TRN-B2-WIN', 'to_branch_id' => $branch2->id, 'item_ids' => [$i4->id]],
            ], JSON_THROW_ON_ERROR));
            $destB3 = base64_encode(json_encode([
                'actor_id' => $owner->id,
                'branch_id' => $branch1->id,
                'idempotency_key' => 'dup-dest-b3',
                'transfer' => ['transfer_number' => 'TRN-B3-WIN', 'to_branch_id' => $branch3->id, 'item_ids' => [$i4->id]],
            ], JSON_THROW_ON_ERROR));

            $resultsDispatch = $this->runBarrierWorkers([
                [$workerScript, 'create_transfer', $destB2, $barrierDir.'/r5', $go3],
                [$workerScript, 'create_transfer', $destB3, $barrierDir.'/r6', $go3],
            ], [$barrierDir.'/r5', $barrierDir.'/r6'], $go3);

            $okDisp = array_values(array_filter($resultsDispatch, static fn (array $r): bool => $r['ok'] === true));
            $failDisp = array_values(array_filter($resultsDispatch, static fn (array $r): bool => $r['ok'] === false));
            $this->assertCount(1, $okDisp);
            $this->assertCount(1, $failDisp);
            $this->assertSame('ITEM_IN_TRANSIT', $failDisp[0]['error_code']);
            $this->assertSame(422, $failDisp[0]['status']);

            $i4->refresh();
            $this->assertSame(GoldItemStatus::IN_TRANSIT, $i4->status);
            $this->assertSame(InventoryLocationType::IN_TRANSIT, $i4->location_type);
            $this->assertSame(1, BranchTransferItem::query()->where('gold_item_id', $i4->id)->count());
        } finally {
            $this->removeBarrierDir($barrierDir);
        }
    }

    public function test_worker_waits_for_inflight_processing_key_and_replays_after_commit(): void
    {
        $shop = Shop::factory()->branchless()->create(['code' => 'HOLD-PROC']);
        $shop->settings()->create(['default_karat' => 21, 'allowed_wastage_mg' => 200]);
        $owner = User::factory()->forShop($shop)->create();
        $owner->assignRole(RoleName::OWNER->value);

        $barrierDir = storage_path('framework/testing/hold_proc_'.uniqid('', true));
        mkdir($barrierDir, 0777, true);
        $workerScript = base_path('tests/Support/concurrent_inventory_worker.php');

        $go = $barrierDir.'/go';
        file_put_contents($go, 'GO');
        $processingFile = $barrierDir.'/w1_processing';
        $releaseFile = $barrierDir.'/w1_release';
        $w2BeforeExecute = $barrierDir.'/w2_before_execute';

        try {
            $p1 = base64_encode(json_encode([
                'actor_id' => $owner->id,
                'idempotency_key' => 'held-processing-key',
                'processing_file' => $processingFile,
                'release_file' => $releaseFile,
                'scrap' => ['lot_code' => 'LOT-HELD', 'karat' => 21, 'weight_mg' => 11_000],
            ], JSON_THROW_ON_ERROR));

            $p2 = base64_encode(json_encode([
                'actor_id' => $owner->id,
                'idempotency_key' => 'held-processing-key',
                'before_execute_file' => $w2BeforeExecute,
                'scrap' => ['lot_code' => 'LOT-HELD', 'karat' => 21, 'weight_mg' => 11_000],
            ], JSON_THROW_ON_ERROR));

            $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];

            $cmd1 = implode(' ', array_map('escapeshellarg', [PHP_BINARY, $workerScript, 'idempotent_scrap_delayed', $p1, $barrierDir.'/r1', $go]));
            $proc1 = proc_open($cmd1, $descriptors, $pipes1, base_path());
            $this->assertIsResource($proc1);
            fclose($pipes1[0]);

            // Wait until Worker 1 has inserted status='processing' and is deliberately paused inside $operation().
            $deadline = microtime(true) + 15.0;
            while (! file_exists($processingFile)) {
                if (microtime(true) > $deadline) {
                    $this->fail('Worker 1 never reached paused processing state.');
                }
                usleep(5000);
            }

            // Confirm nothing has committed yet while Worker 1 holds the processing lock.
            $this->assertSame(0, ScrapGoldLot::query()->forShop($shop->id)->count());
            $this->assertSame(0, IdempotencyKey::query()->forShop($shop->id)->where('status', 'completed')->count());

            // Now spawn Worker 2 with the exact same key and payload.
            $cmd2 = implode(' ', array_map('escapeshellarg', [PHP_BINARY, $workerScript, 'idempotent_scrap', $p2, $barrierDir.'/r2', $go]));
            $proc2 = proc_open($cmd2, $descriptors, $pipes2, base_path());
            $this->assertIsResource($proc2);
            fclose($pipes2[0]);

            $deadline2 = microtime(true) + 15.0;
            while (! file_exists($w2BeforeExecute)) {
                if (microtime(true) > $deadline2) {
                    $this->fail('Worker 2 never started execution.');
                }
                usleep(5000);
            }

            // Prove Worker 2 blocks in InnoDB waiting for Worker 1 rather than returning prematurely.
            usleep(350_000);
            $status2 = proc_get_status($proc2);
            $this->assertTrue($status2['running'], 'Worker 2 must block waiting on Worker 1 while key is processing.');

            // Release Worker 1 so it finishes the operation and commits 'completed'.
            file_put_contents($releaseFile, 'RELEASE');

            $out1 = stream_get_contents($pipes1[1]);
            $err1 = stream_get_contents($pipes1[2]);
            fclose($pipes1[1]);
            fclose($pipes1[2]);
            $exit1 = proc_close($proc1);

            $out2 = stream_get_contents($pipes2[1]);
            $err2 = stream_get_contents($pipes2[2]);
            fclose($pipes2[1]);
            fclose($pipes2[2]);
            $exit2 = proc_close($proc2);

            $this->assertSame(0, $exit1, "Worker 1 failed: {$out1} | {$err1}");
            $this->assertSame(0, $exit2, "Worker 2 failed: {$out2} | {$err2}");

            $res1 = json_decode((string) $out1, true);
            $res2 = json_decode((string) $out2, true);

            $this->assertIsArray($res1);
            $this->assertIsArray($res2);
            $this->assertTrue($res1['ok']);
            $this->assertTrue($res2['ok']);
            $this->assertFalse((bool) $res1['result']['replayed']);
            $this->assertTrue((bool) $res2['result']['replayed']);
            $this->assertSame($res1['result']['body']['id'], $res2['result']['body']['id']);
            $this->assertGreaterThanOrEqual((float) $res1['operation_finished_at'], (float) $res2['finished_at']);

            $this->assertSame(1, ScrapGoldLot::query()->forShop($shop->id)->where('lot_code', 'LOT-HELD')->count());
            $this->assertSame(1, InventoryMovement::query()->forShop($shop->id)->count());
            $this->assertSame(1, IdempotencyKey::query()->forShop($shop->id)->where('idempotency_key', 'held-processing-key')->count());
        } finally {
            $this->removeBarrierDir($barrierDir);
        }
    }

    public function test_concurrent_workshop_dispatch_never_exceeds_available_scrap_weight(): void
    {
        $shop = Shop::factory()->branched()->create(['code' => 'DSP-CNC']);
        $shop->settings()->create(['default_karat' => 21, 'allowed_wastage_mg' => 200]);
        $branch1 = Branch::factory()->for($shop)->main()->create(['code' => 'B1']);
        $owner = User::factory()->forShop($shop)->allBranches()->create();
        $owner->assignRole(RoleName::OWNER->value);

        $context = new OperatingContext(
            shopId: $shop->id,
            shop: $shop->load('settings'),
            hasBranches: true,
            scope: OperatingScope::BRANCH,
            branchId: $branch1->id,
            branch: $branch1,
        );

        /** @var ScrapGoldService $scrapService */
        $scrapService = app(ScrapGoldService::class);
        $lot = $scrapService->receiveScrap($context, [
            'lot_code' => 'LOT-RACE-DISP',
            'karat' => 21,
            'weight_mg' => 10_000,
        ], $owner);

        $barrierDir = storage_path('framework/testing/dsp_barrier_'.uniqid('', true));
        mkdir($barrierDir, 0777, true);
        $go = $barrierDir.'/go';
        $workerScript = base_path('tests/Support/concurrent_inventory_worker.php');

        try {
            $p1 = base64_encode(json_encode([
                'actor_id' => $owner->id,
                'branch_id' => $branch1->id,
                'scrap_lot_id' => $lot->id,
                'idempotency_key' => 'dsp-race-key-1',
                'dispatch' => [
                    'order_number' => 'WKS-RACE-1',
                    'workshop_name' => 'Smith One',
                    'sent_weight_mg' => 6_000,
                ],
            ], JSON_THROW_ON_ERROR));

            $p2 = base64_encode(json_encode([
                'actor_id' => $owner->id,
                'branch_id' => $branch1->id,
                'scrap_lot_id' => $lot->id,
                'idempotency_key' => 'dsp-race-key-2',
                'dispatch' => [
                    'order_number' => 'WKS-RACE-2',
                    'workshop_name' => 'Smith Two',
                    'sent_weight_mg' => 6_000,
                ],
            ], JSON_THROW_ON_ERROR));

            $results = $this->runBarrierWorkers([
                [$workerScript, 'dispatch_workshop', $p1, $barrierDir.'/r1', $go],
                [$workerScript, 'dispatch_workshop', $p2, $barrierDir.'/r2', $go],
            ], [$barrierDir.'/r1', $barrierDir.'/r2'], $go);

            $ok = array_values(array_filter($results, static fn (array $r): bool => $r['ok'] === true));
            $fail = array_values(array_filter($results, static fn (array $r): bool => $r['ok'] === false));

            $this->assertCount(1, $ok);
            $this->assertCount(1, $fail);
            $this->assertSame('INSUFFICIENT_SCRAP_WEIGHT', $fail[0]['error_code']);
            $this->assertSame(422, $fail[0]['status']);

            $lot->refresh();
            $this->assertSame(4_000, $lot->available_weight_mg);
            $this->assertSame(6_000, $lot->in_workshop_weight_mg);
            $this->assertSame(ScrapLotStatus::PARTIALLY_IN_WORKSHOP, $lot->status);
            $this->assertSame(1, WorkshopOrder::query()->forShop($shop->id)->where('scrap_lot_id', $lot->id)->count());
            $this->assertSame(
                1,
                InventoryMovement::query()
                    ->forShop($shop->id)
                    ->where('movement_type', InventoryMovementType::WORKSHOP_DISPATCH)
                    ->count()
            );
        } finally {
            $this->removeBarrierDir($barrierDir);
        }
    }

    public function test_concurrent_workshop_receipt_with_different_keys_commits_strictly_once(): void
    {
        $shop = Shop::factory()->branched()->create(['code' => 'REC-CNC']);
        $shop->settings()->create(['default_karat' => 21, 'allowed_wastage_mg' => 200]);
        $branch1 = Branch::factory()->for($shop)->main()->create(['code' => 'B1']);
        $owner = User::factory()->forShop($shop)->allBranches()->create();
        $owner->assignRole(RoleName::OWNER->value);

        $context = new OperatingContext(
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

        $lot = $scrapService->receiveScrap($context, [
            'lot_code' => 'LOT-REC-RACE',
            'karat' => 21,
            'weight_mg' => 10_000,
        ], $owner);

        $order = $workshopService->dispatchToWorkshop($context, $lot, [
            'order_number' => 'WKS-REC-RACE',
            'workshop_name' => 'Concurrent Smith',
            'sent_weight_mg' => 10_000,
        ], $owner);

        $barrierDir = storage_path('framework/testing/rec_barrier_'.uniqid('', true));
        mkdir($barrierDir, 0777, true);
        $go = $barrierDir.'/go';
        $workerScript = base_path('tests/Support/concurrent_inventory_worker.php');

        try {
            $p1 = base64_encode(json_encode([
                'actor_id' => $owner->id,
                'branch_id' => $branch1->id,
                'workshop_order_id' => $order->id,
                'idempotency_key' => 'rec-race-key-1',
                'receive' => [
                    'receipt_number' => 'WR-RACE-1',
                    'items' => [
                        ['code' => 'ITM-REC-1', 'name' => 'Ring One', 'karat' => 21, 'weight_mg' => 9_900],
                    ],
                ],
            ], JSON_THROW_ON_ERROR));

            $p2 = base64_encode(json_encode([
                'actor_id' => $owner->id,
                'branch_id' => $branch1->id,
                'workshop_order_id' => $order->id,
                'idempotency_key' => 'rec-race-key-2',
                'receive' => [
                    'receipt_number' => 'WR-RACE-2',
                    'items' => [
                        ['code' => 'ITM-REC-2', 'name' => 'Ring Two', 'karat' => 21, 'weight_mg' => 9_900],
                    ],
                ],
            ], JSON_THROW_ON_ERROR));

            $results = $this->runBarrierWorkers([
                [$workerScript, 'receive_workshop', $p1, $barrierDir.'/r1', $go],
                [$workerScript, 'receive_workshop', $p2, $barrierDir.'/r2', $go],
            ], [$barrierDir.'/r1', $barrierDir.'/r2'], $go);

            $ok = array_values(array_filter($results, static fn (array $r): bool => $r['ok'] === true));
            $fail = array_values(array_filter($results, static fn (array $r): bool => $r['ok'] === false));

            $this->assertCount(1, $ok);
            $this->assertCount(1, $fail);
            $this->assertSame('WORKSHOP_ORDER_ALREADY_RECEIVED', $fail[0]['error_code']);
            $this->assertSame(409, $fail[0]['status']);

            $lot->refresh();
            $order->refresh();

            $this->assertSame(0, $lot->in_workshop_weight_mg);
            $this->assertSame(ScrapLotStatus::DEPLETED, $lot->status);
            $this->assertSame(WorkshopOrderStatus::COMPLETED, $order->status);
            $this->assertSame(1, WorkshopReceipt::query()->forShop($shop->id)->where('workshop_order_id', $order->id)->count());
            $this->assertSame(1, WastageRecord::query()->forShop($shop->id)->where('workshop_order_id', $order->id)->count());
            $this->assertSame(1, GoldItem::query()->forShop($shop->id)->where('workshop_order_id', $order->id)->count());
            $this->assertSame(
                1,
                InventoryMovement::query()
                    ->forShop($shop->id)
                    ->where('movement_type', InventoryMovementType::WORKSHOP_RETURN_APPROVED)
                    ->count()
            );
            $this->assertSame(
                1,
                InventoryMovement::query()
                    ->forShop($shop->id)
                    ->where('movement_type', InventoryMovementType::WORKSHOP_WASTAGE)
                    ->count()
            );
        } finally {
            $this->removeBarrierDir($barrierDir);
        }
    }

    public function test_l_aud_2_parent_shop_locks_on_branch_transfers_do_not_serialize_unrelated_shops(): void
    {
        $shopA = Shop::factory()->branched()->create(['code' => 'SHP-A-NB']);
        $shopA->settings()->create(['default_karat' => 21, 'allowed_wastage_mg' => 200]);
        $branchA1 = Branch::factory()->for($shopA)->main()->create(['code' => 'A1']);
        $ownerA = User::factory()->forShop($shopA)->allBranches()->create();
        $ownerA->assignRole(RoleName::OWNER->value);

        $shopB = Shop::factory()->branched()->create(['code' => 'SHP-B-NB']);
        $shopB->settings()->create(['default_karat' => 21, 'allowed_wastage_mg' => 200]);
        $branchB1 = Branch::factory()->for($shopB)->main()->create(['code' => 'B1']);
        $branchB2 = Branch::factory()->for($shopB)->create(['code' => 'B2']);
        $ownerB = User::factory()->forShop($shopB)->allBranches()->create();
        $ownerB->assignRole(RoleName::OWNER->value);

        $contextB = new OperatingContext(
            shopId: $shopB->id,
            shop: $shopB->load('settings'),
            hasBranches: true,
            scope: OperatingScope::BRANCH,
            branchId: $branchB1->id,
            branch: $branchB1,
        );

        /** @var BranchTransferService $transferService */
        $transferService = app(BranchTransferService::class);
        $itemB = GoldItem::factory()->forBranch($shopB->id, $branchB1->id)->create(['code' => 'B-NB-1', 'created_by' => $ownerB->id]);
        $transferB = $transferService->createTransfer($contextB, [
            'transfer_number' => 'TRN-SHPB-NB',
            'to_branch_id' => $branchB2->id,
            'item_ids' => [$itemB->id],
        ], $ownerB);

        $barrierDir = storage_path('framework/testing/cross_shop_lock_'.uniqid('', true));
        mkdir($barrierDir, 0777, true);
        $workerScript = base_path('tests/Support/concurrent_inventory_worker.php');
        $go = $barrierDir.'/go';
        file_put_contents($go, 'GO');
        $processingFile = $barrierDir.'/shop_a_held';
        $releaseFile = $barrierDir.'/shop_a_release';

        try {
            $pHoldA = base64_encode(json_encode([
                'actor_id' => $ownerA->id,
                'branch_id' => $branchA1->id,
                'processing_file' => $processingFile,
                'release_file' => $releaseFile,
            ], JSON_THROW_ON_ERROR));

            $pAcceptB = base64_encode(json_encode([
                'actor_id' => $ownerB->id,
                'branch_id' => $branchB2->id,
                'idempotency_key' => 'shop-b-non-blocking-accept',
                'transfer_id' => $transferB->id,
                'accept' => ['receipt_number' => 'RCP-SHPB-NB', 'item_ids' => [$itemB->id]],
            ], JSON_THROW_ON_ERROR));

            $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
            $cmdA = implode(' ', array_map('escapeshellarg', [PHP_BINARY, $workerScript, 'shop_lock_delayed', $pHoldA, $barrierDir.'/ra', $go]));
            $procA = proc_open($cmdA, $descriptors, $pipesA, base_path());
            $this->assertIsResource($procA);
            fclose($pipesA[0]);

            $deadline = microtime(true) + 15.0;
            while (! file_exists($processingFile)) {
                if (microtime(true) > $deadline) {
                    $this->fail('Worker A never acquired Shop A FOR UPDATE lock.');
                }
                usleep(5000);
            }

            // While Shop A is paused holding its parent Shop row lock in InnoDB, Shop B executes BranchTransferService::acceptItems()
            $cmdB = implode(' ', array_map('escapeshellarg', [PHP_BINARY, $workerScript, 'accept_transfer', $pAcceptB, $barrierDir.'/rb', $go]));
            $procB = proc_open($cmdB, $descriptors, $pipesB, base_path());
            $this->assertIsResource($procB);
            fclose($pipesB[0]);

            // Wait ONLY for Shop B to complete BEFORE releasing Shop A!
            $outB = stream_get_contents($pipesB[1]);
            $errB = stream_get_contents($pipesB[2]);
            fclose($pipesB[1]);
            fclose($pipesB[2]);
            $exitB = proc_close($procB);

            // Prove Shop A was STILL locked and running while Shop B completed cleanly!
            $statusA = proc_get_status($procA);
            $this->assertTrue($statusA['running'], 'Shop B must commit independently while Shop A still holds its Shop lock.');

            file_put_contents($releaseFile, 'RELEASE');
            $outA = stream_get_contents($pipesA[1]);
            $errA = stream_get_contents($pipesA[2]);
            fclose($pipesA[1]);
            fclose($pipesA[2]);
            $exitA = proc_close($procA);

            $this->assertSame(0, $exitA, "Worker A failed: {$outA} | {$errA}");
            $this->assertSame(0, $exitB, "Worker B failed: {$outB} | {$errB}");

            $resB = json_decode((string) $outB, true);
            $this->assertIsArray($resB);
            $this->assertTrue($resB['ok']);
            $this->assertSame(BranchTransferStatus::COMPLETED, $transferB->fresh()->status);
            $this->assertSame(GoldItemStatus::AVAILABLE, $itemB->fresh()->status);
            $this->assertSame($branchB2->id, $itemB->fresh()->branch_id);
        } finally {
            if (! file_exists($releaseFile)) {
                @file_put_contents($releaseFile, 'RELEASE');
            }
            $this->removeBarrierDir($barrierDir);
        }
    }

    public function test_f_aud_3_concurrent_branch_deactivation_blocks_scrap_and_consignment_intake_post_lock(): void
    {
        $shop = Shop::factory()->branched()->create(['code' => 'F3-DEACT']);
        $shop->settings()->create(['default_karat' => 21, 'allowed_wastage_mg' => 200]);
        $branchScrap = Branch::factory()->for($shop)->main()->create(['code' => 'BR-S1', 'is_active' => true]);
        $branchConsign = Branch::factory()->for($shop)->create(['code' => 'BR-C1', 'is_active' => true]);

        $owner = User::factory()->forShop($shop)->allBranches()->create();
        $owner->assignRole(RoleName::OWNER->value);

        $barrierDir = storage_path('framework/testing/f3_deact_'.uniqid('', true));
        mkdir($barrierDir, 0777, true);
        $workerScript = base_path('tests/Support/concurrent_inventory_worker.php');
        $go = $barrierDir.'/go';
        file_put_contents($go, 'GO');
        $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];

        try {
            // Race 1: Concurrent branch deactivation vs ScrapGoldService::receiveScrap()
            $procFile1 = $barrierDir.'/d1_locked';
            $relFile1 = $barrierDir.'/d1_release';
            $w2Before1 = $barrierDir.'/s2_before';

            $pDeact1 = base64_encode(json_encode([
                'actor_id' => $owner->id,
                'branch_id' => $branchScrap->id,
                'target_branch_id' => $branchScrap->id,
                'processing_file' => $procFile1,
                'release_file' => $relFile1,
            ], JSON_THROW_ON_ERROR));

            $pScrap = base64_encode(json_encode([
                'actor_id' => $owner->id,
                'branch_id' => $branchScrap->id,
                'idempotency_key' => 'f3-race-scrap',
                'before_execute_file' => $w2Before1,
                'scrap' => ['lot_code' => 'RACE-DEACT-LOT', 'karat' => 21, 'weight_mg' => 7_500],
            ], JSON_THROW_ON_ERROR));

            $cmdA1 = implode(' ', array_map('escapeshellarg', [PHP_BINARY, $workerScript, 'deactivate_branch_delayed', $pDeact1, $barrierDir.'/ra1', $go]));
            $procA1 = proc_open($cmdA1, $descriptors, $pipesA1, base_path());
            $this->assertIsResource($procA1);
            fclose($pipesA1[0]);

            $deadline = microtime(true) + 15.0;
            while (! file_exists($procFile1)) {
                if (microtime(true) > $deadline) {
                    $this->fail('Deactivation worker 1 never acquired Shop/Branch locks.');
                }
                usleep(5000);
            }

            // Spawn Scrap intake worker while branch is STILL active in committed DB -> pre-lock OperatingContext succeeds, then blocks on InnoDB Shop lock
            $cmdB1 = implode(' ', array_map('escapeshellarg', [PHP_BINARY, $workerScript, 'idempotent_scrap', $pScrap, $barrierDir.'/rb1', $go]));
            $procB1 = proc_open($cmdB1, $descriptors, $pipesB1, base_path());
            $this->assertIsResource($procB1);
            fclose($pipesB1[0]);

            $deadlineB1 = microtime(true) + 15.0;
            while (! file_exists($w2Before1)) {
                if (microtime(true) > $deadlineB1) {
                    $this->fail('Scrap worker never reached execute boundary.');
                }
                usleep(5000);
            }

            usleep(350_000);
            $this->assertTrue(proc_get_status($procB1)['running'], 'Scrap worker must block on Shop lock until deactivation commits.');

            // Release deactivation worker so branch becomes inactive and commits BEFORE scrap worker acquires locks
            file_put_contents($relFile1, 'RELEASE');

            $outA1 = stream_get_contents($pipesA1[1]);
            $errA1 = stream_get_contents($pipesA1[2]);
            fclose($pipesA1[1]);
            fclose($pipesA1[2]);
            $exitA1 = proc_close($procA1);

            $outB1 = stream_get_contents($pipesB1[1]);
            $errB1 = stream_get_contents($pipesB1[2]);
            fclose($pipesB1[1]);
            fclose($pipesB1[2]);
            $exitB1 = proc_close($procB1);

            $this->assertSame(0, $exitA1, "Deactivation worker 1 failed: {$outA1} | {$errA1}");
            $this->assertSame(0, $exitB1, "Scrap worker failed: {$outB1} | {$errB1}");

            $resA1 = json_decode((string) $outA1, true);
            $resB1 = json_decode((string) $outB1, true);
            $this->assertTrue($resA1['ok']);
            $this->assertFalse($resB1['ok']);
            $this->assertSame('INVALID_OPERATING_BRANCH', $resB1['error_code']);
            $this->assertSame(403, $resB1['status']);
            $this->assertFalse((bool) $branchScrap->fresh()->is_active);
            $this->assertSame(0, ScrapGoldLot::query()->forShop($shop->id)->count());
            $this->assertSame(0, InventoryMovement::query()->forShop($shop->id)->count());
            $this->assertSame(0, IdempotencyKey::query()->forShop($shop->id)->where('idempotency_key', 'f3-race-scrap')->count());

            // Race 2: Concurrent branch deactivation vs ConsignmentService::receiveConsignment()
            $procFile2 = $barrierDir.'/d2_locked';
            $relFile2 = $barrierDir.'/d2_release';
            $w2Before2 = $barrierDir.'/c2_before';

            $pDeact2 = base64_encode(json_encode([
                'actor_id' => $owner->id,
                'branch_id' => $branchConsign->id,
                'target_branch_id' => $branchConsign->id,
                'processing_file' => $procFile2,
                'release_file' => $relFile2,
            ], JSON_THROW_ON_ERROR));

            $pConsign = base64_encode(json_encode([
                'actor_id' => $owner->id,
                'branch_id' => $branchConsign->id,
                'idempotency_key' => 'f3-race-consign',
                'before_execute_file' => $w2Before2,
                'consignment' => [
                    'receipt_number' => 'CON-DEACT-RACE',
                    'merchant_code' => 'MRC-RACE',
                    'merchant_name' => 'Race Merchant',
                    'items' => [
                        ['code' => 'CON-RACE-1', 'name' => 'Race Consigned Ring', 'karat' => 21, 'weight_mg' => 4_000],
                    ],
                ],
            ], JSON_THROW_ON_ERROR));

            $cmdA2 = implode(' ', array_map('escapeshellarg', [PHP_BINARY, $workerScript, 'deactivate_branch_delayed', $pDeact2, $barrierDir.'/ra2', $go]));
            $procA2 = proc_open($cmdA2, $descriptors, $pipesA2, base_path());
            $this->assertIsResource($procA2);
            fclose($pipesA2[0]);

            $deadline2 = microtime(true) + 15.0;
            while (! file_exists($procFile2)) {
                if (microtime(true) > $deadline2) {
                    $this->fail('Deactivation worker 2 never acquired Shop/Branch locks.');
                }
                usleep(5000);
            }

            $cmdB2 = implode(' ', array_map('escapeshellarg', [PHP_BINARY, $workerScript, 'idempotent_consignment', $pConsign, $barrierDir.'/rb2', $go]));
            $procB2 = proc_open($cmdB2, $descriptors, $pipesB2, base_path());
            $this->assertIsResource($procB2);
            fclose($pipesB2[0]);

            $deadlineB2 = microtime(true) + 15.0;
            while (! file_exists($w2Before2)) {
                if (microtime(true) > $deadlineB2) {
                    $this->fail('Consignment worker never reached execute boundary.');
                }
                usleep(5000);
            }

            usleep(350_000);
            $this->assertTrue(proc_get_status($procB2)['running'], 'Consignment worker must block on Shop lock until deactivation commits.');

            file_put_contents($relFile2, 'RELEASE');

            $outA2 = stream_get_contents($pipesA2[1]);
            $errA2 = stream_get_contents($pipesA2[2]);
            fclose($pipesA2[1]);
            fclose($pipesA2[2]);
            $exitA2 = proc_close($procA2);

            $outB2 = stream_get_contents($pipesB2[1]);
            $errB2 = stream_get_contents($pipesB2[2]);
            fclose($pipesB2[1]);
            fclose($pipesB2[2]);
            $exitB2 = proc_close($procB2);

            $this->assertSame(0, $exitA2, "Deactivation worker 2 failed: {$outA2} | {$errA2}");
            $this->assertSame(0, $exitB2, "Consignment worker failed: {$outB2} | {$errB2}");

            $resA2 = json_decode((string) $outA2, true);
            $resB2 = json_decode((string) $outB2, true);
            $this->assertTrue($resA2['ok']);
            $this->assertFalse($resB2['ok']);
            $this->assertSame('INVALID_OPERATING_BRANCH', $resB2['error_code']);
            $this->assertSame(403, $resB2['status']);
            $this->assertFalse((bool) $branchConsign->fresh()->is_active);
            $this->assertSame(0, ConsignmentReceipt::query()->forShop($shop->id)->count());
            $this->assertSame(0, GoldItem::query()->forShop($shop->id)->count());
            $this->assertSame(0, InventoryMovement::query()->forShop($shop->id)->count());
            $this->assertSame(0, IdempotencyKey::query()->forShop($shop->id)->where('idempotency_key', 'f3-race-consign')->count());
        } finally {
            foreach ([$barrierDir.'/d1_release', $barrierDir.'/d2_release'] as $rel) {
                if (! file_exists($rel)) {
                    @file_put_contents($rel, 'RELEASE');
                }
            }
            $this->removeBarrierDir($barrierDir);
        }
    }
}
