<?php

namespace App\Services\Ledger;

use App\Enums\GoldItemStatus;
use App\Enums\LedgerAccountRole;
use App\Enums\LedgerAccountType;
use App\Enums\LedgerNormalBalance;
use App\Enums\LedgerUnit;
use App\Enums\OwnershipType;
use App\Models\GoldItem;
use App\Models\LedgerAccount;
use App\Models\Merchant;
use App\Models\Shop;
use Illuminate\Support\Facades\DB;

class LedgerAccountService
{
    /**
     * Provision (or retrieve) the 5 shop-level system ledger accounts inside an existing Shop X-lock.
     *
     * @return array<string, LedgerAccount>
     */
    public function ensureSystemAccounts(Shop $lockedShop): array
    {
        $definitions = [
            [
                'role' => LedgerAccountRole::GOLD_INVENTORY_ASSET,
                'code' => 'SYS-GOLD-INV',
                'name' => 'Gold Inventory Asset',
                'type' => LedgerAccountType::ASSET,
                'unit' => LedgerUnit::GOLD,
                'normal_balance' => LedgerNormalBalance::DEBIT,
            ],
            [
                'role' => LedgerAccountRole::MAKING_CHARGES_EXPENSE,
                'code' => 'SYS-MAKING-EXP',
                'name' => 'Making Charges Expense',
                'type' => LedgerAccountType::EXPENSE,
                'unit' => LedgerUnit::MONEY,
                'normal_balance' => LedgerNormalBalance::DEBIT,
            ],
            [
                'role' => LedgerAccountRole::CASH_TREASURY_ASSET,
                'code' => 'SYS-CASH-TREASURY',
                'name' => 'Cash & Treasury Clearing',
                'type' => LedgerAccountType::ASSET,
                'unit' => LedgerUnit::MONEY,
                'normal_balance' => LedgerNormalBalance::DEBIT,
            ],
            [
                'role' => LedgerAccountRole::GOLD_CONVERSION_CLEARING,
                'code' => 'SYS-GOLD-CONV',
                'name' => 'Gold-to-Money Conversion Clearing',
                'type' => LedgerAccountType::CLEARING,
                'unit' => LedgerUnit::DUAL,
                'normal_balance' => LedgerNormalBalance::DEBIT,
            ],
            [
                'role' => LedgerAccountRole::CONSIGNMENT_COST_CLEARING,
                'code' => 'SYS-CONSIGN-COST',
                'name' => 'Consignment Sale Payable Clearing',
                'type' => LedgerAccountType::EXPENSE,
                'unit' => LedgerUnit::DUAL,
                'normal_balance' => LedgerNormalBalance::DEBIT,
            ],
        ];

        $accounts = [];
        foreach ($definitions as $def) {
            /** @var LedgerAccount $account */
            $account = LedgerAccount::query()->firstOrCreate(
                [
                    'shop_id' => $lockedShop->id,
                    'merchant_id' => null,
                    'account_role' => $def['role']->value,
                ],
                [
                    'code' => $def['code'],
                    'name' => $def['name'],
                    'account_type' => $def['type'],
                    'unit' => $def['unit'],
                    'normal_balance' => $def['normal_balance'],
                    'karat' => null,
                    'is_system' => true,
                    'is_active' => true,
                ]
            );

            $accounts[$def['role']->value] = $account;
        }

        return $accounts;
    }

    /**
     * Provision (or retrieve) the merchant's gold and money payable accounts inside an existing Shop + Merchant X-lock.
     *
     * @return array{gold: LedgerAccount, money: LedgerAccount}
     */
    public function ensureMerchantPayableAccounts(Shop $lockedShop, Merchant $lockedMerchant): array
    {
        $goldCode = $this->buildMerchantAccountCode('AP-GOLD-', $lockedMerchant);
        $moneyCode = $this->buildMerchantAccountCode('AP-MONEY-', $lockedMerchant);

        /** @var LedgerAccount $goldAccount */
        $goldAccount = LedgerAccount::query()->firstOrCreate(
            [
                'shop_id' => $lockedShop->id,
                'merchant_id' => $lockedMerchant->id,
                'account_role' => LedgerAccountRole::MERCHANT_PAYABLE_GOLD->value,
            ],
            [
                'code' => $goldCode,
                'name' => substr($lockedMerchant->name.' - Gold Payable', 0, 150),
                'account_type' => LedgerAccountType::LIABILITY,
                'unit' => LedgerUnit::GOLD,
                'normal_balance' => LedgerNormalBalance::CREDIT,
                'karat' => (int) ($lockedShop->settings?->default_karat ?? 21),
                'is_system' => true,
                'is_active' => true,
            ]
        );

        /** @var LedgerAccount $moneyAccount */
        $moneyAccount = LedgerAccount::query()->firstOrCreate(
            [
                'shop_id' => $lockedShop->id,
                'merchant_id' => $lockedMerchant->id,
                'account_role' => LedgerAccountRole::MERCHANT_PAYABLE_MONEY->value,
            ],
            [
                'code' => $moneyCode,
                'name' => substr($lockedMerchant->name.' - Money Payable', 0, 150),
                'account_type' => LedgerAccountType::LIABILITY,
                'unit' => LedgerUnit::MONEY,
                'normal_balance' => LedgerNormalBalance::CREDIT,
                'karat' => null,
                'is_system' => true,
                'is_active' => true,
            ]
        );

        return [
            'gold' => $goldAccount,
            'money' => $moneyAccount,
        ];
    }

    /**
     * Derive a single merchant's gold (mg, total & per-karat) and money (piasters) payable balances
     * strictly from immutable journal_lines (LEDGER-005, LEDGER-014, F-P3-05).
     *
     * @return array{gold_payable_mg: int, gold_payable_by_karat: array<int, int>, money_payable_piasters: int}
     */
    public function deriveMerchantBalances(
        int $shopId,
        int $merchantId,
        ?int $upToPeriodNumber = null,
        ?int $exactPeriodId = null,
    ): array {
        $query = DB::table('journal_lines as jl')
            ->join('ledger_accounts as la', 'la.id', '=', 'jl.ledger_account_id')
            ->join('journal_entries as je', 'je.id', '=', 'jl.journal_entry_id')
            ->join('business_periods as bp', 'bp.id', '=', 'je.business_period_id')
            ->where('jl.shop_id', $shopId)
            ->where('jl.merchant_id', $merchantId)
            ->whereIn('la.account_role', [
                LedgerAccountRole::MERCHANT_PAYABLE_GOLD->value,
                LedgerAccountRole::MERCHANT_PAYABLE_MONEY->value,
            ]);

        if ($upToPeriodNumber !== null) {
            $query->where('bp.period_number', '<=', $upToPeriodNumber);
        }

        if ($exactPeriodId !== null) {
            $query->where('je.business_period_id', $exactPeriodId);
        }

        $row = $query->selectRaw(
            'COALESCE(SUM(CASE WHEN la.account_role = ? THEN CAST(jl.credit_mg AS SIGNED) - CAST(jl.debit_mg AS SIGNED) ELSE 0 END), 0) AS gold_payable_mg, '
            .'COALESCE(SUM(CASE WHEN la.account_role = ? THEN CAST(jl.credit_piasters AS SIGNED) - CAST(jl.debit_piasters AS SIGNED) ELSE 0 END), 0) AS money_payable_piasters',
            [
                LedgerAccountRole::MERCHANT_PAYABLE_GOLD->value,
                LedgerAccountRole::MERCHANT_PAYABLE_MONEY->value,
            ]
        )->first();

        $byKarat = $this->deriveMerchantGoldBalancesByKarat($shopId, $merchantId, $upToPeriodNumber, $exactPeriodId);

        return [
            'gold_payable_mg' => (int) ($row->gold_payable_mg ?? 0),
            'gold_payable_by_karat' => $byKarat,
            'money_payable_piasters' => (int) ($row->money_payable_piasters ?? 0),
        ];
    }

    /**
     * Derive per-karat gold payable balances (mg) for a single merchant strictly from journal_lines (F-P3-05).
     *
     * @return array<int, int> Map of karat => signed balance in mg (sorted ascending by karat; non-zero entries only)
     */
    public function deriveMerchantGoldBalancesByKarat(
        int $shopId,
        int $merchantId,
        ?int $upToPeriodNumber = null,
        ?int $exactPeriodId = null,
    ): array {
        $query = DB::table('journal_lines as jl')
            ->join('ledger_accounts as la', 'la.id', '=', 'jl.ledger_account_id')
            ->join('journal_entries as je', 'je.id', '=', 'jl.journal_entry_id')
            ->join('business_periods as bp', 'bp.id', '=', 'je.business_period_id')
            ->where('jl.shop_id', $shopId)
            ->where('jl.merchant_id', $merchantId)
            ->where('la.account_role', LedgerAccountRole::MERCHANT_PAYABLE_GOLD->value);

        if ($upToPeriodNumber !== null) {
            $query->where('bp.period_number', '<=', $upToPeriodNumber);
        }

        if ($exactPeriodId !== null) {
            $query->where('je.business_period_id', $exactPeriodId);
        }

        $rows = $query
            ->groupBy('jl.karat')
            ->orderBy('jl.karat')
            ->selectRaw('jl.karat, COALESCE(SUM(CAST(jl.credit_mg AS SIGNED) - CAST(jl.debit_mg AS SIGNED)), 0) AS gold_payable_mg')
            ->get();

        $byKarat = [];
        foreach ($rows as $row) {
            $balance = (int) $row->gold_payable_mg;
            if ($balance !== 0 && $row->karat !== null) {
                $byKarat[(int) $row->karat] = $balance;
            }
        }

        ksort($byKarat, SORT_NUMERIC);

        return $byKarat;
    }

    /**
     * Derive per-karat gold payable balances for all merchants of a shop strictly from journal_lines (F-P3-05).
     *
     * @return array<int, array<int, int>> Map of merchant_id => [karat => mg]
     */
    public function deriveAllMerchantGoldBalancesByKaratForShop(
        int $shopId,
        ?int $upToPeriodNumber = null,
        ?int $exactPeriodId = null,
    ): array {
        $query = DB::table('journal_lines as jl')
            ->join('ledger_accounts as la', 'la.id', '=', 'jl.ledger_account_id')
            ->join('journal_entries as je', 'je.id', '=', 'jl.journal_entry_id')
            ->join('business_periods as bp', 'bp.id', '=', 'je.business_period_id')
            ->where('jl.shop_id', $shopId)
            ->whereNotNull('jl.merchant_id')
            ->where('la.account_role', LedgerAccountRole::MERCHANT_PAYABLE_GOLD->value);

        if ($upToPeriodNumber !== null) {
            $query->where('bp.period_number', '<=', $upToPeriodNumber);
        }

        if ($exactPeriodId !== null) {
            $query->where('je.business_period_id', $exactPeriodId);
        }

        $rows = $query
            ->groupBy('jl.merchant_id', 'jl.karat')
            ->orderBy('jl.merchant_id')
            ->orderBy('jl.karat')
            ->selectRaw('jl.merchant_id, jl.karat, COALESCE(SUM(CAST(jl.credit_mg AS SIGNED) - CAST(jl.debit_mg AS SIGNED)), 0) AS gold_payable_mg')
            ->get();

        $result = [];
        foreach ($rows as $row) {
            $balance = (int) $row->gold_payable_mg;
            if ($balance !== 0 && $row->karat !== null) {
                $result[(int) $row->merchant_id][(int) $row->karat] = $balance;
            }
        }

        foreach ($result as $merchantId => $karatMap) {
            ksort($karatMap, SORT_NUMERIC);
            $result[$merchantId] = $karatMap;
        }

        return $result;
    }

    /**
     * Derive gold weight (mg) per karat currently reserved for sold consigned items awaiting item-linked settlement (F-P3-06).
     *
     * Must be called in canonical lock order (after merchants/settlements/payments/treasuries) when $lockForUpdate is true.
     *
     * @return array<int, int> Map of karat => reserved_weight_mg
     */
    public function derivePendingConsignmentGoldByKarat(
        int $shopId,
        int $merchantId,
        bool $lockForUpdate = false,
    ): array {
        $query = GoldItem::query()
            ->where('shop_id', $shopId)
            ->where('merchant_id', $merchantId)
            ->where('ownership_type', OwnershipType::CONSIGNMENT)
            ->where('status', GoldItemStatus::SOLD)
            ->where('consignment_settlement_status', 'pending_settlement')
            ->orderBy('id');

        if ($lockForUpdate) {
            $query->lockForUpdate();
        }

        $items = $query->get(['id', 'karat', 'weight_mg']);

        $reserved = [];
        foreach ($items as $item) {
            $karat = (int) $item->karat;
            $reserved[$karat] = ($reserved[$karat] ?? 0) + (int) $item->weight_mg;
        }

        ksort($reserved, SORT_NUMERIC);

        return $reserved;
    }

    /**
     * Derive balances for all merchants of a shop strictly from journal_lines.
     *
     * @return array<int, array{gold_payable_mg: int, gold_payable_by_karat: array<int, int>, money_payable_piasters: int}>
     */
    public function deriveAllMerchantBalancesForShop(
        int $shopId,
        ?int $upToPeriodNumber = null,
        ?int $exactPeriodId = null,
    ): array {
        $query = DB::table('journal_lines as jl')
            ->join('ledger_accounts as la', 'la.id', '=', 'jl.ledger_account_id')
            ->join('journal_entries as je', 'je.id', '=', 'jl.journal_entry_id')
            ->join('business_periods as bp', 'bp.id', '=', 'je.business_period_id')
            ->where('jl.shop_id', $shopId)
            ->whereNotNull('jl.merchant_id')
            ->whereIn('la.account_role', [
                LedgerAccountRole::MERCHANT_PAYABLE_GOLD->value,
                LedgerAccountRole::MERCHANT_PAYABLE_MONEY->value,
            ]);

        if ($upToPeriodNumber !== null) {
            $query->where('bp.period_number', '<=', $upToPeriodNumber);
        }

        if ($exactPeriodId !== null) {
            $query->where('je.business_period_id', $exactPeriodId);
        }

        $rows = $query
            ->groupBy('jl.merchant_id')
            ->selectRaw(
                'jl.merchant_id, '
                .'COALESCE(SUM(CASE WHEN la.account_role = ? THEN CAST(jl.credit_mg AS SIGNED) - CAST(jl.debit_mg AS SIGNED) ELSE 0 END), 0) AS gold_payable_mg, '
                .'COALESCE(SUM(CASE WHEN la.account_role = ? THEN CAST(jl.credit_piasters AS SIGNED) - CAST(jl.debit_piasters AS SIGNED) ELSE 0 END), 0) AS money_payable_piasters',
                [
                    LedgerAccountRole::MERCHANT_PAYABLE_GOLD->value,
                    LedgerAccountRole::MERCHANT_PAYABLE_MONEY->value,
                ]
            )
            ->get();

        $byKaratAll = $this->deriveAllMerchantGoldBalancesByKaratForShop($shopId, $upToPeriodNumber, $exactPeriodId);

        $result = [];
        foreach ($rows as $row) {
            $mId = (int) $row->merchant_id;
            $result[$mId] = [
                'gold_payable_mg' => (int) $row->gold_payable_mg,
                'gold_payable_by_karat' => $byKaratAll[$mId] ?? [],
                'money_payable_piasters' => (int) $row->money_payable_piasters,
            ];
        }

        return $result;
    }

    /**
     * Derive trial-balance totals for every ledger account in a shop.
     *
     * @return array<int, array{debit_piasters: int, credit_piasters: int, debit_mg: int, credit_mg: int}>
     */
    public function deriveAccountTotalsForShop(int $shopId, ?int $upToPeriodNumber = null): array
    {
        $query = DB::table('journal_lines as jl')
            ->join('journal_entries as je', 'je.id', '=', 'jl.journal_entry_id')
            ->join('business_periods as bp', 'bp.id', '=', 'je.business_period_id')
            ->where('jl.shop_id', $shopId);

        if ($upToPeriodNumber !== null) {
            $query->where('bp.period_number', '<=', $upToPeriodNumber);
        }

        $rows = $query
            ->groupBy('jl.ledger_account_id')
            ->selectRaw(
                'jl.ledger_account_id, '
                .'COALESCE(SUM(jl.debit_piasters), 0) AS debit_piasters, '
                .'COALESCE(SUM(jl.credit_piasters), 0) AS credit_piasters, '
                .'COALESCE(SUM(jl.debit_mg), 0) AS debit_mg, '
                .'COALESCE(SUM(jl.credit_mg), 0) AS credit_mg'
            )
            ->get();

        $result = [];
        foreach ($rows as $row) {
            $result[(int) $row->ledger_account_id] = [
                'debit_piasters' => (int) $row->debit_piasters,
                'credit_piasters' => (int) $row->credit_piasters,
                'debit_mg' => (int) $row->debit_mg,
                'credit_mg' => (int) $row->credit_mg,
            ];
        }

        return $result;
    }

    /**
     * Verify dual-unit AND per-karat trial balance across the entire shop ledger (or up to a specific period) (F-P3-12).
     *
     * Prevents cross-karat netting from hiding gold purity discrepancies (e.g., 18k credit vs 21k debit).
     *
     * @return array{
     *     total_debit_piasters: int,
     *     total_credit_piasters: int,
     *     total_debit_mg: int,
     *     total_credit_mg: int,
     *     gold_by_karat: array<int, array{debit_mg: int, credit_mg: int, is_balanced: bool}>,
     *     karat_trial_balance_verified: bool,
     *     is_balanced: bool
     * }
     */
    public function verifyShopTrialBalance(int $shopId, ?int $upToPeriodNumber = null): array
    {
        $query = DB::table('journal_lines as jl')
            ->join('journal_entries as je', 'je.id', '=', 'jl.journal_entry_id')
            ->join('business_periods as bp', 'bp.id', '=', 'je.business_period_id')
            ->where('jl.shop_id', $shopId);

        if ($upToPeriodNumber !== null) {
            $query->where('bp.period_number', '<=', $upToPeriodNumber);
        }

        $row = $query->selectRaw(
            'COALESCE(SUM(jl.debit_piasters), 0) AS total_debit_piasters, '
            .'COALESCE(SUM(jl.credit_piasters), 0) AS total_credit_piasters, '
            .'COALESCE(SUM(jl.debit_mg), 0) AS total_debit_mg, '
            .'COALESCE(SUM(jl.credit_mg), 0) AS total_credit_mg'
        )->first();

        $karatQuery = DB::table('journal_lines as jl')
            ->join('journal_entries as je', 'je.id', '=', 'jl.journal_entry_id')
            ->join('business_periods as bp', 'bp.id', '=', 'je.business_period_id')
            ->where('jl.shop_id', $shopId)
            ->where(static function ($builder): void {
                $builder->where('jl.debit_mg', '>', 0)
                    ->orWhere('jl.credit_mg', '>', 0);
            });

        if ($upToPeriodNumber !== null) {
            $karatQuery->where('bp.period_number', '<=', $upToPeriodNumber);
        }

        $karatRows = $karatQuery
            ->groupBy('jl.karat')
            ->orderBy('jl.karat')
            ->selectRaw(
                'jl.karat, COALESCE(SUM(jl.debit_mg), 0) AS debit_mg, COALESCE(SUM(jl.credit_mg), 0) AS credit_mg'
            )
            ->get();

        $goldByKarat = [];
        $karatTrialBalanceVerified = true;

        foreach ($karatRows as $karatRow) {
            $kDebit = (int) $karatRow->debit_mg;
            $kCredit = (int) $karatRow->credit_mg;

            if ($karatRow->karat === null) {
                $karatTrialBalanceVerified = false;

                continue;
            }

            $karat = (int) $karatRow->karat;
            $kBalanced = $kDebit === $kCredit;
            if (! $kBalanced) {
                $karatTrialBalanceVerified = false;
            }

            $goldByKarat[$karat] = [
                'debit_mg' => $kDebit,
                'credit_mg' => $kCredit,
                'is_balanced' => $kBalanced,
            ];
        }

        ksort($goldByKarat, SORT_NUMERIC);

        $debitPiasters = (int) ($row->total_debit_piasters ?? 0);
        $creditPiasters = (int) ($row->total_credit_piasters ?? 0);
        $debitMg = (int) ($row->total_debit_mg ?? 0);
        $creditMg = (int) ($row->total_credit_mg ?? 0);

        return [
            'total_debit_piasters' => $debitPiasters,
            'total_credit_piasters' => $creditPiasters,
            'total_debit_mg' => $debitMg,
            'total_credit_mg' => $creditMg,
            'gold_by_karat' => $goldByKarat,
            'karat_trial_balance_verified' => $karatTrialBalanceVerified,
            'is_balanced' => $debitPiasters === $creditPiasters
                && $debitMg === $creditMg
                && $karatTrialBalanceVerified,
        ];
    }

    private function buildMerchantAccountCode(string $prefix, Merchant $merchant): string
    {
        $base = strtoupper($prefix.$merchant->code);
        if (strlen($base) <= 64) {
            return $base;
        }

        $suffix = '-'.$merchant->id;

        return substr($base, 0, 64 - strlen($suffix)).$suffix;
    }
}
