<?php

namespace Tests\Feature\Ledger;

use App\Enums\LedgerAccountRole;
use App\Enums\MerchantDocumentStatus;
use App\Enums\OperatingScope;
use App\Enums\RoleName;
use App\Exceptions\LedgerException;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\BranchUser;
use App\Models\DailyClosing;
use App\Models\GoldItem;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\LedgerAccount;
use App\Models\Merchant;
use App\Models\MerchantPurchase;
use App\Models\Shop;
use App\Models\ShopSetting;
use App\Models\Treasury;
use App\Models\User;
use App\Services\Ledger\MerchantLedgerOperationService;
use App\Support\Tenancy\OperatingContext;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use LogicException;
use Tests\Support\TruncatesDatabaseTables;
use Tests\TestCase;

class Phase3RemediationRegressionTest extends TestCase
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
     * F-P3-01:
     * - Generic journal reverse endpoint rejects MERCHANT_PURCHASE and CONSIGNMENT_SALE_PAYABLE (409 USE_DOCUMENT_REVERSAL_ENDPOINT).
     * - Dedicated POST /v1/purchases/{id}/reverse rejects reversal when purchase gold/money was already settled/paid (409),
     *   and succeeds cleanly once unconsumed, updating merchant_purchases.status = reversed & reversed_by_journal_id,
     *   replaying idempotently, rejecting duplicate reversal, and enforcing reversed-model immutability & tenant isolation.
     */
    public function test_f_p3_01_purchase_journal_cannot_bypass_via_generic_reverse_and_dedicated_purchase_reversal_works(): void
    {
        [$shopA, $branchA1, , $ownerA, $accountantA, $cashierA] = $this->createBranchedShopFixture('FP301-A');
        [, , $accountantB] = $this->createBranchlessShopFixture('FP301-B');

        $this->actingAs($accountantA)->postJson('/api/v1/periods', ['business_date' => '2026-12-01'], ['Idempotency-Key' => 'fp1-p1'])->assertStatus(201);
        $merchantId = (int) $this->actingAs($accountantA)->postJson('/api/v1/merchants', [
            'code' => 'MRC-FP1',
            'name' => 'Purchase Reversal Merchant',
        ], ['Idempotency-Key' => 'fp1-m1'])->assertStatus(201)->json('data.id');

        // 1. Record purchase (100g 21k + 700,000 piasters making)
        $purRes = $this->actingAs($accountantA)->postJson("/api/v1/merchants/{$merchantId}/purchases", [
            'karat' => 21,
            'gold_weight_mg' => 100_000,
            'making_charges_piasters' => 700_000,
        ], ['Idempotency-Key' => 'fp1-pur1'])->assertStatus(201);

        $purchaseId = (int) $purRes->json('data.id');
        $purchaseJeId = (int) $purRes->json('data.journal_entry_id');

        // 2. Partially settle 37.125g -> merchant now only has 62.875g 21k left
        $setId = (int) $this->actingAs($accountantA)->postJson("/api/v1/merchants/{$merchantId}/settlements", [
            'karat' => 21,
            'weight_mg' => 37_125,
            'rate_piasters_per_gram' => 420_004,
        ], ['Idempotency-Key' => 'fp1-set1'])->assertStatus(201)->json('data.id');

        // 3. Generic journal reversal of MERCHANT_PURCHASE MUST fail with 409 USE_DOCUMENT_REVERSAL_ENDPOINT!
        $this->actingAs($accountantA)->postJson("/api/v1/ledger/journals/{$purchaseJeId}/reverse", [
            'reason' => 'Bypass attempt on purchase journal',
        ], ['Idempotency-Key' => 'fp1-bypass-pur'])
            ->assertStatus(409)
            ->assertJsonPath('error_code', 'USE_DOCUMENT_REVERSAL_ENDPOINT');

        // 4. Consignment sale payable journal ALSO rejected by generic journal reverse!
        $this->actingAs($ownerA)->postJson('/api/v1/inventory/consignments', [
            'receipt_number' => 'CON-FP1-01',
            'merchant_id' => $merchantId,
            'merchant_code' => 'MRC-FP1',
            'merchant_name' => 'Purchase Reversal Merchant',
            'items' => [[
                'code' => 'CON-FP1-ITEM',
                'name' => 'Consigned Ring',
                'karat' => 18,
                'weight_mg' => 5_000,
                'price_piasters' => 2_000_000,
            ]],
        ], ['Idempotency-Key' => 'fp1-con-in', 'X-Branch-Id' => (string) $branchA1->id])->assertStatus(201);

        $this->actingAs($cashierA)->postJson('/api/v1/sales', [
            'item_codes' => ['CON-FP1-ITEM'],
        ], ['Idempotency-Key' => 'fp1-con-sale', 'X-Branch-Id' => (string) $branchA1->id])->assertStatus(201);

        $consignJeId = (int) JournalEntry::query()
            ->forShop($shopA->id)
            ->where('entry_type', 'consignment_sale_payable')
            ->value('id');

        $this->actingAs($accountantA)->postJson("/api/v1/ledger/journals/{$consignJeId}/reverse", [
            'reason' => 'Bypass attempt on consignment sale journal',
        ], ['Idempotency-Key' => 'fp1-bypass-con'])
            ->assertStatus(409)
            ->assertJsonPath('error_code', 'USE_DOCUMENT_REVERSAL_ENDPOINT');

        // 5. Dedicated purchase reversal MUST fail with 409 INSUFFICIENT_GOLD_PAYABLE_FOR_REVERSAL while 37.125g is settled!
        $this->actingAs($accountantA)->postJson("/api/v1/purchases/{$purchaseId}/reverse", [
            'reason' => 'Attempt before reversing settlement',
        ], ['Idempotency-Key' => 'fp1-pur-rev-blocked'])
            ->assertStatus(409)
            ->assertJsonPath('error_code', 'INSUFFICIENT_GOLD_PAYABLE_FOR_REVERSAL');

        // 6. Reverse settlement first -> gold payable returns to 100g 21k -> dedicated purchase reversal succeeds!
        $this->actingAs($accountantA)->postJson("/api/v1/settlements/{$setId}/reverse", [
            'reason' => 'Undo settlement before purchase reversal',
        ], ['Idempotency-Key' => 'fp1-set-rev'])->assertStatus(200);

        // Tenant isolation on purchase show & reverse
        $this->actingAs($accountantB)->getJson("/api/v1/purchases/{$purchaseId}")->assertStatus(403);
        $this->actingAs($accountantB)->postJson("/api/v1/purchases/{$purchaseId}/reverse", [], ['Idempotency-Key' => 'fp1-xt'])->assertStatus(403);

        $revRes = $this->actingAs($accountantA)->postJson("/api/v1/purchases/{$purchaseId}/reverse", [
            'reason' => 'Supplier cancelled invoice',
        ], ['Idempotency-Key' => 'fp1-pur-rev-ok']);

        $revRes->assertStatus(200)
            ->assertHeader('X-Idempotency-Replayed', 'false')
            ->assertJsonPath('data.status', MerchantDocumentStatus::REVERSED->value)
            ->assertJsonPath('data.reversal_reason', 'Supplier cancelled invoice')
            ->assertJsonPath('data.reversed_by_journal.total_debit_mg', 100_000)
            ->assertJsonPath('data.reversed_by_journal.total_credit_mg', 100_000)
            ->assertJsonPath('data.reversed_by_journal.total_debit_piasters', 700_000)
            ->assertJsonPath('data.reversed_by_journal.total_credit_piasters', 700_000);

        $revJournalId = (int) $revRes->json('data.reversed_by_journal_id');
        $this->assertGreaterThan(0, $revJournalId);

        // Idempotent replay works cleanly
        $this->actingAs($accountantA)->postJson("/api/v1/purchases/{$purchaseId}/reverse", [
            'reason' => 'Supplier cancelled invoice',
        ], ['Idempotency-Key' => 'fp1-pur-rev-ok'])
            ->assertStatus(200)
            ->assertHeader('X-Idempotency-Replayed', 'true')
            ->assertJsonPath('data.reversed_by_journal_id', $revJournalId);

        // Duplicate reversal with new key -> 409 ALREADY_REVERSED
        $this->actingAs($accountantA)->postJson("/api/v1/purchases/{$purchaseId}/reverse", [
            'reason' => 'Second reversal attempt',
        ], ['Idempotency-Key' => 'fp1-pur-rev-dup'])
            ->assertStatus(409)
            ->assertJsonPath('error_code', 'ALREADY_REVERSED');

        // GET /v1/purchases/{id} reflects REVERSED state & reversed_by_journal
        $this->actingAs($accountantA)->getJson("/api/v1/purchases/{$purchaseId}")
            ->assertStatus(200)
            ->assertJsonPath('data.status', MerchantDocumentStatus::REVERSED->value)
            ->assertJsonPath('data.reversed_by_journal_id', $revJournalId);

        // Reversed MerchantPurchase model cannot be mutated
        $purchaseModel = MerchantPurchase::findOrFail($purchaseId);
        $this->expectException(LogicException::class);
        $purchaseModel->update(['notes' => 'tamper after reversal']);
    }

    /**
     * F-P3-02:
     * Manual journal endpoint enforces:
     *  - strict account unit compatibility (MONEY rejects mg, GOLD rejects piasters -> 422 INVALID_ACCOUNT_UNIT),
     *  - blocked workflow-exclusive control accounts (CASH_TREASURY_ASSET, GOLD_CONVERSION_CLEARING, CONSIGNMENT_COST_CLEARING -> 422 PROTECTED_LEDGER_ACCOUNT),
     *  - inactive merchant rejection (422 MERCHANT_INACTIVE),
     *  - per-karat gold balance enforcement (18k vs 21k imbalance -> 422 UNBALANCED_JOURNAL_ENTRY),
     *  - non-negative merchant gold/money payable invariant (422 INSUFFICIENT_MERCHANT_*).
     */
    public function test_f_p3_02_manual_journal_enforces_unit_purity_protected_accounts_active_merchant_and_non_negative_balances(): void
    {
        [$shopA, , , , $accountantA] = $this->createBranchedShopFixture('FP302-A');

        $this->actingAs($accountantA)->postJson('/api/v1/periods', ['business_date' => '2026-12-01'], ['Idempotency-Key' => 'fp2-p1'])->assertStatus(201);
        $merchantId = (int) $this->actingAs($accountantA)->postJson('/api/v1/merchants', [
            'code' => 'MRC-FP2',
            'name' => 'Manual Guard Merchant',
        ], ['Idempotency-Key' => 'fp2-m1'])->assertStatus(201)->json('data.id');

        $goldAsset = LedgerAccount::query()->forShop($shopA->id)->where('account_role', LedgerAccountRole::GOLD_INVENTORY_ASSET->value)->firstOrFail();
        $makingExp = LedgerAccount::query()->forShop($shopA->id)->where('account_role', LedgerAccountRole::MAKING_CHARGES_EXPENSE->value)->firstOrFail();
        $cashTreasury = LedgerAccount::query()->forShop($shopA->id)->where('account_role', LedgerAccountRole::CASH_TREASURY_ASSET->value)->firstOrFail();
        $goldConv = LedgerAccount::query()->forShop($shopA->id)->where('account_role', LedgerAccountRole::GOLD_CONVERSION_CLEARING->value)->firstOrFail();
        $consignCost = LedgerAccount::query()->forShop($shopA->id)->where('account_role', LedgerAccountRole::CONSIGNMENT_COST_CLEARING->value)->firstOrFail();
        $mrcGold = LedgerAccount::query()->forShop($shopA->id)->where('merchant_id', $merchantId)->where('account_role', LedgerAccountRole::MERCHANT_PAYABLE_GOLD->value)->firstOrFail();
        $mrcMoney = LedgerAccount::query()->forShop($shopA->id)->where('merchant_id', $merchantId)->where('account_role', LedgerAccountRole::MERCHANT_PAYABLE_MONEY->value)->firstOrFail();

        // 1. Unit mismatch: piasters posted to GOLD account, mg posted to MONEY account -> 422 INVALID_ACCOUNT_UNIT
        $this->actingAs($accountantA)->postJson('/api/v1/ledger/journals', [
            'description' => 'Cross-unit pollution attack',
            'lines' => [
                ['ledger_account_id' => $makingExp->id, 'debit_piasters' => 500_000],
                ['ledger_account_id' => $mrcGold->id, 'credit_piasters' => 500_000],
            ],
        ], ['Idempotency-Key' => 'fp2-unit-1'])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'INVALID_ACCOUNT_UNIT');

        $this->actingAs($accountantA)->postJson('/api/v1/ledger/journals', [
            'description' => 'Gold on money account attack',
            'lines' => [
                ['ledger_account_id' => $goldAsset->id, 'debit_mg' => 10_000, 'karat' => 21],
                ['ledger_account_id' => $mrcMoney->id, 'credit_mg' => 10_000, 'karat' => 21],
            ],
        ], ['Idempotency-Key' => 'fp2-unit-2'])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'INVALID_ACCOUNT_UNIT');

        // 2. Protected workflow-exclusive control accounts -> 422 PROTECTED_LEDGER_ACCOUNT
        $this->actingAs($accountantA)->postJson('/api/v1/ledger/journals', [
            'description' => 'Manual cash treasury bypass',
            'lines' => [
                ['ledger_account_id' => $makingExp->id, 'debit_piasters' => 100_000],
                ['ledger_account_id' => $cashTreasury->id, 'credit_piasters' => 100_000],
            ],
        ], ['Idempotency-Key' => 'fp2-prot-1'])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'PROTECTED_LEDGER_ACCOUNT');

        $this->actingAs($accountantA)->postJson('/api/v1/ledger/journals', [
            'description' => 'Manual gold conversion clearing bypass',
            'lines' => [
                ['ledger_account_id' => $goldAsset->id, 'debit_mg' => 10_000, 'karat' => 21],
                ['ledger_account_id' => $goldConv->id, 'credit_mg' => 10_000, 'karat' => 21],
            ],
        ], ['Idempotency-Key' => 'fp2-prot-2'])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'PROTECTED_LEDGER_ACCOUNT');

        $this->actingAs($accountantA)->postJson('/api/v1/ledger/journals', [
            'description' => 'Manual consignment cost clearing bypass',
            'lines' => [
                ['ledger_account_id' => $consignCost->id, 'debit_mg' => 10_000, 'karat' => 21],
                ['ledger_account_id' => $mrcGold->id, 'credit_mg' => 10_000, 'karat' => 21],
            ],
        ], ['Idempotency-Key' => 'fp2-prot-3'])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'PROTECTED_LEDGER_ACCOUNT');

        // 3. Per-karat imbalance in manual journal (debit 18k vs credit 21k) -> 422 UNBALANCED_JOURNAL_ENTRY
        $this->actingAs($accountantA)->postJson('/api/v1/ledger/journals', [
            'description' => 'Cross-karat gold journal imbalance',
            'lines' => [
                ['ledger_account_id' => $goldAsset->id, 'debit_mg' => 10_000, 'karat' => 18],
                ['ledger_account_id' => $mrcGold->id, 'credit_mg' => 10_000, 'karat' => 21],
            ],
        ], ['Idempotency-Key' => 'fp2-karat-unbal'])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'UNBALANCED_JOURNAL_ENTRY');

        // 4. Negative merchant payable debit guard -> 422 INSUFFICIENT_MERCHANT_GOLD_BALANCE / MONEY_BALANCE
        $this->actingAs($accountantA)->postJson('/api/v1/ledger/journals', [
            'description' => 'Drive merchant gold payable negative',
            'lines' => [
                ['ledger_account_id' => $mrcGold->id, 'debit_mg' => 5_000, 'karat' => 21],
                ['ledger_account_id' => $goldAsset->id, 'credit_mg' => 5_000, 'karat' => 21],
            ],
        ], ['Idempotency-Key' => 'fp2-neg-gold'])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'INSUFFICIENT_MERCHANT_GOLD_BALANCE');

        $this->actingAs($accountantA)->postJson('/api/v1/ledger/journals', [
            'description' => 'Drive merchant money payable negative',
            'lines' => [
                ['ledger_account_id' => $mrcMoney->id, 'debit_piasters' => 50_000],
                ['ledger_account_id' => $makingExp->id, 'credit_piasters' => 50_000],
            ],
        ], ['Idempotency-Key' => 'fp2-neg-money'])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'INSUFFICIENT_MERCHANT_MONEY_BALANCE');

        // 5. Inactive merchant blocked in manual journals -> 422 MERCHANT_INACTIVE
        $this->actingAs($accountantA)->patchJson("/api/v1/merchants/{$merchantId}", ['is_active' => false])->assertStatus(200);

        $this->actingAs($accountantA)->postJson('/api/v1/ledger/journals', [
            'description' => 'Posting to inactive merchant',
            'lines' => [
                ['ledger_account_id' => $makingExp->id, 'debit_piasters' => 100_000],
                ['ledger_account_id' => $mrcMoney->id, 'credit_piasters' => 100_000],
            ],
        ], ['Idempotency-Key' => 'fp2-inactive'])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'MERCHANT_INACTIVE');

        // Re-activate merchant -> valid manual adjustment succeeds AND statement reflects exact balance!
        $this->actingAs($accountantA)->patchJson("/api/v1/merchants/{$merchantId}", ['is_active' => true])->assertStatus(200);

        $this->actingAs($accountantA)->postJson('/api/v1/ledger/journals', [
            'description' => 'Valid manual 18k adjustment',
            'lines' => [
                ['ledger_account_id' => $goldAsset->id, 'debit_mg' => 10_000, 'karat' => 18],
                ['ledger_account_id' => $mrcGold->id, 'credit_mg' => 10_000, 'karat' => 18],
            ],
        ], ['Idempotency-Key' => 'fp2-valid'])->assertStatus(201);

        $this->actingAs($accountantA)->getJson("/api/v1/merchants/{$merchantId}/statement")
            ->assertStatus(200)
            ->assertJsonPath('data.balances.gold_payable_mg', 10_000)
            ->assertJsonPath('data.balances.gold_payable_by_karat.18', 10_000)
            ->assertJsonPath('data.reconciled_with_lines', true);
    }

    /**
     * F-P3-03:
     * Closed Day 1 integrity_verified remains TRUE after:
     *  - Creating a new merchant on Day 2 (with Day 2 transactions),
     *  - Renaming the Day 1 merchant on Day 2 (while closed Day 1 statement preserves the historical Day 1 name!),
     * AND flips to FALSE immediately if EITHER Day 1 journal_lines OR stored daily_closings numeric snapshot data is tampered in DB!
     */
    public function test_f_p3_03_closed_period_checksum_survives_new_merchant_and_rename_while_detecting_tampering(): void
    {
        [$shopA, , , , $accountantA] = $this->createBranchedShopFixture('FP303-A');

        $day1Id = (int) $this->actingAs($accountantA)->postJson('/api/v1/periods', ['business_date' => '2026-12-01'], ['Idempotency-Key' => 'fp3-p1'])->assertStatus(201)->json('data.id');
        $m1Id = (int) $this->actingAs($accountantA)->postJson('/api/v1/merchants', [
            'code' => 'MRC-D1',
            'name' => 'Original Day 1 Merchant Name',
        ], ['Idempotency-Key' => 'fp3-m1'])->assertStatus(201)->json('data.id');

        $this->actingAs($accountantA)->postJson("/api/v1/merchants/{$m1Id}/purchases", [
            'karat' => 21,
            'gold_weight_mg' => 20_000,
            'making_charges_piasters' => 500_000,
        ], ['Idempotency-Key' => 'fp3-pur1'])->assertStatus(201);

        $this->actingAs($accountantA)->postJson("/api/v1/periods/{$day1Id}/close", [], ['Idempotency-Key' => 'fp3-cl1'])->assertStatus(200);

        $this->actingAs($accountantA)->getJson("/api/v1/periods/{$day1Id}/statement")
            ->assertStatus(200)
            ->assertJsonPath('data.integrity_verified', true)
            ->assertJsonPath('data.merchant_statements.0.merchant_name', 'Original Day 1 Merchant Name');

        // Open Day 2, create brand-new merchant with Day 2 purchase, AND rename Day 1 merchant!
        $this->actingAs($accountantA)->postJson('/api/v1/periods', ['business_date' => '2026-12-02'], ['Idempotency-Key' => 'fp3-p2'])->assertStatus(201);
        $m2Id = (int) $this->actingAs($accountantA)->postJson('/api/v1/merchants', [
            'code' => 'MRC-D2',
            'name' => 'Brand New Day 2 Merchant',
        ], ['Idempotency-Key' => 'fp3-m2'])->assertStatus(201)->json('data.id');

        $this->actingAs($accountantA)->postJson("/api/v1/merchants/{$m2Id}/purchases", [
            'karat' => 18,
            'gold_weight_mg' => 15_000,
            'making_charges_piasters' => 100_000,
        ], ['Idempotency-Key' => 'fp3-pur2'])->assertStatus(201);

        $this->actingAs($accountantA)->patchJson("/api/v1/merchants/{$m1Id}", [
            'name' => 'Renamed Merchant on Day 2 LLC',
        ])->assertStatus(200);

        // Day 1 statement MUST remain integrity_verified = true AND preserve the historical Day 1 name!
        $this->actingAs($accountantA)->getJson("/api/v1/periods/{$day1Id}/statement")
            ->assertStatus(200)
            ->assertJsonPath('data.integrity_verified', true)
            ->assertJsonPath('data.merchant_statements.0.merchant_name', 'Original Day 1 Merchant Name')
            ->assertJsonPath('data.merchant_statements.0.closing_gold_payable_by_karat.21', 20_000);

        // Tamper test 1: Modify stored daily_closings.merchant_statements numeric balance directly via raw SQL -> integrity_verified MUST become FALSE!
        $closing = DailyClosing::query()->forShop($shopA->id)->where('business_period_id', $day1Id)->firstOrFail();
        $originalJson = $closing->getRawOriginal('merchant_statements');
        $tamperedStatements = $closing->merchant_statements;
        $tamperedStatements[0]['closing_gold_payable_mg'] = 19_999;

        DB::table('daily_closings')
            ->where('id', $closing->id)
            ->update(['merchant_statements' => json_encode($tamperedStatements, JSON_THROW_ON_ERROR)]);

        $this->actingAs($accountantA)->getJson("/api/v1/periods/{$day1Id}/statement")
            ->assertStatus(200)
            ->assertJsonPath('data.integrity_verified', false);

        // Restore stored daily_closings JSON -> verified again
        DB::table('daily_closings')
            ->where('id', $closing->id)
            ->update(['merchant_statements' => $originalJson]);

        $this->actingAs($accountantA)->getJson("/api/v1/periods/{$day1Id}/statement")
            ->assertStatus(200)
            ->assertJsonPath('data.integrity_verified', true);

        // Tamper test 2: Modify Day 1 journal_lines directly via raw SQL -> integrity_verified MUST become FALSE!
        $day1GoldLine = JournalLine::query()
            ->forShop($shopA->id)
            ->where('merchant_id', $m1Id)
            ->where('credit_mg', 20_000)
            ->firstOrFail();

        DB::table('journal_lines')
            ->where('id', $day1GoldLine->id)
            ->update(['credit_mg' => 19_999]);

        $this->actingAs($accountantA)->getJson("/api/v1/periods/{$day1Id}/statement")
            ->assertStatus(200)
            ->assertJsonPath('data.integrity_verified', false);
    }

    /**
     * F-P3-04:
     * Branch-1-only accountant:
     *  - Cannot see Branch 2 payments nested inside GET /v1/settlements/{id} or GET /v1/merchants/{id}/settlements,
     *  - Receives 403 on GET /v1/settlements/{id} and POST /v1/settlements/{id}/reverse for a settlement covering Branch 2 consignment items,
     *  - Does NOT see Branch 2 consignment settlements in GET /v1/merchants/{id}/settlements.
     */
    public function test_f_p3_04_branch_restricted_accountant_cannot_leak_payments_or_reverse_other_branch_consignment_settlement(): void
    {
        [$shopA, $branchA1, $branchA2, $ownerA, $accountantA] = $this->createBranchedShopFixture('FP304-A');

        $cashierB2 = User::factory()->forShop($shopA)->create(['all_branches_access' => false]);
        $cashierB2->assignRole(RoleName::CASHIER->value);
        BranchUser::query()->create(['shop_id' => $shopA->id, 'branch_id' => $branchA2->id, 'user_id' => $cashierB2->id, 'is_default' => true, 'is_active' => true]);

        $branch1Accountant = User::factory()->forShop($shopA)->create(['all_branches_access' => false]);
        $branch1Accountant->assignRole(RoleName::ACCOUNTANT->value);
        BranchUser::query()->create(['shop_id' => $shopA->id, 'branch_id' => $branchA1->id, 'user_id' => $branch1Accountant->id, 'is_default' => true, 'is_active' => true]);

        $this->actingAs($accountantA)->postJson('/api/v1/periods', ['business_date' => '2026-12-01'], ['Idempotency-Key' => 'fp4-p1'])->assertStatus(201);
        $merchantId = (int) $this->actingAs($accountantA)->postJson('/api/v1/merchants', ['code' => 'MRC-FP4', 'name' => 'Branch Leak Merchant'], ['Idempotency-Key' => 'fp4-m1'])->assertStatus(201)->json('data.id');

        // Part A: Shop-level purchase & settlement with BOTH Branch 1 and Branch 2 treasury payments linked
        $this->actingAs($accountantA)->postJson("/api/v1/merchants/{$merchantId}/purchases", [
            'karat' => 21,
            'gold_weight_mg' => 20_000,
            'making_charges_piasters' => 0,
        ], ['Idempotency-Key' => 'fp4-pur'])->assertStatus(201);

        $shopSetId = (int) $this->actingAs($accountantA)->postJson("/api/v1/merchants/{$merchantId}/settlements", [
            'karat' => 21,
            'weight_mg' => 10_000,
            'rate_piasters_per_gram' => 400_000,
        ], ['Idempotency-Key' => 'fp4-set-shop'])->assertStatus(201)->json('data.id');

        $trsB1 = Treasury::factory()->forBranch($shopA->id, $branchA1->id, 'TRS-FP4-B1')->create(['balance_piasters' => 5_000_000]);
        $trsB2 = Treasury::factory()->forBranch($shopA->id, $branchA2->id, 'TRS-FP4-B2')->create(['balance_piasters' => 5_000_000]);

        $payB1Id = (int) $this->actingAs($accountantA)->postJson("/api/v1/merchants/{$merchantId}/payments", [
            'amount_piasters' => 1_000_000,
            'settlement_id' => $shopSetId,
            'treasury_id' => $trsB1->id,
        ], ['Idempotency-Key' => 'fp4-pay-b1'])->assertStatus(201)->json('data.id');

        $payB2Id = (int) $this->actingAs($accountantA)->postJson("/api/v1/merchants/{$merchantId}/payments", [
            'amount_piasters' => 1_500_000,
            'settlement_id' => $shopSetId,
            'treasury_id' => $trsB2->id,
        ], ['Idempotency-Key' => 'fp4-pay-b2'])->assertStatus(201)->json('data.id');

        // Branch-1-only accountant sees ONLY Branch 1 payment in GET /v1/settlements/{shopSetId} (Branch 2 payment hidden!)
        $showShopSet = $this->actingAs($branch1Accountant)->getJson("/api/v1/settlements/{$shopSetId}")->assertStatus(200);
        $visiblePaymentIds = collect($showShopSet->json('data.payments'))->pluck('id')->all();
        $this->assertContains($payB1Id, $visiblePaymentIds);
        $this->assertNotContains($payB2Id, $visiblePaymentIds);

        // Part B: Branch 2 consignment item sold and settled by all-branches accountant
        $this->actingAs($ownerA)->postJson('/api/v1/inventory/consignments', [
            'receipt_number' => 'CON-FP4-B2',
            'merchant_id' => $merchantId,
            'merchant_code' => 'MRC-FP4',
            'merchant_name' => 'Branch Leak Merchant',
            'items' => [[
                'code' => 'CON-FP4-ITEM-B2',
                'name' => 'Branch 2 Consigned Necklace',
                'karat' => 21,
                'weight_mg' => 8_000,
                'price_piasters' => 4_000_000,
            ]],
        ], ['Idempotency-Key' => 'fp4-con-b2', 'X-Branch-Id' => (string) $branchA2->id])->assertStatus(201);

        $itemB2 = GoldItem::query()->forShop($shopA->id)->where('code', 'CON-FP4-ITEM-B2')->firstOrFail();

        $this->actingAs($cashierB2)->postJson('/api/v1/sales', [
            'item_codes' => ['CON-FP4-ITEM-B2'],
        ], ['Idempotency-Key' => 'fp4-sale-b2', 'X-Branch-Id' => (string) $branchA2->id])->assertStatus(201);

        $consignSetId = (int) $this->actingAs($accountantA)->postJson("/api/v1/merchants/{$merchantId}/settlements", [
            'gold_item_ids' => [$itemB2->id],
            'rate_piasters_per_gram' => 400_000,
        ], ['Idempotency-Key' => 'fp4-set-b2'])->assertStatus(201)->json('data.id');

        // Branch-1-only accountant MUST get 403 on BOTH GET and POST /reverse for Branch 2 consignment settlement!
        $this->actingAs($branch1Accountant)->getJson("/api/v1/settlements/{$consignSetId}")->assertStatus(403);
        $this->actingAs($branch1Accountant)->postJson("/api/v1/settlements/{$consignSetId}/reverse", [
            'reason' => 'Cross-branch reversal attack',
        ], ['Idempotency-Key' => 'fp4-rev-b2-attack'])->assertStatus(403);

        // Consignment item remains strictly 'settled'
        $this->assertSame('settled', $itemB2->fresh()->consignment_settlement_status);

        // Listing settlements for Branch-1-only accountant excludes Branch 2 consignment settlement AND hides Branch 2 payments!
        $listRes = $this->actingAs($branch1Accountant)->getJson("/api/v1/merchants/{$merchantId}/settlements")->assertStatus(200);
        $visibleSettlementIds = collect($listRes->json('data'))->pluck('id')->all();
        $this->assertContains($shopSetId, $visibleSettlementIds);
        $this->assertNotContains($consignSetId, $visibleSettlementIds);
        $allNestedPayIds = collect($listRes->json('data'))->flatMap(static fn (array $s): array => $s['payments'] ?? [])->pluck('id')->all();
        $this->assertNotContains($payB2Id, $allNestedPayIds);
    }

    /**
     * F-P3-05:
     * Per-karat gold accounting:
     *  - Buying 10g 18k gold CANNOT be settled as 24k or 21k (422 INSUFFICIENT_MERCHANT_GOLD_BALANCE),
     *  - Settling as 18k succeeds,
     *  - Mixing 18k and 21k consignment items in one settlement is rejected (422 MIXED_KARAT_SETTLEMENT),
     *  - Providing a mismatched explicit karat for a consignment item settlement is rejected (422 KARAT_MISMATCH).
     */
    public function test_f_p3_05_per_karat_gold_accounting_prevents_cross_karat_and_mixed_karat_settlements(): void
    {
        [$shopA, $branchA1, , $ownerA, $accountantA, $cashierA] = $this->createBranchedShopFixture('FP305-A');

        $this->actingAs($accountantA)->postJson('/api/v1/periods', ['business_date' => '2026-12-01'], ['Idempotency-Key' => 'fp5-p1'])->assertStatus(201);
        $merchantId = (int) $this->actingAs($accountantA)->postJson('/api/v1/merchants', ['code' => 'MRC-FP5', 'name' => 'Karat Integrity Merchant'], ['Idempotency-Key' => 'fp5-m1'])->assertStatus(201)->json('data.id');

        // 1. Purchase 10g 18k gold
        $this->actingAs($accountantA)->postJson("/api/v1/merchants/{$merchantId}/purchases", [
            'karat' => 18,
            'gold_weight_mg' => 10_000,
            'making_charges_piasters' => 0,
        ], ['Idempotency-Key' => 'fp5-pur-18k'])->assertStatus(201);

        // Attempt to settle 10g as 24k -> 422 INSUFFICIENT_MERCHANT_GOLD_BALANCE!
        $this->actingAs($accountantA)->postJson("/api/v1/merchants/{$merchantId}/settlements", [
            'karat' => 24,
            'weight_mg' => 10_000,
            'rate_piasters_per_gram' => 500_000,
        ], ['Idempotency-Key' => 'fp5-set-24k-bad'])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'INSUFFICIENT_MERCHANT_GOLD_BALANCE');

        // Attempt to settle with omitted karat (defaults to 21k) -> 422 INSUFFICIENT_MERCHANT_GOLD_BALANCE!
        $this->actingAs($accountantA)->postJson("/api/v1/merchants/{$merchantId}/settlements", [
            'weight_mg' => 10_000,
            'rate_piasters_per_gram' => 420_000,
        ], ['Idempotency-Key' => 'fp5-set-21k-bad'])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'INSUFFICIENT_MERCHANT_GOLD_BALANCE');

        // Settle cleanly as 18k -> 201!
        $this->actingAs($accountantA)->postJson("/api/v1/merchants/{$merchantId}/settlements", [
            'karat' => 18,
            'weight_mg' => 10_000,
            'rate_piasters_per_gram' => 360_000,
        ], ['Idempotency-Key' => 'fp5-set-18k-ok'])
            ->assertStatus(201)
            ->assertJsonPath('data.karat', 18)
            ->assertJsonPath('data.total_piasters', 3_600_000);

        // 2. Receive & sell 18k + 21k consignment items -> mixed-karat settlement rejected (422 MIXED_KARAT_SETTLEMENT)
        $this->actingAs($ownerA)->postJson('/api/v1/inventory/consignments', [
            'receipt_number' => 'CON-FP5-MIX',
            'merchant_id' => $merchantId,
            'merchant_code' => 'MRC-FP5',
            'merchant_name' => 'Karat Integrity Merchant',
            'items' => [
                ['code' => 'CON-MIX-18', 'name' => '18k Piece', 'karat' => 18, 'weight_mg' => 4_000, 'price_piasters' => 1_800_000],
                ['code' => 'CON-MIX-21', 'name' => '21k Piece', 'karat' => 21, 'weight_mg' => 5_000, 'price_piasters' => 2_500_000],
            ],
        ], ['Idempotency-Key' => 'fp5-con-in', 'X-Branch-Id' => (string) $branchA1->id])->assertStatus(201);

        $this->actingAs($cashierA)->postJson('/api/v1/sales', [
            'item_codes' => ['CON-MIX-18', 'CON-MIX-21'],
        ], ['Idempotency-Key' => 'fp5-con-sale', 'X-Branch-Id' => (string) $branchA1->id])->assertStatus(201);

        $item18 = GoldItem::query()->forShop($shopA->id)->where('code', 'CON-MIX-18')->firstOrFail();
        $item21 = GoldItem::query()->forShop($shopA->id)->where('code', 'CON-MIX-21')->firstOrFail();

        $this->actingAs($accountantA)->postJson("/api/v1/merchants/{$merchantId}/settlements", [
            'gold_item_ids' => [$item18->id, $item21->id],
            'rate_piasters_per_gram' => 420_000,
        ], ['Idempotency-Key' => 'fp5-mix-bad'])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'MIXED_KARAT_SETTLEMENT');

        // Explicit karat mismatch on single consignment item -> 422 KARAT_MISMATCH
        $this->actingAs($accountantA)->postJson("/api/v1/merchants/{$merchantId}/settlements", [
            'gold_item_ids' => [$item18->id],
            'karat' => 21,
            'rate_piasters_per_gram' => 420_000,
        ], ['Idempotency-Key' => 'fp5-karat-mismatch'])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'KARAT_MISMATCH');

        // Statement exposes exact per-karat balances: 18 => 4000, 21 => 5000
        $this->actingAs($accountantA)->getJson("/api/v1/merchants/{$merchantId}/statement")
            ->assertStatus(200)
            ->assertJsonPath('data.balances.gold_payable_mg', 9_000)
            ->assertJsonPath('data.balances.gold_payable_by_karat.18', 4_000)
            ->assertJsonPath('data.balances.gold_payable_by_karat.21', 5_000);
    }

    /**
     * F-P3-06:
     *  - Unlinked full payment blocks settlement reversal (409 INSUFFICIENT_MONEY_PAYABLE_FOR_REVERSAL) until unlinked payment is reversed.
     *  - Generic (non-item) settlement cannot consume gold payable reserved for sold pending_settlement consignment items
     *    (422 GOLD_RESERVED_FOR_CONSIGNMENT_SETTLEMENT), preventing sold consigned items from ever being stranded.
     */
    public function test_f_p3_06_unlinked_payment_blocks_negative_settlement_reversal_and_generic_settlement_respects_consignment_reserve(): void
    {
        [$shopA, $branchA1, , $ownerA, $accountantA, $cashierA] = $this->createBranchedShopFixture('FP306-A');

        $this->actingAs($accountantA)->postJson('/api/v1/periods', ['business_date' => '2026-12-01'], ['Idempotency-Key' => 'fp6-p1'])->assertStatus(201);
        $merchantId = (int) $this->actingAs($accountantA)->postJson('/api/v1/merchants', ['code' => 'MRC-FP6', 'name' => 'Lifecycle Guard Merchant'], ['Idempotency-Key' => 'fp6-m1'])->assertStatus(201)->json('data.id');

        // Part A: Unlinked payment blocks settlement reversal from driving money payable negative
        $this->actingAs($accountantA)->postJson("/api/v1/merchants/{$merchantId}/purchases", [
            'karat' => 21,
            'gold_weight_mg' => 10_000,
            'making_charges_piasters' => 0,
        ], ['Idempotency-Key' => 'fp6-pur'])->assertStatus(201);

        $setId = (int) $this->actingAs($accountantA)->postJson("/api/v1/merchants/{$merchantId}/settlements", [
            'karat' => 21,
            'weight_mg' => 10_000,
            'rate_piasters_per_gram' => 400_000,
        ], ['Idempotency-Key' => 'fp6-set'])->assertStatus(201)->json('data.id');

        $unlinkedPayId = (int) $this->actingAs($accountantA)->postJson("/api/v1/merchants/{$merchantId}/payments", [
            'amount_piasters' => 4_000_000,
        ], ['Idempotency-Key' => 'fp6-unlinked-pay'])->assertStatus(201)->json('data.id');

        $this->actingAs($accountantA)->postJson("/api/v1/settlements/{$setId}/reverse", [
            'reason' => 'Must fail because unlinked payment already paid the 4,000,000 piasters',
        ], ['Idempotency-Key' => 'fp6-set-rev-blocked'])
            ->assertStatus(409)
            ->assertJsonPath('error_code', 'INSUFFICIENT_MONEY_PAYABLE_FOR_REVERSAL');

        // Reverse unlinked payment first -> now settlement reversal succeeds cleanly with non-negative balances!
        $this->actingAs($accountantA)->postJson("/api/v1/payments/{$unlinkedPayId}/reverse", [
            'reason' => 'Reverse unlinked payment first',
        ], ['Idempotency-Key' => 'fp6-pay-rev'])->assertStatus(200);

        $this->actingAs($accountantA)->postJson("/api/v1/settlements/{$setId}/reverse", [
            'reason' => 'Reverse settlement after payment reversal',
        ], ['Idempotency-Key' => 'fp6-set-rev-ok'])->assertStatus(200);

        // Part B: Sold consignment item reserves its 5g 21k gold payable so generic settlement cannot strand it!
        $this->actingAs($ownerA)->postJson('/api/v1/inventory/consignments', [
            'receipt_number' => 'CON-FP6-RES',
            'merchant_id' => $merchantId,
            'merchant_code' => 'MRC-FP6',
            'merchant_name' => 'Lifecycle Guard Merchant',
            'items' => [[
                'code' => 'CON-FP6-5G',
                'name' => 'Consigned 5g Ring',
                'karat' => 21,
                'weight_mg' => 5_000,
                'price_piasters' => 2_500_000,
            ]],
        ], ['Idempotency-Key' => 'fp6-con-in', 'X-Branch-Id' => (string) $branchA1->id])->assertStatus(201);

        $this->actingAs($cashierA)->postJson('/api/v1/sales', [
            'item_codes' => ['CON-FP6-5G'],
        ], ['Idempotency-Key' => 'fp6-con-sale', 'X-Branch-Id' => (string) $branchA1->id])->assertStatus(201);

        // Merchant has 15g 21k total (10g purchase + 5g pending consignment).
        // Generic settlement for 12g MUST be blocked (only 10g unreserved!) -> 422 GOLD_RESERVED_FOR_CONSIGNMENT_SETTLEMENT!
        $this->actingAs($accountantA)->postJson("/api/v1/merchants/{$merchantId}/settlements", [
            'karat' => 21,
            'weight_mg' => 12_000,
            'rate_piasters_per_gram' => 400_000,
        ], ['Idempotency-Key' => 'fp6-gen-over-reserve'])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'GOLD_RESERVED_FOR_CONSIGNMENT_SETTLEMENT');

        // Generic settlement for 10g (exact unreserved balance) succeeds!
        $this->actingAs($accountantA)->postJson("/api/v1/merchants/{$merchantId}/settlements", [
            'karat' => 21,
            'weight_mg' => 10_000,
            'rate_piasters_per_gram' => 400_000,
        ], ['Idempotency-Key' => 'fp6-gen-10g-ok'])->assertStatus(201);

        // Item-linked settlement for the 5g sold consignment item succeeds and transitions to 'settled'!
        $item = GoldItem::query()->forShop($shopA->id)->where('code', 'CON-FP6-5G')->firstOrFail();
        $this->actingAs($accountantA)->postJson("/api/v1/merchants/{$merchantId}/settlements", [
            'gold_item_ids' => [$item->id],
            'rate_piasters_per_gram' => 400_000,
        ], ['Idempotency-Key' => 'fp6-con-settle-ok'])->assertStatus(201);

        $this->assertSame('settled', $item->fresh()->consignment_settlement_status);
    }

    /**
     * F-P3-07:
     *  - Reversing a treasury-linked payment after the treasury is deactivated or soft-deleted returns 422 TREASURY_INACTIVE.
     *  - Receiving consignment with an inactive registered merchant's code (omitting merchant_id) returns 422 MERCHANT_INACTIVE.
     */
    public function test_f_p3_07_inactive_treasury_reversal_and_inactive_merchant_consignment_by_code_are_blocked(): void
    {
        [$shopA, $branchA1, , $ownerA, $accountantA] = $this->createBranchedShopFixture('FP307-A');

        $this->actingAs($accountantA)->postJson('/api/v1/periods', ['business_date' => '2026-12-01'], ['Idempotency-Key' => 'fp7-p1'])->assertStatus(201);
        $merchantId = (int) $this->actingAs($accountantA)->postJson('/api/v1/merchants', [
            'code' => 'MRC-FP7',
            'name' => 'Edge Guard Merchant',
        ], ['Idempotency-Key' => 'fp7-m1'])->assertStatus(201)->json('data.id');

        $this->actingAs($accountantA)->postJson("/api/v1/merchants/{$merchantId}/purchases", [
            'gold_weight_mg' => 0,
            'making_charges_piasters' => 1_000_000,
        ], ['Idempotency-Key' => 'fp7-pur'])->assertStatus(201);

        $treasury = Treasury::factory()->forBranch($shopA->id, $branchA1->id, 'TRS-FP7-1')->create([
            'balance_piasters' => 3_000_000,
        ]);

        $payId = (int) $this->actingAs($accountantA)->postJson("/api/v1/merchants/{$merchantId}/payments", [
            'amount_piasters' => 500_000,
            'treasury_id' => $treasury->id,
        ], ['Idempotency-Key' => 'fp7-pay'])->assertStatus(201)->json('data.id');

        // 1. Deactivate treasury -> payment reversal MUST fail 422 TREASURY_INACTIVE and not credit inactive treasury!
        $treasury->update(['is_active' => false]);

        $this->actingAs($accountantA)->postJson("/api/v1/payments/{$payId}/reverse", [
            'reason' => 'Reversal into inactive treasury',
        ], ['Idempotency-Key' => 'fp7-rev-inactive-trs'])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'TREASURY_INACTIVE');

        // 2. Soft-delete treasury -> STILL blocked with 422 TREASURY_INACTIVE!
        $treasury->update(['is_active' => true]);
        $treasury->delete();

        $this->actingAs($accountantA)->postJson("/api/v1/payments/{$payId}/reverse", [
            'reason' => 'Reversal into deleted treasury',
        ], ['Idempotency-Key' => 'fp7-rev-deleted-trs'])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'TREASURY_INACTIVE');

        $this->assertSame(2_500_000, Treasury::withTrashed()->findOrFail($treasury->id)->balance_piasters);

        // 3. Deactivate merchant -> consignment intake using merchant_code WITHOUT merchant_id MUST fail 422 MERCHANT_INACTIVE!
        $this->actingAs($accountantA)->patchJson("/api/v1/merchants/{$merchantId}", ['is_active' => false])->assertStatus(200);

        $this->actingAs($ownerA)->postJson('/api/v1/inventory/consignments', [
            'receipt_number' => 'CON-FP7-INACTIVE',
            'merchant_code' => 'MRC-FP7',
            'merchant_name' => 'Edge Guard Merchant',
            'items' => [[
                'code' => 'CON-FP7-ITEM',
                'name' => 'Blocked Inactive Consignment',
                'karat' => 21,
                'weight_mg' => 5_000,
                'price_piasters' => 2_000_000,
            ]],
        ], ['Idempotency-Key' => 'fp7-con-inactive', 'X-Branch-Id' => (string) $branchA1->id])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'MERCHANT_INACTIVE');
    }

    /**
     * F-P3-08:
     *  - Extreme settlement weight * rate returns 422 (never HTTP 500) at BOTH HTTP validation AND service layer!
     *  - SaleService audit log includes business_period_id and consignment_journal_entry_ids.
     */
    public function test_f_p3_08_overflow_returns_422_never_500_and_sale_audit_records_period_and_consignment_journals(): void
    {
        [$shopA, $branchA1, , $ownerA, $accountantA, $cashierA] = $this->createBranchedShopFixture('FP308-A');

        $periodId = (int) $this->actingAs($accountantA)->postJson('/api/v1/periods', ['business_date' => '2026-12-01'], ['Idempotency-Key' => 'fp8-p1'])->assertStatus(201)->json('data.id');
        $merchantId = (int) $this->actingAs($accountantA)->postJson('/api/v1/merchants', ['code' => 'MRC-FP8', 'name' => 'Overflow & Audit Merchant'], ['Idempotency-Key' => 'fp8-m1'])->assertStatus(201)->json('data.id');

        // 1. HTTP layer rejects extreme values cleanly with 422 VALIDATION_ERROR (never 500!)
        $this->actingAs($accountantA)->postJson("/api/v1/merchants/{$merchantId}/settlements", [
            'karat' => 21,
            'weight_mg' => 1_000_000_000_000,
            'rate_piasters_per_gram' => 100_000_000_000,
        ], ['Idempotency-Key' => 'fp8-overflow-http'])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'VALIDATION_ERROR');

        // 2. Service layer direct overflow defense-in-depth -> 422 LedgerException (never uncaught InvalidArgumentException / 500)
        $merchant = Merchant::findOrFail($merchantId);
        $ctx = new OperatingContext($shopA->id, $shopA, true, OperatingScope::SHOP);
        /** @var MerchantLedgerOperationService $ops */
        $ops = app(MerchantLedgerOperationService::class);
        $ops->recordPurchase($ctx, $merchant, ['karat' => 21, 'gold_weight_mg' => 1_000_000_000_000, 'making_charges_piasters' => 0], $accountantA);

        try {
            $ops->createSettlement($ctx, $merchant, [
                'karat' => 21,
                'weight_mg' => 1_000_000_000_000,
                'rate_piasters_per_gram' => 100_000_000_000,
            ], $accountantA);
            $this->fail('Expected LedgerException with HTTP 422 for integer overflow.');
        } catch (LedgerException $e) {
            $this->assertSame(422, $e->statusCode);
        }

        // 3. Sale audit log records business_period_id and consignment_journal_entry_ids
        $this->actingAs($ownerA)->postJson('/api/v1/inventory/consignments', [
            'receipt_number' => 'CON-FP8-AUD',
            'merchant_id' => $merchantId,
            'merchant_code' => 'MRC-FP8',
            'merchant_name' => 'Overflow & Audit Merchant',
            'items' => [[
                'code' => 'CON-FP8-ITEM',
                'name' => 'Audited Consigned Bracelet',
                'karat' => 21,
                'weight_mg' => 5_000,
                'price_piasters' => 2_200_000,
            ]],
        ], ['Idempotency-Key' => 'fp8-con-in', 'X-Branch-Id' => (string) $branchA1->id])->assertStatus(201);

        $saleId = (int) $this->actingAs($cashierA)->postJson('/api/v1/sales', [
            'item_codes' => ['CON-FP8-ITEM'],
        ], ['Idempotency-Key' => 'fp8-sale', 'X-Branch-Id' => (string) $branchA1->id])->assertStatus(201)->json('data.id');

        $consignJeId = (int) JournalEntry::query()
            ->forShop($shopA->id)
            ->where('entry_type', 'consignment_sale_payable')
            ->value('id');

        $audit = AuditLog::query()
            ->where('shop_id', $shopA->id)
            ->where('action', 'sales.invoice.created')
            ->where('auditable_id', $saleId)
            ->firstOrFail();

        $this->assertSame($periodId, $audit->new_values['business_period_id']);
        $this->assertSame([$consignJeId], $audit->new_values['consignment_journal_entry_ids']);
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
