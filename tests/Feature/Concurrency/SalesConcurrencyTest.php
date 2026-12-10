<?php

namespace Tests\Feature\Concurrency;

use App\Enums\GoldItemStatus;
use App\Enums\InventoryMovementType;
use App\Enums\RoleName;
use App\Models\Branch;
use App\Models\BranchTransfer;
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
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Tests\Support\RunsConcurrentWorkers;
use Tests\Support\TruncatesDatabaseTables;
use Tests\TestCase;

class SalesConcurrencyTest extends TestCase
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

    /**
     * Mandatory 60-request multi-instance HTTP concurrency test (Section 4 / CONC-SALES-01):
     * - 2 independent running Laravel HTTP server OS processes (independent DB connections).
     * - 20 distinct idempotency keys x 3 simultaneous repeats = 60 concurrent HTTP POST requests.
     * - Reversed item ordering [P2, P1] mixed across repeats and across both server instances.
     * - Expected: exactly 20 invoices, 20 treasury movements, each 30,000 EGP (3,000,000 piasters),
     *   treasury balance = 60,000,000 piasters, 2 replays per key, 0 duplicate state transitions.
     */
    public function test_sixty_concurrent_http_requests_across_two_independent_app_instances(): void
    {
        $shop = Shop::factory()->branched()->create(['code' => 'CNC-60']);
        $shop->settings()->create(['default_karat' => 21, 'allowed_wastage_mg' => 200]);

        $branch = Branch::factory()->main()->create(['shop_id' => $shop->id, 'code' => 'BR-01', 'name' => 'Main Branch']);
        $treasury = Treasury::factory()->forBranch($shop->id, $branch->id, 'TRS-BR-01')->create([
            'balance_piasters' => 0,
        ]);

        $cashier = User::factory()->forShop($shop)->create(['email' => 'cashier.60@goldshop.local']);
        $cashier->assignRole(RoleName::CASHIER->value);
        BranchUser::query()->create([
            'shop_id' => $shop->id,
            'branch_id' => $branch->id,
            'user_id' => $cashier->id,
            'is_default' => true,
            'is_active' => true,
        ]);

        $token = $cashier->createToken('concurrency-60-suite')->plainTextToken;

        // Seed 20 distinct pairs of items priced at 12,000 EGP + 18,000 EGP = 30,000 EGP each.
        // Pair 1 literally uses P1 / P2; Pairs 2..20 use P1-02 / P2-02 .. P1-20 / P2-20.
        $pairs = [];
        for ($k = 1; $k <= 20; $k++) {
            $code1 = $k === 1 ? 'P1' : sprintf('P1-%02d', $k);
            $code2 = $k === 1 ? 'P2' : sprintf('P2-%02d', $k);

            GoldItem::factory()->forBranch($shop->id, $branch->id)->create([
                'code' => $code1,
                'name' => "Gold Item {$code1}",
                'karat' => 21,
                'weight_mg' => 10_000,
                'price_piasters' => 1_200_000,
            ]);
            GoldItem::factory()->forBranch($shop->id, $branch->id)->create([
                'code' => $code2,
                'name' => "Gold Item {$code2}",
                'karat' => 21,
                'weight_mg' => 15_000,
                'price_piasters' => 1_800_000,
            ]);

            $pairs[$k] = [
                'key' => sprintf('CONC60-KEY-%02d', $k),
                'forward' => [$code1, $code2],
                'reversed' => [$code2, $code1],
            ];
        }

        $server1 = $this->startHttpServerInstance();
        $server2 = $this->startHttpServerInstance();

        try {
            $this->assertNotSame($server1['pid'], $server2['pid'], 'Two independent OS server processes must be running.');
            $this->assertNotSame($server1['port'], $server2['port']);

            // Build 60 HTTP requests interleaved across both independent app instances so copies of each key
            // collide concurrently on Instance 1 and Instance 2 with reversed [P2, P1] payloads.
            $requests = [];
            for ($k = 1; $k <= 20; $k++) {
                $pair = $pairs[$k];

                $requests[] = [
                    'key' => $pair['key'],
                    'instance' => 1,
                    'url' => "http://127.0.0.1:{$server1['port']}/api/v1/sales",
                    'payload' => ['item_codes' => $pair['forward'], 'payment_method' => 'cash'],
                ];
                $requests[] = [
                    'key' => $pair['key'],
                    'instance' => 2,
                    'url' => "http://127.0.0.1:{$server2['port']}/api/v1/sales",
                    'payload' => ['item_codes' => $pair['reversed'], 'payment_method' => 'cash'],
                ];
                $requests[] = [
                    'key' => $pair['key'],
                    'instance' => ($k % 2 === 0) ? 1 : 2,
                    'url' => sprintf('http://127.0.0.1:%d/api/v1/sales', ($k % 2 === 0) ? $server1['port'] : $server2['port']),
                    'payload' => ['item_codes' => ($k % 2 === 0) ? $pair['reversed'] : $pair['forward'], 'payment_method' => 'cash'],
                ];
            }

            $this->assertCount(60, $requests);

            $responses = $this->dispatchConcurrentHttpRequests($requests, $token, $branch->id);
            $this->assertCount(60, $responses);

            $servedPids = [];
            $replayedByKey = [];
            $invoiceIdsByKey = [];
            $invoiceNumbersByKey = [];

            foreach ($responses as $res) {
                $this->assertSame(0, $res['curl_errno'], "cURL error on key {$res['key']}: {$res['curl_error']}");
                $this->assertSame(
                    201,
                    $res['status'],
                    "Expected HTTP 201 for key {$res['key']} on instance {$res['instance']}, got {$res['status']}: {$res['raw_body']}"
                );

                $decoded = $res['json'];
                $this->assertIsArray($decoded);
                $this->assertTrue($decoded['success'] ?? false);
                $this->assertSame(3_000_000, $decoded['data']['total_piasters']);
                $this->assertSame(25_000, $decoded['data']['total_weight_mg']);
                $this->assertCount(2, $decoded['data']['items']);

                if ($res['server_pid'] !== null) {
                    $servedPids[$res['server_pid']] = true;
                }

                $replayedByKey[$res['key']][] = $res['replayed'];
                $invoiceIdsByKey[$res['key']][] = $decoded['data']['id'];
                $invoiceNumbersByKey[$res['key']][] = $decoded['data']['invoice_number'];
            }

            // Prove both independent OS server processes served live traffic during the 60-request burst.
            $this->assertCount(2, $servedPids, 'Both independent server instances must serve requests.');

            $totalCreated = 0;
            $totalReplayed = 0;
            foreach ($pairs as $pair) {
                $key = $pair['key'];
                $this->assertCount(3, $invoiceIdsByKey[$key]);
                $this->assertCount(1, array_unique($invoiceIdsByKey[$key]), "All 3 requests for {$key} must return identical invoice ID.");
                $this->assertCount(1, array_unique($invoiceNumbersByKey[$key]), "All 3 requests for {$key} must return identical invoice number.");

                $flags = $replayedByKey[$key];
                sort($flags);
                $this->assertSame([false, true, true], $flags, "Key {$key} must execute once (false) and replay twice (true, true).");
                $totalCreated++;
                $totalReplayed += 2;
            }

            $this->assertSame(20, $totalCreated);
            $this->assertSame(40, $totalReplayed);

            // Database integrity assertions across all 20 keys.
            $invoices = Invoice::query()->forShop($shop->id)->get();
            $this->assertCount(20, $invoices);
            foreach ($invoices as $invoice) {
                $this->assertSame(3_000_000, $invoice->total_piasters);
                $this->assertSame(25_000, $invoice->total_weight_mg);
            }

            $this->assertSame(40, InvoiceItem::query()->forShop($shop->id)->count());
            $this->assertSame(40, GoldItem::query()->forShop($shop->id)->where('status', GoldItemStatus::SOLD)->count());
            $this->assertSame(40, InventoryMovement::query()->forShop($shop->id)->where('movement_type', InventoryMovementType::SALE)->count());
            $this->assertSame(20, IdempotencyKey::query()->forShop($shop->id)->where('status', 'completed')->count());

            $treasuryMovements = TreasuryMovement::query()->forShop($shop->id)->orderBy('id')->get();
            $this->assertCount(20, $treasuryMovements);

            // Verify strict contiguous balance progression from 0 -> 60,000,000 piasters (zero lost updates!).
            $runningBalance = 0;
            foreach ($treasuryMovements as $movement) {
                $this->assertSame(3_000_000, $movement->amount_piasters);
                $this->assertSame($runningBalance, $movement->balance_before_piasters);
                $runningBalance += 3_000_000;
                $this->assertSame($runningBalance, $movement->balance_after_piasters);
            }

            $this->assertSame(60_000_000, $treasury->fresh()->balance_piasters);
        } finally {
            $this->stopHttpServerInstance($server1);
            $this->stopHttpServerInstance($server2);
        }
    }

    /**
     * Application Restart & Replay Verification (Section 8 / T-SALES-08):
     * 1. Execute sale on App Server Instance #1.
     * 2. Terminate Instance #1 completely.
     * 3. Boot a brand-new App Server Instance #2 (new OS process / PID).
     * 4. Resubmit identical request (and reversed [P2, P1]) with the same Idempotency-Key.
     * 5. Confirm identical invoice ID & invoice number and zero duplicate DB mutations.
     */
    public function test_application_restart_preserves_idempotent_replay_without_duplicate_records(): void
    {
        $shop = Shop::factory()->branchless()->create(['code' => 'RST-SHOP']);
        $shop->settings()->create(['default_karat' => 21, 'allowed_wastage_mg' => 200]);

        $cashier = User::factory()->forShop($shop)->create(['email' => 'cashier.restart@goldshop.local']);
        $cashier->assignRole(RoleName::CASHIER->value);
        $token = $cashier->createToken('restart-replay-test')->plainTextToken;

        GoldItem::factory()->create(['shop_id' => $shop->id, 'code' => 'P1', 'price_piasters' => 1_200_000]);
        GoldItem::factory()->create(['shop_id' => $shop->id, 'code' => 'P2', 'price_piasters' => 1_800_000]);

        // Phase 1: Execute sale on App Server Instance #1
        $server1 = $this->startHttpServerInstance();
        $firstPid = $server1['pid'];

        try {
            $initial = $this->sendSingleHttpSale(
                "http://127.0.0.1:{$server1['port']}/api/v1/sales",
                $token,
                'KEY-RESTART-001',
                ['item_codes' => ['P1', 'P2'], 'payment_method' => 'cash'],
            );
        } finally {
            $this->stopHttpServerInstance($server1);
        }

        $this->assertSame(201, $initial['status'], "Initial sale failed: {$initial['raw_body']}");
        $this->assertFalse($initial['replayed']);
        $originalInvoiceId = $initial['json']['data']['id'];
        $originalInvoiceNumber = $initial['json']['data']['invoice_number'];
        $this->assertSame(3_000_000, $initial['json']['data']['total_piasters']);

        // Phase 2: Boot brand-new App Server Instance #2 after full process termination
        $server2 = $this->startHttpServerInstance();

        try {
            $this->assertNotSame($firstPid, $server2['pid'], 'Restarted app server must run in a brand-new OS process.');

            // Replay identical payload
            $replayExact = $this->sendSingleHttpSale(
                "http://127.0.0.1:{$server2['port']}/api/v1/sales",
                $token,
                'KEY-RESTART-001',
                ['item_codes' => ['P1', 'P2'], 'payment_method' => 'cash'],
            );

            $this->assertSame(201, $replayExact['status']);
            $this->assertTrue($replayExact['replayed']);
            $this->assertSame($originalInvoiceId, $replayExact['json']['data']['id']);
            $this->assertSame($originalInvoiceNumber, $replayExact['json']['data']['invoice_number']);

            // Replay with reversed canonical item ordering [P2, P1]
            $replayReversed = $this->sendSingleHttpSale(
                "http://127.0.0.1:{$server2['port']}/api/v1/sales",
                $token,
                'KEY-RESTART-001',
                ['item_codes' => ['P2', 'P1'], 'payment_method' => 'cash'],
            );

            $this->assertSame(201, $replayReversed['status']);
            $this->assertTrue($replayReversed['replayed']);
            $this->assertSame($originalInvoiceId, $replayReversed['json']['data']['id']);
            $this->assertSame($originalInvoiceNumber, $replayReversed['json']['data']['invoice_number']);
        } finally {
            $this->stopHttpServerInstance($server2);
        }

        // Confirm zero duplicate rows were created after restart replays
        $this->assertSame(1, Invoice::query()->forShop($shop->id)->count());
        $this->assertSame(2, InvoiceItem::query()->forShop($shop->id)->count());
        $this->assertSame(2, InventoryMovement::query()->forShop($shop->id)->where('movement_type', InventoryMovementType::SALE)->count());
        $this->assertSame(1, TreasuryMovement::query()->forShop($shop->id)->count());
        $this->assertSame(3_000_000, Treasury::query()->forShop($shop->id)->firstOrFail()->balance_piasters);
    }

    /**
     * Conflicting Sales Scenario (Section 5 / CONC-SALES-02):
     * Tests natural simultaneous race PLUS both deterministic lock-contention race outcomes:
     * - Outcome A: [P2] wins -> [P1, P2] rolls back cleanly, P1 stays available, 0 partial rows.
     * - Outcome B: [P1, P2] wins -> [P2] fails cleanly, 1 invoice of 30,000 EGP, 0 partial rows.
     */
    public function test_conflicting_p1_p2_vs_p2_races_preserve_atomicity_for_both_outcomes(): void
    {
        $workerScript = base_path('tests/Support/concurrent_sales_worker.php');
        $barrierDir = storage_path('framework/testing/sales_race_'.uniqid('', true));
        mkdir($barrierDir, 0777, true);

        try {
            // --- Scenario A: Natural simultaneous barrier race ([P1, P2] vs [P2]) ---
            [$shop1, $cashier1, $p1a, $p2a] = $this->createTwoItemShop('RACE-NAT');
            $go1 = $barrierDir.'/go_nat';

            $payloadNatA = base64_encode(json_encode([
                'actor_id' => $cashier1->id,
                'idempotency_key' => 'race-nat-p1p2',
                'sale' => ['item_codes' => ['P1', 'P2']],
            ], JSON_THROW_ON_ERROR));
            $payloadNatB = base64_encode(json_encode([
                'actor_id' => $cashier1->id,
                'idempotency_key' => 'race-nat-p2',
                'sale' => ['item_codes' => ['P2']],
            ], JSON_THROW_ON_ERROR));

            $natResults = $this->runBarrierWorkers([
                [$workerScript, 'idempotent_sale', $payloadNatA, $barrierDir.'/nat_r1', $go1],
                [$workerScript, 'idempotent_sale', $payloadNatB, $barrierDir.'/nat_r2', $go1],
            ], [$barrierDir.'/nat_r1', $barrierDir.'/nat_r2'], $go1);

            $natWinners = array_values(array_filter($natResults, static fn (array $r): bool => $r['ok'] === true));
            $natLosers = array_values(array_filter($natResults, static fn (array $r): bool => $r['ok'] === false));
            $this->assertCount(1, $natWinners);
            $this->assertCount(1, $natLosers);
            $this->assertSame(422, $natLosers[0]['status']);
            $this->assertSame('ITEM_NOT_AVAILABLE', $natLosers[0]['error_code']);
            $this->assertSame(1, Invoice::query()->forShop($shop1->id)->count());
            $this->assertSame(1, TreasuryMovement::query()->forShop($shop1->id)->count());
            $this->assertSame(GoldItemStatus::SOLD, $p2a->fresh()->status);

            if ($natWinners[0]['result']['body']['total_piasters'] === 1_800_000) {
                $this->assertSame(GoldItemStatus::AVAILABLE, $p1a->fresh()->status);
                $this->assertSame(1, InvoiceItem::query()->forShop($shop1->id)->count());
            } else {
                $this->assertSame(3_000_000, $natWinners[0]['result']['body']['total_piasters']);
                $this->assertSame(GoldItemStatus::SOLD, $p1a->fresh()->status);
                $this->assertSame(2, InvoiceItem::query()->forShop($shop1->id)->count());
            }

            // --- Scenario B: Verified Outcome 1 ([P2] holds active InnoDB lock & commits while [P1, P2] contends) ---
            [$shop2, $cashier2, $p1b, $p2b] = $this->createTwoItemShop('RACE-P2WIN');
            $signalB = $barrierDir.'/p2_in_tx';

            [$winnerB, $loserB] = $this->runStaggeredLockContentionRace(
                workerScript: $workerScript,
                barrierDir: $barrierDir,
                prefix: 'p2win',
                signalFile: $signalB,
                firstPayload: [
                    'actor_id' => $cashier2->id,
                    'idempotency_key' => 'race-p2win-winner',
                    'sale' => ['item_codes' => ['P2']],
                    'signal_in_tx_file' => $signalB,
                    'hold_in_tx_ms' => 250,
                ],
                secondPayload: [
                    'actor_id' => $cashier2->id,
                    'idempotency_key' => 'race-p2win-loser',
                    'sale' => ['item_codes' => ['P1', 'P2']],
                ],
            );

            $this->assertTrue($winnerB['ok']);
            $this->assertSame(1_800_000, $winnerB['result']['body']['total_piasters']);
            $this->assertFalse($loserB['ok']);
            $this->assertSame(422, $loserB['status']);
            $this->assertSame('ITEM_NOT_AVAILABLE', $loserB['error_code']);

            // Crucial business assertion: P1 MUST remain available with zero partial invoice/treasury rows!
            $this->assertSame(GoldItemStatus::AVAILABLE, $p1b->fresh()->status);
            $this->assertSame(GoldItemStatus::SOLD, $p2b->fresh()->status);
            $this->assertSame(1, Invoice::query()->forShop($shop2->id)->count());
            $this->assertSame(1, InvoiceItem::query()->forShop($shop2->id)->count());
            $this->assertSame(1, TreasuryMovement::query()->forShop($shop2->id)->count());
            $this->assertSame(1_800_000, Treasury::query()->forShop($shop2->id)->firstOrFail()->balance_piasters);
            $this->assertSame(0, IdempotencyKey::query()->forShop($shop2->id)->where('idempotency_key', 'race-p2win-loser')->count());

            // --- Scenario C: Verified Outcome 2 ([P1, P2] holds active InnoDB lock & commits while [P2] contends) ---
            [$shop3, $cashier3, $p1c, $p2c] = $this->createTwoItemShop('RACE-BOTHWIN');
            $signalC = $barrierDir.'/p1p2_in_tx';

            [$winnerC, $loserC] = $this->runStaggeredLockContentionRace(
                workerScript: $workerScript,
                barrierDir: $barrierDir,
                prefix: 'bothwin',
                signalFile: $signalC,
                firstPayload: [
                    'actor_id' => $cashier3->id,
                    'idempotency_key' => 'race-bothwin-winner',
                    'sale' => ['item_codes' => ['P1', 'P2']],
                    'signal_in_tx_file' => $signalC,
                    'hold_in_tx_ms' => 250,
                ],
                secondPayload: [
                    'actor_id' => $cashier3->id,
                    'idempotency_key' => 'race-bothwin-loser',
                    'sale' => ['item_codes' => ['P2']],
                ],
            );

            $this->assertTrue($winnerC['ok']);
            $this->assertSame(3_000_000, $winnerC['result']['body']['total_piasters']);
            $this->assertFalse($loserC['ok']);
            $this->assertSame(422, $loserC['status']);
            $this->assertSame('ITEM_NOT_AVAILABLE', $loserC['error_code']);

            $this->assertSame(GoldItemStatus::SOLD, $p1c->fresh()->status);
            $this->assertSame(GoldItemStatus::SOLD, $p2c->fresh()->status);
            $this->assertSame(1, Invoice::query()->forShop($shop3->id)->count());
            $this->assertSame(2, InvoiceItem::query()->forShop($shop3->id)->count());
            $this->assertSame(1, TreasuryMovement::query()->forShop($shop3->id)->count());
            $this->assertSame(3_000_000, Treasury::query()->forShop($shop3->id)->firstOrFail()->balance_piasters);
            $this->assertSame(0, IdempotencyKey::query()->forShop($shop3->id)->where('idempotency_key', 'race-bothwin-loser')->count());
        } finally {
            $this->removeBarrierDir($barrierDir);
        }
    }

    /**
     * Concurrent Duplicate Keys, Payload Conflict Race, and Cross-Shop Identical Key Race (CONC-SALES-03).
     */
    public function test_concurrent_duplicate_requests_payload_conflict_and_cross_shop_identical_keys(): void
    {
        [$shopA, $cashierA] = $this->createTwoItemShop('CROSS-A');
        [$shopB, $cashierB] = $this->createTwoItemShop('CROSS-B');

        GoldItem::factory()->create(['shop_id' => $shopA->id, 'code' => 'P3', 'price_piasters' => 500_000]);
        GoldItem::factory()->create(['shop_id' => $shopA->id, 'code' => 'P4', 'price_piasters' => 700_000]);
        GoldItem::factory()->create(['shop_id' => $shopA->id, 'code' => 'P5', 'price_piasters' => 400_000]);
        GoldItem::factory()->create(['shop_id' => $shopA->id, 'code' => 'P6', 'price_piasters' => 600_000]);

        $workerScript = base_path('tests/Support/concurrent_sales_worker.php');
        $barrierDir = storage_path('framework/testing/sales_cross_'.uniqid('', true));
        mkdir($barrierDir, 0777, true);

        try {
            // 0. Simultaneous duplicate requests with same key and reversed item order [P5, P6] vs [P6, P5] -> 1 executes, 1 replays
            $go0 = $barrierDir.'/go_dup';
            $dupForward = base64_encode(json_encode([
                'actor_id' => $cashierA->id,
                'idempotency_key' => 'DUP-CANON-RACE-KEY',
                'sale' => ['item_codes' => ['P5', 'P6']],
            ], JSON_THROW_ON_ERROR));
            $dupReversed = base64_encode(json_encode([
                'actor_id' => $cashierA->id,
                'idempotency_key' => 'DUP-CANON-RACE-KEY',
                'sale' => ['item_codes' => ['P6', 'P5']],
            ], JSON_THROW_ON_ERROR));

            $dupResults = $this->runBarrierWorkers([
                [$workerScript, 'idempotent_sale', $dupForward, $barrierDir.'/d1', $go0],
                [$workerScript, 'idempotent_sale', $dupReversed, $barrierDir.'/d2', $go0],
            ], [$barrierDir.'/d1', $barrierDir.'/d2'], $go0);

            $this->assertTrue($dupResults[0]['ok']);
            $this->assertTrue($dupResults[1]['ok']);
            $this->assertSame($dupResults[0]['result']['body']['id'], $dupResults[1]['result']['body']['id']);
            $this->assertSame($dupResults[0]['result']['body']['invoice_number'], $dupResults[1]['result']['body']['invoice_number']);
            $dupFlags = [(bool) $dupResults[0]['result']['replayed'], (bool) $dupResults[1]['result']['replayed']];
            sort($dupFlags);
            $this->assertSame([false, true], $dupFlags);
            $this->assertSame(1, Invoice::query()->forShop($shopA->id)->count());

            // 1. Cross-shop simultaneous identical key + identical item codes P1, P2 -> BOTH commit cleanly!
            $go1 = $barrierDir.'/go_cross';
            $payloadA = base64_encode(json_encode([
                'actor_id' => $cashierA->id,
                'idempotency_key' => 'SHARED-RACE-KEY-001',
                'sale' => ['item_codes' => ['P1', 'P2']],
            ], JSON_THROW_ON_ERROR));
            $payloadB = base64_encode(json_encode([
                'actor_id' => $cashierB->id,
                'idempotency_key' => 'SHARED-RACE-KEY-001',
                'sale' => ['item_codes' => ['P2', 'P1']],
            ], JSON_THROW_ON_ERROR));

            $crossResults = $this->runBarrierWorkers([
                [$workerScript, 'idempotent_sale', $payloadA, $barrierDir.'/c1', $go1],
                [$workerScript, 'idempotent_sale', $payloadB, $barrierDir.'/c2', $go1],
            ], [$barrierDir.'/c1', $barrierDir.'/c2'], $go1);

            $this->assertTrue($crossResults[0]['ok']);
            $this->assertTrue($crossResults[1]['ok']);
            $this->assertFalse($crossResults[0]['result']['replayed']);
            $this->assertFalse($crossResults[1]['result']['replayed']);
            $this->assertSame(2, Invoice::query()->forShop($shopA->id)->count());
            $this->assertSame(1, Invoice::query()->forShop($shopB->id)->count());
            $this->assertSame(2, IdempotencyKey::query()->where('idempotency_key', 'SHARED-RACE-KEY-001')->count());

            // 2. Concurrent conflicting payloads on same key in Shop A -> 1 commits, 1 returns 409 IDEMPOTENCY_CONFLICT
            $go2 = $barrierDir.'/go_conflict';
            $conflictA = base64_encode(json_encode([
                'actor_id' => $cashierA->id,
                'idempotency_key' => 'CONFLICT-RACE-KEY',
                'sale' => ['item_codes' => ['P3', 'P4']],
            ], JSON_THROW_ON_ERROR));
            $conflictB = base64_encode(json_encode([
                'actor_id' => $cashierA->id,
                'idempotency_key' => 'CONFLICT-RACE-KEY',
                'sale' => ['item_codes' => ['P3']],
            ], JSON_THROW_ON_ERROR));

            $conflictResults = $this->runBarrierWorkers([
                [$workerScript, 'idempotent_sale', $conflictA, $barrierDir.'/cf1', $go2],
                [$workerScript, 'idempotent_sale', $conflictB, $barrierDir.'/cf2', $go2],
            ], [$barrierDir.'/cf1', $barrierDir.'/cf2'], $go2);

            $ok = array_values(array_filter($conflictResults, static fn (array $r): bool => $r['ok'] === true));
            $fail = array_values(array_filter($conflictResults, static fn (array $r): bool => $r['ok'] === false));
            $this->assertCount(1, $ok);
            $this->assertCount(1, $fail);
            $this->assertSame(409, $fail[0]['status']);
            $this->assertSame('IDEMPOTENCY_CONFLICT', $fail[0]['error_code']);
        } finally {
            $this->removeBarrierDir($barrierDir);
        }
    }

    /**
     * AUD-P2-01 Mandatory Verification:
     * 20 parallel independent OS processes executing 20 distinct valid idempotent sales in the SAME shop
     * and SAME treasury simultaneously, repeated across 3 consecutive rounds (60 total distinct sales).
     * Previously failed 14/20 (70%) with HTTP 500 DeadlockException; must now achieve 20/20 on every round
     * with zero deadlocks, zero lost treasury updates, and contiguous movement balance chains.
     */
    public function test_twenty_parallel_independent_sales_with_distinct_keys_succeed_across_multiple_rounds(): void
    {
        $workerScript = base_path('tests/Support/concurrent_sales_worker.php');

        for ($round = 1; $round <= 3; $round++) {
            $shop = Shop::factory()->branched()->create(['code' => "AUD20-R{$round}"]);
            $shop->settings()->create(['default_karat' => 21, 'allowed_wastage_mg' => 200]);
            $branch = Branch::factory()->main()->create(['shop_id' => $shop->id, 'code' => 'BR-01', 'name' => 'Branch 1']);
            $treasury = Treasury::factory()->forBranch($shop->id, $branch->id, 'TRS-BR-01')->create(['balance_piasters' => 0]);

            $cashier = User::factory()->forShop($shop)->create();
            $cashier->assignRole(RoleName::CASHIER->value);
            BranchUser::query()->create([
                'shop_id' => $shop->id,
                'branch_id' => $branch->id,
                'user_id' => $cashier->id,
                'is_default' => true,
                'is_active' => true,
            ]);

            $barrierDir = storage_path("framework/testing/aud20_r{$round}_".uniqid('', true));
            mkdir($barrierDir, 0777, true);
            $goFile = $barrierDir.'/go';

            try {
                $commands = [];
                $readyFiles = [];
                $expectedTotal = 0;

                for ($i = 1; $i <= 20; $i++) {
                    $price = 1_000_000 + ($i * 100_000);
                    $expectedTotal += $price;
                    $code = sprintf('R%d-ITEM-%02d', $round, $i);
                    $item = GoldItem::factory()->forBranch($shop->id, $branch->id)->create([
                        'code' => $code,
                        'price_piasters' => $price,
                    ]);

                    $payload = base64_encode(json_encode([
                        'actor_id' => $cashier->id,
                        'branch_id' => $branch->id,
                        'idempotency_key' => sprintf('AUD20-R%d-KEY-%02d', $round, $i),
                        'sale' => ($i % 2 === 0) ? ['item_codes' => [$code]] : ['item_ids' => [$item->id]],
                    ], JSON_THROW_ON_ERROR));

                    $rf = $barrierDir."/r_{$i}";
                    $readyFiles[] = $rf;
                    $commands[] = [$workerScript, 'idempotent_sale', $payload, $rf, $goFile];
                }

                $results = $this->runBarrierWorkers($commands, $readyFiles, $goFile);
                $this->assertCount(20, $results);

                foreach ($results as $idx => $res) {
                    $this->assertTrue(
                        $res['ok'],
                        "Round {$round} worker {$idx} failed unexpectedly: ".json_encode($res)
                    );
                    $this->assertFalse($res['result']['replayed']);
                }

                $this->assertSame(20, Invoice::query()->forShop($shop->id)->count());
                $this->assertSame(20, InvoiceItem::query()->forShop($shop->id)->count());
                $this->assertSame(20, GoldItem::query()->forShop($shop->id)->where('status', GoldItemStatus::SOLD)->count());
                $this->assertSame(20, InventoryMovement::query()->forShop($shop->id)->where('movement_type', InventoryMovementType::SALE)->count());
                $this->assertSame(20, IdempotencyKey::query()->forShop($shop->id)->where('status', 'completed')->count());
                $this->assertSame(0, IdempotencyKey::query()->forShop($shop->id)->where('status', 'processing')->count());

                $movements = TreasuryMovement::query()->forShop($shop->id)->where('treasury_id', $treasury->id)->orderBy('id')->get();
                $this->assertCount(20, $movements);

                $running = 0;
                foreach ($movements as $m) {
                    $this->assertSame($running, $m->balance_before_piasters);
                    $running += $m->amount_piasters;
                    $this->assertSame($running, $m->balance_after_piasters);
                }

                $this->assertSame($expectedTotal, $running);
                $this->assertSame($expectedTotal, $treasury->fresh()->balance_piasters);
            } finally {
                $this->removeBarrierDir($barrierDir);
            }
        }
    }

    /**
     * AUD-P2-01 & AUD-P2-02 Verification:
     * - 6-way same-item race (mixed item_codes & item_ids) -> strictly 1 wins, 5 clean 422 ITEM_NOT_AVAILABLE, 0 deadlocks.
     * - 8-way opposite overlapping order race -> 0 deadlocks, exact consistency.
     * - SaleService vs BranchTransferService race on overlapping GoldItem -> strictly mutually exclusive.
     */
    public function test_same_item_race_opposite_ordering_and_sale_vs_branch_transfer_race(): void
    {
        $workerScript = base_path('tests/Support/concurrent_sales_worker.php');
        $barrierDir = storage_path('framework/testing/aud_races_'.uniqid('', true));
        mkdir($barrierDir, 0777, true);

        try {
            // 1. 6-way same-item race on [P1]
            $shop1 = Shop::factory()->branched()->create(['code' => 'RACE-6W']);
            $shop1->settings()->create(['default_karat' => 21, 'allowed_wastage_mg' => 200]);
            $b1 = Branch::factory()->main()->create(['shop_id' => $shop1->id, 'code' => 'BR-01', 'name' => 'B1']);
            $trs1 = Treasury::factory()->forBranch($shop1->id, $b1->id, 'TRS-BR-01')->create(['balance_piasters' => 0]);
            $cashier1 = User::factory()->forShop($shop1)->create();
            $cashier1->assignRole(RoleName::CASHIER->value);
            BranchUser::query()->create(['shop_id' => $shop1->id, 'branch_id' => $b1->id, 'user_id' => $cashier1->id, 'is_default' => true, 'is_active' => true]);
            $p1 = GoldItem::factory()->forBranch($shop1->id, $b1->id)->create(['code' => 'P1', 'price_piasters' => 1_200_000]);

            $go1 = $barrierDir.'/go_6w';
            $cmds1 = [];
            $rf1 = [];
            for ($i = 0; $i < 6; $i++) {
                $f = $barrierDir."/s6_{$i}";
                $rf1[] = $f;
                $cmds1[] = [$workerScript, 'idempotent_sale', base64_encode(json_encode([
                    'actor_id' => $cashier1->id,
                    'branch_id' => $b1->id,
                    'idempotency_key' => "S6-KEY-{$i}",
                    'sale' => ($i % 2 === 0) ? ['item_codes' => ['P1']] : ['item_ids' => [$p1->id]],
                ], JSON_THROW_ON_ERROR)), $f, $go1];
            }
            $res1 = $this->runBarrierWorkers($cmds1, $rf1, $go1);
            $ok1 = array_values(array_filter($res1, static fn (array $r): bool => $r['ok'] === true));
            $fail1 = array_values(array_filter($res1, static fn (array $r): bool => $r['ok'] === false));
            $this->assertCount(1, $ok1);
            $this->assertCount(5, $fail1);
            foreach ($fail1 as $f) {
                $this->assertSame(422, $f['status']);
                $this->assertSame('ITEM_NOT_AVAILABLE', $f['error_code']);
            }
            $this->assertSame(1, Invoice::query()->forShop($shop1->id)->count());
            $this->assertSame(1_200_000, $trs1->fresh()->balance_piasters);

            // 2. 8-way opposite overlapping item ordering race (mixed item_codes & item_ids)
            $shop2 = Shop::factory()->branched()->create(['code' => 'RACE-8W']);
            $shop2->settings()->create(['default_karat' => 21, 'allowed_wastage_mg' => 200]);
            $b2 = Branch::factory()->main()->create(['shop_id' => $shop2->id, 'code' => 'BR-01', 'name' => 'B1']);
            $trs2 = Treasury::factory()->forBranch($shop2->id, $b2->id, 'TRS-BR-01')->create(['balance_piasters' => 0]);
            $cashier2 = User::factory()->forShop($shop2)->create();
            $cashier2->assignRole(RoleName::CASHIER->value);
            BranchUser::query()->create(['shop_id' => $shop2->id, 'branch_id' => $b2->id, 'user_id' => $cashier2->id, 'is_default' => true, 'is_active' => true]);

            $i1 = GoldItem::factory()->forBranch($shop2->id, $b2->id)->create(['code' => 'ZZ-P1', 'price_piasters' => 1_200_000]);
            $i2 = GoldItem::factory()->forBranch($shop2->id, $b2->id)->create(['code' => 'MM-P2', 'price_piasters' => 1_800_000]);
            $i3 = GoldItem::factory()->forBranch($shop2->id, $b2->id)->create(['code' => 'AA-P3', 'price_piasters' => 900_000]);

            $orderPayloads = [
                ['item_codes' => ['ZZ-P1', 'MM-P2']],
                ['item_codes' => ['MM-P2', 'ZZ-P1']],
                ['item_codes' => ['MM-P2', 'AA-P3']],
                ['item_codes' => ['AA-P3', 'MM-P2']],
                ['item_codes' => ['AA-P3', 'ZZ-P1']],
                ['item_ids' => [$i2->id, $i1->id]],
                ['item_ids' => [$i3->id, $i1->id]],
                ['item_codes' => ['AA-P3']],
            ];
            $go2 = $barrierDir.'/go_8w';
            $cmds2 = [];
            $rf2 = [];
            foreach ($orderPayloads as $idx => $salePayload) {
                $f = $barrierDir."/s8_{$idx}";
                $rf2[] = $f;
                $cmds2[] = [$workerScript, 'idempotent_sale', base64_encode(json_encode([
                    'actor_id' => $cashier2->id,
                    'branch_id' => $b2->id,
                    'idempotency_key' => "S8-KEY-{$idx}",
                    'sale' => $salePayload,
                ], JSON_THROW_ON_ERROR)), $f, $go2];
            }
            $res2 = $this->runBarrierWorkers($cmds2, $rf2, $go2);
            $ok2 = array_values(array_filter($res2, static fn (array $r): bool => $r['ok'] === true));
            $fail2 = array_values(array_filter($res2, static fn (array $r): bool => $r['ok'] === false));
            $this->assertGreaterThanOrEqual(1, count($ok2));
            foreach ($fail2 as $f) {
                $this->assertSame(422, $f['status'], 'Every losing request must return clean 422, never 500 DeadlockException.');
                $this->assertSame('ITEM_NOT_AVAILABLE', $f['error_code']);
            }
            $expectedSum2 = array_sum(array_map(static fn (array $r): int => (int) $r['result']['body']['total_piasters'], $ok2));
            $this->assertSame($expectedSum2, $trs2->fresh()->balance_piasters);
            $this->assertSame(count($ok2), Invoice::query()->forShop($shop2->id)->count());

            // 3. Sale vs BranchTransfer race on overlapping item [P2]
            $shop3 = Shop::factory()->branched()->create(['code' => 'RACE-STRN']);
            $shop3->settings()->create(['default_karat' => 21, 'allowed_wastage_mg' => 200]);
            $brFrom = Branch::factory()->main()->create(['shop_id' => $shop3->id, 'code' => 'BR-01', 'name' => 'B1']);
            $brTo = Branch::factory()->create(['shop_id' => $shop3->id, 'code' => 'BR-02', 'name' => 'B2']);
            $owner3 = User::factory()->forShop($shop3)->allBranches()->create();
            $owner3->assignRole(RoleName::OWNER->value);
            $s3p1 = GoldItem::factory()->forBranch($shop3->id, $brFrom->id)->create(['code' => 'P1', 'price_piasters' => 1_200_000]);
            $s3p2 = GoldItem::factory()->forBranch($shop3->id, $brFrom->id)->create(['code' => 'P2', 'price_piasters' => 1_800_000]);

            $go3 = $barrierDir.'/go_strn';
            $res3 = $this->runBarrierWorkers([
                [$workerScript, 'idempotent_sale', base64_encode(json_encode([
                    'actor_id' => $owner3->id,
                    'branch_id' => $brFrom->id,
                    'idempotency_key' => 'STRN-SALE-KEY',
                    'sale' => ['item_codes' => ['P1', 'P2']],
                ], JSON_THROW_ON_ERROR)), $barrierDir.'/st1', $go3],
                [$workerScript, 'transfer_create', base64_encode(json_encode([
                    'actor_id' => $owner3->id,
                    'branch_id' => $brFrom->id,
                    'idempotency_key' => 'STRN-TRN-KEY',
                    'transfer' => ['transfer_number' => 'TRN-RACE-01', 'to_branch_id' => $brTo->id, 'item_ids' => [$s3p2->id]],
                ], JSON_THROW_ON_ERROR)), $barrierDir.'/st2', $go3],
            ], [$barrierDir.'/st1', $barrierDir.'/st2'], $go3);

            $ok3 = array_values(array_filter($res3, static fn (array $r): bool => $r['ok'] === true));
            $fail3 = array_values(array_filter($res3, static fn (array $r): bool => $r['ok'] === false));
            $this->assertCount(1, $ok3);
            $this->assertCount(1, $fail3);
            $this->assertSame(422, $fail3[0]['status']);

            if ($res3[0]['ok']) {
                // Sale won
                $this->assertSame(GoldItemStatus::SOLD, $s3p1->fresh()->status);
                $this->assertSame(GoldItemStatus::SOLD, $s3p2->fresh()->status);
                $this->assertSame(1, Invoice::query()->forShop($shop3->id)->count());
                $this->assertSame(0, BranchTransfer::query()->forShop($shop3->id)->count());
            } else {
                // Transfer won -> P1 must remain available with 0 invoices/treasury movements!
                $this->assertSame(GoldItemStatus::AVAILABLE, $s3p1->fresh()->status);
                $this->assertSame(GoldItemStatus::IN_TRANSIT, $s3p2->fresh()->status);
                $this->assertSame(0, Invoice::query()->forShop($shop3->id)->count());
                $this->assertSame(0, TreasuryMovement::query()->forShop($shop3->id)->count());
                $this->assertSame(1, BranchTransfer::query()->forShop($shop3->id)->count());
            }
        } finally {
            $this->removeBarrierDir($barrierDir);
        }
    }

    /**
     * Multi-branch + branchless concurrent treasury isolation PLUS 12-way duplicate storm & 9-way conflicting payload storm.
     */
    public function test_concurrent_treasury_isolation_and_same_key_duplicate_and_conflict_storms(): void
    {
        $workerScript = base_path('tests/Support/concurrent_sales_worker.php');
        $barrierDir = storage_path('framework/testing/aud_storms_'.uniqid('', true));
        mkdir($barrierDir, 0777, true);

        try {
            // 1. 15-way parallel idempotent treasury updates across Shop A Branch 1, Shop A Branch 2, and Branchless Shop B
            $shopA = Shop::factory()->branched()->create(['code' => 'TRS-ISO-A']);
            $shopA->settings()->create(['default_karat' => 21, 'allowed_wastage_mg' => 200]);
            $bA1 = Branch::factory()->main()->create(['shop_id' => $shopA->id, 'code' => 'BR-01', 'name' => 'B1']);
            $bA2 = Branch::factory()->create(['shop_id' => $shopA->id, 'code' => 'BR-02', 'name' => 'B2']);
            $trsA1 = Treasury::factory()->forBranch($shopA->id, $bA1->id, 'TRS-BR-01')->create(['balance_piasters' => 0]);
            $trsA2 = Treasury::factory()->forBranch($shopA->id, $bA2->id, 'TRS-BR-02')->create(['balance_piasters' => 0]);
            $ownerA = User::factory()->forShop($shopA)->allBranches()->create();
            $ownerA->assignRole(RoleName::OWNER->value);

            $shopB = Shop::factory()->branchless()->create(['code' => 'TRS-ISO-B']);
            $shopB->settings()->create(['default_karat' => 21, 'allowed_wastage_mg' => 200]);
            $trsB = Treasury::factory()->create(['shop_id' => $shopB->id, 'branch_id' => null, 'code' => 'TRS-MAIN', 'balance_piasters' => 0]);
            $cashierB = User::factory()->forShop($shopB)->create();
            $cashierB->assignRole(RoleName::CASHIER->value);

            $goTrs = $barrierDir.'/go_trs';
            $cmdsTrs = [];
            $rfTrs = [];
            $expA1 = 0;
            $expA2 = 0;
            $expB = 0;

            for ($i = 1; $i <= 5; $i++) {
                $p1 = 1_000_000 + ($i * 10_000);
                $expA1 += $p1;
                GoldItem::factory()->forBranch($shopA->id, $bA1->id)->create(['code' => "TA1-{$i}", 'price_piasters' => $p1]);
                $f1 = $barrierDir."/ta1_{$i}";
                $rfTrs[] = $f1;
                $cmdsTrs[] = [$workerScript, 'idempotent_sale', base64_encode(json_encode([
                    'actor_id' => $ownerA->id, 'branch_id' => $bA1->id, 'idempotency_key' => "ISO-A1-{$i}", 'sale' => ['item_codes' => ["TA1-{$i}"]],
                ], JSON_THROW_ON_ERROR)), $f1, $goTrs];

                $p2 = 2_000_000 + ($i * 20_000);
                $expA2 += $p2;
                GoldItem::factory()->forBranch($shopA->id, $bA2->id)->create(['code' => "TA2-{$i}", 'price_piasters' => $p2]);
                $f2 = $barrierDir."/ta2_{$i}";
                $rfTrs[] = $f2;
                $cmdsTrs[] = [$workerScript, 'idempotent_sale', base64_encode(json_encode([
                    'actor_id' => $ownerA->id, 'branch_id' => $bA2->id, 'idempotency_key' => "ISO-A2-{$i}", 'sale' => ['item_codes' => ["TA2-{$i}"]],
                ], JSON_THROW_ON_ERROR)), $f2, $goTrs];

                $p3 = 3_000_000 + ($i * 30_000);
                $expB += $p3;
                GoldItem::factory()->create(['shop_id' => $shopB->id, 'code' => "TB-{$i}", 'price_piasters' => $p3]);
                $f3 = $barrierDir."/tb_{$i}";
                $rfTrs[] = $f3;
                $cmdsTrs[] = [$workerScript, 'idempotent_sale', base64_encode(json_encode([
                    'actor_id' => $cashierB->id, 'branch_id' => null, 'idempotency_key' => "ISO-B-{$i}", 'sale' => ['item_codes' => ["TB-{$i}"]],
                ], JSON_THROW_ON_ERROR)), $f3, $goTrs];
            }

            $resTrs = $this->runBarrierWorkers($cmdsTrs, $rfTrs, $goTrs);
            foreach ($resTrs as $r) {
                $this->assertTrue($r['ok'], 'Concurrent idempotent multi-treasury sale failed: '.json_encode($r));
            }
            $this->assertSame($expA1, $trsA1->fresh()->balance_piasters);
            $this->assertSame($expA2, $trsA2->fresh()->balance_piasters);
            $this->assertSame($expB, $trsB->fresh()->balance_piasters);

            // 2. 12-way same-key duplicate storm (mixed forward/reversed item order)
            [$shopDup, $cashierDup] = $this->createTwoItemShop('STORM-DUP');
            $goDup = $barrierDir.'/go_sdup';
            $cmdsDup = [];
            $rfDup = [];
            for ($i = 0; $i < 12; $i++) {
                $f = $barrierDir."/dup_{$i}";
                $rfDup[] = $f;
                $cmdsDup[] = [$workerScript, 'idempotent_sale', base64_encode(json_encode([
                    'actor_id' => $cashierDup->id,
                    'idempotency_key' => 'STORM-DUP-KEY',
                    'sale' => ['item_codes' => ($i % 2 === 0) ? ['P1', 'P2'] : ['P2', 'P1']],
                ], JSON_THROW_ON_ERROR)), $f, $goDup];
            }
            $resDup = $this->runBarrierWorkers($cmdsDup, $rfDup, $goDup);
            $createdDup = 0;
            $replayedDup = 0;
            $invoiceIds = [];
            foreach ($resDup as $r) {
                $this->assertTrue($r['ok']);
                $invoiceIds[] = $r['result']['body']['id'];
                if ($r['result']['replayed']) {
                    $replayedDup++;
                } else {
                    $createdDup++;
                }
            }
            $this->assertSame(1, $createdDup);
            $this->assertSame(11, $replayedDup);
            $this->assertCount(1, array_unique($invoiceIds));
            $this->assertSame(1, Invoice::query()->forShop($shopDup->id)->count());
            $this->assertSame(1, TreasuryMovement::query()->forShop($shopDup->id)->count());

            // 3. 9-way same-key conflicting payload storm (3x [P1, P2], 3x [P1], 3x [P2])
            [$shopConf, $cashierConf] = $this->createTwoItemShop('STORM-CONF');
            $variants = [['P1', 'P2'], ['P1'], ['P2']];
            $goConf = $barrierDir.'/go_sconf';
            $cmdsConf = [];
            $rfConf = [];
            for ($i = 0; $i < 9; $i++) {
                $f = $barrierDir."/conf_{$i}";
                $rfConf[] = $f;
                $cmdsConf[] = [$workerScript, 'idempotent_sale', base64_encode(json_encode([
                    'actor_id' => $cashierConf->id,
                    'idempotency_key' => 'STORM-CONF-KEY',
                    'sale' => ['item_codes' => $variants[$i % 3]],
                ], JSON_THROW_ON_ERROR)), $f, $goConf];
            }
            $resConf = $this->runBarrierWorkers($cmdsConf, $rfConf, $goConf);
            $okConf = array_values(array_filter($resConf, static fn (array $r): bool => $r['ok'] === true));
            $failConf = array_values(array_filter($resConf, static fn (array $r): bool => $r['ok'] === false));
            $this->assertCount(3, $okConf);
            $this->assertCount(6, $failConf);
            foreach ($failConf as $f) {
                $this->assertSame(409, $f['status']);
                $this->assertSame('IDEMPOTENCY_CONFLICT', $f['error_code']);
            }
            $this->assertSame(1, Invoice::query()->forShop($shopConf->id)->count());
            $this->assertSame(1, TreasuryMovement::query()->forShop($shopConf->id)->count());
        } finally {
            $this->removeBarrierDir($barrierDir);
        }
    }

    /**
     * AUD-P2-03 Verification:
     * - Employee deactivated while queued waiting for the Shop lock cannot complete a sale (403 ACCOUNT_INACTIVE).
     * - Employee whose branch membership is revoked while queued waiting for the Shop lock cannot complete a sale (403 BRANCH_ACCESS_DENIED).
     */
    public function test_deactivated_or_branch_revoked_employee_waiting_for_shop_lock_cannot_complete_sale(): void
    {
        $workerScript = base_path('tests/Support/concurrent_sales_worker.php');
        $barrierDir = storage_path('framework/testing/aud_actor_'.uniqid('', true));
        mkdir($barrierDir, 0777, true);

        try {
            // 1. Deactivation while queued on Shop lock
            $shop1 = Shop::factory()->branched()->create(['code' => 'REV-DEACT']);
            $shop1->settings()->create(['default_karat' => 21, 'allowed_wastage_mg' => 200]);
            $b1 = Branch::factory()->main()->create(['shop_id' => $shop1->id, 'code' => 'BR-01', 'name' => 'B1']);
            $owner1 = User::factory()->forShop($shop1)->allBranches()->create();
            $owner1->assignRole(RoleName::OWNER->value);
            $cashier1 = User::factory()->forShop($shop1)->create();
            $cashier1->assignRole(RoleName::CASHIER->value);
            BranchUser::query()->create(['shop_id' => $shop1->id, 'branch_id' => $b1->id, 'user_id' => $cashier1->id, 'is_default' => true, 'is_active' => true]);
            $p1 = GoldItem::factory()->forBranch($shop1->id, $b1->id)->create(['code' => 'P1', 'price_piasters' => 1_200_000]);

            $sig1 = $barrierDir.'/sig_deact';
            [$ownerRes1, $cashierRes1] = $this->runStaggeredActionPair(
                workerScript: $workerScript,
                barrierDir: $barrierDir,
                prefix: 'deact',
                signalFile: $sig1,
                firstAction: 'hold_shop_and_deactivate_actor',
                firstPayload: [
                    'shop_id' => $shop1->id,
                    'target_user_id' => $cashier1->id,
                    'owner_id' => $owner1->id,
                    'locked_shop_file' => $sig1,
                    'hold_ms' => 250,
                ],
                secondAction: 'idempotent_sale',
                secondPayload: [
                    'actor_id' => $cashier1->id,
                    'branch_id' => $b1->id,
                    'idempotency_key' => 'DEACT-INFLIGHT-KEY',
                    'sale' => ['item_codes' => ['P1']],
                ],
            );

            $this->assertTrue($ownerRes1['ok']);
            $this->assertFalse($cashierRes1['ok']);
            $this->assertSame(403, $cashierRes1['status']);
            $this->assertSame('ACCOUNT_INACTIVE', $cashierRes1['error_code']);
            $this->assertSame(GoldItemStatus::AVAILABLE, $p1->fresh()->status);
            $this->assertSame(0, Invoice::query()->forShop($shop1->id)->count());
            $this->assertSame(0, TreasuryMovement::query()->forShop($shop1->id)->count());
            $this->assertSame(0, IdempotencyKey::query()->forShop($shop1->id)->count());

            // 2. Branch membership revocation while queued on Shop lock (employee stays active, reassigned to Branch 2 only)
            $shop2 = Shop::factory()->branched()->create(['code' => 'REV-BR']);
            $shop2->settings()->create(['default_karat' => 21, 'allowed_wastage_mg' => 200]);
            $b2a = Branch::factory()->main()->create(['shop_id' => $shop2->id, 'code' => 'BR-01', 'name' => 'B1']);
            $b2b = Branch::factory()->create(['shop_id' => $shop2->id, 'code' => 'BR-02', 'name' => 'B2']);
            $owner2 = User::factory()->forShop($shop2)->allBranches()->create();
            $owner2->assignRole(RoleName::OWNER->value);
            $cashier2 = User::factory()->forShop($shop2)->create();
            $cashier2->assignRole(RoleName::CASHIER->value);
            BranchUser::query()->create(['shop_id' => $shop2->id, 'branch_id' => $b2a->id, 'user_id' => $cashier2->id, 'is_default' => true, 'is_active' => true]);
            $p2 = GoldItem::factory()->forBranch($shop2->id, $b2a->id)->create(['code' => 'P1', 'price_piasters' => 1_200_000]);

            $sig2 = $barrierDir.'/sig_revbr';
            [$ownerRes2, $cashierRes2] = $this->runStaggeredActionPair(
                workerScript: $workerScript,
                barrierDir: $barrierDir,
                prefix: 'revbr',
                signalFile: $sig2,
                firstAction: 'hold_shop_and_revoke_branch',
                firstPayload: [
                    'shop_id' => $shop2->id,
                    'target_user_id' => $cashier2->id,
                    'owner_id' => $owner2->id,
                    'locked_shop_file' => $sig2,
                    'hold_ms' => 250,
                    'replacement_branches' => [['branch_id' => $b2b->id, 'is_default' => true, 'is_active' => true]],
                ],
                secondAction: 'idempotent_sale',
                secondPayload: [
                    'actor_id' => $cashier2->id,
                    'branch_id' => $b2a->id,
                    'idempotency_key' => 'REVBR-INFLIGHT-KEY',
                    'sale' => ['item_codes' => ['P1']],
                ],
            );

            $this->assertTrue($ownerRes2['ok']);
            $this->assertFalse($cashierRes2['ok']);
            $this->assertSame(403, $cashierRes2['status']);
            $this->assertSame('BRANCH_ACCESS_DENIED', $cashierRes2['error_code']);
            $this->assertSame(GoldItemStatus::AVAILABLE, $p2->fresh()->status);
            $this->assertSame(0, Invoice::query()->forShop($shop2->id)->count());
            $this->assertSame(0, TreasuryMovement::query()->forShop($shop2->id)->count());
            $this->assertSame(0, IdempotencyKey::query()->forShop($shop2->id)->count());
        } finally {
            $this->removeBarrierDir($barrierDir);
        }
    }

    /**
     * AUD-P2-05 Real MariaDB Deadlock & Retry Verification:
     * Provokes a genuine MariaDB SQLSTATE[40001]/1213 deadlock via an external reverse-order transaction
     * (locking gold_items with heavier undo weight first, then requesting shops FOR UPDATE) and verifies
     * both IdempotencyService -> SaleService and standalone SaleService recover cleanly with zero duplicate
     * invoices, zero duplicate movements, and exact treasury balance.
     */
    public function test_real_mariadb_deadlock_retries_cleanly_without_duplicate_side_effects(): void
    {
        $workerScript = base_path('tests/Support/concurrent_sales_worker.php');
        $barrierDir = storage_path('framework/testing/aud_dl_'.uniqid('', true));
        mkdir($barrierDir, 0777, true);

        try {
            foreach (['idempotent_sale', 'standalone_sale'] as $mode) {
                $shop = Shop::factory()->branched()->create(['code' => 'DL-'.strtoupper(substr($mode, 0, 5))]);
                $shop->settings()->create(['default_karat' => 21, 'allowed_wastage_mg' => 200]);
                $branch = Branch::factory()->main()->create(['shop_id' => $shop->id, 'code' => 'BR-01', 'name' => 'B1']);
                $treasury = Treasury::factory()->forBranch($shop->id, $branch->id, 'TRS-BR-01')->create(['balance_piasters' => 0]);
                $cashier = User::factory()->forShop($shop)->create();
                $cashier->assignRole(RoleName::CASHIER->value);
                BranchUser::query()->create(['shop_id' => $shop->id, 'branch_id' => $branch->id, 'user_id' => $cashier->id, 'is_default' => true, 'is_active' => true]);

                $target = GoldItem::factory()->forBranch($shop->id, $branch->id)->create(['code' => 'P1', 'price_piasters' => 1_200_000]);
                $dummies = [];
                for ($d = 1; $d <= 5; $d++) {
                    $dummies[] = GoldItem::factory()->forBranch($shop->id, $branch->id)->create(['code' => "DMY-{$d}", 'price_piasters' => 100_000])->id;
                }

                $beforeStatus = (string) (DB::select('SHOW ENGINE INNODB STATUS')[0]->Status ?? '');
                preg_match('/LATEST DETECTED DEADLOCK\n-+\n([^\n]+)/', $beforeStatus, $mBefore);

                $lockedItemF = $barrierDir."/{$mode}_locked_item";
                $proceedShopF = $barrierDir."/{$mode}_proceed_shop";
                $rProv = $barrierDir."/{$mode}_r_prov";
                $gProv = $barrierDir."/{$mode}_g_prov";
                $rSale = $barrierDir."/{$mode}_r_sale";
                $gSale = $barrierDir."/{$mode}_g_sale";

                $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];

                $pProv = proc_open([PHP_BINARY, $workerScript, 'raw_deadlock_provoker', base64_encode(json_encode([
                    'shop_id' => $shop->id,
                    'gold_item_id' => $target->id,
                    'dummy_item_ids' => $dummies,
                    'locked_item_file' => $lockedItemF,
                    'proceed_to_shop_file' => $proceedShopF,
                ], JSON_THROW_ON_ERROR)), $rProv, $gProv], $descriptors, $pipesProv, base_path());
                fclose($pipesProv[0]);

                $salePayload = [
                    'actor_id' => $cashier->id,
                    'branch_id' => $branch->id,
                    'sale' => ['item_codes' => ['P1']],
                ];
                if ($mode === 'idempotent_sale') {
                    $salePayload['idempotency_key'] = 'DL-RETRY-KEY-1';
                }

                $pSale = proc_open([PHP_BINARY, $workerScript, $mode, base64_encode(json_encode($salePayload, JSON_THROW_ON_ERROR)), $rSale, $gSale], $descriptors, $pipesSale, base_path());
                fclose($pipesSale[0]);

                $deadline = microtime(true) + 15.0;
                while (! file_exists($rProv) || ! file_exists($rSale)) {
                    if (microtime(true) > $deadline) {
                        $this->fail("Timed out waiting for deadlock workers ({$mode}).");
                    }
                    usleep(3000);
                }

                file_put_contents($gProv, 'GO');
                while (! file_exists($lockedItemF)) {
                    if (microtime(true) > $deadline) {
                        $this->fail("Timed out waiting for provoker gold_items lock ({$mode}).");
                    }
                    usleep(2000);
                }

                // Release sale so it locks shops (and idempotency_keys/users/branches/treasuries) then blocks on gold_items(P1)
                file_put_contents($gSale, 'GO');
                usleep(250_000);

                // Provoker now requests shops FOR UPDATE -> genuine InnoDB 1213 deadlock cycle!
                file_put_contents($proceedShopF, 'GO');

                $outProv = stream_get_contents($pipesProv[1]);
                fclose($pipesProv[1]);
                fclose($pipesProv[2]);
                proc_close($pProv);

                $outSale = stream_get_contents($pipesSale[1]);
                fclose($pipesSale[1]);
                fclose($pipesSale[2]);
                proc_close($pSale);

                $saleDecoded = json_decode((string) $outSale, true);
                $this->assertIsArray($saleDecoded, "Invalid sale JSON ({$mode}): {$outSale}");
                $this->assertTrue($saleDecoded['ok'], "Sale failed after real InnoDB deadlock ({$mode}): {$outSale} | provoker: {$outProv}");

                $afterStatus = (string) (DB::select('SHOW ENGINE INNODB STATUS')[0]->Status ?? '');
                preg_match('/LATEST DETECTED DEADLOCK\n-+\n([^\n]+)/', $afterStatus, $mAfter);
                $this->assertNotSame($mBefore[1] ?? '', $mAfter[1] ?? '', "Expected a genuine MariaDB 1213 deadlock event during {$mode}.");

                // Confirm zero duplicate invoices, zero duplicate movements, exact treasury balance!
                $this->assertSame(1, Invoice::query()->forShop($shop->id)->count());
                $this->assertSame(1, InvoiceItem::query()->forShop($shop->id)->count());
                $this->assertSame(1, InventoryMovement::query()->forShop($shop->id)->where('movement_type', InventoryMovementType::SALE)->count());
                $this->assertSame(1, TreasuryMovement::query()->forShop($shop->id)->count());
                $this->assertSame(1_200_000, $treasury->fresh()->balance_piasters);
                $this->assertSame(GoldItemStatus::SOLD, $target->fresh()->status);

                if ($mode === 'idempotent_sale') {
                    $this->assertSame(1, IdempotencyKey::query()->forShop($shop->id)->where('status', 'completed')->count());
                    $this->assertSame(0, IdempotencyKey::query()->forShop($shop->id)->where('status', 'processing')->count());
                }
            }
        } finally {
            $this->removeBarrierDir($barrierDir);
        }
    }

    /**
     * @return array{0: Shop, 1: User, 2: GoldItem, 3: GoldItem}
     */
    private function createTwoItemShop(string $code): array
    {
        $shop = Shop::factory()->branchless()->create(['code' => $code]);
        $shop->settings()->create(['default_karat' => 21, 'allowed_wastage_mg' => 200]);

        $cashier = User::factory()->forShop($shop)->create();
        $cashier->assignRole(RoleName::CASHIER->value);

        $p1 = GoldItem::factory()->create(['shop_id' => $shop->id, 'code' => 'P1', 'price_piasters' => 1_200_000]);
        $p2 = GoldItem::factory()->create(['shop_id' => $shop->id, 'code' => 'P2', 'price_piasters' => 1_800_000]);

        return [$shop, $cashier, $p1, $p2];
    }

    /**
     * Launch Worker 1, wait until it signals it is inside its open InnoDB transaction holding row locks,
     * then immediately release Worker 2 so Worker 2 genuinely blocks on MariaDB row locks before waking up.
     *
     * @param  array<string, mixed>  $firstPayload
     * @param  array<string, mixed>  $secondPayload
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    private function runStaggeredLockContentionRace(
        string $workerScript,
        string $barrierDir,
        string $prefix,
        string $signalFile,
        array $firstPayload,
        array $secondPayload,
    ): array {
        return $this->runStaggeredActionPair(
            workerScript: $workerScript,
            barrierDir: $barrierDir,
            prefix: $prefix,
            signalFile: $signalFile,
            firstAction: 'idempotent_sale',
            firstPayload: $firstPayload,
            secondAction: 'idempotent_sale',
            secondPayload: $secondPayload,
        );
    }

    /**
     * @param  array<string, mixed>  $firstPayload
     * @param  array<string, mixed>  $secondPayload
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    private function runStaggeredActionPair(
        string $workerScript,
        string $barrierDir,
        string $prefix,
        string $signalFile,
        string $firstAction,
        array $firstPayload,
        string $secondAction,
        array $secondPayload,
    ): array {
        $ready1 = $barrierDir."/{$prefix}_r1";
        $ready2 = $barrierDir."/{$prefix}_r2";
        $go1 = $barrierDir."/{$prefix}_go1";
        $go2 = $barrierDir."/{$prefix}_go2";

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $p1 = proc_open([
            PHP_BINARY,
            $workerScript,
            $firstAction,
            base64_encode(json_encode($firstPayload, JSON_THROW_ON_ERROR)),
            $ready1,
            $go1,
        ], $descriptors, $pipes1, base_path());
        $this->assertIsResource($p1);
        fclose($pipes1[0]);

        $p2 = proc_open([
            PHP_BINARY,
            $workerScript,
            $secondAction,
            base64_encode(json_encode($secondPayload, JSON_THROW_ON_ERROR)),
            $ready2,
            $go2,
        ], $descriptors, $pipes2, base_path());
        $this->assertIsResource($p2);
        fclose($pipes2[0]);

        $deadline = microtime(true) + 15.0;
        while (! file_exists($ready1) || ! file_exists($ready2)) {
            if (microtime(true) > $deadline) {
                $this->fail("Timed out waiting for staggered race workers ({$prefix}).");
            }
            usleep(5000);
        }

        // Release Worker 1 first
        file_put_contents($go1, 'GO');

        // Wait until Worker 1 has acquired locks and written invoice inside its open transaction
        $signalDeadline = microtime(true) + 15.0;
        while (! file_exists($signalFile)) {
            if (microtime(true) > $signalDeadline) {
                $this->fail("Timed out waiting for Worker 1 lock signal ({$prefix}).");
            }
            usleep(2000);
        }

        // Release Worker 2 while Worker 1 still holds its open InnoDB transaction lock!
        file_put_contents($go2, 'GO');

        $out1 = stream_get_contents($pipes1[1]);
        $err1 = stream_get_contents($pipes1[2]);
        fclose($pipes1[1]);
        fclose($pipes1[2]);
        $exit1 = proc_close($p1);

        $out2 = stream_get_contents($pipes2[1]);
        $err2 = stream_get_contents($pipes2[2]);
        fclose($pipes2[1]);
        fclose($pipes2[2]);
        $exit2 = proc_close($p2);

        $this->assertSame(0, $exit1, "Worker 1 failed ({$exit1}): {$out1} | {$err1}");
        $this->assertSame(0, $exit2, "Worker 2 failed ({$exit2}): {$out2} | {$err2}");

        $decoded1 = json_decode((string) $out1, true);
        $decoded2 = json_decode((string) $out2, true);
        $this->assertIsArray($decoded1, "Invalid Worker 1 JSON: {$out1}");
        $this->assertIsArray($decoded2, "Invalid Worker 2 JSON: {$out2}");

        return [$decoded1, $decoded2];
    }

    /**
     * Spawn an independent PHP HTTP server OS process pointed strictly at the isolated test database.
     *
     * @return array{proc: resource, pipes: array<int, resource>, port: int, pid: int}
     */
    private function startHttpServerInstance(): array
    {
        $port = $this->findFreeLocalPort();
        $router = base_path('tests/Support/testing_http_server_router.php');

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $proc = proc_open(
            [PHP_BINARY, '-S', "127.0.0.1:{$port}", $router],
            $descriptors,
            $pipes,
            base_path(),
        );
        $this->assertIsResource($proc, 'Failed to launch independent HTTP app server instance.');
        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $status = proc_get_status($proc);
        $pid = (int) $status['pid'];

        // Poll the health endpoint until the server is listening and verified against the test DB.
        $deadline = microtime(true) + 15.0;
        $healthy = false;
        $reportedPid = $pid;

        while (microtime(true) < $deadline) {
            $ch = curl_init("http://127.0.0.1:{$port}/__test_health");
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT_MS => 300,
                CURLOPT_TIMEOUT_MS => 1000,
            ]);
            $body = curl_exec($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            if ($code === 200 && is_string($body)) {
                $health = json_decode($body, true);
                if (is_array($health) && ($health['ok'] ?? false) === true) {
                    $this->assertSame('goldshopmanagementsystem_test', $health['db']);
                    $reportedPid = (int) $health['pid'];
                    $healthy = true;
                    break;
                }
            }

            usleep(50_000);
        }

        if (! $healthy) {
            $err = stream_get_contents($pipes[2]);
            proc_terminate($proc);
            proc_close($proc);
            $this->fail("HTTP server instance on port {$port} failed to become healthy. STDERR: {$err}");
        }

        return [
            'proc' => $proc,
            'pipes' => $pipes,
            'port' => $port,
            'pid' => $reportedPid,
        ];
    }

    /**
     * @param  array{proc: resource, pipes: array<int, resource>, port: int, pid: int}  $server
     */
    private function stopHttpServerInstance(array $server): void
    {
        $status = proc_get_status($server['proc']);
        if ($status['running']) {
            proc_terminate($server['proc']);
            usleep(100_000);
            $status = proc_get_status($server['proc']);
            if ($status['running'] && PHP_OS_FAMILY === 'Windows') {
                @exec('taskkill /F /PID '.(int) $server['pid'].' 2>NUL');
            }
        }

        if (is_resource($server['pipes'][1])) {
            fclose($server['pipes'][1]);
        }
        if (is_resource($server['pipes'][2])) {
            fclose($server['pipes'][2]);
        }
        @proc_close($server['proc']);
    }

    private function findFreeLocalPort(): int
    {
        $socket = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        $this->assertNotFalse($socket, "Unable to allocate free local TCP port: {$errstr}");
        $name = stream_socket_get_name($socket, false);
        fclose($socket);
        $parts = explode(':', (string) $name);

        return (int) end($parts);
    }

    /**
     * Dispatch N real concurrent HTTP POST requests simultaneously using curl_multi.
     *
     * @param  list<array{key: string, instance: int, url: string, payload: array<string, mixed>}>  $requests
     * @return list<array{key: string, instance: int, curl_errno: int, curl_error: string, status: int, replayed: bool, server_pid: int|null, raw_body: string, json: array<string, mixed>|null}>
     */
    private function dispatchConcurrentHttpRequests(array $requests, string $bearerToken, ?int $branchId): array
    {
        $mh = curl_multi_init();
        $handles = [];
        $responseHeaders = [];

        foreach ($requests as $idx => $req) {
            $responseHeaders[$idx] = [];
            $ch = curl_init($req['url']);

            $headers = [
                'Accept: application/json',
                'Content-Type: application/json',
                'Authorization: Bearer '.$bearerToken,
                'Idempotency-Key: '.$req['key'],
            ];
            if ($branchId !== null) {
                $headers[] = 'X-Branch-Id: '.$branchId;
            }

            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => json_encode($req['payload'], JSON_THROW_ON_ERROR),
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 15,
                CURLOPT_TIMEOUT => 45,
                CURLOPT_HEADERFUNCTION => static function ($curl, string $headerLine) use (&$responseHeaders, $idx): int {
                    $len = strlen($headerLine);
                    $parts = explode(':', $headerLine, 2);
                    if (count($parts) === 2) {
                        $responseHeaders[$idx][strtolower(trim($parts[0]))] = trim($parts[1]);
                    }

                    return $len;
                },
            ]);

            curl_multi_add_handle($mh, $ch);
            $handles[$idx] = $ch;
        }

        do {
            $mrc = curl_multi_exec($mh, $active);
            if ($active > 0) {
                curl_multi_select($mh, 0.2);
            }
        } while ($active > 0 && $mrc === CURLM_OK);

        $results = [];
        foreach ($handles as $idx => $ch) {
            $rawBody = (string) curl_multi_getcontent($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $errno = curl_errno($ch);
            $error = curl_error($ch);
            curl_multi_remove_handle($mh, $ch);
            curl_close($ch);

            $hdrs = $responseHeaders[$idx];
            $replayed = ($hdrs['x-idempotency-replayed'] ?? 'false') === 'true';
            $serverPid = isset($hdrs['x-test-server-pid']) ? (int) $hdrs['x-test-server-pid'] : null;

            $decoded = json_decode($rawBody, true);
            $results[] = [
                'key' => $requests[$idx]['key'],
                'instance' => $requests[$idx]['instance'],
                'curl_errno' => $errno,
                'curl_error' => $error,
                'status' => $status,
                'replayed' => $replayed,
                'server_pid' => $serverPid,
                'raw_body' => $rawBody,
                'json' => is_array($decoded) ? $decoded : null,
            ];
        }

        curl_multi_close($mh);

        return $results;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{status: int, replayed: bool, server_pid: int|null, raw_body: string, json: array<string, mixed>|null}
     */
    private function sendSingleHttpSale(
        string $url,
        string $bearerToken,
        string $idempotencyKey,
        array $payload,
        ?int $branchId = null,
    ): array {
        $results = $this->dispatchConcurrentHttpRequests([[
            'key' => $idempotencyKey,
            'instance' => 1,
            'url' => $url,
            'payload' => $payload,
        ]], $bearerToken, $branchId);

        $r = $results[0];
        $this->assertSame(0, $r['curl_errno'], "cURL error: {$r['curl_error']}");

        return [
            'status' => $r['status'],
            'replayed' => $r['replayed'],
            'server_pid' => $r['server_pid'],
            'raw_body' => $r['raw_body'],
            'json' => $r['json'],
        ];
    }
}
