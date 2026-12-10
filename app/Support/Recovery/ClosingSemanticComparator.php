<?php

namespace App\Support\Recovery;

/**
 * DR-Q3 & RECOVERY-008: Holistic semantic comparator for daily closing snapshots.
 *
 * Compares authoritative business facts (invoice totals, journal counts, trial balance,
 * per-merchant opening/delta/closing gold & money balances, and per-entry ledger impacts)
 * rather than relying on primary-key equality alone when surrogate PKs are remapped.
 */
final class ClosingSemanticComparator
{
    /**
     * Compare a durable closing record against a live BusinessPeriodService::buildPeriodSnapshot() array.
     *
     * @param  array<string, mixed>  $actualSnapshot
     * @return list<array<string, mixed>> Empty list when semantically identical; structured diffs otherwise.
     */
    public static function compare(
        DurableClosingRecord $expected,
        array $actualSnapshot,
        IdRemapRegistry $idMap,
    ): array {
        $diffs = [];

        $scalarChecks = [
            'invoices_count' => [$expected->invoicesCount, (int) ($actualSnapshot['invoices_count'] ?? 0)],
            'invoices_total_piasters' => [$expected->invoicesTotalPiasters, (int) ($actualSnapshot['invoices_total_piasters'] ?? 0)],
            'journal_entries_count' => [$expected->journalEntriesCount, (int) ($actualSnapshot['journal_entries_count'] ?? 0)],
            'total_merchant_payable_gold_mg' => [$expected->totalMerchantPayableGoldMg, (int) ($actualSnapshot['total_merchant_payable_gold_mg'] ?? 0)],
            'total_merchant_payable_money_piasters' => [$expected->totalMerchantPayableMoneyPiasters, (int) ($actualSnapshot['total_merchant_payable_money_piasters'] ?? 0)],
        ];

        foreach ($scalarChecks as $field => [$expVal, $actVal]) {
            if ($expVal !== $actVal) {
                $diffs[] = [
                    'field' => $field,
                    'expected' => $expVal,
                    'actual' => $actVal,
                ];
            }
        }

        // Compare trial balance totals and per-karat balances.
        $expectedTb = is_array($expected->summaryPayload['trial_balance'] ?? null)
            ? $expected->summaryPayload['trial_balance']
            : [];
        $actualTb = is_array($actualSnapshot['trial_balance'] ?? null)
            ? $actualSnapshot['trial_balance']
            : [];

        foreach (['total_debit_piasters', 'total_credit_piasters', 'total_debit_mg', 'total_credit_mg'] as $tbField) {
            $expVal = (int) ($expectedTb[$tbField] ?? 0);
            $actVal = (int) ($actualTb[$tbField] ?? 0);
            if ($expVal !== $actVal) {
                $diffs[] = [
                    'field' => 'trial_balance.'.$tbField,
                    'expected' => $expVal,
                    'actual' => $actVal,
                ];
            }
        }

        if (! (bool) ($actualTb['is_balanced'] ?? false)) {
            $diffs[] = [
                'field' => 'trial_balance.is_balanced',
                'expected' => true,
                'actual' => false,
            ];
        }

        $expectedKarats = self::normalizeTrialBalanceKarats($expectedTb['gold_by_karat'] ?? []);
        $actualKarats = self::normalizeTrialBalanceKarats($actualTb['gold_by_karat'] ?? []);
        if ($expectedKarats !== $actualKarats) {
            $diffs[] = [
                'field' => 'trial_balance.gold_by_karat',
                'expected' => $expectedKarats,
                'actual' => $actualKarats,
            ];
        }

        // Compare merchant statements (mapped via id_map for merchants & journal_entries).
        $expectedMerchants = self::canonicalizeMerchantStatements($expected->merchantStatements, $idMap, applyRemap: true);
        $actualMerchants = self::canonicalizeMerchantStatements(
            is_array($actualSnapshot['merchant_statements'] ?? null) ? $actualSnapshot['merchant_statements'] : [],
            $idMap,
            applyRemap: false
        );

        if ($expectedMerchants !== $actualMerchants) {
            $diffs[] = [
                'field' => 'merchant_statements',
                'expected_merchants_count' => count($expectedMerchants),
                'actual_merchants_count' => count($actualMerchants),
                'expected' => $expectedMerchants,
                'actual' => $actualMerchants,
            ];
        }

        return $diffs;
    }

    /**
     * @return array<int, array{debit_mg: int, credit_mg: int, is_balanced: bool}>
     */
    private static function normalizeTrialBalanceKarats(mixed $goldByKarat): array
    {
        if (! is_array($goldByKarat)) {
            return [];
        }

        $out = [];
        foreach ($goldByKarat as $karat => $stats) {
            if (! is_array($stats)) {
                continue;
            }
            $debit = (int) ($stats['debit_mg'] ?? 0);
            $credit = (int) ($stats['credit_mg'] ?? 0);
            if ($debit === 0 && $credit === 0) {
                continue;
            }
            $kInt = (int) ($stats['karat'] ?? $karat);
            $out[$kInt] = [
                'debit_mg' => $debit,
                'credit_mg' => $credit,
                'is_balanced' => (bool) ($stats['is_balanced'] ?? ($debit === $credit)),
            ];
        }
        ksort($out, SORT_NUMERIC);

        return $out;
    }

    /**
     * @param  list<array<string, mixed>>  $statements
     * @return array<int, array<string, mixed>>
     */
    private static function canonicalizeMerchantStatements(
        array $statements,
        IdRemapRegistry $idMap,
        bool $applyRemap,
    ): array {
        $rows = [];

        foreach ($statements as $row) {
            if (! is_array($row)) {
                continue;
            }

            $merchantId = (int) ($row['merchant_id'] ?? 0);
            if ($applyRemap && $merchantId > 0) {
                $merchantId = $idMap->resolve('merchants', $merchantId);
            }

            $openingGold = (int) ($row['opening_gold_payable_mg'] ?? 0);
            $deltaGold = (int) ($row['period_gold_delta_mg'] ?? 0);
            $closingGold = (int) ($row['closing_gold_payable_mg'] ?? 0);
            $openingMoney = (int) ($row['opening_money_payable_piasters'] ?? 0);
            $deltaMoney = (int) ($row['period_money_delta_piasters'] ?? 0);
            $closingMoney = (int) ($row['closing_money_payable_piasters'] ?? 0);

            $openingByKarat = self::normalizeKaratMap($row['opening_gold_payable_by_karat'] ?? []);
            $deltaByKarat = self::normalizeKaratMap($row['period_gold_delta_by_karat'] ?? []);
            $closingByKarat = self::normalizeKaratMap($row['closing_gold_payable_by_karat'] ?? []);

            $entries = [];
            foreach (is_array($row['period_entries'] ?? null) ? $row['period_entries'] : [] as $entry) {
                if (! is_array($entry)) {
                    continue;
                }
                $jeId = isset($entry['journal_entry_id']) && $entry['journal_entry_id'] !== null
                    ? (int) $entry['journal_entry_id']
                    : null;
                if ($applyRemap && $jeId !== null && $jeId > 0) {
                    $jeId = $idMap->resolve('journal_entries', $jeId);
                }

                $entries[] = [
                    'entry_number' => (string) ($entry['entry_number'] ?? ''),
                    'entry_type' => (string) ($entry['entry_type'] ?? ''),
                    'journal_entry_id' => $jeId,
                    'gold_delta_mg' => (int) ($entry['gold_delta_mg'] ?? 0),
                    'money_delta_piasters' => (int) ($entry['money_delta_piasters'] ?? 0),
                ];
            }

            usort($entries, static fn (array $a, array $b): int => strcmp($a['entry_number'], $b['entry_number']));

            $hasFootprint = $openingGold !== 0
                || $deltaGold !== 0
                || $closingGold !== 0
                || $openingMoney !== 0
                || $deltaMoney !== 0
                || $closingMoney !== 0
                || $openingByKarat !== []
                || $deltaByKarat !== []
                || $closingByKarat !== []
                || $entries !== [];

            if (! $hasFootprint) {
                continue;
            }

            $rows[$merchantId] = [
                'merchant_id' => $merchantId,
                'opening_gold_payable_mg' => $openingGold,
                'opening_gold_payable_by_karat' => $openingByKarat,
                'period_gold_delta_mg' => $deltaGold,
                'period_gold_delta_by_karat' => $deltaByKarat,
                'closing_gold_payable_mg' => $closingGold,
                'closing_gold_payable_by_karat' => $closingByKarat,
                'opening_money_payable_piasters' => $openingMoney,
                'period_money_delta_piasters' => $deltaMoney,
                'closing_money_payable_piasters' => $closingMoney,
                'period_entries' => $entries,
            ];
        }

        ksort($rows, SORT_NUMERIC);

        return $rows;
    }

    /**
     * @return array<int, int>
     */
    private static function normalizeKaratMap(mixed $map): array
    {
        if (! is_array($map)) {
            return [];
        }

        $out = [];
        foreach ($map as $karat => $mg) {
            if (is_array($mg) && isset($mg['karat'], $mg['mg'])) {
                $kInt = (int) $mg['karat'];
                $mgInt = (int) $mg['mg'];
            } else {
                $kInt = (int) $karat;
                $mgInt = (int) $mg;
            }
            if ($mgInt !== 0) {
                $out[$kInt] = $mgInt;
            }
        }
        ksort($out, SORT_NUMERIC);

        return $out;
    }
}
