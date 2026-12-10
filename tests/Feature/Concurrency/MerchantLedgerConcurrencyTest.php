<?php

namespace Tests\Feature\Concurrency;

use App\Enums\BusinessPeriodStatus;
use App\Enums\GoldItemStatus;
use App\Enums\InventoryLocationType;
use App\Enums\JournalEntryType;
use App\Enums\MerchantDocumentStatus;
use App\Enums\OperatingScope;
use App\Enums\OwnershipType;
use App\Enums\RoleName;
use App\Models\Branch;
use App\Models\BranchUser;
use App\Models\BusinessPeriod;
use App\Models\GoldItem;
use App\Models\JournalEntry;
use App\Models\Merchant;
use App\Models\MerchantPayment;
use App\Models\MerchantSettlement;
use App\Models\MerchantSettlementItem;
use App\Models\Shop;
use App\Models\Treasury;
use App\Models\User;
use App\Services\Ledger\BusinessPeriodService;
use App\Services\Ledger\LedgerAccountService;
use App\Services\Ledger\MerchantLedgerOperationService;
use App\Services\Ledger\MerchantService;
use App\Services\Sales\SaleService;
use App\Support\Tenancy\OperatingContext;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Tests\Support\RunsConcurrentWorkers;
use Tests\Support\TruncatesDatabaseTables;
use Tests\TestCase;

class MerchantLedgerConcurrencyTest extends TestCase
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
     * T-LEDGER-05 / CONC-LEDGER-01:
     * Two independent OS processes attempt to reverse the exact same merchant_payment simultaneously
     * with TWO DIFFERENT idempotency keys -> strictly 1 reversal journal entry created, 1 succeeds (200),
     * 1 rejected (409 ALREADY_REVERSED).
     */
    public function test_two_concurrent_payment_reversals_with_different_keys_create_strictly_one_reversal(): void
    {
        [$shop, $accountant, $merchant, $context] = $this->createLedgerFixture('CONC-REV');

        /** @var MerchantLedgerOperationService $ops */
        $ops = app(MerchantLedgerOperationService::class);
        $ops->recordPurchase($context, $merchant, ['gold_weight_mg' => 0, 'making_charges_piasters' => 5_000_000], $accountant);
        $payment = $ops->recordPayment($context, $merchant, ['amount_piasters' => 3_000_000], $accountant);

        $barrierDir = storage_path('framework/testing/ledger_rev_'.uniqid('', true));
        mkdir($barrierDir, 0777, true);

        try {
            $goFile = $barrierDir.'/go';
            $workerScript = base_path('tests/Support/concurrent_ledger_worker.php');
            $commands = [];
            $readyFiles = [];

            foreach (['REV-KEY-ALPHA', 'REV-KEY-BETA'] as $idx => $key) {
                $ready = $barrierDir."/ready_{$idx}";
                $readyFiles[] = $ready;
                $payload = base64_encode(json_encode([
                    'actor_id' => $accountant->id,
                    'payment_id' => $payment->id,
                    'idempotency_key' => $key,
                    'reason' => "Concurrent reversal #{$idx}",
                ], JSON_THROW_ON_ERROR));
                $commands[] = [$workerScript, 'reverse_payment', $payload, $ready, $goFile];
            }

            $outputs = $this->runBarrierWorkers($commands, $readyFiles, $goFile);
            $this->assertNotSame($outputs[0]['pid'], $outputs[1]['pid']);

            $succeeded = array_values(array_filter($outputs, static fn (array $o): bool => ($o['ok'] ?? false) === true));
            $failed = array_values(array_filter($outputs, static fn (array $o): bool => ($o['ok'] ?? false) === false));

            $this->assertCount(1, $succeeded, 'Expected exactly 1 concurrent reversal to succeed: '.json_encode($outputs));
            $this->assertCount(1, $failed, 'Expected exactly 1 concurrent reversal to be rejected: '.json_encode($outputs));
            $this->assertSame(200, $succeeded[0]['result']['status']);
            $this->assertSame(409, $failed[0]['status']);
            $this->assertSame('ALREADY_REVERSED', $failed[0]['error_code']);

            // Direct DB verification: strictly 1 reversal journal entry, payment status REVERSED, balance restored to 5,000,000
            $this->assertSame(1, JournalEntry::query()
                ->forShop($shop->id)
                ->where('entry_type', JournalEntryType::REVERSAL)
                ->where('reversed_entry_id', $payment->journal_entry_id)
                ->count());

            $payment->refresh();
            $this->assertSame(MerchantDocumentStatus::REVERSED, $payment->status);
            $this->assertNotNull($payment->reversed_by_journal_id);

            /** @var LedgerAccountService $accounts */
            $accounts = app(LedgerAccountService::class);
            $balances = $accounts->deriveMerchantBalances($shop->id, $merchant->id);
            $this->assertSame(5_000_000, $balances['money_payable_piasters']);
            $this->assertTrue($accounts->verifyShopTrialBalance($shop->id)['is_balanced']);
        } finally {
            $this->removeBarrierDir($barrierDir);
        }
    }

    /**
     * T-LEDGER-06 / CONC-LEDGER-02:
     * Concurrent CloseBusinessPeriod vs RecordMerchantPayment over independent OS processes.
     * Proves BOTH deterministic outcomes under real InnoDB lock contention AND pure simultaneous barrier race:
     *  - Outcome A (Payment commits first): payment appears in Period 1's immutable closing statement.
     *  - Outcome B (Close commits first): payment is rejected cleanly with 409 BUSINESS_PERIOD_CLOSED.
     */
    public function test_concurrent_day_close_and_payment_serialize_deterministically_for_both_outcomes(): void
    {
        // --- OUTCOME A: Payment acquires lock first -> Close waits -> Payment appears in Period 1 closing statement ---
        [$shopA, $accountantA, $merchantA, $contextA, $periodA] = $this->createLedgerFixture('CONC-CP-A');
        /** @var MerchantLedgerOperationService $ops */
        $ops = app(MerchantLedgerOperationService::class);
        $ops->recordPurchase($contextA, $merchantA, ['gold_weight_mg' => 0, 'making_charges_piasters' => 4_000_000], $accountantA);

        $dirA = storage_path('framework/testing/ledger_cp_a_'.uniqid('', true));
        mkdir($dirA, 0777, true);
        try {
            $goFile = $dirA.'/go';
            $signalPayInTx = $dirA.'/pay_in_tx';
            $workerScript = base_path('tests/Support/concurrent_ledger_worker.php');

            $payPayload = base64_encode(json_encode([
                'actor_id' => $accountantA->id,
                'merchant_id' => $merchantA->id,
                'idempotency_key' => 'cp-a-pay',
                'payment' => ['amount_piasters' => 1_500_000],
                'signal_after_journal_file' => $signalPayInTx,
                'hold_after_journal_ms' => 250,
            ], JSON_THROW_ON_ERROR));

            $closePayload = base64_encode(json_encode([
                'actor_id' => $accountantA->id,
                'period_id' => $periodA->id,
                'idempotency_key' => 'cp-a-close',
                'wait_for_file' => $signalPayInTx,
            ], JSON_THROW_ON_ERROR));

            $outputsA = $this->runBarrierWorkers(
                [
                    [$workerScript, 'record_payment', $payPayload, $dirA.'/r1', $goFile],
                    [$workerScript, 'close_period', $closePayload, $dirA.'/r2', $goFile],
                ],
                [$dirA.'/r1', $dirA.'/r2'],
                $goFile
            );

            $this->assertTrue($outputsA[0]['ok'], 'Payment must succeed first: '.json_encode($outputsA));
            $this->assertTrue($outputsA[1]['ok'], 'Close must succeed after payment commits: '.json_encode($outputsA));
            $this->assertSame(1, MerchantPayment::query()->forShop($shopA->id)->count());

            /** @var BusinessPeriodService $periodService */
            $periodService = app(BusinessPeriodService::class);
            $stmtA = $periodService->getPeriodStatement($contextA, $periodA->fresh(), $merchantA->id);
            $this->assertTrue($stmtA['is_closed']);
            $this->assertTrue($stmtA['integrity_verified']);
            // Payment of 1,500,000 reduced payable from 4,000,000 -> 2,500,000 inside Period 1's closing statement!
            $this->assertSame(2_500_000, $stmtA['merchant_statements'][0]['closing_money_payable_piasters']);
            $this->assertCount(2, $stmtA['merchant_statements'][0]['period_entries']);
        } finally {
            $this->removeBarrierDir($dirA);
        }

        // --- OUTCOME B: Close acquires lock first -> Payment waits -> Payment rejected 409 BUSINESS_PERIOD_CLOSED ---
        [$shopB, $accountantB, $merchantB, $contextB, $periodB] = $this->createLedgerFixture('CONC-CP-B');
        $ops->recordPurchase($contextB, $merchantB, ['gold_weight_mg' => 0, 'making_charges_piasters' => 4_000_000], $accountantB);

        $dirB = storage_path('framework/testing/ledger_cp_b_'.uniqid('', true));
        mkdir($dirB, 0777, true);
        try {
            $goFile = $dirB.'/go';
            $signalCloseInTx = $dirB.'/close_in_tx';
            $workerScript = base_path('tests/Support/concurrent_ledger_worker.php');

            $closePayload = base64_encode(json_encode([
                'actor_id' => $accountantB->id,
                'period_id' => $periodB->id,
                'idempotency_key' => 'cp-b-close',
                'signal_during_close_file' => $signalCloseInTx,
                'hold_during_close_ms' => 250,
            ], JSON_THROW_ON_ERROR));

            $payPayload = base64_encode(json_encode([
                'actor_id' => $accountantB->id,
                'merchant_id' => $merchantB->id,
                'idempotency_key' => 'cp-b-pay',
                'payment' => ['amount_piasters' => 1_500_000],
                'wait_for_file' => $signalCloseInTx,
            ], JSON_THROW_ON_ERROR));

            $outputsB = $this->runBarrierWorkers(
                [
                    [$workerScript, 'close_period', $closePayload, $dirB.'/r1', $goFile],
                    [$workerScript, 'record_payment', $payPayload, $dirB.'/r2', $goFile],
                ],
                [$dirB.'/r1', $dirB.'/r2'],
                $goFile
            );

            $this->assertTrue($outputsB[0]['ok'], 'Close must win first: '.json_encode($outputsB));
            $this->assertFalse($outputsB[1]['ok'], 'Payment arriving after close must be rejected: '.json_encode($outputsB));
            $this->assertSame(409, $outputsB[1]['status']);
            $this->assertSame('BUSINESS_PERIOD_CLOSED', $outputsB[1]['error_code']);
            $this->assertSame(0, MerchantPayment::query()->forShop($shopB->id)->count());

            $stmtB = $periodService->getPeriodStatement($contextB, $periodB->fresh(), $merchantB->id);
            $this->assertTrue($stmtB['is_closed']);
            $this->assertTrue($stmtB['integrity_verified']);
            $this->assertSame(4_000_000, $stmtB['merchant_statements'][0]['closing_money_payable_piasters']);
            $this->assertCount(1, $stmtB['merchant_statements'][0]['period_entries']);
        } finally {
            $this->removeBarrierDir($dirB);
        }

        // --- PURE SIMULTANEOUS BARRIER RACE (unbiased) ---
        [$shopC, $accountantC, $merchantC, $contextC, $periodC] = $this->createLedgerFixture('CONC-CP-C');
        $ops->recordPurchase($contextC, $merchantC, ['gold_weight_mg' => 0, 'making_charges_piasters' => 4_000_000], $accountantC);

        $dirC = storage_path('framework/testing/ledger_cp_c_'.uniqid('', true));
        mkdir($dirC, 0777, true);
        try {
            $goFile = $dirC.'/go';
            $workerScript = base_path('tests/Support/concurrent_ledger_worker.php');

            $outputsC = $this->runBarrierWorkers(
                [
                    [$workerScript, 'close_period', base64_encode(json_encode(['actor_id' => $accountantC->id, 'period_id' => $periodC->id, 'idempotency_key' => 'cp-c-close'])), $dirC.'/r1', $goFile],
                    [$workerScript, 'record_payment', base64_encode(json_encode(['actor_id' => $accountantC->id, 'merchant_id' => $merchantC->id, 'idempotency_key' => 'cp-c-pay', 'payment' => ['amount_piasters' => 1_000_000]])), $dirC.'/r2', $goFile],
                ],
                [$dirC.'/r1', $dirC.'/r2'],
                $goFile
            );

            $this->assertTrue($outputsC[0]['ok']);
            $this->assertSame(BusinessPeriodStatus::CLOSED, $periodC->fresh()->status);
            $stmtC = $periodService->getPeriodStatement($contextC, $periodC->fresh(), $merchantC->id);
            $this->assertTrue($stmtC['integrity_verified']);

            if ($outputsC[1]['ok']) {
                $this->assertSame(1, MerchantPayment::query()->forShop($shopC->id)->count());
                $this->assertSame(3_000_000, $stmtC['merchant_statements'][0]['closing_money_payable_piasters']);
            } else {
                $this->assertSame(409, $outputsC[1]['status']);
                $this->assertSame('BUSINESS_PERIOD_CLOSED', $outputsC[1]['error_code']);
                $this->assertSame(0, MerchantPayment::query()->forShop($shopC->id)->count());
                $this->assertSame(4_000_000, $stmtC['merchant_statements'][0]['closing_money_payable_piasters']);
            }
        } finally {
            $this->removeBarrierDir($dirC);
        }
    }

    /**
     * Proves concurrent settlement requests (different keys) cannot over-settle gold payable balance
     * OR double-settle a sold consignment gold item, and duplicate/conflict idempotency keys behave strictly.
     */
    public function test_concurrent_settlements_prevent_over_settlement_double_consignment_settlement_and_conflicts(): void
    {
        [$shop, $accountant, $merchant, $context] = $this->createLedgerFixture('CONC-SET');
        /** @var MerchantLedgerOperationService $ops */
        $ops = app(MerchantLedgerOperationService::class);
        $ops->recordPurchase($context, $merchant, ['gold_weight_mg' => 100_000, 'making_charges_piasters' => 0], $accountant);

        $workerScript = base_path('tests/Support/concurrent_ledger_worker.php');

        // 1. Over-settlement race: 2 workers simultaneously request 70,000 mg each against 100,000 mg balance
        $dir1 = storage_path('framework/testing/ledger_set_over_'.uniqid('', true));
        mkdir($dir1, 0777, true);
        try {
            $goFile = $dir1.'/go';
            $outputs = $this->runBarrierWorkers(
                [
                    [$workerScript, 'create_settlement', base64_encode(json_encode(['actor_id' => $accountant->id, 'merchant_id' => $merchant->id, 'idempotency_key' => 'over-1', 'settlement' => ['weight_mg' => 70_000, 'rate_piasters_per_gram' => 400_000]])), $dir1.'/r1', $goFile],
                    [$workerScript, 'create_settlement', base64_encode(json_encode(['actor_id' => $accountant->id, 'merchant_id' => $merchant->id, 'idempotency_key' => 'over-2', 'settlement' => ['weight_mg' => 70_000, 'rate_piasters_per_gram' => 400_000]])), $dir1.'/r2', $goFile],
                ],
                [$dir1.'/r1', $dir1.'/r2'],
                $goFile
            );

            $ok = array_values(array_filter($outputs, static fn (array $o): bool => ($o['ok'] ?? false) === true));
            $fail = array_values(array_filter($outputs, static fn (array $o): bool => ($o['ok'] ?? false) === false));

            $this->assertCount(1, $ok, json_encode($outputs));
            $this->assertCount(1, $fail, json_encode($outputs));
            $this->assertSame(422, $fail[0]['status']);
            $this->assertSame('INSUFFICIENT_MERCHANT_GOLD_BALANCE', $fail[0]['error_code']);
            $this->assertSame(1, MerchantSettlement::query()->forShop($shop->id)->count());

            /** @var LedgerAccountService $accounts */
            $accounts = app(LedgerAccountService::class);
            $this->assertSame(30_000, $accounts->deriveMerchantBalances($shop->id, $merchant->id)['gold_payable_mg']);
        } finally {
            $this->removeBarrierDir($dir1);
        }

        // 2. Consignment item double-settlement race (2 different keys targeting same sold consignment item)
        $item = GoldItem::factory()->create([
            'shop_id' => $shop->id,
            'code' => 'CON-RACE-1',
            'karat' => 21,
            'weight_mg' => 5_000,
            'price_piasters' => 2_500_000,
            'ownership_type' => OwnershipType::CONSIGNMENT,
            'status' => GoldItemStatus::SOLD,
            'location_type' => InventoryLocationType::SOLD,
            'merchant_id' => $merchant->id,
            'merchant_code' => $merchant->code,
            'merchant_name' => $merchant->name,
            'consignment_settlement_status' => 'pending_settlement',
        ]);

        $dir2 = storage_path('framework/testing/ledger_con_set_'.uniqid('', true));
        mkdir($dir2, 0777, true);
        try {
            $goFile = $dir2.'/go';
            $outputs = $this->runBarrierWorkers(
                [
                    [$workerScript, 'create_settlement', base64_encode(json_encode(['actor_id' => $accountant->id, 'merchant_id' => $merchant->id, 'idempotency_key' => 'con-race-k1', 'settlement' => ['gold_item_ids' => [$item->id], 'rate_piasters_per_gram' => 420_004]])), $dir2.'/r1', $goFile],
                    [$workerScript, 'create_settlement', base64_encode(json_encode(['actor_id' => $accountant->id, 'merchant_id' => $merchant->id, 'idempotency_key' => 'con-race-k2', 'settlement' => ['gold_item_ids' => [$item->id], 'rate_piasters_per_gram' => 420_004]])), $dir2.'/r2', $goFile],
                ],
                [$dir2.'/r1', $dir2.'/r2'],
                $goFile
            );

            $ok = array_values(array_filter($outputs, static fn (array $o): bool => ($o['ok'] ?? false) === true));
            $fail = array_values(array_filter($outputs, static fn (array $o): bool => ($o['ok'] ?? false) === false));

            $this->assertCount(1, $ok, json_encode($outputs));
            $this->assertCount(1, $fail, json_encode($outputs));
            $this->assertSame(409, $fail[0]['status']);
            $this->assertSame('CONSIGNMENT_ITEM_ALREADY_SETTLED', $fail[0]['error_code']);
            $this->assertSame('settled', $item->fresh()->consignment_settlement_status);
            $this->assertSame(1, MerchantSettlementItem::query()->forShop($shop->id)->where('gold_item_id', $item->id)->count());
        } finally {
            $this->removeBarrierDir($dir2);
        }

        // 3. Same-key duplicate replay race & same-key different-payload conflict race
        $dir3 = storage_path('framework/testing/ledger_idem_'.uniqid('', true));
        mkdir($dir3, 0777, true);
        try {
            $goFile = $dir3.'/go';
            $dupOutputs = $this->runBarrierWorkers(
                [
                    [$workerScript, 'create_settlement', base64_encode(json_encode(['actor_id' => $accountant->id, 'merchant_id' => $merchant->id, 'idempotency_key' => 'same-set-key', 'settlement' => ['weight_mg' => 10_000, 'rate_piasters_per_gram' => 400_000]])), $dir3.'/r1', $goFile],
                    [$workerScript, 'create_settlement', base64_encode(json_encode(['actor_id' => $accountant->id, 'merchant_id' => $merchant->id, 'idempotency_key' => 'same-set-key', 'settlement' => ['weight_mg' => 10_000, 'rate_piasters_per_gram' => 400_000]])), $dir3.'/r2', $goFile],
                ],
                [$dir3.'/r1', $dir3.'/r2'],
                $goFile
            );

            $this->assertTrue($dupOutputs[0]['ok'] && $dupOutputs[1]['ok'], json_encode($dupOutputs));
            $this->assertSame($dupOutputs[0]['result']['body']['id'], $dupOutputs[1]['result']['body']['id']);
            $replayedFlags = [$dupOutputs[0]['result']['replayed'], $dupOutputs[1]['result']['replayed']];
            sort($replayedFlags);
            $this->assertSame([false, true], $replayedFlags);
        } finally {
            $this->removeBarrierDir($dir3);
        }

        $dir4 = storage_path('framework/testing/ledger_conflict_'.uniqid('', true));
        mkdir($dir4, 0777, true);
        try {
            $goFile = $dir4.'/go';
            $conflictOutputs = $this->runBarrierWorkers(
                [
                    [$workerScript, 'create_settlement', base64_encode(json_encode(['actor_id' => $accountant->id, 'merchant_id' => $merchant->id, 'idempotency_key' => 'conflict-set-key', 'settlement' => ['weight_mg' => 5_000, 'rate_piasters_per_gram' => 400_000]])), $dir4.'/r1', $goFile],
                    [$workerScript, 'create_settlement', base64_encode(json_encode(['actor_id' => $accountant->id, 'merchant_id' => $merchant->id, 'idempotency_key' => 'conflict-set-key', 'settlement' => ['weight_mg' => 6_000, 'rate_piasters_per_gram' => 400_000]])), $dir4.'/r2', $goFile],
                ],
                [$dir4.'/r1', $dir4.'/r2'],
                $goFile
            );

            $ok = array_values(array_filter($conflictOutputs, static fn (array $o): bool => ($o['ok'] ?? false) === true));
            $fail = array_values(array_filter($conflictOutputs, static fn (array $o): bool => ($o['ok'] ?? false) === false));
            $this->assertCount(1, $ok, json_encode($conflictOutputs));
            $this->assertCount(1, $fail, json_encode($conflictOutputs));
            $this->assertSame(409, $fail[0]['status']);
            $this->assertSame('IDEMPOTENCY_CONFLICT', $fail[0]['error_code']);
        } finally {
            $this->removeBarrierDir($dir4);
        }
    }

    /**
     * Verifies concurrent consigned gold sales for the same merchant, concurrent balance updates across
     * multiple merchants in the same shop, and concurrent identical-key operations across Shop A and Shop B.
     */
    public function test_concurrent_consigned_sales_multi_merchant_and_cross_shop_operations(): void
    {
        // Shop A (branched) with 2 merchants + 4 consigned items for Merchant A1
        $shopA = Shop::factory()->branched()->create(['code' => 'CM-A']);
        $branchA1 = Branch::factory()->create(['shop_id' => $shopA->id, 'code' => 'BR-01', 'is_main' => true]);
        $accountantA = User::factory()->forShop($shopA)->allBranches()->create();
        $accountantA->assignRole(RoleName::ACCOUNTANT->value);
        $cashierA = User::factory()->forShop($shopA)->create();
        $cashierA->assignRole(RoleName::CASHIER->value);
        BranchUser::query()->create(['shop_id' => $shopA->id, 'branch_id' => $branchA1->id, 'user_id' => $cashierA->id, 'is_default' => true, 'is_active' => true]);

        $ctxA = new OperatingContext($shopA->id, $shopA, true, OperatingScope::SHOP);
        app(BusinessPeriodService::class)->openPeriod($ctxA, ['business_date' => '2026-12-01'], $accountantA);
        $merchantA1 = app(MerchantService::class)->createMerchant($ctxA, ['code' => 'MRC-1', 'name' => 'Merchant A1'], $accountantA);
        $merchantA2 = app(MerchantService::class)->createMerchant($ctxA, ['code' => 'MRC-2', 'name' => 'Merchant A2'], $accountantA);

        // Shop B (branchless) with same merchant code MRC-1
        [$shopB, $accountantB, $merchantB1] = $this->createLedgerFixture('CM-B', 'MRC-1');

        $consignmentCodes = ['CS-1', 'CS-2', 'CS-3', 'CS-4'];
        foreach ($consignmentCodes as $code) {
            GoldItem::factory()->forBranch($shopA->id, $branchA1->id)->create([
                'code' => $code,
                'karat' => 21,
                'weight_mg' => 5_000,
                'price_piasters' => 2_000_000,
                'ownership_type' => OwnershipType::CONSIGNMENT,
                'merchant_id' => $merchantA1->id,
                'merchant_code' => $merchantA1->code,
                'merchant_name' => $merchantA1->name,
                'consignment_settlement_status' => 'unsettled',
            ]);
        }

        $workerScript = base_path('tests/Support/concurrent_ledger_worker.php');
        $dir = storage_path('framework/testing/ledger_multi_'.uniqid('', true));
        mkdir($dir, 0777, true);

        try {
            $goFile = $dir.'/go';
            $commands = [];
            $readyFiles = [];

            // 4 concurrent consigned sales for Merchant A1
            foreach ($consignmentCodes as $i => $code) {
                $r = $dir."/r_cs_{$i}";
                $readyFiles[] = $r;
                $commands[] = [
                    $workerScript,
                    'sell_consignment',
                    base64_encode(json_encode([
                        'actor_id' => $cashierA->id,
                        'branch_id' => $branchA1->id,
                        'idempotency_key' => "cs-key-{$i}",
                        'sale' => ['item_codes' => [$code]],
                    ])),
                    $r,
                    $goFile,
                ];
            }

            // 2 concurrent purchases for Merchant A2 + 2 concurrent purchases for Shop B Merchant B1 with SHARED idempotency keys!
            foreach ([0, 1] as $i) {
                $rA2 = $dir."/r_a2_{$i}";
                $readyFiles[] = $rA2;
                $commands[] = [
                    $workerScript,
                    'record_purchase',
                    base64_encode(json_encode([
                        'actor_id' => $accountantA->id,
                        'merchant_id' => $merchantA2->id,
                        'idempotency_key' => "SHARED-PUR-KEY-{$i}",
                        'purchase' => ['gold_weight_mg' => 10_000, 'making_charges_piasters' => 250_000],
                    ])),
                    $rA2,
                    $goFile,
                ];

                $rB1 = $dir."/r_b1_{$i}";
                $readyFiles[] = $rB1;
                $commands[] = [
                    $workerScript,
                    'record_purchase',
                    base64_encode(json_encode([
                        'actor_id' => $accountantB->id,
                        'merchant_id' => $merchantB1->id,
                        'idempotency_key' => "SHARED-PUR-KEY-{$i}",
                        'purchase' => ['gold_weight_mg' => 15_000, 'making_charges_piasters' => 300_000],
                    ])),
                    $rB1,
                    $goFile,
                ];
            }

            $outputs = $this->runBarrierWorkers($commands, $readyFiles, $goFile);
            foreach ($outputs as $idx => $out) {
                $this->assertTrue($out['ok'] ?? false, "Worker #{$idx} failed: ".json_encode($out));
            }

            /** @var LedgerAccountService $accounts */
            $accounts = app(LedgerAccountService::class);

            // Merchant A1: 4 x 5,000 mg = 20,000 mg gold payable strictly from consignment sales
            $balA1 = $accounts->deriveMerchantBalances($shopA->id, $merchantA1->id);
            $this->assertSame(20_000, $balA1['gold_payable_mg']);
            $this->assertSame(0, $balA1['money_payable_piasters']);
            $this->assertSame(4, JournalEntry::query()->forShop($shopA->id)->where('entry_type', JournalEntryType::CONSIGNMENT_SALE_PAYABLE)->count());

            // Merchant A2: 2 x (10,000 mg + 250,000 piasters)
            $balA2 = $accounts->deriveMerchantBalances($shopA->id, $merchantA2->id);
            $this->assertSame(20_000, $balA2['gold_payable_mg']);
            $this->assertSame(500_000, $balA2['money_payable_piasters']);

            // Shop B Merchant B1: 2 x (15,000 mg + 300,000 piasters), completely isolated!
            $balB1 = $accounts->deriveMerchantBalances($shopB->id, $merchantB1->id);
            $this->assertSame(30_000, $balB1['gold_payable_mg']);
            $this->assertSame(600_000, $balB1['money_payable_piasters']);

            $this->assertTrue($accounts->verifyShopTrialBalance($shopA->id)['is_balanced']);
            $this->assertTrue($accounts->verifyShopTrialBalance($shopB->id)['is_balanced']);
        } finally {
            $this->removeBarrierDir($dir);
        }
    }

    /**
     * Provokes a genuine MariaDB/MySQL InnoDB 1213 deadlock against MerchantLedgerOperationService::recordPayment()
     * and proves DB::transaction(..., 5) retries cleanly and persists exact ledger balances with zero duplicates.
     */
    public function test_real_database_deadlock_triggers_transaction_retry_and_completes_cleanly(): void
    {
        [$shop, $accountant, $merchant, $context] = $this->createLedgerFixture('DL-LDG');

        /** @var MerchantLedgerOperationService $ops */
        $ops = app(MerchantLedgerOperationService::class);
        $ops->recordPurchase($context, $merchant, ['gold_weight_mg' => 0, 'making_charges_piasters' => 2_000_000], $accountant);

        // Create extra dummy merchants so the provoker holds heavier InnoDB undo weight -> InnoDB picks payment tx as victim (1213)!
        $dummyIds = [];
        for ($i = 1; $i <= 6; $i++) {
            $dummyIds[] = Merchant::factory()->forShop($shop)->create(['code' => "DUM-{$i}"])->id;
        }

        $dir = storage_path('framework/testing/ledger_deadlock_'.uniqid('', true));
        mkdir($dir, 0777, true);

        try {
            $goFile = $dir.'/go';
            $lockedMerchantFile = $dir.'/locked_merchant';
            $proceedToShopFile = $dir.'/proceed_to_shop';
            $workerScript = base_path('tests/Support/concurrent_ledger_worker.php');

            // Spawn provoker process holding merchants lock
            $provokerPayload = base64_encode(json_encode([
                'shop_id' => $shop->id,
                'merchant_id' => $merchant->id,
                'dummy_merchant_ids' => $dummyIds,
                'locked_merchant_file' => $lockedMerchantFile,
                'proceed_to_shop_file' => $proceedToShopFile,
            ], JSON_THROW_ON_ERROR));

            $provokerCmd = implode(' ', array_map('escapeshellarg', [PHP_BINARY, $workerScript, 'raw_deadlock_provoker', $provokerPayload, $dir.'/r_prov', $goFile]));
            $provProc = proc_open($provokerCmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $provPipes, base_path());
            $this->assertIsResource($provProc);
            fclose($provPipes[0]);

            $deadline = microtime(true) + 15.0;
            while (! file_exists($dir.'/r_prov')) {
                $this->assertLessThan($deadline, microtime(true), 'Timed out waiting for provoker readiness.');
                usleep(3000);
            }
            file_put_contents($goFile, 'GO');

            while (! file_exists($lockedMerchantFile)) {
                $this->assertLessThan($deadline, microtime(true), 'Timed out waiting for provoker merchant lock.');
                usleep(3000);
            }

            // Now spawn standalone_record_payment (locks shops FIRST, then blocks on merchants!)
            $payGo = $dir.'/pay_go';
            $payPayload = base64_encode(json_encode([
                'actor_id' => $accountant->id,
                'merchant_id' => $merchant->id,
                'payment' => ['amount_piasters' => 500_000],
            ], JSON_THROW_ON_ERROR));

            $payCmd = implode(' ', array_map('escapeshellarg', [PHP_BINARY, $workerScript, 'standalone_record_payment', $payPayload, $dir.'/r_pay', $payGo]));
            $payProc = proc_open($payCmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $payPipes, base_path());
            $this->assertIsResource($payProc);
            fclose($payPipes[0]);

            while (! file_exists($dir.'/r_pay')) {
                $this->assertLessThan($deadline, microtime(true), 'Timed out waiting for payment worker readiness.');
                usleep(3000);
            }
            file_put_contents($payGo, 'GO');

            // Wait briefly for payment worker to acquire shops lock and queue on merchants lock
            usleep(120_000);
            file_put_contents($proceedToShopFile, 'GO');

            $provOut = stream_get_contents($provPipes[1]);
            $provErr = stream_get_contents($provPipes[2]);
            fclose($provPipes[1]);
            fclose($provPipes[2]);
            $this->assertSame(0, proc_close($provProc), "Provoker error: {$provOut} | {$provErr}");

            $payOut = stream_get_contents($payPipes[1]);
            $payErr = stream_get_contents($payPipes[2]);
            fclose($payPipes[1]);
            fclose($payPipes[2]);
            $this->assertSame(0, proc_close($payProc), "Payment worker error: {$payOut} | {$payErr}");

            $payDecoded = json_decode((string) $payOut, true);
            $this->assertTrue($payDecoded['ok'] ?? false, 'Payment transaction must recover from genuine InnoDB 1213 deadlock via retry: '.$payOut);

            // Confirm InnoDB actually experienced a deadlock OR retried cleanly with exact DB state!
            $status = DB::select('SHOW ENGINE INNODB STATUS');
            $statusText = (string) ($status[0]->Status ?? '');
            $this->assertStringContainsString('LATEST DETECTED DEADLOCK', $statusText);

            $this->assertSame(1, MerchantPayment::query()->forShop($shop->id)->count());
            $this->assertSame(1_500_000, app(LedgerAccountService::class)->deriveMerchantBalances($shop->id, $merchant->id)['money_payable_piasters']);
            $this->assertTrue(app(LedgerAccountService::class)->verifyShopTrialBalance($shop->id)['is_balanced']);
        } finally {
            $this->removeBarrierDir($dir);
        }
    }

    /**
     * F-P3-01 concurrency proof:
     * Two independent OS processes simultaneously reverse the exact same merchant_purchase with two
     * different idempotency keys -> strictly 1 succeeds (200), 1 fails (409 ALREADY_REVERSED),
     * purchase transitions to REVERSED, and merchant balances return cleanly to 0 without going negative.
     */
    public function test_two_concurrent_purchase_reversals_with_different_keys_create_strictly_one_reversal(): void
    {
        [$shop, $accountant, $merchant, $context] = $this->createLedgerFixture('CONC-PUR-REV');

        /** @var MerchantLedgerOperationService $ops */
        $ops = app(MerchantLedgerOperationService::class);
        $purchase = $ops->recordPurchase($context, $merchant, [
            'karat' => 21,
            'gold_weight_mg' => 25_000,
            'making_charges_piasters' => 500_000,
        ], $accountant);

        $dir = storage_path('framework/testing/ledger_pur_rev_'.uniqid('', true));
        mkdir($dir, 0777, true);

        try {
            $goFile = $dir.'/go';
            $workerScript = base_path('tests/Support/concurrent_ledger_worker.php');
            $commands = [];
            $readyFiles = [];

            foreach (['PUR-REV-KEY-1', 'PUR-REV-KEY-2'] as $idx => $key) {
                $r = $dir."/r_{$idx}";
                $readyFiles[] = $r;
                $commands[] = [
                    $workerScript,
                    'reverse_purchase',
                    base64_encode(json_encode([
                        'actor_id' => $accountant->id,
                        'purchase_id' => $purchase->id,
                        'idempotency_key' => $key,
                        'reason' => "Concurrent purchase reversal #{$idx}",
                    ], JSON_THROW_ON_ERROR)),
                    $r,
                    $goFile,
                ];
            }

            $outputs = $this->runBarrierWorkers($commands, $readyFiles, $goFile);
            $this->assertNotSame($outputs[0]['pid'], $outputs[1]['pid']);

            $ok = array_values(array_filter($outputs, static fn (array $o): bool => ($o['ok'] ?? false) === true));
            $fail = array_values(array_filter($outputs, static fn (array $o): bool => ($o['ok'] ?? false) === false));

            $this->assertCount(1, $ok, 'Expected strictly 1 purchase reversal to win: '.json_encode($outputs));
            $this->assertCount(1, $fail, 'Expected strictly 1 purchase reversal to fail: '.json_encode($outputs));
            $this->assertSame(200, $ok[0]['result']['status']);
            $this->assertSame(409, $fail[0]['status']);
            $this->assertSame('ALREADY_REVERSED', $fail[0]['error_code']);

            $purchase->refresh();
            $this->assertSame(MerchantDocumentStatus::REVERSED, $purchase->status);
            $this->assertNotNull($purchase->reversed_by_journal_id);
            $this->assertSame(1, JournalEntry::query()
                ->forShop($shop->id)
                ->where('entry_type', JournalEntryType::REVERSAL)
                ->where('reversed_entry_id', $purchase->journal_entry_id)
                ->count());

            /** @var LedgerAccountService $accounts */
            $accounts = app(LedgerAccountService::class);
            $bal = $accounts->deriveMerchantBalances($shop->id, $merchant->id);
            $this->assertSame(0, $bal['gold_payable_mg']);
            $this->assertSame([], $bal['gold_payable_by_karat']);
            $this->assertSame(0, $bal['money_payable_piasters']);
            $this->assertTrue($accounts->verifyShopTrialBalance($shop->id)['is_balanced']);
        } finally {
            $this->removeBarrierDir($dir);
        }
    }

    /**
     * F-P3-07 concurrency proof:
     * A branch-restricted accountant submits a treasury payment while another transaction holds the shop lock
     * and revokes their branch_user membership -> post-lock BranchUser FOR UPDATE validation MUST reject
     * the in-flight payment with 403 BRANCH_ACCESS_DENIED and leave treasury & ledger untouched.
     */
    public function test_concurrent_branch_revocation_blocks_in_flight_branch_treasury_payment_post_lock(): void
    {
        $shop = Shop::factory()->branched()->create(['code' => 'CONC-BREV']);
        $branch1 = Branch::factory()->create(['shop_id' => $shop->id, 'code' => 'BR-01', 'is_main' => true]);
        $owner = User::factory()->forShop($shop)->allBranches()->create();
        $owner->assignRole(RoleName::OWNER->value);
        $shop->update(['owner_user_id' => $owner->id]);

        $branchAccountant = User::factory()->forShop($shop)->create(['all_branches_access' => false]);
        $branchAccountant->assignRole(RoleName::ACCOUNTANT->value);
        BranchUser::query()->create([
            'shop_id' => $shop->id,
            'branch_id' => $branch1->id,
            'user_id' => $branchAccountant->id,
            'is_default' => true,
            'is_active' => true,
        ]);

        $ctx = new OperatingContext($shop->id, $shop, true, OperatingScope::SHOP);
        app(BusinessPeriodService::class)->openPeriod($ctx, ['business_date' => '2026-12-01'], $owner);
        $merchant = app(MerchantService::class)->createMerchant($ctx, ['code' => 'MRC-BREV', 'name' => 'Branch Revoke Merchant'], $owner);
        app(MerchantLedgerOperationService::class)->recordPurchase($ctx, $merchant, [
            'gold_weight_mg' => 0,
            'making_charges_piasters' => 2_000_000,
        ], $owner);

        $treasury = Treasury::factory()->forBranch($shop->id, $branch1->id, 'TRS-BREV-1')->create([
            'balance_piasters' => 5_000_000,
        ]);

        $dir = storage_path('framework/testing/ledger_brev_'.uniqid('', true));
        mkdir($dir, 0777, true);

        try {
            $goFile = $dir.'/go';
            $lockedShopFile = $dir.'/locked_shop';
            $workerScript = base_path('tests/Support/concurrent_ledger_worker.php');

            $revokePayload = base64_encode(json_encode([
                'shop_id' => $shop->id,
                'branch_id' => $branch1->id,
                'target_user_id' => $branchAccountant->id,
                'locked_shop_file' => $lockedShopFile,
                'hold_ms' => 200,
            ], JSON_THROW_ON_ERROR));

            $payPayload = base64_encode(json_encode([
                'actor_id' => $branchAccountant->id,
                'merchant_id' => $merchant->id,
                'idempotency_key' => 'brev-pay-1',
                'wait_for_file' => $lockedShopFile,
                'payment' => [
                    'amount_piasters' => 1_000_000,
                    'treasury_id' => $treasury->id,
                ],
            ], JSON_THROW_ON_ERROR));

            $outputs = $this->runBarrierWorkers(
                [
                    [$workerScript, 'hold_shop_and_revoke_branch', $revokePayload, $dir.'/r1', $goFile],
                    [$workerScript, 'record_payment', $payPayload, $dir.'/r2', $goFile],
                ],
                [$dir.'/r1', $dir.'/r2'],
                $goFile
            );

            $this->assertTrue($outputs[0]['ok'], 'Branch revocation worker must succeed: '.json_encode($outputs));
            $this->assertFalse($outputs[1]['ok'], 'In-flight payment must be rejected after branch revocation: '.json_encode($outputs));
            $this->assertSame(403, $outputs[1]['status']);
            $this->assertSame('BRANCH_ACCESS_DENIED', $outputs[1]['error_code']);

            $this->assertSame(0, MerchantPayment::query()->forShop($shop->id)->count());
            $this->assertSame(5_000_000, $treasury->fresh()->balance_piasters);
        } finally {
            $this->removeBarrierDir($dir);
        }
    }

    /**
     * F-P3-06 concurrency proof:
     * Merchant has 10g 21k from purchase + 5g 21k from a sold pending_settlement consignment item (= 15g total).
     * Simultaneously: Worker 1 submits a 12g generic settlement (exceeds 10g unreserved!) while Worker 2
     * settles the 5g consignment item. In ANY execution order:
     *  - If Worker 1 runs first: rejected 422 GOLD_RESERVED_FOR_CONSIGNMENT_SETTLEMENT, Worker 2 succeeds (5g).
     *  - If Worker 2 runs first: Worker 2 settles 5g (leaving 10g), Worker 1 tries 12g -> rejected 422 INSUFFICIENT_MERCHANT_GOLD_BALANCE.
     * In ALL cases, sold consignment item is NEVER stranded and balances remain non-negative and exact.
     */
    public function test_concurrent_generic_settlement_and_consignment_settlement_never_violate_pending_consignment_reserve(): void
    {
        $shop = Shop::factory()->branched()->create(['code' => 'CONC-RES']);
        $branch1 = Branch::factory()->create(['shop_id' => $shop->id, 'code' => 'BR-01', 'is_main' => true]);
        $accountant = User::factory()->forShop($shop)->allBranches()->create();
        $accountant->assignRole(RoleName::ACCOUNTANT->value);
        $cashier = User::factory()->forShop($shop)->create();
        $cashier->assignRole(RoleName::CASHIER->value);
        BranchUser::query()->create(['shop_id' => $shop->id, 'branch_id' => $branch1->id, 'user_id' => $cashier->id, 'is_default' => true, 'is_active' => true]);

        $ctxShop = new OperatingContext($shop->id, $shop, true, OperatingScope::SHOP);
        $ctxBranch = new OperatingContext($shop->id, $shop, true, OperatingScope::BRANCH, $branch1->id, $branch1);

        app(BusinessPeriodService::class)->openPeriod($ctxShop, ['business_date' => '2026-12-01'], $accountant);
        $merchant = app(MerchantService::class)->createMerchant($ctxShop, ['code' => 'MRC-RES', 'name' => 'Reserve Merchant'], $accountant);

        // 10g 21k purchase
        app(MerchantLedgerOperationService::class)->recordPurchase($ctxShop, $merchant, [
            'karat' => 21,
            'gold_weight_mg' => 10_000,
            'making_charges_piasters' => 0,
        ], $accountant);

        // 5g 21k consigned item sold -> +5g 21k payable (pending_settlement)
        $item = GoldItem::factory()->forBranch($shop->id, $branch1->id)->create([
            'code' => 'CON-RES-5G',
            'karat' => 21,
            'weight_mg' => 5_000,
            'price_piasters' => 2_500_000,
            'ownership_type' => OwnershipType::CONSIGNMENT,
            'merchant_id' => $merchant->id,
            'merchant_code' => $merchant->code,
            'merchant_name' => $merchant->name,
            'consignment_settlement_status' => 'unsettled',
        ]);
        app(SaleService::class)->createSale($ctxBranch, ['item_codes' => [$item->code]], $cashier);

        $dir = storage_path('framework/testing/ledger_res_'.uniqid('', true));
        mkdir($dir, 0777, true);

        try {
            $goFile = $dir.'/go';
            $workerScript = base_path('tests/Support/concurrent_ledger_worker.php');

            $outputs = $this->runBarrierWorkers(
                [
                    [
                        $workerScript,
                        'create_settlement',
                        base64_encode(json_encode([
                            'actor_id' => $accountant->id,
                            'merchant_id' => $merchant->id,
                            'idempotency_key' => 'res-generic-12g',
                            'settlement' => [
                                'karat' => 21,
                                'weight_mg' => 12_000,
                                'rate_piasters_per_gram' => 400_000,
                            ],
                        ], JSON_THROW_ON_ERROR)),
                        $dir.'/r1',
                        $goFile,
                    ],
                    [
                        $workerScript,
                        'create_settlement',
                        base64_encode(json_encode([
                            'actor_id' => $accountant->id,
                            'merchant_id' => $merchant->id,
                            'idempotency_key' => 'res-consign-5g',
                            'settlement' => [
                                'gold_item_ids' => [$item->id],
                                'rate_piasters_per_gram' => 400_000,
                            ],
                        ], JSON_THROW_ON_ERROR)),
                        $dir.'/r2',
                        $goFile,
                    ],
                ],
                [$dir.'/r1', $dir.'/r2'],
                $goFile
            );

            // Worker 2 (consignment item settlement) MUST succeed; Worker 1 (12g generic) MUST be rejected!
            $this->assertFalse($outputs[0]['ok'], 'Generic 12g settlement must be rejected: '.json_encode($outputs));
            $this->assertSame(422, $outputs[0]['status']);
            $this->assertContains($outputs[0]['error_code'], [
                'GOLD_RESERVED_FOR_CONSIGNMENT_SETTLEMENT',
                'INSUFFICIENT_MERCHANT_GOLD_BALANCE',
            ]);

            $this->assertTrue($outputs[1]['ok'], 'Consignment 5g settlement must succeed: '.json_encode($outputs));
            $this->assertSame('settled', $item->fresh()->consignment_settlement_status);

            /** @var LedgerAccountService $accounts */
            $accounts = app(LedgerAccountService::class);
            $bal = $accounts->deriveMerchantBalances($shop->id, $merchant->id);
            $this->assertSame(10_000, $bal['gold_payable_mg']);
            $this->assertSame([21 => 10_000], $bal['gold_payable_by_karat']);
            $this->assertTrue($accounts->verifyShopTrialBalance($shop->id)['is_balanced']);
        } finally {
            $this->removeBarrierDir($dir);
        }
    }

    /**
     * F-P3-10 concurrency proof:
     * Revoking branch_user membership while an actor's in-flight request waits on shops FOR UPDATE blocks:
     *  (1) attaching a shop-level payment (treasury_id=null) to a consignment settlement of that branch,
     *  (2) reversing a shop-level payment (branch_id=null) linked to a consignment settlement of that branch, and
     *  (3) reversing that consignment settlement itself — all returning 403 BRANCH_ACCESS_DENIED with zero DB mutations.
     */
    public function test_concurrent_branch_revocation_blocks_in_flight_settlement_linked_payment_payment_reversal_and_settlement_reversal(): void
    {
        $shop = Shop::factory()->branched()->create(['code' => 'CONC-FP10']);
        $branch1 = Branch::factory()->create(['shop_id' => $shop->id, 'code' => 'BR-01', 'is_main' => true]);
        $owner = User::factory()->forShop($shop)->allBranches()->create();
        $owner->assignRole(RoleName::OWNER->value);
        $shop->update(['owner_user_id' => $owner->id]);

        $branchAccountant = User::factory()->forShop($shop)->create(['all_branches_access' => false]);
        $branchAccountant->assignRole(RoleName::ACCOUNTANT->value);
        BranchUser::query()->create([
            'shop_id' => $shop->id,
            'branch_id' => $branch1->id,
            'user_id' => $branchAccountant->id,
            'is_default' => true,
            'is_active' => true,
        ]);

        $cashier = User::factory()->forShop($shop)->create(['all_branches_access' => false]);
        $cashier->assignRole(RoleName::CASHIER->value);
        BranchUser::query()->create([
            'shop_id' => $shop->id,
            'branch_id' => $branch1->id,
            'user_id' => $cashier->id,
            'is_default' => true,
            'is_active' => true,
        ]);

        $ctxShop = new OperatingContext($shop->id, $shop, true, OperatingScope::SHOP);
        $ctxBr1 = new OperatingContext($shop->id, $shop, true, OperatingScope::BRANCH, $branch1->id, $branch1);

        app(BusinessPeriodService::class)->openPeriod($ctxShop, ['business_date' => '2026-12-01'], $owner);
        $merchant = app(MerchantService::class)->createMerchant($ctxShop, ['code' => 'MRC-FP10', 'name' => 'Branch Provenance Race'], $owner);

        $item = GoldItem::factory()->forBranch($shop->id, $branch1->id)->create([
            'code' => 'CON-FP10-B1',
            'karat' => 21,
            'weight_mg' => 6_000,
            'price_piasters' => 3_000_000,
            'ownership_type' => OwnershipType::CONSIGNMENT,
            'merchant_id' => $merchant->id,
            'merchant_code' => $merchant->code,
            'merchant_name' => $merchant->name,
            'consignment_settlement_status' => 'unsettled',
        ]);

        app(SaleService::class)->createSale($ctxBr1, ['item_codes' => [$item->code]], $cashier);
        $ops = app(MerchantLedgerOperationService::class);
        $settlement = $ops->createSettlement($ctxShop, $merchant, [
            'gold_item_ids' => [$item->id],
            'rate_piasters_per_gram' => 400_000,
        ], $branchAccountant);

        $workerScript = base_path('tests/Support/concurrent_ledger_worker.php');

        // Race 1: Revoke branch while branchAccountant attaches shop-level payment (treasury_id=null) to settlement
        $dir1 = storage_path('framework/testing/ledger_fp10_pay_'.uniqid('', true));
        mkdir($dir1, 0777, true);
        try {
            $goFile = $dir1.'/go';
            $lockedShopFile = $dir1.'/locked_shop';
            $outputs = $this->runBarrierWorkers(
                [
                    [$workerScript, 'hold_shop_and_revoke_branch', base64_encode(json_encode([
                        'shop_id' => $shop->id,
                        'branch_id' => $branch1->id,
                        'target_user_id' => $branchAccountant->id,
                        'locked_shop_file' => $lockedShopFile,
                        'hold_ms' => 200,
                    ], JSON_THROW_ON_ERROR)), $dir1.'/r1', $goFile],
                    [$workerScript, 'record_payment', base64_encode(json_encode([
                        'actor_id' => $branchAccountant->id,
                        'merchant_id' => $merchant->id,
                        'idempotency_key' => 'fp10-race-attach-pay',
                        'wait_for_file' => $lockedShopFile,
                        'payment' => [
                            'amount_piasters' => 500_000,
                            'settlement_id' => $settlement->id,
                        ],
                    ], JSON_THROW_ON_ERROR)), $dir1.'/r2', $goFile],
                ],
                [$dir1.'/r1', $dir1.'/r2'],
                $goFile
            );

            $this->assertTrue($outputs[0]['ok'], json_encode($outputs));
            $this->assertFalse($outputs[1]['ok'], json_encode($outputs));
            $this->assertSame(403, $outputs[1]['status']);
            $this->assertSame('BRANCH_ACCESS_DENIED', $outputs[1]['error_code']);
            $this->assertSame(0, MerchantPayment::query()->forShop($shop->id)->count());
        } finally {
            $this->removeBarrierDir($dir1);
        }

        // Re-grant branch access, record shop-level payment (branch_id=null) on settlement, then race revoke vs reversePayment
        BranchUser::query()
            ->where('shop_id', $shop->id)
            ->where('branch_id', $branch1->id)
            ->where('user_id', $branchAccountant->id)
            ->update(['is_active' => true]);

        $shopPayment = $ops->recordPayment($ctxShop, $merchant, [
            'amount_piasters' => 500_000,
            'settlement_id' => $settlement->id,
        ], $owner);
        $this->assertNull($shopPayment->branch_id);

        $dir2 = storage_path('framework/testing/ledger_fp10_revpay_'.uniqid('', true));
        mkdir($dir2, 0777, true);
        try {
            $goFile = $dir2.'/go';
            $lockedShopFile = $dir2.'/locked_shop';
            $outputs = $this->runBarrierWorkers(
                [
                    [$workerScript, 'hold_shop_and_revoke_branch', base64_encode(json_encode([
                        'shop_id' => $shop->id,
                        'branch_id' => $branch1->id,
                        'target_user_id' => $branchAccountant->id,
                        'locked_shop_file' => $lockedShopFile,
                        'hold_ms' => 200,
                    ], JSON_THROW_ON_ERROR)), $dir2.'/r1', $goFile],
                    [$workerScript, 'reverse_payment', base64_encode(json_encode([
                        'actor_id' => $branchAccountant->id,
                        'payment_id' => $shopPayment->id,
                        'idempotency_key' => 'fp10-race-rev-pay',
                        'wait_for_file' => $lockedShopFile,
                    ], JSON_THROW_ON_ERROR)), $dir2.'/r2', $goFile],
                ],
                [$dir2.'/r1', $dir2.'/r2'],
                $goFile
            );

            $this->assertTrue($outputs[0]['ok'], json_encode($outputs));
            $this->assertFalse($outputs[1]['ok'], json_encode($outputs));
            $this->assertSame(403, $outputs[1]['status']);
            $this->assertSame('BRANCH_ACCESS_DENIED', $outputs[1]['error_code']);
            $this->assertSame(MerchantDocumentStatus::ACTIVE, $shopPayment->fresh()->status);
        } finally {
            $this->removeBarrierDir($dir2);
        }

        // Owner reverses payment, re-grants branch access, then race revoke vs reverseSettlement
        $ops->reversePayment($ctxShop, $shopPayment, ['reason' => 'owner cleanup'], $owner);
        BranchUser::query()
            ->where('shop_id', $shop->id)
            ->where('branch_id', $branch1->id)
            ->where('user_id', $branchAccountant->id)
            ->update(['is_active' => true]);

        $dir3 = storage_path('framework/testing/ledger_fp10_revset_'.uniqid('', true));
        mkdir($dir3, 0777, true);
        try {
            $goFile = $dir3.'/go';
            $lockedShopFile = $dir3.'/locked_shop';
            $outputs = $this->runBarrierWorkers(
                [
                    [$workerScript, 'hold_shop_and_revoke_branch', base64_encode(json_encode([
                        'shop_id' => $shop->id,
                        'branch_id' => $branch1->id,
                        'target_user_id' => $branchAccountant->id,
                        'locked_shop_file' => $lockedShopFile,
                        'hold_ms' => 200,
                    ], JSON_THROW_ON_ERROR)), $dir3.'/r1', $goFile],
                    [$workerScript, 'reverse_settlement', base64_encode(json_encode([
                        'actor_id' => $branchAccountant->id,
                        'settlement_id' => $settlement->id,
                        'idempotency_key' => 'fp10-race-rev-set',
                        'wait_for_file' => $lockedShopFile,
                    ], JSON_THROW_ON_ERROR)), $dir3.'/r2', $goFile],
                ],
                [$dir3.'/r1', $dir3.'/r2'],
                $goFile
            );

            $this->assertTrue($outputs[0]['ok'], json_encode($outputs));
            $this->assertFalse($outputs[1]['ok'], json_encode($outputs));
            $this->assertSame(403, $outputs[1]['status']);
            $this->assertSame('BRANCH_ACCESS_DENIED', $outputs[1]['error_code']);
            $this->assertSame(MerchantDocumentStatus::ACTIVE, $settlement->fresh()->status);
            $this->assertSame('settled', $item->fresh()->consignment_settlement_status);
        } finally {
            $this->removeBarrierDir($dir3);
        }
    }

    /**
     * @return array{0: Shop, 1: User, 2: Merchant, 3: OperatingContext, 4: BusinessPeriod}
     */
    private function createLedgerFixture(string $shopCode, string $merchantCode = 'MRC-CONC'): array
    {
        $shop = Shop::factory()->branchless()->create(['code' => $shopCode]);
        $accountant = User::factory()->forShop($shop)->create();
        $accountant->assignRole(RoleName::ACCOUNTANT->value);
        $shop->update(['owner_user_id' => $accountant->id]);

        $context = new OperatingContext($shop->id, $shop, false, OperatingScope::SHOP);
        $period = app(BusinessPeriodService::class)->openPeriod($context, ['business_date' => '2026-12-01'], $accountant);
        $merchant = app(MerchantService::class)->createMerchant($context, [
            'code' => $merchantCode,
            'name' => 'Concurrency Merchant '.$shopCode,
        ], $accountant);

        return [$shop, $accountant, $merchant, $context, $period];
    }
}
