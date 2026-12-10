<?php

namespace App\Support\Ledger;

use App\Models\GoldItem;
use App\Models\JournalEntry;
use App\Models\MerchantPayment;
use App\Models\MerchantSettlement;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Authoritative branch provenance resolver for Phase 3 ledger documents & journals (F-P3-10, F-P3-12).
 *
 * Derives originating branch IDs directly from linked business documents (invoices, consignment receipts,
 * settlement items, payments, and reversed entries) rather than trusting nullable branch_id columns alone.
 */
final class LedgerBranchProvenance
{
    /**
     * Resolve all active branch IDs authorized for a user within a shop.
     *
     * @return list<int>
     */
    public static function authorizedBranchIdsForUser(User $user, int $shopId): array
    {
        $ids = $user->activeBranches()
            ->wherePivot('shop_id', $shopId)
            ->pluck('branches.id')
            ->map(static fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();

        sort($ids, SORT_NUMERIC);

        return $ids;
    }

    /**
     * Determine whether $user may access a record with the given originating branch IDs.
     *
     * @param  list<int>  $requiredBranchIds
     * @param  list<int>|null  $preloadedAuthorizedBranchIds
     */
    public static function userCanAccessBranches(
        User $user,
        bool $shopHasBranches,
        array $requiredBranchIds,
        ?array $preloadedAuthorizedBranchIds = null,
    ): bool {
        if (! $shopHasBranches || $user->hasAllBranchesAccess() || $requiredBranchIds === []) {
            return true;
        }

        if ($preloadedAuthorizedBranchIds !== null) {
            foreach ($requiredBranchIds as $branchId) {
                if (! in_array($branchId, $preloadedAuthorizedBranchIds, true)) {
                    return false;
                }
            }

            return true;
        }

        foreach ($requiredBranchIds as $branchId) {
            if (! $user->hasBranchAccess($branchId)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Resolve originating branch IDs for a single MerchantSettlement from its settled consignment items.
     *
     * @return list<int> Sorted unique branch IDs (empty for pure shop-level or branchless settlements)
     */
    public static function resolveSettlementBranchIds(int $shopId, int $settlementId): array
    {
        return self::resolveSettlementsBranchIds($shopId, [$settlementId])[$settlementId] ?? [];
    }

    /**
     * Batch-resolve originating branch IDs for multiple MerchantSettlement IDs in a single SQL query.
     *
     * @param  list<int>  $settlementIds
     * @return array<int, list<int>>
     */
    public static function resolveSettlementsBranchIds(int $shopId, array $settlementIds): array
    {
        $uniqueIds = array_values(array_unique(array_map('intval', $settlementIds)));
        if ($uniqueIds === []) {
            return [];
        }

        $rows = DB::table('merchant_settlement_items as msi')
            ->join('gold_items as gi', static function ($join): void {
                $join->on('gi.id', '=', 'msi.gold_item_id')
                    ->on('gi.shop_id', '=', 'msi.shop_id');
            })
            ->leftJoin('invoice_items as ii', static function ($join): void {
                $join->on('ii.gold_item_id', '=', 'gi.id')
                    ->on('ii.shop_id', '=', 'gi.shop_id');
            })
            ->leftJoin('invoices as inv', static function ($join): void {
                $join->on('inv.id', '=', 'ii.invoice_id')
                    ->on('inv.shop_id', '=', 'ii.shop_id');
            })
            ->leftJoin('consignment_receipts as cr', static function ($join): void {
                $join->on('cr.id', '=', 'gi.consignment_receipt_id')
                    ->on('cr.shop_id', '=', 'gi.shop_id');
            })
            ->where('msi.shop_id', $shopId)
            ->whereIn('msi.merchant_settlement_id', $uniqueIds)
            ->selectRaw('msi.merchant_settlement_id, COALESCE(inv.branch_id, cr.branch_id) AS resolved_branch_id')
            ->get();

        $map = [];
        foreach ($uniqueIds as $id) {
            $map[$id] = [];
        }

        foreach ($rows as $row) {
            if ($row->resolved_branch_id !== null) {
                $map[(int) $row->merchant_settlement_id][] = (int) $row->resolved_branch_id;
            }
        }

        foreach ($map as $id => $branchIds) {
            $dedup = array_values(array_unique($branchIds));
            sort($dedup, SORT_NUMERIC);
            $map[$id] = $dedup;
        }

        return $map;
    }

    /**
     * Batch-resolve originating branch IDs for GoldItems (sale invoice branch preferred, falling back to receipt branch).
     *
     * @param  list<int>  $goldItemIds
     * @return array<int, list<int>>
     */
    public static function resolveGoldItemsBranchIds(int $shopId, array $goldItemIds): array
    {
        $uniqueIds = array_values(array_unique(array_map('intval', $goldItemIds)));
        if ($uniqueIds === []) {
            return [];
        }

        $rows = DB::table('gold_items as gi')
            ->leftJoin('invoice_items as ii', static function ($join): void {
                $join->on('ii.gold_item_id', '=', 'gi.id')
                    ->on('ii.shop_id', '=', 'gi.shop_id');
            })
            ->leftJoin('invoices as inv', static function ($join): void {
                $join->on('inv.id', '=', 'ii.invoice_id')
                    ->on('inv.shop_id', '=', 'ii.shop_id');
            })
            ->leftJoin('consignment_receipts as cr', static function ($join): void {
                $join->on('cr.id', '=', 'gi.consignment_receipt_id')
                    ->on('cr.shop_id', '=', 'gi.shop_id');
            })
            ->where('gi.shop_id', $shopId)
            ->whereIn('gi.id', $uniqueIds)
            ->selectRaw('gi.id as gold_item_id, COALESCE(inv.branch_id, cr.branch_id) AS resolved_branch_id')
            ->get();

        $map = [];
        foreach ($uniqueIds as $id) {
            $map[$id] = [];
        }

        foreach ($rows as $row) {
            if ($row->resolved_branch_id !== null) {
                $map[(int) $row->gold_item_id][] = (int) $row->resolved_branch_id;
            }
        }

        foreach ($map as $id => $branchIds) {
            $dedup = array_values(array_unique($branchIds));
            sort($dedup, SORT_NUMERIC);
            $map[$id] = $dedup;
        }

        return $map;
    }

    /**
     * Resolve all branch IDs associated with a GoldItem for authorization checks before validation (F-P3-14).
     *
     * Precedence:
     * 1. Sold item -> sale invoice branch (authoritative selling branch)
     * 2. Currently located at a branch -> gold_items.branch_id (covers shop-owned & unsold consignment items)
     * 3. Currently in transit -> transfer from_branch_id & to_branch_id
     * 4. Fallback provenance -> consignment receipt, workshop order, or source scrap lot branch
     *
     * @return list<int> Sorted unique branch IDs
     */
    public static function resolveGoldItemAssociatedBranchIds(GoldItem $item): array
    {
        $invoiceBranchId = $item->invoiceItem?->invoice?->branch_id;
        if ($invoiceBranchId !== null) {
            return [(int) $invoiceBranchId];
        }

        if ($item->branch_id !== null) {
            return [(int) $item->branch_id];
        }

        if ($item->in_transit_transfer_id !== null && $item->inTransitTransfer !== null) {
            $transferBranches = [];
            if ($item->inTransitTransfer->from_branch_id !== null) {
                $transferBranches[] = (int) $item->inTransitTransfer->from_branch_id;
            }
            if ($item->inTransitTransfer->to_branch_id !== null) {
                $transferBranches[] = (int) $item->inTransitTransfer->to_branch_id;
            }
            $transferBranches = array_values(array_unique($transferBranches));
            sort($transferBranches, SORT_NUMERIC);

            if ($transferBranches !== []) {
                return $transferBranches;
            }
        }

        $fallbackBranchId = $item->consignmentReceipt?->branch_id
            ?? $item->workshopOrder?->branch_id
            ?? $item->sourceScrapLot?->branch_id;

        return $fallbackBranchId !== null ? [(int) $fallbackBranchId] : [];
    }

    /**
     * Resolve all originating branch IDs for a MerchantPayment (its treasury branch + its linked settlement's branches).
     *
     * @return list<int>
     */
    public static function resolvePaymentBranchIds(MerchantPayment $payment): array
    {
        $branchIds = [];
        if ($payment->branch_id !== null) {
            $branchIds[] = (int) $payment->branch_id;
        }

        if ($payment->settlement_id !== null) {
            $branchIds = array_merge(
                $branchIds,
                self::resolveSettlementBranchIds((int) $payment->shop_id, (int) $payment->settlement_id)
            );
        }

        $branchIds = array_values(array_unique($branchIds));
        sort($branchIds, SORT_NUMERIC);

        return $branchIds;
    }

    /**
     * Resolve originating branch IDs for a single JournalEntry from its own branch_id and linked documents.
     *
     * @return list<int>
     */
    public static function resolveJournalEntryBranchIds(JournalEntry $entry): array
    {
        return self::resolveJournalEntriesBranchIds((int) $entry->shop_id, [(int) $entry->id])[(int) $entry->id] ?? [];
    }

    /**
     * Batch-resolve originating branch IDs for multiple JournalEntry IDs without N+1 queries.
     *
     * Covers:
     * - direct journal_entries.branch_id
     * - linked MerchantSettlement -> merchant_settlement_items -> invoice / consignment_receipt branch(es)
     * - linked MerchantPayment -> payment.branch_id + payment.settlement -> settlement_items branch(es)
     * - linked GoldItem (CONSIGNMENT_SALE_PAYABLE) -> invoice / consignment_receipt branch
     * - linked reversed_entry_id provenance (for reversal journals)
     *
     * @param  list<int>  $journalEntryIds
     * @return array<int, list<int>>
     */
    public static function resolveJournalEntriesBranchIds(int $shopId, array $journalEntryIds): array
    {
        $uniqueIds = array_values(array_unique(array_map('intval', $journalEntryIds)));
        if ($uniqueIds === []) {
            return [];
        }

        $entries = DB::table('journal_entries')
            ->where('shop_id', $shopId)
            ->whereIn('id', $uniqueIds)
            ->get(['id', 'branch_id', 'source_type', 'source_id', 'reversed_entry_id'])
            ->keyBy('id');

        $reversedIds = [];
        foreach ($entries as $entry) {
            if ($entry->reversed_entry_id !== null && ! $entries->has((int) $entry->reversed_entry_id)) {
                $reversedIds[] = (int) $entry->reversed_entry_id;
            }
        }

        if ($reversedIds !== []) {
            $reversedRows = DB::table('journal_entries')
                ->where('shop_id', $shopId)
                ->whereIn('id', array_values(array_unique($reversedIds)))
                ->get(['id', 'branch_id', 'source_type', 'source_id', 'reversed_entry_id']);

            foreach ($reversedRows as $row) {
                $entries->put((int) $row->id, $row);
            }
        }

        $settlementMorph = (new MerchantSettlement)->getMorphClass();
        $paymentMorph = (new MerchantPayment)->getMorphClass();
        $goldItemMorph = (new GoldItem)->getMorphClass();

        $settlementIds = [];
        $paymentIds = [];
        $goldItemIds = [];

        foreach ($entries as $entry) {
            if ($entry->source_id === null) {
                continue;
            }

            if ($entry->source_type === $settlementMorph) {
                $settlementIds[] = (int) $entry->source_id;
            } elseif ($entry->source_type === $paymentMorph) {
                $paymentIds[] = (int) $entry->source_id;
            } elseif ($entry->source_type === $goldItemMorph) {
                $goldItemIds[] = (int) $entry->source_id;
            }
        }

        $paymentsById = [];
        if ($paymentIds !== []) {
            $paymentRows = DB::table('merchant_payments')
                ->where('shop_id', $shopId)
                ->whereIn('id', array_values(array_unique($paymentIds)))
                ->get(['id', 'branch_id', 'settlement_id']);

            foreach ($paymentRows as $pRow) {
                $paymentsById[(int) $pRow->id] = $pRow;
                if ($pRow->settlement_id !== null) {
                    $settlementIds[] = (int) $pRow->settlement_id;
                }
            }
        }

        $settlementBranches = self::resolveSettlementsBranchIds($shopId, $settlementIds);
        $goldItemBranches = self::resolveGoldItemsBranchIds($shopId, $goldItemIds);

        $resolveRowBranches = static function (object $entryRow) use (
            $settlementMorph,
            $paymentMorph,
            $goldItemMorph,
            $paymentsById,
            $settlementBranches,
            $goldItemBranches
        ): array {
            $ids = [];
            if ($entryRow->branch_id !== null) {
                $ids[] = (int) $entryRow->branch_id;
            }

            if ($entryRow->source_id !== null) {
                $srcId = (int) $entryRow->source_id;
                if ($entryRow->source_type === $settlementMorph) {
                    $ids = array_merge($ids, $settlementBranches[$srcId] ?? []);
                } elseif ($entryRow->source_type === $paymentMorph) {
                    $pRow = $paymentsById[$srcId] ?? null;
                    if ($pRow !== null) {
                        if ($pRow->branch_id !== null) {
                            $ids[] = (int) $pRow->branch_id;
                        }
                        if ($pRow->settlement_id !== null) {
                            $ids = array_merge($ids, $settlementBranches[(int) $pRow->settlement_id] ?? []);
                        }
                    }
                } elseif ($entryRow->source_type === $goldItemMorph) {
                    $ids = array_merge($ids, $goldItemBranches[$srcId] ?? []);
                }
            }

            return $ids;
        };

        $result = [];
        foreach ($uniqueIds as $id) {
            $entryRow = $entries->get($id);
            if ($entryRow === null) {
                $result[$id] = [];

                continue;
            }

            $ids = $resolveRowBranches($entryRow);

            if ($entryRow->reversed_entry_id !== null) {
                $origRow = $entries->get((int) $entryRow->reversed_entry_id);
                if ($origRow !== null) {
                    $ids = array_merge($ids, $resolveRowBranches($origRow));
                }
            }

            $ids = array_values(array_unique($ids));
            sort($ids, SORT_NUMERIC);
            $result[$id] = $ids;
        }

        return $result;
    }
}
