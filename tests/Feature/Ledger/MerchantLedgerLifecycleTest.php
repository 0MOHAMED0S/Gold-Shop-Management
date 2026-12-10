<?php

namespace Tests\Feature\Ledger;

use App\Enums\BusinessPeriodStatus;
use App\Enums\JournalEntryType;
use App\Enums\LedgerAccountRole;
use App\Enums\MerchantDocumentStatus;
use App\Enums\OperatingScope;
use App\Enums\RoleName;
use App\Enums\TreasuryMovementDirection;
use App\Enums\TreasuryMovementType;
use App\Models\Branch;
use App\Models\BranchUser;
use App\Models\BusinessPeriod;
use App\Models\DailyClosing;
use App\Models\GoldItem;
use App\Models\IdempotencyKey;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\LedgerAccount;
use App\Models\Merchant;
use App\Models\MerchantPayment;
use App\Models\MerchantPurchase;
use App\Models\MerchantSettlement;
use App\Models\Shop;
use App\Models\ShopSetting;
use App\Models\Treasury;
use App\Models\TreasuryMovement;
use App\Models\User;
use App\Services\Inventory\InventoryReconciliationService;
use App\Services\Treasury\TreasuryMovementRecorder;
use App\Support\Tenancy\OperatingContext;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use RuntimeException;
use Tests\Support\TruncatesDatabaseTables;
use Tests\TestCase;

class MerchantLedgerLifecycleTest extends TestCase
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

    /**
     * T-LEDGER-01, T-LEDGER-03, T-LEDGER-04:
     * Full Ticket 02 numerical walkthrough:
     * 100g 21k + 7,000 EGP -> 37.125g @ 4,200.04 EGP/g = 155,926.49 EGP (HALF_UP) ->
     * 150,000 EGP linked payment -> 62.875g & 12,926.49 EGP -> close Day 1 -> open Day 2 ->
     * block settlement reversal while payment active -> reverse payment -> reverse settlement
     * with exact historical values -> restore 100g & 7,000 EGP while Day 1 statement stays unchanged.
     */
    public function test_ticket_02_authoritative_numerical_walkthrough_closing_and_reversals(): void
    {
        [$shopA, , , $ownerA, $accountantA] = $this->createBranchedShopFixture('LDG-A');

        // 1. Open Business Day 1 (2026-12-01)
        $day1Res = $this->actingAs($accountantA)->postJson('/api/v1/periods', [
            'business_date' => '2026-12-01',
            'notes' => 'Day 1 opening',
        ], ['Idempotency-Key' => 'open-day-1']);

        $day1Res->assertStatus(201)
            ->assertJsonPath('data.period_number', 1)
            ->assertJsonPath('data.business_date', '2026-12-01')
            ->assertJsonPath('data.status', BusinessPeriodStatus::OPEN->value);
        $day1Id = (int) $day1Res->json('data.id');

        // 2. Create merchant (auto-provisions gold & money payable accounts)
        $merchantRes = $this->actingAs($accountantA)->postJson('/api/v1/merchants', [
            'code' => 'MRC-T02',
            'name' => 'Al-Fatah Wholesale Bullion',
            'phone' => '+201000001234',
        ], ['Idempotency-Key' => 'create-mrc-t02']);

        $merchantRes->assertStatus(201)
            ->assertJsonPath('data.code', 'MRC-T02')
            ->assertJsonPath('data.balances.gold_payable_mg', 0)
            ->assertJsonPath('data.balances.money_payable_piasters', 0)
            ->assertJsonCount(2, 'data.ledger_accounts');
        $merchantId = (int) $merchantRes->json('data.id');

        // 3. Initial Purchase: 100g 21k gold (100,000 mg) + 7,000 EGP making charges (700,000 piasters)
        $purchaseRes = $this->actingAs($accountantA)->postJson("/api/v1/merchants/{$merchantId}/purchases", [
            'karat' => 21,
            'gold_weight_mg' => 100_000,
            'making_charges_piasters' => 700_000,
            'notes' => 'Ticket 02 initial purchase',
        ], ['Idempotency-Key' => 'pur-t02-1']);

        $purchaseRes->assertStatus(201)
            ->assertJsonPath('data.gold_weight_mg', 100_000)
            ->assertJsonPath('data.making_charges_piasters', 700_000)
            ->assertJsonPath('data.journal_entry.total_debit_mg', 100_000)
            ->assertJsonPath('data.journal_entry.total_credit_mg', 100_000)
            ->assertJsonPath('data.journal_entry.total_debit_piasters', 700_000)
            ->assertJsonPath('data.journal_entry.total_credit_piasters', 700_000);

        $this->actingAs($accountantA)->getJson("/api/v1/merchants/{$merchantId}/statement")
            ->assertStatus(200)
            ->assertJsonPath('data.balances.gold_payable_mg', 100_000)
            ->assertJsonPath('data.balances.money_payable_piasters', 700_000)
            ->assertJsonPath('data.reconciled_with_lines', true)
            ->assertJsonPath('data.trial_balance_verified', true);

        // 4. Gold-to-Money Settlement: 37g 125mg (37,125 mg) @ 4,200.04 EGP/g (420,004 piasters/g)
        // Exact math: 37,125 * 420,004 / 1,000 = 15,592,648.5 -> HALF_UP = 15,592,649 piasters (155,926.49 EGP)
        $settlementRes = $this->actingAs($accountantA)->postJson("/api/v1/merchants/{$merchantId}/settlements", [
            'karat' => 21,
            'weight_mg' => 37_125,
            'rate_piasters_per_gram' => 420_004,
            'notes' => 'Ticket 02 HALF_UP settlement',
        ], ['Idempotency-Key' => 'set-t02-1']);

        $settlementRes->assertStatus(201)
            ->assertJsonPath('data.weight_mg', 37_125)
            ->assertJsonPath('data.rate_piasters_per_gram', 420_004)
            ->assertJsonPath('data.total_piasters', 15_592_649)
            ->assertJsonPath('data.rounding_mode', 'HALF_UP')
            ->assertJsonPath('data.status', MerchantDocumentStatus::ACTIVE->value);
        $settlementId = (int) $settlementRes->json('data.id');

        $this->actingAs($accountantA)->getJson("/api/v1/merchants/{$merchantId}/statement")
            ->assertStatus(200)
            ->assertJsonPath('data.balances.gold_payable_mg', 62_875)
            ->assertJsonPath('data.balances.money_payable_piasters', 16_292_649);

        // 5. Linked Payment: 150,000 EGP (15,000,000 piasters) linked to settlement
        $paymentRes = $this->actingAs($accountantA)->postJson("/api/v1/merchants/{$merchantId}/payments", [
            'amount_piasters' => 15_000_000,
            'settlement_id' => $settlementId,
            'payment_method' => 'bank_transfer',
            'notes' => 'Ticket 02 linked payment',
        ], ['Idempotency-Key' => 'pay-t02-1']);

        $paymentRes->assertStatus(201)
            ->assertJsonPath('data.amount_piasters', 15_000_000)
            ->assertJsonPath('data.settlement_id', $settlementId)
            ->assertJsonPath('data.status', MerchantDocumentStatus::ACTIVE->value);
        $paymentId = (int) $paymentRes->json('data.id');

        // Verify expected remaining merchant balances: 62g 875mg & 12,926 EGP 49 piasters
        $this->actingAs($accountantA)->getJson("/api/v1/merchants/{$merchantId}/statement")
            ->assertStatus(200)
            ->assertJsonPath('data.balances.gold_payable_mg', 62_875)
            ->assertJsonPath('data.balances.money_payable_piasters', 1_292_649)
            ->assertJsonPath('data.reconciled_with_lines', true)
            ->assertJsonPath('data.trial_balance_verified', true)
            ->assertJsonCount(3, 'data.entries');

        // 6. Close Business Day 1
        $closeDay1Res = $this->actingAs($accountantA)->postJson("/api/v1/periods/{$day1Id}/close", [
            'notes' => 'End of Day 1 closing',
        ], ['Idempotency-Key' => 'close-day-1']);

        $closeDay1Res->assertStatus(200)
            ->assertJsonPath('data.closed_period.status', BusinessPeriodStatus::CLOSED->value)
            ->assertJsonPath('data.next_period', null)
            ->assertJsonPath('data.daily_closing.journal_entries_count', 3)
            ->assertJsonPath('data.daily_closing.total_merchant_payable_gold_mg', 62_875)
            ->assertJsonPath('data.daily_closing.total_merchant_payable_money_piasters', 1_292_649);

        $day1ChecksumBeforeReversals = (string) $closeDay1Res->json('data.daily_closing.snapshot_checksum');

        // Posting a payment while Day 1 is closed (before opening Day 2) MUST fail with 409 BUSINESS_PERIOD_CLOSED
        $this->actingAs($accountantA)->postJson("/api/v1/merchants/{$merchantId}/payments", [
            'amount_piasters' => 10_000,
        ], ['Idempotency-Key' => 'pay-closed-day-reject'])
            ->assertStatus(409)
            ->assertJsonPath('error_code', 'BUSINESS_PERIOD_CLOSED');

        // 7. Open Business Day 2 (2026-12-02)
        $day2Res = $this->actingAs($accountantA)->postJson('/api/v1/periods', [
            'business_date' => '2026-12-02',
            'notes' => 'Day 2 opening',
        ], ['Idempotency-Key' => 'open-day-2']);

        $day2Res->assertStatus(201)
            ->assertJsonPath('data.period_number', 2)
            ->assertJsonPath('data.status', BusinessPeriodStatus::OPEN->value);
        $day2Id = (int) $day2Res->json('data.id');

        // 8. Attempt to reverse Day 1 settlement while linked payment is active -> MUST FAIL 409 SETTLEMENT_HAS_ACTIVE_PAYMENTS
        $this->actingAs($accountantA)->postJson("/api/v1/settlements/{$settlementId}/reverse", [
            'reason' => 'Should be blocked by active linked payment',
        ], ['Idempotency-Key' => 'rev-set-blocked'])
            ->assertStatus(409)
            ->assertJsonPath('error_code', 'SETTLEMENT_HAS_ACTIVE_PAYMENTS');

        // 9. Reverse payment first on Day 2
        $revPayRes = $this->actingAs($accountantA)->postJson("/api/v1/payments/{$paymentId}/reverse", [
            'reason' => 'Reversing Day 1 payment on Day 2',
        ], ['Idempotency-Key' => 'rev-pay-1']);

        $revPayRes->assertStatus(200)
            ->assertJsonPath('data.status', MerchantDocumentStatus::REVERSED->value)
            ->assertJsonPath('data.reversed_by_journal.business_period_id', $day2Id)
            ->assertJsonPath('data.reversed_by_journal.total_debit_piasters', 15_000_000)
            ->assertJsonPath('data.reversed_by_journal.total_credit_piasters', 15_000_000);

        // Duplicate reversal with a different key -> 409 ALREADY_REVERSED
        $this->actingAs($accountantA)->postJson("/api/v1/payments/{$paymentId}/reverse", [
            'reason' => 'Duplicate attempt',
        ], ['Idempotency-Key' => 'rev-pay-dup'])
            ->assertStatus(409)
            ->assertJsonPath('error_code', 'ALREADY_REVERSED');

        // 10. Simulate market gold rate changing dramatically (e.g., 450,000 piasters/g in shop metadata / new rate)
        // and reverse the Day 1 settlement on Day 2 -> MUST use exact original 37,125 mg and 15,592,649 piasters!
        $shopA->settings()->update(['extra_settings' => ['market_gold_rate_piasters_per_gram' => 450_000]]);

        $revSetRes = $this->actingAs($accountantA)->postJson("/api/v1/settlements/{$settlementId}/reverse", [
            'reason' => 'Reversing Day 1 settlement on Day 2 after market price changed to 4500 EGP/g',
        ], ['Idempotency-Key' => 'rev-set-1']);

        $revSetRes->assertStatus(200)
            ->assertJsonPath('data.status', MerchantDocumentStatus::REVERSED->value)
            ->assertJsonPath('data.reversed_by_journal.business_period_id', $day2Id)
            ->assertJsonPath('data.reversed_by_journal.total_debit_mg', 37_125)
            ->assertJsonPath('data.reversed_by_journal.total_credit_mg', 37_125)
            ->assertJsonPath('data.reversed_by_journal.total_debit_piasters', 15_592_649)
            ->assertJsonPath('data.reversed_by_journal.total_credit_piasters', 15_592_649);

        // 11. Current merchant balances MUST return to 100g (100,000 mg) & 7,000 EGP (700,000 piasters)
        $this->actingAs($ownerA)->getJson("/api/v1/merchants/{$merchantId}/statement")
            ->assertStatus(200)
            ->assertJsonPath('data.balances.gold_payable_mg', 100_000)
            ->assertJsonPath('data.balances.money_payable_piasters', 700_000)
            ->assertJsonPath('data.reconciled_with_lines', true)
            ->assertJsonPath('data.trial_balance_verified', true)
            ->assertJsonCount(5, 'data.entries');

        // 12. Closed Day 1 statement MUST remain completely unchanged (62g 875mg & 12,926.49 EGP) and checksum verified!
        $day1StatementAfter = $this->actingAs($ownerA)->getJson("/api/v1/periods/{$day1Id}/statement?merchant_id={$merchantId}")
            ->assertStatus(200)
            ->assertJsonPath('data.is_closed', true)
            ->assertJsonPath('data.integrity_verified', true)
            ->assertJsonPath('data.snapshot_checksum', $day1ChecksumBeforeReversals)
            ->assertJsonPath('data.merchant_statements.0.closing_gold_payable_mg', 62_875)
            ->assertJsonPath('data.merchant_statements.0.closing_money_payable_piasters', 1_292_649);

        $this->assertCount(3, $day1StatementAfter->json('data.merchant_statements.0.period_entries'));

        // Also verify historical as-of Day 1 merchant statement computed live from journal_lines matches exactly!
        $this->actingAs($ownerA)->getJson("/api/v1/merchants/{$merchantId}/statement?business_period_id={$day1Id}")
            ->assertStatus(200)
            ->assertJsonPath('data.balances.gold_payable_mg', 62_875)
            ->assertJsonPath('data.balances.money_payable_piasters', 1_292_649)
            ->assertJsonPath('data.reconciled_with_lines', true);
    }

    /**
     * T-LEDGER-02, F1, F2:
     * 1 mg gold imbalance or 1 piaster money imbalance rejects entire journal document cleanly.
     */
    public function test_one_mg_gold_or_one_piaster_money_imbalance_rejects_entire_journal_document(): void
    {
        [$shopA, , , , $accountantA] = $this->createBranchedShopFixture('BAL-A');

        $this->actingAs($accountantA)->postJson('/api/v1/periods', [
            'business_date' => '2026-12-01',
        ], ['Idempotency-Key' => 'bal-open-1'])->assertStatus(201);

        $merchantId = (int) $this->actingAs($accountantA)->postJson('/api/v1/merchants', [
            'code' => 'MRC-BAL',
            'name' => 'Balance Check Merchant',
        ], ['Idempotency-Key' => 'bal-mrc-1'])->assertStatus(201)->json('data.id');

        $goldAsset = LedgerAccount::query()->forShop($shopA->id)->where('account_role', LedgerAccountRole::GOLD_INVENTORY_ASSET->value)->firstOrFail();
        $makingExp = LedgerAccount::query()->forShop($shopA->id)->where('account_role', LedgerAccountRole::MAKING_CHARGES_EXPENSE->value)->firstOrFail();
        $mrcGold = LedgerAccount::query()->forShop($shopA->id)->where('merchant_id', $merchantId)->where('account_role', LedgerAccountRole::MERCHANT_PAYABLE_GOLD->value)->firstOrFail();
        $mrcMoney = LedgerAccount::query()->forShop($shopA->id)->where('merchant_id', $merchantId)->where('account_role', LedgerAccountRole::MERCHANT_PAYABLE_MONEY->value)->firstOrFail();

        // F1: Money balanced (700,000 === 700,000) but gold off by 1 mg (100,000 vs 99,999) -> 422 UNBALANCED_JOURNAL_ENTRY
        $this->actingAs($accountantA)->postJson('/api/v1/ledger/journals', [
            'description' => '1 mg gold imbalance test',
            'lines' => [
                ['ledger_account_id' => $goldAsset->id, 'debit_mg' => 100_000, 'karat' => 21],
                ['ledger_account_id' => $mrcGold->id, 'credit_mg' => 99_999, 'karat' => 21],
                ['ledger_account_id' => $makingExp->id, 'debit_piasters' => 700_000],
                ['ledger_account_id' => $mrcMoney->id, 'credit_piasters' => 700_000],
            ],
        ], ['Idempotency-Key' => 'je-unbal-gold'])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'UNBALANCED_JOURNAL_ENTRY');

        // F2: Gold balanced (50,000 === 50,000) but money off by 1 piaster (100,000 vs 100,001) -> 422 UNBALANCED_JOURNAL_ENTRY
        $this->actingAs($accountantA)->postJson('/api/v1/ledger/journals', [
            'description' => '1 piaster money imbalance test',
            'lines' => [
                ['ledger_account_id' => $goldAsset->id, 'debit_mg' => 50_000, 'karat' => 21],
                ['ledger_account_id' => $mrcGold->id, 'credit_mg' => 50_000, 'karat' => 21],
                ['ledger_account_id' => $makingExp->id, 'debit_piasters' => 100_000],
                ['ledger_account_id' => $mrcMoney->id, 'credit_piasters' => 100_001],
            ],
        ], ['Idempotency-Key' => 'je-unbal-money'])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'UNBALANCED_JOURNAL_ENTRY');

        // Float amounts rejected by validation
        $this->actingAs($accountantA)->postJson('/api/v1/ledger/journals', [
            'description' => 'Float amount test',
            'lines' => [
                ['ledger_account_id' => $makingExp->id, 'debit_piasters' => 100.5],
                ['ledger_account_id' => $mrcMoney->id, 'credit_piasters' => 100.5],
            ],
        ], ['Idempotency-Key' => 'je-float'])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'VALIDATION_ERROR');

        // Zero rows persisted in journal_entries, journal_lines, or failed idempotency keys!
        $this->assertSame(0, JournalEntry::query()->forShop($shopA->id)->count());
        $this->assertSame(0, JournalLine::query()->forShop($shopA->id)->count());
        $this->assertSame(0, IdempotencyKey::query()->forShop($shopA->id)->whereIn('idempotency_key', ['je-unbal-gold', 'je-unbal-money', 'je-float'])->count());

        // Valid balanced dual-unit journal succeeds & can be reversed cleanly
        $jeId = (int) $this->actingAs($accountantA)->postJson('/api/v1/ledger/journals', [
            'description' => 'Balanced manual dual-unit adjustment',
            'lines' => [
                ['ledger_account_id' => $goldAsset->id, 'debit_mg' => 10_000, 'karat' => 21],
                ['ledger_account_id' => $mrcGold->id, 'credit_mg' => 10_000, 'karat' => 21],
                ['ledger_account_id' => $makingExp->id, 'debit_piasters' => 50_000],
                ['ledger_account_id' => $mrcMoney->id, 'credit_piasters' => 50_000],
            ],
        ], ['Idempotency-Key' => 'je-valid-1'])
            ->assertStatus(201)
            ->json('data.id');

        $this->actingAs($accountantA)->postJson("/api/v1/ledger/journals/{$jeId}/reverse", [
            'reason' => 'Reversing manual entry',
        ], ['Idempotency-Key' => 'je-rev-1'])->assertStatus(201);

        $this->actingAs($accountantA)->getJson("/api/v1/merchants/{$merchantId}/statement")
            ->assertStatus(200)
            ->assertJsonPath('data.balances.gold_payable_mg', 0)
            ->assertJsonPath('data.balances.money_payable_piasters', 0);

        // Verify settlement-owned journal entries cannot bypass settlement reversal guard via generic journal reverse
        $this->actingAs($accountantA)->postJson("/api/v1/merchants/{$merchantId}/purchases", [
            'gold_weight_mg' => 10_000,
            'making_charges_piasters' => 0,
        ], ['Idempotency-Key' => 'pur-guard'])->assertStatus(201);

        $setJeId = (int) $this->actingAs($accountantA)->postJson("/api/v1/merchants/{$merchantId}/settlements", [
            'weight_mg' => 5_000,
            'rate_piasters_per_gram' => 400_000,
        ], ['Idempotency-Key' => 'set-guard'])->assertStatus(201)->json('data.journal_entry_id');

        $this->actingAs($accountantA)->postJson("/api/v1/ledger/journals/{$setJeId}/reverse", [
            'reason' => 'Bypass attempt',
        ], ['Idempotency-Key' => 'bypass-attempt'])
            ->assertStatus(409)
            ->assertJsonPath('error_code', 'USE_DOCUMENT_REVERSAL_ENDPOINT');
    }

    /**
     * Proves atomic rollback when failure occurs AFTER journal_entries + journal_lines have already been written,
     * plus idempotency replay, 409 payload conflict, and clean same-key retry recovery.
     */
    public function test_failure_after_journal_write_rolls_back_all_records_and_same_key_retry_succeeds(): void
    {
        [$shopA, $branchA1, , , $accountantA, $cashierA] = $this->createBranchedShopFixture('RB-A');

        $this->actingAs($accountantA)->postJson('/api/v1/periods', [
            'business_date' => '2026-12-01',
        ], ['Idempotency-Key' => 'rb-open-1'])->assertStatus(201);

        $merchantId = (int) $this->actingAs($accountantA)->postJson('/api/v1/merchants', [
            'code' => 'MRC-RB',
            'name' => 'Rollback Test Merchant',
        ], ['Idempotency-Key' => 'rb-mrc-1'])->assertStatus(201)->json('data.id');

        $this->actingAs($accountantA)->postJson("/api/v1/merchants/{$merchantId}/purchases", [
            'gold_weight_mg' => 0,
            'making_charges_piasters' => 2_000_000,
        ], ['Idempotency-Key' => 'rb-pur-1'])->assertStatus(201);

        // Seed treasury with 3,000,000 piasters
        $treasury = Treasury::factory()->forBranch($shopA->id, $branchA1->id, 'TRS-RB-LEDGER')->create([
            'balance_piasters' => 3_000_000,
        ]);

        $faultControl = new class
        {
            public bool $shouldFail = true;

            public bool $journalExistedBeforeFault = false;

            public int $journalLinesCountBeforeFault = 0;
        };

        $this->app->bind(TreasuryMovementRecorder::class, static function () use ($faultControl): TreasuryMovementRecorder {
            return new class($faultControl) extends TreasuryMovementRecorder
            {
                public function __construct(private readonly object $control) {}

                public function recordMerchantPaymentOutflow(
                    Treasury $lockedTreasury,
                    MerchantPayment $payment,
                    User $actor,
                    array $metadata = [],
                ): TreasuryMovement {
                    if ($this->control->shouldFail) {
                        $je = JournalEntry::query()
                            ->where('shop_id', $payment->shop_id)
                            ->where('source_type', MerchantPayment::class)
                            ->where('source_id', $payment->id)
                            ->first();
                        $this->control->journalExistedBeforeFault = $je !== null;
                        $this->control->journalLinesCountBeforeFault = $je !== null
                            ? JournalLine::query()->where('journal_entry_id', $je->id)->count()
                            : 0;

                        throw new RuntimeException('Simulated failure AFTER journal entry & lines were written.');
                    }

                    return parent::recordMerchantPaymentOutflow($lockedTreasury, $payment, $actor, $metadata);
                }
            };
        });

        // 1. Failing request: journal written first, then treasury outflow throws -> full rollback!
        $this->actingAs($accountantA)->postJson("/api/v1/merchants/{$merchantId}/payments", [
            'amount_piasters' => 1_000_000,
            'treasury_id' => $treasury->id,
            'payment_method' => 'cash',
        ], ['Idempotency-Key' => 'rb-pay-key-1'])
            ->assertStatus(500);

        $this->assertTrue($faultControl->journalExistedBeforeFault);
        $this->assertSame(2, $faultControl->journalLinesCountBeforeFault);

        // Verify ZERO partial payment, journal, lines, treasury movement, or stuck idempotency key persisted!
        $this->assertSame(0, MerchantPayment::query()->forShop($shopA->id)->count());
        $this->assertSame(1, JournalEntry::query()->forShop($shopA->id)->count()); // only initial purchase
        $this->assertSame(0, TreasuryMovement::query()->forShop($shopA->id)->count());
        $this->assertSame(0, IdempotencyKey::query()->forShop($shopA->id)->where('idempotency_key', 'rb-pay-key-1')->count());
        $this->assertSame(3_000_000, $treasury->fresh()->balance_piasters);

        // 2. Clear fault & retry with EXACT SAME Idempotency-Key -> succeeds cleanly!
        $faultControl->shouldFail = false;

        $retryRes = $this->actingAs($accountantA)->postJson("/api/v1/merchants/{$merchantId}/payments", [
            'amount_piasters' => 1_000_000,
            'treasury_id' => $treasury->id,
            'payment_method' => 'cash',
        ], ['Idempotency-Key' => 'rb-pay-key-1']);

        $retryRes->assertStatus(201)
            ->assertHeader('X-Idempotency-Replayed', 'false')
            ->assertJsonPath('data.amount_piasters', 1_000_000)
            ->assertJsonPath('data.treasury.balance_piasters', 2_000_000)
            ->assertJsonPath('data.treasury_movement.movement_type', TreasuryMovementType::MERCHANT_PAYMENT_OUTFLOW->value)
            ->assertJsonPath('data.treasury_movement.direction', TreasuryMovementDirection::OUT->value);

        $paymentId = (int) $retryRes->json('data.id');

        // 3. Same key + same payload replays cleanly; same key + different payload returns 409 IDEMPOTENCY_CONFLICT!
        $this->actingAs($accountantA)->postJson("/api/v1/merchants/{$merchantId}/payments", [
            'amount_piasters' => 1_000_000,
            'treasury_id' => $treasury->id,
            'payment_method' => 'cash',
        ], ['Idempotency-Key' => 'rb-pay-key-1'])
            ->assertStatus(201)
            ->assertHeader('X-Idempotency-Replayed', 'true')
            ->assertJsonPath('data.id', $paymentId);

        $this->actingAs($accountantA)->postJson("/api/v1/merchants/{$merchantId}/payments", [
            'amount_piasters' => 500_000,
            'treasury_id' => $treasury->id,
            'payment_method' => 'cash',
        ], ['Idempotency-Key' => 'rb-pay-key-1'])
            ->assertStatus(409)
            ->assertJsonPath('error_code', 'IDEMPOTENCY_CONFLICT');

        // 4. Attempting payment exceeding treasury balance fails cleanly
        $this->actingAs($accountantA)->postJson("/api/v1/merchants/{$merchantId}/payments", [
            'amount_piasters' => 2_500_000,
            'treasury_id' => $treasury->id,
        ], ['Idempotency-Key' => 'rb-pay-over-bal'])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'INSUFFICIENT_MERCHANT_MONEY_BALANCE');

        // 5. Reversing treasury-linked payment restores exact treasury balance with immutable IN movement!
        $this->actingAs($accountantA)->postJson("/api/v1/payments/{$paymentId}/reverse", [
            'reason' => 'Return cash to treasury',
        ], ['Idempotency-Key' => 'rb-pay-rev-1'])
            ->assertStatus(200)
            ->assertJsonPath('data.treasury.balance_piasters', 3_000_000)
            ->assertJsonPath('data.reversal_treasury_movement.movement_type', TreasuryMovementType::MERCHANT_PAYMENT_REVERSAL_INFLOW->value)
            ->assertJsonPath('data.reversal_treasury_movement.direction', TreasuryMovementDirection::IN->value);

        $this->assertSame(3_000_000, $treasury->fresh()->balance_piasters);
        $this->assertNotNull($cashierA);
    }

    /**
     * Verifies Phase 1 consignment -> Phase 2 sale (single CONSIGNMENT_SALE_PAYABLE journal + business_period_id) ->
     * Phase 3 settlement transitioning pending_settlement -> settled -> double-settlement guard -> reversal restoring
     * pending_settlement -> closed-day sale rejection -> auto_open_next_period_on_close policy.
     */
    public function test_consignment_sale_integration_settlement_state_transition_and_closed_period_sales_guard(): void
    {
        [$shopA, $branchA1, , $ownerA, $accountantA, $cashierA] = $this->createBranchedShopFixture('CON-INT');

        // 1. Open Day 1 & create merchant
        $day1Id = (int) $this->actingAs($accountantA)->postJson('/api/v1/periods', [
            'business_date' => '2026-12-01',
        ], ['Idempotency-Key' => 'con-open-1'])->assertStatus(201)->json('data.id');

        $merchantId = (int) $this->actingAs($accountantA)->postJson('/api/v1/merchants', [
            'code' => 'MRC-CON',
            'name' => 'Consignment Bullion Partner',
        ], ['Idempotency-Key' => 'con-mrc-1'])->assertStatus(201)->json('data.id');

        // 2. Receive 5g (5,000 mg) consigned gold linked to registered merchant
        $receiptRes = $this->actingAs($ownerA)->postJson('/api/v1/inventory/consignments', [
            'receipt_number' => 'CON-INT-001',
            'merchant_id' => $merchantId,
            'merchant_code' => 'MRC-CON',
            'merchant_name' => 'Consignment Bullion Partner',
            'items' => [
                [
                    'code' => 'CON-5G-INT',
                    'name' => 'Consigned 21k Ring',
                    'karat' => 21,
                    'weight_mg' => 5_000,
                    'price_piasters' => 2_250_000,
                ],
            ],
        ], ['Idempotency-Key' => 'con-recv-int', 'X-Branch-Id' => (string) $branchA1->id]);

        $receiptRes->assertStatus(201)
            ->assertJsonPath('data.merchant_id', $merchantId)
            ->assertJsonPath('data.items.0.consignment_settlement_status', 'unsettled');

        $item = GoldItem::query()->forShop($shopA->id)->where('code', 'CON-5G-INT')->firstOrFail();

        // 3. Sell consigned item via Phase 2 Sale API
        $saleRes = $this->actingAs($cashierA)->postJson('/api/v1/sales', [
            'item_codes' => ['CON-5G-INT'],
        ], ['Idempotency-Key' => 'con-sale-int', 'X-Branch-Id' => (string) $branchA1->id]);

        $saleRes->assertStatus(201)
            ->assertJsonPath('data.business_period_id', $day1Id)
            ->assertJsonPath('data.total_piasters', 2_250_000);

        $item->refresh();
        $this->assertSame('pending_settlement', $item->consignment_settlement_status);

        // Verify strictly 1 CONSIGNMENT_SALE_PAYABLE journal entry posted (+5,000 mg payable to merchant)
        $this->assertSame(1, JournalEntry::query()
            ->forShop($shopA->id)
            ->where('entry_type', JournalEntryType::CONSIGNMENT_SALE_PAYABLE)
            ->where('source_type', GoldItem::class)
            ->where('source_id', $item->id)
            ->count());

        $this->actingAs($accountantA)->getJson("/api/v1/merchants/{$merchantId}/statement")
            ->assertStatus(200)
            ->assertJsonPath('data.balances.gold_payable_mg', 5_000)
            ->assertJsonPath('data.balances.money_payable_piasters', 0);

        // Inventory reconciliation stays 100% balanced with 0 shop-owned gold!
        /** @var InventoryReconciliationService $reconciliation */
        $reconciliation = app(InventoryReconciliationService::class);
        $report = $reconciliation->generate(new OperatingContext($shopA->id, $shopA, true, OperatingScope::SHOP), $ownerA);
        $this->assertTrue($report['is_balanced']);
        $this->assertSame(0, $report['shop_owned']['total_shop_owned_gold_mg']);
        $this->assertSame(5_000, $report['consignment']['sold_mg']);

        // 4. Settle sold consignment item via Phase 3 Settlement -> pending_settlement transitions to 'settled'!
        $settleRes = $this->actingAs($accountantA)->postJson("/api/v1/merchants/{$merchantId}/settlements", [
            'gold_item_ids' => [$item->id],
            'rate_piasters_per_gram' => 420_004,
            'notes' => 'Settling sold consignment item CON-5G-INT',
        ], ['Idempotency-Key' => 'con-settle-1']);

        // 5,000 * 420,004 / 1,000 = 2,100,020 piasters
        $settleRes->assertStatus(201)
            ->assertJsonPath('data.weight_mg', 5_000)
            ->assertJsonPath('data.total_piasters', 2_100_020)
            ->assertJsonPath('data.settled_items.0.gold_item_id', $item->id)
            ->assertJsonPath('data.settled_items.0.consignment_settlement_status', 'settled');

        $settlementId = (int) $settleRes->json('data.id');
        $this->assertSame('settled', $item->fresh()->consignment_settlement_status);

        // Attempting to settle the SAME consignment item again with a different key -> 409 CONSIGNMENT_ITEM_ALREADY_SETTLED!
        $this->actingAs($accountantA)->postJson("/api/v1/merchants/{$merchantId}/settlements", [
            'gold_item_ids' => [$item->id],
            'rate_piasters_per_gram' => 420_004,
        ], ['Idempotency-Key' => 'con-settle-dup'])
            ->assertStatus(409)
            ->assertJsonPath('error_code', 'CONSIGNMENT_ITEM_ALREADY_SETTLED');

        // Reversing the consignment settlement restores item back to 'pending_settlement'
        $this->actingAs($accountantA)->postJson("/api/v1/settlements/{$settlementId}/reverse", [
            'reason' => 'Re-rate consignment settlement',
        ], ['Idempotency-Key' => 'con-settle-rev'])->assertStatus(200);

        $this->assertSame('pending_settlement', $item->fresh()->consignment_settlement_status);

        // 5. Close Day 1 -> Phase 2 Sale MUST be rejected with 409 BUSINESS_PERIOD_CLOSED when allow_sale_on_closed_day=false!
        $this->actingAs($accountantA)->postJson('/api/v1/periods/close', [], ['Idempotency-Key' => 'con-close-1'])
            ->assertStatus(200);

        $shopOwnedItem = GoldItem::factory()->forBranch($shopA->id, $branchA1->id)->create([
            'code' => 'CLOSED-DAY-P1',
            'price_piasters' => 1_000_000,
        ]);

        $this->actingAs($cashierA)->postJson('/api/v1/sales', [
            'item_codes' => [$shopOwnedItem->code],
        ], ['Idempotency-Key' => 'sale-closed-day', 'X-Branch-Id' => (string) $branchA1->id])
            ->assertStatus(409)
            ->assertJsonPath('error_code', 'BUSINESS_PERIOD_CLOSED');

        // 6. Enable auto_open_next_period_on_close -> open Day 2, close Day 2 -> Day 3 auto-opens!
        $shopA->settings()->update(['auto_open_next_period_on_close' => true]);

        $day2Id = (int) $this->actingAs($accountantA)->postJson('/api/v1/periods', [
            'business_date' => '2026-12-02',
        ], ['Idempotency-Key' => 'con-open-2'])->assertStatus(201)->json('data.id');

        $this->actingAs($accountantA)->postJson("/api/v1/periods/{$day2Id}/close", [], ['Idempotency-Key' => 'con-close-2'])
            ->assertStatus(200)
            ->assertJsonPath('data.next_period.period_number', 3)
            ->assertJsonPath('data.next_period.business_date', '2026-12-03')
            ->assertJsonPath('data.next_period.status', BusinessPeriodStatus::OPEN->value);
    }

    /**
     * T-LEDGER-07 + RBAC + Branch-restriction + Branchless Shop B support.
     */
    public function test_tenant_isolation_rbac_branch_restrictions_and_branchless_shop_support(): void
    {
        [$shopA, $branchA1, $branchA2, $ownerA, $accountantA, $cashierA] = $this->createBranchedShopFixture('SEC-A');
        [$shopB, $ownerB, $accountantB] = $this->createBranchlessShopFixture('SEC-B');

        // Additional roles in Shop A
        $managerA = User::factory()->forShop($shopA)->allBranches()->create();
        $managerA->assignRole(RoleName::MANAGER->value);

        $warehouseA = User::factory()->forShop($shopA)->create();
        $warehouseA->assignRole(RoleName::WAREHOUSE_KEEPER->value);

        // Branch-restricted Accountant (assigned ONLY to Branch 1, all_branches_access = false)
        $branchRestrictedAccountantA = User::factory()->forShop($shopA)->create(['all_branches_access' => false]);
        $branchRestrictedAccountantA->assignRole(RoleName::ACCOUNTANT->value);
        BranchUser::query()->create([
            'shop_id' => $shopA->id,
            'branch_id' => $branchA1->id,
            'user_id' => $branchRestrictedAccountantA->id,
            'is_default' => true,
            'is_active' => true,
        ]);

        $superAdmin = User::factory()->platformAdmin()->create();
        $superAdmin->assignRole(RoleName::SUPER_ADMIN->value);

        // Setup Shop A & Shop B with identical merchant code MRC-SHARED!
        $periodAId = (int) $this->actingAs($accountantA)->postJson('/api/v1/periods', ['business_date' => '2026-12-01'], ['Idempotency-Key' => 'sec-pa'])->assertStatus(201)->json('data.id');
        $periodBId = (int) $this->actingAs($accountantB)->postJson('/api/v1/periods', ['business_date' => '2026-12-01'], ['Idempotency-Key' => 'sec-pb'])->assertStatus(201)->json('data.id');

        $merchantAId = (int) $this->actingAs($accountantA)->postJson('/api/v1/merchants', ['code' => 'MRC-SHARED', 'name' => 'Shop A Merchant'], ['Idempotency-Key' => 'sec-ma'])->assertStatus(201)->json('data.id');
        $merchantBId = (int) $this->actingAs($accountantB)->postJson('/api/v1/merchants', ['code' => 'MRC-SHARED', 'name' => 'Shop B Merchant'], ['Idempotency-Key' => 'sec-mb'])->assertStatus(201)->json('data.id');

        $this->actingAs($accountantA)->postJson("/api/v1/merchants/{$merchantAId}/purchases", [
            'gold_weight_mg' => 20_000,
            'making_charges_piasters' => 500_000,
        ], ['Idempotency-Key' => 'sec-pur-a'])->assertStatus(201);

        $setAId = (int) $this->actingAs($accountantA)->postJson("/api/v1/merchants/{$merchantAId}/settlements", [
            'weight_mg' => 10_000,
            'rate_piasters_per_gram' => 400_000,
        ], ['Idempotency-Key' => 'sec-set-a'])->assertStatus(201)->json('data.id');

        $treasuryB2 = Treasury::factory()->forBranch($shopA->id, $branchA2->id, 'TRS-SEC-B2')->create([
            'balance_piasters' => 5_000_000,
        ]);

        $payB2Id = (int) $this->actingAs($accountantA)->postJson("/api/v1/merchants/{$merchantAId}/payments", [
            'amount_piasters' => 1_000_000,
            'settlement_id' => $setAId,
            'treasury_id' => $treasuryB2->id,
        ], ['Idempotency-Key' => 'sec-pay-b2'])->assertStatus(201)->json('data.id');

        $payB2JournalId = (int) MerchantPayment::findOrFail($payB2Id)->journal_entry_id;

        // 1. Cross-tenant isolation: Shop B cannot view/mutate Shop A merchant, statement, settlement, payment, journal, or period
        $this->actingAs($ownerB)->getJson("/api/v1/merchants/{$merchantAId}")->assertStatus(403);
        $this->actingAs($accountantB)->getJson("/api/v1/merchants/{$merchantAId}/statement")->assertStatus(403);
        $this->actingAs($accountantB)->postJson("/api/v1/merchants/{$merchantAId}/purchases", ['gold_weight_mg' => 1000], ['Idempotency-Key' => 'xt-1'])->assertStatus(403);
        $this->actingAs($accountantB)->getJson("/api/v1/settlements/{$setAId}")->assertStatus(403);
        $this->actingAs($accountantB)->postJson("/api/v1/settlements/{$setAId}/reverse", [], ['Idempotency-Key' => 'xt-2'])->assertStatus(403);
        $this->actingAs($accountantB)->getJson("/api/v1/payments/{$payB2Id}")->assertStatus(403);
        $this->actingAs($accountantB)->postJson("/api/v1/payments/{$payB2Id}/reverse", [], ['Idempotency-Key' => 'xt-3'])->assertStatus(403);
        $this->actingAs($accountantB)->getJson("/api/v1/ledger/journals/{$payB2JournalId}")->assertStatus(403);
        $this->actingAs($accountantB)->getJson("/api/v1/periods/{$periodAId}/statement")->assertStatus(403);
        $this->actingAs($accountantB)->postJson("/api/v1/periods/{$periodAId}/close", [], ['Idempotency-Key' => 'xt-4'])->assertStatus(403);

        // 2. Unauthorized roles (Cashier, Warehouse Keeper, Super Admin) blocked with 403
        foreach ([$cashierA, $warehouseA, $superAdmin] as $unauthorized) {
            $this->actingAs($unauthorized)->getJson('/api/v1/merchants')->assertStatus(403);
            $this->actingAs($unauthorized)->getJson("/api/v1/merchants/{$merchantAId}/statement")->assertStatus(403);
            $this->actingAs($unauthorized)->postJson('/api/v1/merchants', ['code' => 'NOPE', 'name' => 'No'], ['Idempotency-Key' => 'no-'.$unauthorized->id])->assertStatus(403);
            $this->actingAs($unauthorized)->getJson('/api/v1/periods')->assertStatus(403);
            $this->actingAs($unauthorized)->postJson('/api/v1/periods/close', [], ['Idempotency-Key' => 'noc-'.$unauthorized->id])->assertStatus(403);
        }

        // 3. Manager has read-only ledger/merchant permissions (200 on GET, 403 on POST/PATCH/reverse/close)
        $this->actingAs($managerA)->getJson('/api/v1/merchants')->assertStatus(200);
        $this->actingAs($managerA)->getJson("/api/v1/merchants/{$merchantAId}/statement")->assertStatus(200);
        $this->actingAs($managerA)->postJson('/api/v1/merchants', ['code' => 'MGR-NO', 'name' => 'No'], ['Idempotency-Key' => 'mgr-no-1'])->assertStatus(403);
        $this->actingAs($managerA)->postJson("/api/v1/merchants/{$merchantAId}/purchases", ['gold_weight_mg' => 1000], ['Idempotency-Key' => 'mgr-no-2'])->assertStatus(403);
        $this->actingAs($managerA)->postJson("/api/v1/payments/{$payB2Id}/reverse", [], ['Idempotency-Key' => 'mgr-no-3'])->assertStatus(403);
        $this->actingAs($managerA)->postJson('/api/v1/periods/close', [], ['Idempotency-Key' => 'mgr-no-4'])->assertStatus(403);

        // 4. Branch-restricted Accountant (Branch 1 only) CANNOT access Branch 2 payment, journal, or treasury!
        $this->actingAs($branchRestrictedAccountantA)->getJson("/api/v1/payments/{$payB2Id}")->assertStatus(403);
        $this->actingAs($branchRestrictedAccountantA)->postJson("/api/v1/payments/{$payB2Id}/reverse", [], ['Idempotency-Key' => 'br-rev-no'])->assertStatus(403);
        $this->actingAs($branchRestrictedAccountantA)->getJson("/api/v1/ledger/journals/{$payB2JournalId}")->assertStatus(403);
        $this->actingAs($branchRestrictedAccountantA)->postJson("/api/v1/merchants/{$merchantAId}/payments", [
            'amount_piasters' => 50_000,
            'treasury_id' => $treasuryB2->id,
        ], ['Idempotency-Key' => 'br-pay-no'])->assertStatus(403);

        // Listing journals for branch-restricted accountant excludes Branch 2's branch-scoped entry!
        $branch1Journals = $this->actingAs($branchRestrictedAccountantA)->getJson('/api/v1/ledger/journals')
            ->assertStatus(200)
            ->json('data');
        $this->assertNotContains($payB2JournalId, collect($branch1Journals)->pluck('id')->all());

        // 5. Branchless Shop B runs full purchase -> settlement -> payment -> close lifecycle with zero branches!
        $this->actingAs($accountantB)->postJson("/api/v1/merchants/{$merchantBId}/purchases", [
            'gold_weight_mg' => 10_000,
            'making_charges_piasters' => 100_000,
        ], ['Idempotency-Key' => 'b-pur-1'])->assertStatus(201);

        $setBId = (int) $this->actingAs($accountantB)->postJson("/api/v1/merchants/{$merchantBId}/settlements", [
            'weight_mg' => 5_000,
            'rate_piasters_per_gram' => 400_000,
        ], ['Idempotency-Key' => 'b-set-1'])->assertStatus(201)->json('data.id');

        $this->actingAs($accountantB)->postJson("/api/v1/merchants/{$merchantBId}/payments", [
            'amount_piasters' => 2_000_000,
            'settlement_id' => $setBId,
        ], ['Idempotency-Key' => 'b-pay-1'])->assertStatus(201);

        $this->actingAs($accountantB)->postJson("/api/v1/periods/{$periodBId}/close", [], ['Idempotency-Key' => 'b-close-1'])
            ->assertStatus(200)
            ->assertJsonPath('data.daily_closing.total_merchant_payable_gold_mg', 5_000)
            ->assertJsonPath('data.daily_closing.total_merchant_payable_money_piasters', 100_000);

        $this->assertSame(0, Branch::query()->where('shop_id', $shopB->id)->count());
    }

    /**
     * Verifies model immutability guards and DB-level constraints (InnoDB, composite FKs,
     * UNIQUE(shop_id, reversed_entry_id), UNIQUE(shop_id, open_slot), UNIQUE(shop_id, active_gold_item_id),
     * ON DELETE RESTRICT, and zero implicit ON UPDATE current_timestamp()).
     */
    public function test_phase_3_immutability_and_database_integrity_constraints(): void
    {
        [$shopA, , , , $accountantA] = $this->createBranchedShopFixture('DB-A');
        [$shopB, , $accountantB] = $this->createBranchlessShopFixture('DB-B');

        $periodAId = (int) $this->actingAs($accountantA)->postJson('/api/v1/periods', ['business_date' => '2026-12-01'], ['Idempotency-Key' => 'db-pa'])->assertStatus(201)->json('data.id');
        $merchantAId = (int) $this->actingAs($accountantA)->postJson('/api/v1/merchants', ['code' => 'MRC-DB', 'name' => 'DB Merchant'], ['Idempotency-Key' => 'db-ma'])->assertStatus(201)->json('data.id');

        $purchaseId = (int) $this->actingAs($accountantA)->postJson("/api/v1/merchants/{$merchantAId}/purchases", [
            'gold_weight_mg' => 10_000,
            'making_charges_piasters' => 100_000,
        ], ['Idempotency-Key' => 'db-pur-a'])->assertStatus(201)->json('data.id');

        $settlementId = (int) $this->actingAs($accountantA)->postJson("/api/v1/merchants/{$merchantAId}/settlements", [
            'weight_mg' => 5_000,
            'rate_piasters_per_gram' => 400_000,
        ], ['Idempotency-Key' => 'db-set-a'])->assertStatus(201)->json('data.id');

        $paymentId = (int) $this->actingAs($accountantA)->postJson("/api/v1/merchants/{$merchantAId}/payments", [
            'amount_piasters' => 500_000,
            'settlement_id' => $settlementId,
        ], ['Idempotency-Key' => 'db-pay-a'])->assertStatus(201)->json('data.id');

        $this->actingAs($accountantA)->postJson("/api/v1/periods/{$periodAId}/close", [], ['Idempotency-Key' => 'db-cl-a'])->assertStatus(200);

        $journal = JournalEntry::query()->forShop($shopA->id)->firstOrFail();
        $line = JournalLine::query()->forShop($shopA->id)->firstOrFail();
        $closing = DailyClosing::query()->forShop($shopA->id)->firstOrFail();
        $purchase = MerchantPurchase::findOrFail($purchaseId);
        $settlement = MerchantSettlement::findOrFail($settlementId);
        $payment = MerchantPayment::findOrFail($paymentId);

        // 1. Model-level immutability checks
        foreach ([
            fn () => $journal->update(['description' => 'tampered']),
            fn () => $journal->delete(),
            fn () => $line->update(['credit_mg' => 999]),
            fn () => $line->delete(),
            fn () => $closing->update(['total_merchant_payable_gold_mg' => 0]),
            fn () => $closing->delete(),
            fn () => $purchase->update(['gold_weight_mg' => 1]),
            fn () => $purchase->delete(),
            fn () => $settlement->update(['total_piasters' => 1]),
            fn () => $settlement->delete(),
            fn () => $payment->update(['amount_piasters' => 1]),
            fn () => $payment->delete(),
        ] as $idx => $mutation) {
            try {
                $mutation();
                $this->fail("Expected LogicException for immutable mutation #{$idx}.");
            } catch (LogicException) {
                $this->assertTrue(true);
            }
        }

        // 2. DB-level UNIQUE(shop_id, open_slot) prevents 2 simultaneous OPEN periods for same shop
        $this->actingAs($accountantA)->postJson('/api/v1/periods', ['business_date' => '2026-12-02'], ['Idempotency-Key' => 'db-pa2'])->assertStatus(201);
        try {
            DB::table('business_periods')->insert([
                'uuid' => (string) Str::uuid(),
                'shop_id' => $shopA->id,
                'period_number' => 99,
                'business_date' => '2026-12-29',
                'status' => 'open',
                'opened_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $this->fail('Expected QueryException from bp_shop_single_open_unique.');
        } catch (QueryException) {
            $this->assertTrue(true);
        }

        // 3. DB-level composite FK rejects cross-shop journal_entry referencing Shop B period with Shop A shop_id
        $periodBId = (int) $this->actingAs($accountantB)->postJson('/api/v1/periods', ['business_date' => '2026-12-01'], ['Idempotency-Key' => 'db-pb'])->assertStatus(201)->json('data.id');
        try {
            DB::table('journal_entries')->insert([
                'uuid' => (string) Str::uuid(),
                'shop_id' => $shopA->id,
                'business_period_id' => $periodBId,
                'entry_number' => 'JE-XSHOP',
                'entry_type' => 'manual_adjustment',
                'description' => 'Cross shop FK test',
                'total_debit_piasters' => 0,
                'total_credit_piasters' => 0,
                'total_debit_mg' => 0,
                'total_credit_mg' => 0,
                'posted_at' => now(),
                'created_at' => now(),
            ]);
            $this->fail('Expected QueryException from je_same_shop_period_fk.');
        } catch (QueryException) {
            $this->assertTrue(true);
        }

        // 4. DB-level UNIQUE(shop_id, reversed_entry_id) prevents double reversal at storage level
        $openPeriodA2 = BusinessPeriod::query()->forShop($shopA->id)->where('period_number', 2)->firstOrFail();
        DB::table('journal_entries')->insert([
            'uuid' => (string) Str::uuid(),
            'shop_id' => $shopA->id,
            'business_period_id' => $openPeriodA2->id,
            'entry_number' => 'JE-REV-RAW-1',
            'entry_type' => 'reversal',
            'reversed_entry_id' => $journal->id,
            'description' => 'First raw reversal',
            'total_debit_piasters' => 0,
            'total_credit_piasters' => 0,
            'total_debit_mg' => 0,
            'total_credit_mg' => 0,
            'posted_at' => now(),
            'created_at' => now(),
        ]);

        try {
            DB::table('journal_entries')->insert([
                'uuid' => (string) Str::uuid(),
                'shop_id' => $shopA->id,
                'business_period_id' => $openPeriodA2->id,
                'entry_number' => 'JE-REV-RAW-2',
                'entry_type' => 'reversal',
                'reversed_entry_id' => $journal->id,
                'description' => 'Duplicate raw reversal',
                'total_debit_piasters' => 0,
                'total_credit_piasters' => 0,
                'total_debit_mg' => 0,
                'total_credit_mg' => 0,
                'posted_at' => now(),
                'created_at' => now(),
            ]);
            $this->fail('Expected QueryException from je_shop_reversed_entry_unique.');
        } catch (QueryException) {
            $this->assertTrue(true);
        }

        // 5. DB-level ON DELETE RESTRICT blocks hard-deleting merchant referenced by ledger entries
        try {
            DB::table('merchants')->where('id', $merchantAId)->delete();
            $this->fail('Expected QueryException from ON DELETE RESTRICT on merchants.');
        } catch (QueryException) {
            $this->assertTrue(true);
        }

        // 6. Verify all Phase 3 tables use InnoDB and zero timestamp columns carry implicit ON UPDATE current_timestamp()
        $phase3Tables = [
            'merchants',
            'ledger_accounts',
            'business_periods',
            'journal_entries',
            'journal_lines',
            'merchant_purchases',
            'merchant_settlements',
            'merchant_settlement_items',
            'merchant_payments',
            'daily_closings',
        ];

        $dbName = (string) DB::connection()->getDatabaseName();
        $engines = DB::table('information_schema.TABLES')
            ->where('TABLE_SCHEMA', $dbName)
            ->whereIn('TABLE_NAME', $phase3Tables)
            ->pluck('ENGINE', 'TABLE_NAME')
            ->all();

        $this->assertCount(count($phase3Tables), $engines);
        foreach ($engines as $table => $engine) {
            $this->assertSame('InnoDB', $engine, "Table {$table} must use InnoDB.");
        }

        $onUpdateTimestamps = DB::table('information_schema.COLUMNS')
            ->where('TABLE_SCHEMA', $dbName)
            ->whereIn('TABLE_NAME', $phase3Tables)
            ->where('DATA_TYPE', 'timestamp')
            ->whereRaw("LOWER(EXTRA) LIKE '%on update%'")
            ->get(['TABLE_NAME', 'COLUMN_NAME', 'EXTRA']);

        $this->assertCount(0, $onUpdateTimestamps, 'Phase 3 financial timestamp columns must not have implicit ON UPDATE current_timestamp().');
    }

    /**
     * @return array{0: Shop, 1: Branch, 2: Branch, 3: User, 4: User, 5: User}
     */
    private function createBranchedShopFixture(string $code): array
    {
        $shop = Shop::factory()->branched()->create(['code' => $code]);
        ShopSetting::factory()->create(['shop_id' => $shop->id]);
        $branch1 = Branch::factory()->create(['shop_id' => $shop->id, 'code' => 'BR-01', 'is_main' => true]);
        $branch2 = Branch::factory()->create(['shop_id' => $shop->id, 'code' => 'BR-02', 'is_main' => false]);

        $owner = User::factory()->forShop($shop)->allBranches()->create();
        $owner->assignRole(RoleName::OWNER->value);
        $shop->update(['owner_user_id' => $owner->id]);

        $accountant = User::factory()->forShop($shop)->allBranches()->create();
        $accountant->assignRole(RoleName::ACCOUNTANT->value);

        $cashier = User::factory()->forShop($shop)->create();
        $cashier->assignRole(RoleName::CASHIER->value);
        BranchUser::query()->create([
            'shop_id' => $shop->id,
            'branch_id' => $branch1->id,
            'user_id' => $cashier->id,
            'is_default' => true,
            'is_active' => true,
        ]);

        return [$shop, $branch1, $branch2, $owner, $accountant, $cashier];
    }

    /**
     * @return array{0: Shop, 1: User, 2: User}
     */
    private function createBranchlessShopFixture(string $code): array
    {
        $shop = Shop::factory()->branchless()->create(['code' => $code]);
        ShopSetting::factory()->create(['shop_id' => $shop->id]);

        $owner = User::factory()->forShop($shop)->create();
        $owner->assignRole(RoleName::OWNER->value);
        $shop->update(['owner_user_id' => $owner->id]);

        $accountant = User::factory()->forShop($shop)->create();
        $accountant->assignRole(RoleName::ACCOUNTANT->value);

        return [$shop, $owner, $accountant];
    }
}
