<?php

namespace Tests\Feature\Ledger;

use App\Enums\BranchTransferStatus;
use App\Enums\GoldItemStatus;
use App\Enums\InventoryLocationType;
use App\Enums\LedgerAccountRole;
use App\Enums\MerchantDocumentStatus;
use App\Enums\OwnershipType;
use App\Enums\RoleName;
use App\Models\Branch;
use App\Models\BranchTransfer;
use App\Models\BranchUser;
use App\Models\DailyClosing;
use App\Models\GoldItem;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\LedgerAccount;
use App\Models\MerchantPayment;
use App\Models\MerchantSettlement;
use App\Models\Shop;
use App\Models\ShopSetting;
use App\Models\Treasury;
use App\Models\User;
use App\Services\Ledger\LedgerAccountService;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Tests\Support\TruncatesDatabaseTables;
use Tests\TestCase;

class Phase3FinalRemediationTest extends TestCase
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
     * F-P3-10:
     * Comprehensive cross-branch provenance isolation across journals, settlement-linked payments,
     * payment retrieval/reversals, multi-branch consignment batches, authorized Branch-2 access,
     * all-branch owner/accountant access, shop-level records, and branchless shops.
     */
    public function test_f_p3_10_branch_provenance_enforced_across_journals_payments_reversals_and_branchless_shops(): void
    {
        [$shopA, $br1, $br2, $ownerA, $accAllA, $accBr1, $accBr2, $cashBr1, $cashBr2] = $this->createTwoBranchFixture('FP10-A');
        [$shopB, $ownerB, $accB] = $this->createBranchlessShopFixture('FP10-B');

        $trsBr1 = Treasury::factory()->forBranch($shopA->id, $br1->id, 'TRS-FP10-B1')->create(['balance_piasters' => 20_000_000]);
        $trsBr2 = Treasury::factory()->forBranch($shopA->id, $br2->id, 'TRS-FP10-B2')->create(['balance_piasters' => 20_000_000]);

        $this->actingAs($accAllA)->postJson('/api/v1/periods', ['business_date' => '2026-12-01'], ['Idempotency-Key' => 'fp10-p1'])->assertStatus(201);
        $mId = (int) $this->actingAs($accAllA)->postJson('/api/v1/merchants', ['code' => 'MRC-FP10', 'name' => 'Branch Provenance Merchant'], ['Idempotency-Key' => 'fp10-m1'])->assertStatus(201)->json('data.id');

        // 1. Shop-level purchase + settlement (branch_id=null, NO consignment items) -> accessible to Branch-1 user!
        $this->actingAs($accAllA)->postJson("/api/v1/merchants/{$mId}/purchases", [
            'karat' => 21, 'gold_weight_mg' => 10_000, 'making_charges_piasters' => 0,
        ], ['Idempotency-Key' => 'fp10-pur-shop'])->assertStatus(201);

        $shopSetRes = $this->actingAs($accAllA)->postJson("/api/v1/merchants/{$mId}/settlements", [
            'karat' => 21, 'weight_mg' => 5_000, 'rate_piasters_per_gram' => 400_000,
        ], ['Idempotency-Key' => 'fp10-set-shop'])->assertStatus(201);
        $shopSetId = (int) $shopSetRes->json('data.id');
        $shopSetJeId = (int) $shopSetRes->json('data.journal_entry_id');
        $this->assertNull(JournalEntry::findOrFail($shopSetJeId)->branch_id);

        // Branch-1 user CAN access pure shop-level settlement & its journal
        $this->actingAs($accBr1)->getJson("/api/v1/settlements/{$shopSetId}")->assertStatus(200);
        $this->actingAs($accBr1)->getJson("/api/v1/ledger/journals/{$shopSetJeId}")->assertStatus(200);

        // 2. Branch-2 consigned item sold & settled -> journal_entries.branch_id MUST preserve br2->id!
        $this->actingAs($ownerA)->postJson('/api/v1/inventory/consignments', [
            'receipt_number' => 'CON-FP10-B2',
            'merchant_id' => $mId,
            'merchant_code' => 'MRC-FP10',
            'merchant_name' => 'Branch Provenance Merchant',
            'items' => [[
                'code' => 'CON-FP10-B2-I1',
                'name' => 'Branch 2 Piece',
                'karat' => 21,
                'weight_mg' => 6_000,
                'price_piasters' => 3_000_000,
            ]],
        ], ['Idempotency-Key' => 'fp10-con-b2', 'X-Branch-Id' => (string) $br2->id])->assertStatus(201);

        $itemB2 = GoldItem::query()->forShop($shopA->id)->where('code', 'CON-FP10-B2-I1')->firstOrFail();

        $this->actingAs($cashBr2)->postJson('/api/v1/sales', [
            'item_codes' => ['CON-FP10-B2-I1'],
        ], ['Idempotency-Key' => 'fp10-sale-b2', 'X-Branch-Id' => (string) $br2->id])->assertStatus(201);

        $br2SetRes = $this->actingAs($accAllA)->postJson("/api/v1/merchants/{$mId}/settlements", [
            'gold_item_ids' => [$itemB2->id],
            'rate_piasters_per_gram' => 400_000,
        ], ['Idempotency-Key' => 'fp10-set-b2'])->assertStatus(201);
        $br2SetId = (int) $br2SetRes->json('data.id');
        $br2SetJeId = (int) $br2SetRes->json('data.journal_entry_id');
        $this->assertSame($br2->id, JournalEntry::findOrFail($br2SetJeId)->branch_id);

        // Shop-level (treasury_id=null) payment linked to Branch-2 settlement
        $shopPayOnBr2Set = $this->actingAs($accAllA)->postJson("/api/v1/merchants/{$mId}/payments", [
            'amount_piasters' => 500_000,
            'settlement_id' => $br2SetId,
        ], ['Idempotency-Key' => 'fp10-shoppay-b2'])->assertStatus(201);
        $shopPayId = (int) $shopPayOnBr2Set->json('data.id');
        $shopPayJeId = (int) $shopPayOnBr2Set->json('data.journal_entry_id');
        $this->assertNull(MerchantPayment::findOrFail($shopPayId)->branch_id);
        $this->assertSame($br2->id, JournalEntry::findOrFail($shopPayJeId)->branch_id);

        // Branch-2 treasury payment linked to Branch-2 settlement
        $br2TrsPayRes = $this->actingAs($accAllA)->postJson("/api/v1/merchants/{$mId}/payments", [
            'amount_piasters' => 400_000,
            'settlement_id' => $br2SetId,
            'treasury_id' => $trsBr2->id,
        ], ['Idempotency-Key' => 'fp10-trspay-b2'])->assertStatus(201);
        $br2TrsPayId = (int) $br2TrsPayRes->json('data.id');

        // 3. Multi-branch consignment settlement ([BR-01 item, BR-02 item]) -> journal.branch_id = null,
        //    yet provenance [br1, br2] MUST still deny BOTH Branch-1-only AND Branch-2-only users!
        $this->actingAs($ownerA)->postJson('/api/v1/inventory/consignments', [
            'receipt_number' => 'CON-FP10-MB1',
            'merchant_id' => $mId,
            'merchant_code' => 'MRC-FP10',
            'merchant_name' => 'Branch Provenance Merchant',
            'items' => [['code' => 'CON-MB-1', 'name' => 'MB B1', 'karat' => 18, 'weight_mg' => 3_000, 'price_piasters' => 1_500_000]],
        ], ['Idempotency-Key' => 'fp10-mb1', 'X-Branch-Id' => (string) $br1->id])->assertStatus(201);
        $this->actingAs($ownerA)->postJson('/api/v1/inventory/consignments', [
            'receipt_number' => 'CON-FP10-MB2',
            'merchant_id' => $mId,
            'merchant_code' => 'MRC-FP10',
            'merchant_name' => 'Branch Provenance Merchant',
            'items' => [['code' => 'CON-MB-2', 'name' => 'MB B2', 'karat' => 18, 'weight_mg' => 4_000, 'price_piasters' => 2_000_000]],
        ], ['Idempotency-Key' => 'fp10-mb2', 'X-Branch-Id' => (string) $br2->id])->assertStatus(201);

        $this->actingAs($cashBr1)->postJson('/api/v1/sales', ['item_codes' => ['CON-MB-1']], ['Idempotency-Key' => 'fp10-mbs1', 'X-Branch-Id' => (string) $br1->id])->assertStatus(201);
        $this->actingAs($cashBr2)->postJson('/api/v1/sales', ['item_codes' => ['CON-MB-2']], ['Idempotency-Key' => 'fp10-mbs2', 'X-Branch-Id' => (string) $br2->id])->assertStatus(201);

        $mb1 = GoldItem::query()->forShop($shopA->id)->where('code', 'CON-MB-1')->firstOrFail();
        $mb2 = GoldItem::query()->forShop($shopA->id)->where('code', 'CON-MB-2')->firstOrFail();

        $multiSetRes = $this->actingAs($accAllA)->postJson("/api/v1/merchants/{$mId}/settlements", [
            'gold_item_ids' => [$mb1->id, $mb2->id],
            'rate_piasters_per_gram' => 360_000,
        ], ['Idempotency-Key' => 'fp10-mb-set'])->assertStatus(201);
        $multiSetId = (int) $multiSetRes->json('data.id');
        $multiSetJeId = (int) $multiSetRes->json('data.journal_entry_id');
        $this->assertNull(JournalEntry::findOrFail($multiSetJeId)->branch_id);

        // --- ASSERTIONS FOR BRANCH-1-ONLY ACCOUNTANT (ALL DENIED, ZERO LEAKAGE, ZERO PARTIAL WRITES) ---
        $payCountBefore = MerchantPayment::query()->forShop($shopA->id)->count();
        $jeCountBefore = JournalEntry::query()->forShop($shopA->id)->count();
        $trsBr1BalBefore = (int) $trsBr1->fresh()->balance_piasters;

        // Journal list & detail
        $br1Journals = $this->actingAs($accBr1)->getJson('/api/v1/ledger/journals')->assertStatus(200)->json('data');
        $br1JournalIds = collect($br1Journals)->pluck('id')->all();
        $this->assertNotContains($br2SetJeId, $br1JournalIds);
        $this->assertNotContains($shopPayJeId, $br1JournalIds);
        $this->assertNotContains($multiSetJeId, $br1JournalIds);
        $this->assertContains($shopSetJeId, $br1JournalIds);

        $this->actingAs($accBr1)->getJson("/api/v1/ledger/journals/{$br2SetJeId}")->assertStatus(403);
        $this->actingAs($accBr1)->getJson("/api/v1/ledger/journals/{$shopPayJeId}")->assertStatus(403);
        $this->actingAs($accBr1)->getJson("/api/v1/ledger/journals/{$multiSetJeId}")->assertStatus(403);

        // Cross-branch payment attachment & anti-oracle remaining-amount probe
        $overProbe = $this->actingAs($accBr1)->postJson("/api/v1/merchants/{$mId}/payments", [
            'amount_piasters' => 9_999_999,
            'settlement_id' => $br2SetId,
        ], ['Idempotency-Key' => 'fp10-br1-oracle']);
        $overProbe->assertStatus(403)
            ->assertJsonPath('error_code', 'BRANCH_ACCESS_DENIED')
            ->assertJsonMissingPath('errors.remaining_settlement_piasters')
            ->assertJsonMissingPath('errors.settlement_number');

        $this->actingAs($accBr1)->postJson("/api/v1/merchants/{$mId}/payments", [
            'amount_piasters' => 100_000,
            'settlement_id' => $br2SetId,
            'treasury_id' => $trsBr1->id,
        ], ['Idempotency-Key' => 'fp10-br1-attach-b2'])
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'BRANCH_ACCESS_DENIED');

        $this->actingAs($accBr1)->postJson("/api/v1/merchants/{$mId}/payments", [
            'amount_piasters' => 100_000,
            'settlement_id' => $multiSetId,
        ], ['Idempotency-Key' => 'fp10-br1-attach-mb'])
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'BRANCH_ACCESS_DENIED');

        // Payment list, show, and reversal on Branch-2-linked payments (both treasury & shop-level!)
        $br1Payments = $this->actingAs($accBr1)->getJson("/api/v1/merchants/{$mId}/payments")->assertStatus(200)->json('data');
        $br1PaymentIds = collect($br1Payments)->pluck('id')->all();
        $this->assertNotContains($shopPayId, $br1PaymentIds);
        $this->assertNotContains($br2TrsPayId, $br1PaymentIds);

        $this->actingAs($accBr1)->getJson("/api/v1/payments/{$shopPayId}")->assertStatus(403);
        $this->actingAs($accBr1)->getJson("/api/v1/payments/{$br2TrsPayId}")->assertStatus(403);
        $this->actingAs($accBr1)->postJson("/api/v1/payments/{$shopPayId}/reverse", ['reason' => 'denied'], ['Idempotency-Key' => 'fp10-br1-rev-sp'])->assertStatus(403);
        $this->actingAs($accBr1)->postJson("/api/v1/payments/{$br2TrsPayId}/reverse", ['reason' => 'denied'], ['Idempotency-Key' => 'fp10-br1-rev-tp'])->assertStatus(403);

        // Verify ZERO DB mutations occurred from all denied requests!
        $this->assertSame($payCountBefore, MerchantPayment::query()->forShop($shopA->id)->count());
        $this->assertSame($jeCountBefore, JournalEntry::query()->forShop($shopA->id)->count());
        $this->assertSame($trsBr1BalBefore, (int) $trsBr1->fresh()->balance_piasters);
        $this->assertSame(MerchantDocumentStatus::ACTIVE, MerchantPayment::findOrFail($shopPayId)->status);
        $this->assertSame(MerchantDocumentStatus::ACTIVE, MerchantPayment::findOrFail($br2TrsPayId)->status);

        // --- ASSERTIONS FOR AUTHORIZED BRANCH-2 ACCOUNTANT (CAN ACCESS BRANCH-2 RESOURCES, DENIED MULTI-BRANCH) ---
        $this->actingAs($accBr2)->getJson("/api/v1/settlements/{$br2SetId}")->assertStatus(200);
        $this->actingAs($accBr2)->getJson("/api/v1/ledger/journals/{$br2SetJeId}")->assertStatus(200);
        $this->actingAs($accBr2)->getJson("/api/v1/payments/{$shopPayId}")->assertStatus(200);
        $this->actingAs($accBr2)->getJson("/api/v1/payments/{$br2TrsPayId}")->assertStatus(200);
        $this->actingAs($accBr2)->getJson("/api/v1/ledger/journals/{$multiSetJeId}")->assertStatus(403);

        $br2NewPayId = (int) $this->actingAs($accBr2)->postJson("/api/v1/merchants/{$mId}/payments", [
            'amount_piasters' => 200_000,
            'settlement_id' => $br2SetId,
            'treasury_id' => $trsBr2->id,
        ], ['Idempotency-Key' => 'fp10-br2-own-pay'])->assertStatus(201)->json('data.id');

        $this->actingAs($accBr2)->postJson("/api/v1/payments/{$br2NewPayId}/reverse", ['reason' => 'br2 own reversal'], ['Idempotency-Key' => 'fp10-br2-own-rev'])->assertStatus(200);

        // --- ASSERTIONS FOR OWNER & ALL-BRANCH ACCOUNTANT ---
        $this->actingAs($ownerA)->getJson("/api/v1/ledger/journals/{$br2SetJeId}")->assertStatus(200);
        $this->actingAs($ownerA)->getJson("/api/v1/ledger/journals/{$multiSetJeId}")->assertStatus(200);
        $this->actingAs($ownerA)->getJson("/api/v1/payments/{$shopPayId}")->assertStatus(200);

        // --- ASSERTIONS FOR BRANCHLESS SHOP B (ZERO BRANCHES, FULL WORKFLOW UNAFFECTED) ---
        $this->actingAs($accB)->postJson('/api/v1/periods', ['business_date' => '2026-12-01'], ['Idempotency-Key' => 'fp10-b-p1'])->assertStatus(201);
        $mBId = (int) $this->actingAs($accB)->postJson('/api/v1/merchants', ['code' => 'MRC-B', 'name' => 'Branchless Merchant'], ['Idempotency-Key' => 'fp10-b-m1'])->assertStatus(201)->json('data.id');

        $this->actingAs($ownerB)->postJson('/api/v1/inventory/consignments', [
            'receipt_number' => 'CON-B-01',
            'merchant_id' => $mBId,
            'merchant_code' => 'MRC-B',
            'merchant_name' => 'Branchless Merchant',
            'items' => [['code' => 'CON-B-I1', 'name' => 'Branchless Consigned', 'karat' => 21, 'weight_mg' => 5_000, 'price_piasters' => 2_500_000]],
        ], ['Idempotency-Key' => 'fp10-b-con'])->assertStatus(201);
        $this->actingAs($ownerB)->postJson('/api/v1/sales', ['item_codes' => ['CON-B-I1']], ['Idempotency-Key' => 'fp10-b-sale'])->assertStatus(201);
        $itemB = GoldItem::query()->forShop($shopB->id)->where('code', 'CON-B-I1')->firstOrFail();

        $setB = $this->actingAs($accB)->postJson("/api/v1/merchants/{$mBId}/settlements", [
            'gold_item_ids' => [$itemB->id],
            'rate_piasters_per_gram' => 400_000,
        ], ['Idempotency-Key' => 'fp10-b-set'])->assertStatus(201)->json('data');
        $payB = $this->actingAs($accB)->postJson("/api/v1/merchants/{$mBId}/payments", [
            'amount_piasters' => 1_000_000,
            'settlement_id' => $setB['id'],
        ], ['Idempotency-Key' => 'fp10-b-pay'])->assertStatus(201)->json('data');

        $this->assertNull(JournalEntry::findOrFail((int) $setB['journal_entry_id'])->branch_id);
        $this->actingAs($accB)->getJson("/api/v1/ledger/journals/{$setB['journal_entry_id']}")->assertStatus(200);
        $this->actingAs($accB)->getJson("/api/v1/payments/{$payB['id']}")->assertStatus(200);
        $this->actingAs($accB)->postJson("/api/v1/payments/{$payB['id']}/reverse", ['reason' => 'branchless rev'], ['Idempotency-Key' => 'fp10-b-payrev'])->assertStatus(200);
        $this->assertSame(0, Branch::query()->where('shop_id', $shopB->id)->count());
    }

    /**
     * F-P3-11:
     * - Rejects zero-net 2-account wash and partial self-offsetting manual journals (422 SELF_OFFSETTING_JOURNAL_ENTRY).
     * - Preserves legitimate split-memo, multi-karat, and dual-unit manual adjustments.
     * - Duplicate manual reversal deterministically returns 409 ALREADY_REVERSED (never INSUFFICIENT_*_FOR_REVERSAL).
     * - Inactive treasury on payment reversal emits neutral merchant-payment message.
     */
    public function test_f_p3_11_manual_journal_hygiene_and_deterministic_already_reversed_precedence(): void
    {
        [$shopA, $br1, , , $accAllA] = $this->createTwoBranchFixture('FP11-A');

        $this->actingAs($accAllA)->postJson('/api/v1/periods', ['business_date' => '2026-12-01'], ['Idempotency-Key' => 'fp11-p1'])->assertStatus(201);
        $mId = (int) $this->actingAs($accAllA)->postJson('/api/v1/merchants', ['code' => 'MRC-FP11', 'name' => 'Hygiene Merchant'], ['Idempotency-Key' => 'fp11-m1'])->assertStatus(201)->json('data.id');

        $goldAsset = LedgerAccount::query()->forShop($shopA->id)->where('account_role', LedgerAccountRole::GOLD_INVENTORY_ASSET->value)->firstOrFail();
        $makingExp = LedgerAccount::query()->forShop($shopA->id)->where('account_role', LedgerAccountRole::MAKING_CHARGES_EXPENSE->value)->firstOrFail();
        $mrcGold = LedgerAccount::query()->forShop($shopA->id)->where('merchant_id', $mId)->where('account_role', LedgerAccountRole::MERCHANT_PAYABLE_GOLD->value)->firstOrFail();
        $mrcMoney = LedgerAccount::query()->forShop($shopA->id)->where('merchant_id', $mId)->where('account_role', LedgerAccountRole::MERCHANT_PAYABLE_MONEY->value)->firstOrFail();

        // 1. Two-account zero-net gold wash -> 422 SELF_OFFSETTING_JOURNAL_ENTRY, 0 rows persisted
        $this->actingAs($accAllA)->postJson('/api/v1/ledger/journals', [
            'description' => 'Zero-net wash attempt',
            'lines' => [
                ['ledger_account_id' => $mrcGold->id, 'debit_mg' => 10_000, 'karat' => 21],
                ['ledger_account_id' => $mrcGold->id, 'credit_mg' => 10_000, 'karat' => 21],
                ['ledger_account_id' => $goldAsset->id, 'debit_mg' => 1_000, 'karat' => 21],
                ['ledger_account_id' => $goldAsset->id, 'credit_mg' => 1_000, 'karat' => 21],
            ],
        ], ['Idempotency-Key' => 'fp11-wash-gold'])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'SELF_OFFSETTING_JOURNAL_ENTRY');

        // 2. Partial self-offsetting money wash -> 422 SELF_OFFSETTING_JOURNAL_ENTRY
        $this->actingAs($accAllA)->postJson('/api/v1/ledger/journals', [
            'description' => 'Partial money wash attempt',
            'lines' => [
                ['ledger_account_id' => $makingExp->id, 'debit_piasters' => 100_000],
                ['ledger_account_id' => $makingExp->id, 'credit_piasters' => 50_000],
                ['ledger_account_id' => $mrcMoney->id, 'credit_piasters' => 50_000],
            ],
        ], ['Idempotency-Key' => 'fp11-wash-money'])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'SELF_OFFSETTING_JOURNAL_ENTRY');

        $this->assertSame(0, JournalEntry::query()->forShop($shopA->id)->count());
        $this->assertSame(0, JournalLine::query()->forShop($shopA->id)->count());

        // 3. Legitimate split-memo & multi-karat manual adjustment succeeds!
        $validJeId = (int) $this->actingAs($accAllA)->postJson('/api/v1/ledger/journals', [
            'description' => 'Legitimate split-memo multi-karat adjustment',
            'lines' => [
                ['ledger_account_id' => $goldAsset->id, 'debit_mg' => 6_000, 'karat' => 21, 'memo' => 'Lot A'],
                ['ledger_account_id' => $goldAsset->id, 'debit_mg' => 4_000, 'karat' => 21, 'memo' => 'Lot B'],
                ['ledger_account_id' => $mrcGold->id, 'credit_mg' => 10_000, 'karat' => 21],
                ['ledger_account_id' => $goldAsset->id, 'debit_mg' => 5_000, 'karat' => 18],
                ['ledger_account_id' => $mrcGold->id, 'credit_mg' => 5_000, 'karat' => 18],
                ['ledger_account_id' => $makingExp->id, 'debit_piasters' => 200_000],
                ['ledger_account_id' => $mrcMoney->id, 'credit_piasters' => 200_000],
            ],
        ], ['Idempotency-Key' => 'fp11-valid'])->assertStatus(201)->json('data.id');

        // 4. First reversal succeeds (balance returns to 0); second reversal MUST return 409 ALREADY_REVERSED (not INSUFFICIENT_*)!
        $this->actingAs($accAllA)->postJson("/api/v1/ledger/journals/{$validJeId}/reverse", [
            'reason' => 'First manual reversal',
        ], ['Idempotency-Key' => 'fp11-rev-1'])->assertStatus(201);

        $this->actingAs($accAllA)->postJson("/api/v1/ledger/journals/{$validJeId}/reverse", [
            'reason' => 'Second manual reversal attempt',
        ], ['Idempotency-Key' => 'fp11-rev-2'])
            ->assertStatus(409)
            ->assertJsonPath('error_code', 'ALREADY_REVERSED');

        // 5. Neutral treasury-inactive message on payment reversal
        $this->actingAs($accAllA)->postJson("/api/v1/merchants/{$mId}/purchases", [
            'gold_weight_mg' => 0, 'making_charges_piasters' => 500_000,
        ], ['Idempotency-Key' => 'fp11-pur'])->assertStatus(201);
        $trs = Treasury::factory()->forBranch($shopA->id, $br1->id, 'TRS-FP11')->create(['balance_piasters' => 1_000_000]);
        $payId = (int) $this->actingAs($accAllA)->postJson("/api/v1/merchants/{$mId}/payments", [
            'amount_piasters' => 200_000,
            'treasury_id' => $trs->id,
        ], ['Idempotency-Key' => 'fp11-pay'])->assertStatus(201)->json('data.id');
        $trs->update(['is_active' => false]);

        $revInact = $this->actingAs($accAllA)->postJson("/api/v1/payments/{$payId}/reverse", ['reason' => 'test'], ['Idempotency-Key' => 'fp11-payrev'])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'TREASURY_INACTIVE');
        $this->assertStringNotContainsString('cannot record sales', (string) $revInact->json('message'));
    }

    /**
     * F-P3-12:
     * - Per-karat trial balance detects cross-karat DB discrepancies (even when aggregate mg totals match) and blocks closing.
     * - Multi-branch, multi-karat merchant & period statements preserve exact shop-level aggregate balances
     *   while redacting other branches' invoice/item/settlement/payment descriptions & IDs for branch-restricted callers.
     */
    public function test_f_p3_12_per_karat_trial_balance_and_branch_scoped_statement_isolation(): void
    {
        [$shopA, $br1, $br2, $ownerA, $accAllA, $accBr1, $accBr2, $cashBr1, $cashBr2] = $this->createTwoBranchFixture('FP12-A');

        $trsBr1 = Treasury::factory()->forBranch($shopA->id, $br1->id, 'TRS-FP12-B1')->create(['balance_piasters' => 20_000_000]);
        $trsBr2 = Treasury::factory()->forBranch($shopA->id, $br2->id, 'TRS-FP12-B2')->create(['balance_piasters' => 20_000_000]);

        $day1Id = (int) $this->actingAs($accAllA)->postJson('/api/v1/periods', ['business_date' => '2026-12-01'], ['Idempotency-Key' => 'fp12-p1'])->assertStatus(201)->json('data.id');
        $mId = (int) $this->actingAs($accAllA)->postJson('/api/v1/merchants', ['code' => 'MRC-FP12', 'name' => 'Multi Branch Karat Merchant'], ['Idempotency-Key' => 'fp12-m1'])->assertStatus(201)->json('data.id');

        // Shop-level 24k purchase
        $this->actingAs($accAllA)->postJson("/api/v1/merchants/{$mId}/purchases", [
            'karat' => 24, 'gold_weight_mg' => 10_000, 'making_charges_piasters' => 100_000,
        ], ['Idempotency-Key' => 'fp12-pur-24k'])->assertStatus(201);

        // Branch 1: 18k consignment sale + Branch 1 treasury payment
        $this->actingAs($ownerA)->postJson('/api/v1/inventory/consignments', [
            'receipt_number' => 'CON-FP12-B1',
            'merchant_id' => $mId,
            'merchant_code' => 'MRC-FP12',
            'merchant_name' => 'Multi Branch Karat Merchant',
            'items' => [['code' => 'CON-B1-ALPHA-18K', 'name' => 'B1 18k Ring', 'karat' => 18, 'weight_mg' => 4_000, 'price_piasters' => 2_000_000]],
        ], ['Idempotency-Key' => 'fp12-con-b1', 'X-Branch-Id' => (string) $br1->id])->assertStatus(201);
        $this->actingAs($cashBr1)->postJson('/api/v1/sales', ['item_codes' => ['CON-B1-ALPHA-18K']], ['Idempotency-Key' => 'fp12-sale-b1', 'X-Branch-Id' => (string) $br1->id])->assertStatus(201);
        $b1PayNum = (string) $this->actingAs($accAllA)->postJson("/api/v1/merchants/{$mId}/payments", [
            'amount_piasters' => 50_000, 'treasury_id' => $trsBr1->id,
        ], ['Idempotency-Key' => 'fp12-pay-b1'])->assertStatus(201)->json('data.payment_number');

        // Branch 2: 21k consignment sale + settlement + Branch 2 treasury payment
        $this->actingAs($ownerA)->postJson('/api/v1/inventory/consignments', [
            'receipt_number' => 'CON-FP12-B2',
            'merchant_id' => $mId,
            'merchant_code' => 'MRC-FP12',
            'merchant_name' => 'Multi Branch Karat Merchant',
            'items' => [['code' => 'CON-B2-OMEGA-21K', 'name' => 'B2 21k Necklace', 'karat' => 21, 'weight_mg' => 8_000, 'price_piasters' => 4_000_000]],
        ], ['Idempotency-Key' => 'fp12-con-b2', 'X-Branch-Id' => (string) $br2->id])->assertStatus(201);
        $this->actingAs($cashBr2)->postJson('/api/v1/sales', ['item_codes' => ['CON-B2-OMEGA-21K']], ['Idempotency-Key' => 'fp12-sale-b2', 'X-Branch-Id' => (string) $br2->id])->assertStatus(201);
        $itemB2 = GoldItem::query()->forShop($shopA->id)->where('code', 'CON-B2-OMEGA-21K')->firstOrFail();

        $b2Set = $this->actingAs($accAllA)->postJson("/api/v1/merchants/{$mId}/settlements", [
            'gold_item_ids' => [$itemB2->id],
            'rate_piasters_per_gram' => 400_000,
        ], ['Idempotency-Key' => 'fp12-set-b2'])->assertStatus(201)->json('data');

        $b2PayNum = (string) $this->actingAs($accAllA)->postJson("/api/v1/merchants/{$mId}/payments", [
            'amount_piasters' => 1_000_000, 'settlement_id' => $b2Set['id'], 'treasury_id' => $trsBr2->id,
        ], ['Idempotency-Key' => 'fp12-pay-b2'])->assertStatus(201)->json('data.payment_number');

        // 1. Check GET /api/v1/ledger/accounts returns per-karat trial balance (18k, 21k, 24k all balanced!)
        $accountsRes = $this->actingAs($ownerA)->getJson('/api/v1/ledger/accounts')->assertStatus(200);
        $accountsRes->assertJsonPath('data.trial_balance.is_balanced', true)
            ->assertJsonPath('data.trial_balance.karat_trial_balance_verified', true)
            ->assertJsonPath('data.trial_balance.gold_by_karat.18.is_balanced', true)
            ->assertJsonPath('data.trial_balance.gold_by_karat.21.is_balanced', true)
            ->assertJsonPath('data.trial_balance.gold_by_karat.24.is_balanced', true);

        // 2. Compare statements: Owner vs Branch-1 Accountant vs Branch-2 Accountant
        $ownerStmt = $this->actingAs($ownerA)->getJson("/api/v1/merchants/{$mId}/statement")->assertStatus(200)->json('data');
        $br1Stmt = $this->actingAs($accBr1)->getJson("/api/v1/merchants/{$mId}/statement")->assertStatus(200)->json('data');
        $br2Stmt = $this->actingAs($accBr2)->getJson("/api/v1/merchants/{$mId}/statement")->assertStatus(200)->json('data');

        // Aggregate balances match identically across all authorized viewers & reconcile 100%
        $this->assertSame($ownerStmt['balances'], $br1Stmt['balances']);
        $this->assertSame($ownerStmt['balances'], $br2Stmt['balances']);
        $this->assertTrue($br1Stmt['reconciled_with_lines']);
        $this->assertTrue($br2Stmt['reconciled_with_lines']);
        $this->assertFalse($ownerStmt['branch_scope_filtered']);
        $this->assertSame(0, $ownerStmt['redacted_other_branch_entries_count']);

        // Branch-1 sees Branch-1 & shop-level entries, ZERO Branch-2 item/settlement/payment identifiers!
        $this->assertTrue($br1Stmt['branch_scope_filtered']);
        $this->assertSame(3, $br1Stmt['redacted_other_branch_entries_count']);
        $br1Json = json_encode($br1Stmt['entries'], JSON_THROW_ON_ERROR);
        $this->assertStringContainsString('CON-B1-ALPHA-18K', $br1Json);
        $this->assertStringContainsString($b1PayNum, $br1Json);
        $this->assertStringNotContainsString('CON-B2-OMEGA-21K', $br1Json);
        $this->assertStringNotContainsString((string) $b2Set['settlement_number'], $br1Json);
        $this->assertStringNotContainsString($b2PayNum, $br1Json);

        // Branch-2 sees Branch-2 & shop-level entries, ZERO Branch-1 item/payment identifiers!
        $this->assertTrue($br2Stmt['branch_scope_filtered']);
        $this->assertSame(2, $br2Stmt['redacted_other_branch_entries_count']);
        $br2Json = json_encode($br2Stmt['entries'], JSON_THROW_ON_ERROR);
        $this->assertStringContainsString('CON-B2-OMEGA-21K', $br2Json);
        $this->assertStringContainsString($b2PayNum, $br2Json);
        $this->assertStringNotContainsString('CON-B1-ALPHA-18K', $br2Json);
        $this->assertStringNotContainsString($b1PayNum, $br2Json);

        // 3. Close Day 1 -> verify CLOSED period statement ALSO redacts Branch-2 entries for Branch-1 while keeping integrity_verified = true!
        $this->actingAs($accAllA)->postJson("/api/v1/periods/{$day1Id}/close", [], ['Idempotency-Key' => 'fp12-close-1'])->assertStatus(200);

        $br1ClosedStmt = $this->actingAs($accBr1)->getJson("/api/v1/periods/{$day1Id}/statement?merchant_id={$mId}")->assertStatus(200)->json('data');
        $ownerClosedStmt = $this->actingAs($ownerA)->getJson("/api/v1/periods/{$day1Id}/statement?merchant_id={$mId}")->assertStatus(200)->json('data');

        $this->assertTrue($br1ClosedStmt['integrity_verified']);
        $this->assertTrue($ownerClosedStmt['integrity_verified']);
        $this->assertTrue($br1ClosedStmt['branch_scope_filtered']);
        $this->assertSame(3, $br1ClosedStmt['redacted_other_branch_entries_count']);
        $this->assertStringNotContainsString('CON-B2-OMEGA-21K', json_encode($br1ClosedStmt['merchant_statements'], JSON_THROW_ON_ERROR));
        $this->assertStringContainsString('CON-B2-OMEGA-21K', json_encode($ownerClosedStmt['merchant_statements'], JSON_THROW_ON_ERROR));

        // Stored DailyClosing in DB was NEVER mutated by branch redaction!
        $storedClosing = DailyClosing::query()->forShop($shopA->id)->where('business_period_id', $day1Id)->firstOrFail();
        $this->assertStringContainsString('CON-B2-OMEGA-21K', (string) $storedClosing->getRawOriginal('merchant_statements'));

        // 4. Cross-karat trial balance tamper detection: open Day 2, tamper 1 gold line karat 24 -> 18 -> MUST fail verifyShopTrialBalance AND block close!
        $day2Id = (int) $this->actingAs($accAllA)->postJson('/api/v1/periods', ['business_date' => '2026-12-02'], ['Idempotency-Key' => 'fp12-p2'])->assertStatus(201)->json('data.id');
        $this->actingAs($accAllA)->postJson("/api/v1/merchants/{$mId}/purchases", [
            'karat' => 24, 'gold_weight_mg' => 5_000, 'making_charges_piasters' => 0,
        ], ['Idempotency-Key' => 'fp12-d2-pur'])->assertStatus(201);

        $line24 = JournalLine::query()->forShop($shopA->id)->where('merchant_id', $mId)->where('karat', 24)->where('credit_mg', 5_000)->firstOrFail();
        DB::table('journal_lines')->where('id', $line24->id)->update(['karat' => 18]);

        $tb = app(LedgerAccountService::class)->verifyShopTrialBalance($shopA->id);
        $this->assertSame($tb['total_debit_mg'], $tb['total_credit_mg']); // aggregate mg still equal!
        $this->assertFalse($tb['karat_trial_balance_verified']);
        $this->assertFalse($tb['is_balanced']);
        $this->assertFalse($tb['gold_by_karat'][18]['is_balanced']);
        $this->assertFalse($tb['gold_by_karat'][24]['is_balanced']);

        // Closing Day 2 while cross-karat imbalanced MUST fail cleanly with 409!
        $this->actingAs($accAllA)->postJson("/api/v1/periods/{$day2Id}/close", [], ['Idempotency-Key' => 'fp12-close-tampered'])
            ->assertStatus(409);
    }

    /**
     * F-P3-13:
     * DailyClosingResource must enforce viewer-scoped branch redaction across ALL period endpoints
     * (GET /v1/periods, GET /v1/periods/{id}, POST /v1/periods/close, POST /v1/periods/{id}/close,
     * AND cross-user idempotency replays) for Branch-1 Accountant, Branch-1 Manager, Branch-2 Accountant,
     * while preserving full visibility for All-Branch Owner & branchless users and keeping stored DB snapshots immutable.
     */
    public function test_f_p3_13_daily_closing_resource_redacts_cross_branch_entries_across_all_period_endpoints_and_replays(): void
    {
        [$shopA, $br1, $br2, $ownerA, $accAllA, $accBr1, $accBr2, $cashBr1, $cashBr2] = $this->createTwoBranchFixture('FP13-A');
        [$shopB, $ownerB, $accB] = $this->createBranchlessShopFixture('FP13-B');

        $mgrBr1 = User::factory()->forShop($shopA)->create(['all_branches_access' => false]);
        $mgrBr1->assignRole(RoleName::MANAGER->value);
        BranchUser::query()->create(['shop_id' => $shopA->id, 'branch_id' => $br1->id, 'user_id' => $mgrBr1->id, 'is_default' => true, 'is_active' => true]);

        $trsShop = Treasury::factory()->create([
            'shop_id' => $shopA->id,
            'branch_id' => null,
            'code' => 'TRS-FP13-SHOP',
            'balance_piasters' => 50_000_000,
        ]);
        $trsBr1 = Treasury::factory()->forBranch($shopA->id, $br1->id, 'TRS-FP13-B1')->create(['balance_piasters' => 50_000_000]);

        $day1Id = (int) $this->actingAs($ownerA)->postJson('/api/v1/periods', ['business_date' => '2026-12-01'], ['Idempotency-Key' => 'fp13-p1'])->assertStatus(201)->json('data.id');
        $mId = (int) $this->actingAs($ownerA)->postJson('/api/v1/merchants', ['code' => 'MRC-FP13', 'name' => 'Closing Redaction Merchant'], ['Idempotency-Key' => 'fp13-m1'])->assertStatus(201)->json('data.id');

        // Shop-level purchase
        $this->actingAs($ownerA)->postJson("/api/v1/merchants/{$mId}/purchases", [
            'purchase_number' => 'PUR-FP13-SHOP',
            'karat' => 21,
            'gold_weight_mg' => 50_000,
            'making_charges_piasters' => 500_000,
        ], ['Idempotency-Key' => 'fp13-pur-shop'])->assertStatus(201);

        // Branch 1 consignment sale + Branch 1 payment
        $this->actingAs($ownerA)->postJson('/api/v1/inventory/consignments', [
            'receipt_number' => 'CON-FP13-B1',
            'merchant_id' => $mId,
            'merchant_code' => 'MRC-FP13',
            'merchant_name' => 'Closing Redaction Merchant',
            'items' => [['code' => 'FP13-B1-VISIBLE', 'name' => 'B1 Ring', 'karat' => 21, 'weight_mg' => 5_000, 'price_piasters' => 2_500_000]],
        ], ['Idempotency-Key' => 'fp13-con-b1', 'X-Branch-Id' => (string) $br1->id])->assertStatus(201);
        $this->actingAs($cashBr1)->postJson('/api/v1/sales', ['item_codes' => ['FP13-B1-VISIBLE']], ['Idempotency-Key' => 'fp13-sale-b1', 'X-Branch-Id' => (string) $br1->id])->assertStatus(201);
        $this->actingAs($accBr1)->postJson("/api/v1/merchants/{$mId}/payments", [
            'payment_number' => 'PAY-FP13-B1-VISIBLE',
            'amount_piasters' => 100_000,
            'treasury_id' => $trsBr1->id,
        ], ['Idempotency-Key' => 'fp13-pay-b1'])->assertStatus(201);

        // Branch 2 consignment sale + Branch 2 settlement + shop-level payment linked to BR2 settlement + BR2 manual journal
        $this->actingAs($ownerA)->postJson('/api/v1/inventory/consignments', [
            'receipt_number' => 'CON-FP13-B2',
            'merchant_id' => $mId,
            'merchant_code' => 'MRC-FP13',
            'merchant_name' => 'Closing Redaction Merchant',
            'items' => [['code' => 'FP13-B2-SECRET-ITEM', 'name' => 'B2 Secret Necklace', 'karat' => 21, 'weight_mg' => 12_000, 'price_piasters' => 6_000_000]],
        ], ['Idempotency-Key' => 'fp13-con-b2', 'X-Branch-Id' => (string) $br2->id])->assertStatus(201);
        $this->actingAs($cashBr2)->postJson('/api/v1/sales', ['item_codes' => ['FP13-B2-SECRET-ITEM']], ['Idempotency-Key' => 'fp13-sale-b2', 'X-Branch-Id' => (string) $br2->id])->assertStatus(201);
        $itemB2 = GoldItem::query()->forShop($shopA->id)->where('code', 'FP13-B2-SECRET-ITEM')->firstOrFail();

        $setB2Id = (int) $this->actingAs($ownerA)->postJson("/api/v1/merchants/{$mId}/settlements", [
            'settlement_number' => 'SET-FP13-B2-SECRET',
            'gold_item_ids' => [$itemB2->id],
            'rate_piasters_per_gram' => 420_000,
        ], ['Idempotency-Key' => 'fp13-set-b2'])->assertStatus(201)->json('data.id');

        $this->actingAs($ownerA)->postJson("/api/v1/merchants/{$mId}/payments", [
            'payment_number' => 'PAY-FP13-B2-SECRET',
            'amount_piasters' => 1_000_000,
            'settlement_id' => $setB2Id,
            'treasury_id' => $trsShop->id,
        ], ['Idempotency-Key' => 'fp13-pay-b2'])->assertStatus(201);

        $makingExp = LedgerAccount::query()->forShop($shopA->id)->where('account_role', LedgerAccountRole::MAKING_CHARGES_EXPENSE->value)->firstOrFail();
        $apMoney = LedgerAccount::query()->forShop($shopA->id)->where('merchant_id', $mId)->where('account_role', LedgerAccountRole::MERCHANT_PAYABLE_MONEY->value)->firstOrFail();

        $this->actingAs($ownerA)->postJson('/api/v1/ledger/journals', [
            'entry_number' => 'JE-FP13-B2-MANUAL',
            'description' => 'FP13 Secret Branch 2 Manual Memo',
            'merchant_id' => $mId,
            'branch_id' => $br2->id,
            'lines' => [
                ['ledger_account_id' => $makingExp->id, 'debit_piasters' => 50_000],
                ['ledger_account_id' => $apMoney->id, 'credit_piasters' => 50_000],
            ],
        ], ['Idempotency-Key' => 'fp13-man-b2'])->assertStatus(201);

        // Close Day 1 as Owner
        $ownerCloseRes = $this->actingAs($ownerA)->postJson("/api/v1/periods/{$day1Id}/close", ['notes' => 'Day 1 Close'], ['Idempotency-Key' => 'fp13-close-d1-owner'])
            ->assertStatus(200);
        $ownerGoldAgg = (int) $ownerCloseRes->json('data.daily_closing.total_merchant_payable_gold_mg');
        $ownerMoneyAgg = (int) $ownerCloseRes->json('data.daily_closing.total_merchant_payable_money_piasters');

        $br2Secrets = [
            'FP13-B2-SECRET-ITEM',
            'SET-FP13-B2-SECRET',
            'PAY-FP13-B2-SECRET',
            'JE-FP13-B2-MANUAL',
            'FP13 Secret Branch 2 Manual Memo',
        ];
        $br1Secrets = ['FP13-B1-VISIBLE', 'PAY-FP13-B1-VISIBLE'];

        // 1. Branch-1 Accountant & Branch-1 Manager on GET /v1/periods and GET /v1/periods/{day1Id}
        foreach ([$accBr1, $mgrBr1] as $br1User) {
            $idxRes = $this->actingAs($br1User)->getJson('/api/v1/periods')->assertStatus(200);
            $showRes = $this->actingAs($br1User)->getJson("/api/v1/periods/{$day1Id}")->assertStatus(200);

            foreach ([$idxRes->json('data.0.daily_closing'), $showRes->json('data.daily_closing')] as $closingJson) {
                $encoded = json_encode($closingJson, JSON_THROW_ON_ERROR);
                $this->assertTrue($closingJson['branch_scope_filtered']);
                $this->assertSame(4, $closingJson['redacted_other_branch_entries_count']);
                $this->assertSame($ownerGoldAgg, $closingJson['total_merchant_payable_gold_mg']);
                $this->assertSame($ownerMoneyAgg, $closingJson['total_merchant_payable_money_piasters']);
                $this->assertStringContainsString('PUR-FP13-SHOP', $encoded);
                $this->assertStringContainsString('FP13-B1-VISIBLE', $encoded);
                $this->assertStringContainsString('PAY-FP13-B1-VISIBLE', $encoded);

                foreach ($br2Secrets as $secret) {
                    $this->assertStringNotContainsString($secret, $encoded);
                }

                // Redacted entries MUST null out journal_entry_id, entry_number, source_type, source_id, reversed_entry_id
                foreach ($closingJson['merchant_statements'][0]['period_entries'] as $entry) {
                    if ($entry['is_redacted_other_branch']) {
                        $this->assertNull($entry['journal_entry_id']);
                        $this->assertNull($entry['entry_number']);
                        $this->assertNull($entry['source_type']);
                        $this->assertNull($entry['source_id']);
                        $this->assertNull($entry['reversed_entry_id']);
                        $this->assertSame('Other branch ledger movement (redacted)', $entry['description']);
                    }
                }
            }
        }

        // 2. Branch-2 Accountant sees Branch-2 & shop-level entries, ZERO Branch-1 identifiers
        $br2ShowClosing = $this->actingAs($accBr2)->getJson("/api/v1/periods/{$day1Id}")->assertStatus(200)->json('data.daily_closing');
        $br2Encoded = json_encode($br2ShowClosing, JSON_THROW_ON_ERROR);
        $this->assertTrue($br2ShowClosing['branch_scope_filtered']);
        $this->assertSame(2, $br2ShowClosing['redacted_other_branch_entries_count']);
        foreach ($br2Secrets as $secret) {
            $this->assertStringContainsString($secret, $br2Encoded);
        }
        foreach ($br1Secrets as $secret) {
            $this->assertStringNotContainsString($secret, $br2Encoded);
        }

        // 3. Owner with all-branch access sees ALL entries unredacted
        $ownerShowClosing = $this->actingAs($ownerA)->getJson("/api/v1/periods/{$day1Id}")->assertStatus(200)->json('data.daily_closing');
        $ownerEncoded = json_encode($ownerShowClosing, JSON_THROW_ON_ERROR);
        $this->assertFalse($ownerShowClosing['branch_scope_filtered']);
        $this->assertSame(0, $ownerShowClosing['redacted_other_branch_entries_count']);
        foreach (array_merge($br1Secrets, $br2Secrets) as $token) {
            $this->assertStringContainsString($token, $ownerEncoded);
        }

        // 4. Cross-user idempotency replay: Branch-1 Accountant replaying Owner's Day 1 close key MUST STILL be redacted!
        $replayRes = $this->actingAs($accBr1)->postJson("/api/v1/periods/{$day1Id}/close", ['notes' => 'Day 1 Close'], ['Idempotency-Key' => 'fp13-close-d1-owner'])
            ->assertStatus(200)
            ->assertHeader('X-Idempotency-Replayed', 'true');
        $replayEncoded = json_encode($replayRes->json('data'), JSON_THROW_ON_ERROR);
        foreach ($br2Secrets as $secret) {
            $this->assertStringNotContainsString($secret, $replayEncoded);
        }
        $this->assertTrue($replayRes->json('data.daily_closing.branch_scope_filtered'));
        $this->assertTrue($replayRes->json('data.closed_period.daily_closing.branch_scope_filtered'));

        // 5. POST /v1/periods/close (closeCurrent) by Branch-1 Accountant on Day 2 MUST redact Day 2 Branch-2 entries
        $this->actingAs($ownerA)->postJson('/api/v1/periods', ['business_date' => '2026-12-02'], ['Idempotency-Key' => 'fp13-p2'])->assertStatus(201);
        $this->actingAs($ownerA)->postJson('/api/v1/ledger/journals', [
            'entry_number' => 'JE-FP13-D2-B2-SECRET',
            'description' => 'Day 2 Secret B2 Memo',
            'merchant_id' => $mId,
            'branch_id' => $br2->id,
            'lines' => [
                ['ledger_account_id' => $makingExp->id, 'debit_piasters' => 20_000],
                ['ledger_account_id' => $apMoney->id, 'credit_piasters' => 20_000],
            ],
        ], ['Idempotency-Key' => 'fp13-man-d2'])->assertStatus(201);

        $closeCurrentRes = $this->actingAs($accBr1)->postJson('/api/v1/periods/close', ['notes' => 'Day 2 close'], ['Idempotency-Key' => 'fp13-close-d2-br1'])
            ->assertStatus(200);
        $closeCurrentEncoded = json_encode($closeCurrentRes->json('data'), JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('JE-FP13-D2-B2-SECRET', $closeCurrentEncoded);
        $this->assertStringNotContainsString('Day 2 Secret B2 Memo', $closeCurrentEncoded);
        $this->assertSame(1, $closeCurrentRes->json('data.daily_closing.redacted_other_branch_entries_count'));

        // 6. POST /v1/periods/{day3Id}/close by Branch-1 Accountant on Day 3 MUST redact Day 3 Branch-2 entries
        $day3Id = (int) $this->actingAs($ownerA)->postJson('/api/v1/periods', ['business_date' => '2026-12-03'], ['Idempotency-Key' => 'fp13-p3'])->assertStatus(201)->json('data.id');
        $this->actingAs($ownerA)->postJson('/api/v1/ledger/journals', [
            'entry_number' => 'JE-FP13-D3-B2-SECRET',
            'description' => 'Day 3 Secret B2 Memo',
            'merchant_id' => $mId,
            'branch_id' => $br2->id,
            'lines' => [
                ['ledger_account_id' => $makingExp->id, 'debit_piasters' => 30_000],
                ['ledger_account_id' => $apMoney->id, 'credit_piasters' => 30_000],
            ],
        ], ['Idempotency-Key' => 'fp13-man-d3'])->assertStatus(201);

        $closeByIdRes = $this->actingAs($accBr1)->postJson("/api/v1/periods/{$day3Id}/close", ['notes' => 'Day 3 close'], ['Idempotency-Key' => 'fp13-close-d3-br1'])
            ->assertStatus(200);
        $closeByIdEncoded = json_encode($closeByIdRes->json('data'), JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('JE-FP13-D3-B2-SECRET', $closeByIdEncoded);
        $this->assertStringNotContainsString('Day 3 Secret B2 Memo', $closeByIdEncoded);
        $this->assertSame(1, $closeByIdRes->json('data.daily_closing.redacted_other_branch_entries_count'));

        // 7. Stored historical DailyClosing in DB was NEVER mutated and integrity checksum remains verified
        $storedD1 = DailyClosing::query()->forShop($shopA->id)->where('business_period_id', $day1Id)->firstOrFail();
        $this->assertStringContainsString('FP13-B2-SECRET-ITEM', (string) $storedD1->getRawOriginal('merchant_statements'));
        $this->actingAs($ownerA)->getJson("/api/v1/periods/{$day1Id}/statement")->assertStatus(200)->assertJsonPath('data.integrity_verified', true);

        // 8. Branchless Shop B continues working cleanly without false redaction
        $day1BId = (int) $this->actingAs($accB)->postJson('/api/v1/periods', ['business_date' => '2026-12-01'], ['Idempotency-Key' => 'fp13-pb1'])->assertStatus(201)->json('data.id');
        $mBId = (int) $this->actingAs($accB)->postJson('/api/v1/merchants', ['code' => 'MRC-FP13-B', 'name' => 'Branchless Supplier'], ['Idempotency-Key' => 'fp13-mb1'])->assertStatus(201)->json('data.id');
        $this->actingAs($accB)->postJson("/api/v1/merchants/{$mBId}/purchases", [
            'purchase_number' => 'PUR-FP13-BRANCHLESS',
            'karat' => 21,
            'gold_weight_mg' => 10_000,
            'making_charges_piasters' => 50_000,
        ], ['Idempotency-Key' => 'fp13-pur-b'])->assertStatus(201);
        $this->actingAs($accB)->postJson("/api/v1/periods/{$day1BId}/close", [], ['Idempotency-Key' => 'fp13-close-b'])->assertStatus(200);

        $bShowClosing = $this->actingAs($accB)->getJson("/api/v1/periods/{$day1BId}")->assertStatus(200)->json('data.daily_closing');
        $this->assertFalse($bShowClosing['branch_scope_filtered']);
        $this->assertSame(0, $bShowClosing['redacted_other_branch_entries_count']);
        $this->assertStringContainsString('PUR-FP13-BRANCHLESS', json_encode($bShowClosing, JSON_THROW_ON_ERROR));
    }

    /**
     * F-P3-14:
     * Cross-branch validation error oracles must return 403 BRANCH_ACCESS_DENIED before any validation
     * that could leak unauthorized item codes or deactivated branch codes, with zero partial writes
     * and full preservation of authorized branch workflows.
     */
    public function test_f_p3_14_cross_branch_validation_error_oracles_return_403_without_leaking_item_or_branch_codes(): void
    {
        [$shopA, $br1, $br2, $ownerA, $accAllA, $accBr1, $accBr2, $cashBr1, $cashBr2] = $this->createTwoBranchFixture('FP14-A');

        $br3 = Branch::factory()->create(['shop_id' => $shopA->id, 'code' => 'BR-03', 'is_active' => true]);
        $br2Off = Branch::factory()->create(['shop_id' => $shopA->id, 'code' => 'BR-02-OFF', 'is_active' => false]);

        $trsBr2 = Treasury::factory()->forBranch($shopA->id, $br2->id, 'TRS-FP14-B2')->create(['balance_piasters' => 20_000_000]);
        $trsBr2Off = Treasury::factory()->forBranch($shopA->id, $br2Off->id, 'TRS-FP14-OFF')->create(['balance_piasters' => 20_000_000]);

        $this->actingAs($ownerA)->postJson('/api/v1/periods', ['business_date' => '2026-12-01'], ['Idempotency-Key' => 'fp14-p1'])->assertStatus(201);
        $mId = (int) $this->actingAs($ownerA)->postJson('/api/v1/merchants', ['code' => 'MRC-FP14', 'name' => 'Oracle Shield Merchant'], ['Idempotency-Key' => 'fp14-m1'])->assertStatus(201)->json('data.id');
        $this->actingAs($ownerA)->postJson("/api/v1/merchants/{$mId}/purchases", [
            'karat' => 21,
            'gold_weight_mg' => 50_000,
            'making_charges_piasters' => 1_000_000,
        ], ['Idempotency-Key' => 'fp14-pur'])->assertStatus(201);

        // Unauthorized Branch-2 shop-owned available item
        $br2OwnedItem = GoldItem::query()->create([
            'shop_id' => $shopA->id,
            'branch_id' => $br2->id,
            'location_type' => InventoryLocationType::BRANCH,
            'code' => 'BR2-OWNED-SECRET-CODE',
            'name' => 'Private Branch 2 Ring',
            'karat' => 21,
            'weight_mg' => 10_000,
            'price_piasters' => 4_500_000,
            'ownership_type' => OwnershipType::SHOP_OWNED,
            'status' => GoldItemStatus::AVAILABLE,
            'created_by' => $ownerA->id,
        ]);

        // Unauthorized Branch-2 -> Branch-3 in-transit shop-owned item (gold_items.branch_id = null)
        $transfer = BranchTransfer::query()->create([
            'shop_id' => $shopA->id,
            'transfer_number' => 'TRF-FP14-23',
            'from_branch_id' => $br2->id,
            'to_branch_id' => $br3->id,
            'status' => BranchTransferStatus::IN_TRANSIT,
            'created_by' => $ownerA->id,
            'dispatched_at' => now(),
        ]);
        $transitItem = GoldItem::query()->create([
            'shop_id' => $shopA->id,
            'branch_id' => null,
            'in_transit_transfer_id' => $transfer->id,
            'location_type' => InventoryLocationType::IN_TRANSIT,
            'code' => 'BR23-TRANSIT-SECRET-CODE',
            'name' => 'Private In-Transit Bangle',
            'karat' => 21,
            'weight_mg' => 8_000,
            'price_piasters' => 3_600_000,
            'ownership_type' => OwnershipType::SHOP_OWNED,
            'status' => GoldItemStatus::IN_TRANSIT,
            'created_by' => $ownerA->id,
        ]);

        // Also seed a legitimate sold Branch-2 consignment item for authorized Branch-2 workflow check
        $this->actingAs($ownerA)->postJson('/api/v1/inventory/consignments', [
            'receipt_number' => 'CON-FP14-B2',
            'merchant_id' => $mId,
            'merchant_code' => 'MRC-FP14',
            'merchant_name' => 'Oracle Shield Merchant',
            'items' => [['code' => 'FP14-B2-CONSIGN', 'name' => 'B2 Consigned Piece', 'karat' => 21, 'weight_mg' => 5_000, 'price_piasters' => 2_500_000]],
        ], ['Idempotency-Key' => 'fp14-con-b2', 'X-Branch-Id' => (string) $br2->id])->assertStatus(201);
        $this->actingAs($cashBr2)->postJson('/api/v1/sales', ['item_codes' => ['FP14-B2-CONSIGN']], ['Idempotency-Key' => 'fp14-sale-b2', 'X-Branch-Id' => (string) $br2->id])->assertStatus(201);
        $br2ConsignItem = GoldItem::query()->forShop($shopA->id)->where('code', 'FP14-B2-CONSIGN')->firstOrFail();

        $settlementsBefore = MerchantSettlement::query()->forShop($shopA->id)->count();
        $paymentsBefore = MerchantPayment::query()->forShop($shopA->id)->count();
        $journalsBefore = JournalEntry::query()->forShop($shopA->id)->count();

        // 1. Branch-1 Accountant probing Branch-2 shop-owned item -> 403 BRANCH_ACCESS_DENIED, zero item code leakage
        $ownedProbe = $this->actingAs($accBr1)->postJson("/api/v1/merchants/{$mId}/settlements", [
            'rate_piasters_per_gram' => 420_000,
            'gold_item_ids' => [$br2OwnedItem->id],
        ], ['Idempotency-Key' => 'fp14-probe-owned'])
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'BRANCH_ACCESS_DENIED');
        $this->assertStringNotContainsString('BR2-OWNED-SECRET-CODE', (string) $ownedProbe->getContent());

        // 2. Branch-1 Accountant probing Branch-2->Branch-3 in-transit item -> 403 BRANCH_ACCESS_DENIED, zero item code leakage
        $transitProbe = $this->actingAs($accBr1)->postJson("/api/v1/merchants/{$mId}/settlements", [
            'rate_piasters_per_gram' => 420_000,
            'gold_item_ids' => [$transitItem->id],
        ], ['Idempotency-Key' => 'fp14-probe-transit'])
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'BRANCH_ACCESS_DENIED');
        $this->assertStringNotContainsString('BR23-TRANSIT-SECRET-CODE', (string) $transitProbe->getContent());

        // 3. Branch-1 Accountant probing deactivated unauthorized branch treasury -> 403 BRANCH_ACCESS_DENIED, zero branch code leakage
        $offTrsProbe = $this->actingAs($accBr1)->postJson("/api/v1/merchants/{$mId}/payments", [
            'amount_piasters' => 50_000,
            'treasury_id' => $trsBr2Off->id,
        ], ['Idempotency-Key' => 'fp14-probe-off-trs'])
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'BRANCH_ACCESS_DENIED');
        $this->assertStringNotContainsString('BR-02-OFF', (string) $offTrsProbe->getContent());

        // 4. Branch-1 Accountant probing deactivated unauthorized branch on manual journal -> 403 BRANCH_ACCESS_DENIED
        $makingExp = LedgerAccount::query()->forShop($shopA->id)->where('account_role', LedgerAccountRole::MAKING_CHARGES_EXPENSE->value)->firstOrFail();
        $apMoney = LedgerAccount::query()->forShop($shopA->id)->where('merchant_id', $mId)->where('account_role', LedgerAccountRole::MERCHANT_PAYABLE_MONEY->value)->firstOrFail();
        $offJournalProbe = $this->actingAs($accBr1)->postJson('/api/v1/ledger/journals', [
            'description' => 'Probe inactive unauthorized branch',
            'merchant_id' => $mId,
            'branch_id' => $br2Off->id,
            'lines' => [
                ['ledger_account_id' => $makingExp->id, 'debit_piasters' => 10_000],
                ['ledger_account_id' => $apMoney->id, 'credit_piasters' => 10_000],
            ],
        ], ['Idempotency-Key' => 'fp14-probe-off-je'])
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'BRANCH_ACCESS_DENIED');
        $this->assertStringNotContainsString('BR-02-OFF', (string) $offJournalProbe->getContent());

        // Confirm ZERO partial writes after all 4 denied operations
        $this->assertSame($settlementsBefore, MerchantSettlement::query()->forShop($shopA->id)->count());
        $this->assertSame($paymentsBefore, MerchantPayment::query()->forShop($shopA->id)->count());
        $this->assertSame($journalsBefore, JournalEntry::query()->forShop($shopA->id)->count());

        // 5. Authorized workflows preserved:
        //    - Owner with all-branch access still gets domain 422 for inactive branch treasury
        //    - Branch-2 Accountant still settles Branch-2 consignment item & pays from Branch-2 treasury cleanly
        $this->actingAs($ownerA)->postJson("/api/v1/merchants/{$mId}/payments", [
            'amount_piasters' => 50_000,
            'treasury_id' => $trsBr2Off->id,
        ], ['Idempotency-Key' => 'fp14-owner-off-trs'])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'INVALID_LEDGER_OPERATION');

        $setId = (int) $this->actingAs($accBr2)->postJson("/api/v1/merchants/{$mId}/settlements", [
            'rate_piasters_per_gram' => 420_000,
            'gold_item_ids' => [$br2ConsignItem->id],
        ], ['Idempotency-Key' => 'fp14-br2-ok-set'])
            ->assertStatus(201)
            ->json('data.id');

        $this->actingAs($accBr2)->postJson("/api/v1/merchants/{$mId}/payments", [
            'amount_piasters' => 500_000,
            'settlement_id' => $setId,
            'treasury_id' => $trsBr2->id,
        ], ['Idempotency-Key' => 'fp14-br2-ok-pay'])
            ->assertStatus(201);
    }

    /**
     * @return array{0: Shop, 1: Branch, 2: Branch, 3: User, 4: User, 5: User, 6: User, 7: User, 8: User}
     */
    private function createTwoBranchFixture(string $code): array
    {
        $shop = Shop::factory()->branched()->create(['code' => $code]);
        ShopSetting::factory()->create(['shop_id' => $shop->id]);
        $br1 = Branch::factory()->create(['shop_id' => $shop->id, 'code' => 'BR-01', 'is_main' => true]);
        $br2 = Branch::factory()->create(['shop_id' => $shop->id, 'code' => 'BR-02', 'is_main' => false]);

        $owner = User::factory()->forShop($shop)->allBranches()->create();
        $owner->assignRole(RoleName::OWNER->value);
        $shop->update(['owner_user_id' => $owner->id]);

        $accAll = User::factory()->forShop($shop)->allBranches()->create();
        $accAll->assignRole(RoleName::ACCOUNTANT->value);

        $accBr1 = User::factory()->forShop($shop)->create(['all_branches_access' => false]);
        $accBr1->assignRole(RoleName::ACCOUNTANT->value);
        BranchUser::query()->create(['shop_id' => $shop->id, 'branch_id' => $br1->id, 'user_id' => $accBr1->id, 'is_default' => true, 'is_active' => true]);

        $accBr2 = User::factory()->forShop($shop)->create(['all_branches_access' => false]);
        $accBr2->assignRole(RoleName::ACCOUNTANT->value);
        BranchUser::query()->create(['shop_id' => $shop->id, 'branch_id' => $br2->id, 'user_id' => $accBr2->id, 'is_default' => true, 'is_active' => true]);

        $cashBr1 = User::factory()->forShop($shop)->create(['all_branches_access' => false]);
        $cashBr1->assignRole(RoleName::CASHIER->value);
        BranchUser::query()->create(['shop_id' => $shop->id, 'branch_id' => $br1->id, 'user_id' => $cashBr1->id, 'is_default' => true, 'is_active' => true]);

        $cashBr2 = User::factory()->forShop($shop)->create(['all_branches_access' => false]);
        $cashBr2->assignRole(RoleName::CASHIER->value);
        BranchUser::query()->create(['shop_id' => $shop->id, 'branch_id' => $br2->id, 'user_id' => $cashBr2->id, 'is_default' => true, 'is_active' => true]);

        return [$shop, $br1, $br2, $owner, $accAll, $accBr1, $accBr2, $cashBr1, $cashBr2];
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
