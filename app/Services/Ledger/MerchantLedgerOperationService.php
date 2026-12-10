<?php

namespace App\Services\Ledger;

use App\Enums\GoldItemStatus;
use App\Enums\JournalEntryType;
use App\Enums\LedgerAccountRole;
use App\Enums\MerchantDocumentStatus;
use App\Enums\OwnershipType;
use App\Enums\PaymentMethod;
use App\Exceptions\InactiveAccountException;
use App\Exceptions\LedgerException;
use App\Exceptions\TenantContextException;
use App\Models\Branch;
use App\Models\BranchUser;
use App\Models\BusinessPeriod;
use App\Models\GoldItem;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\Merchant;
use App\Models\MerchantPayment;
use App\Models\MerchantPurchase;
use App\Models\MerchantSettlement;
use App\Models\MerchantSettlementItem;
use App\Models\Shop;
use App\Models\Treasury;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Treasury\TreasuryMovementRecorder;
use App\Support\Ledger\LedgerBranchProvenance;
use App\Support\Math\ExactIntegerMath;
use App\Support\Tenancy\OperatingContext;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class MerchantLedgerOperationService
{
    public function __construct(
        private readonly LedgerAccountService $ledgerAccountService,
        private readonly JournalPostingService $journalPostingService,
        private readonly BusinessPeriodService $businessPeriodService,
        private readonly TreasuryMovementRecorder $treasuryMovementRecorder,
        private readonly AuditLogger $auditLogger,
    ) {}

    /**
     * Record a gold & making-charges purchase from a merchant in the active open period.
     *
     * Canonical lock order: shops -> users -> business_periods -> merchants.
     *
     * @param  array<string, mixed>  $data
     */
    public function recordPurchase(
        OperatingContext $context,
        Merchant $merchant,
        array $data,
        User $actor,
    ): MerchantPurchase {
        return DB::transaction(function () use ($context, $merchant, $data, $actor): MerchantPurchase {
            /** @var Shop $lockedShop */
            $lockedShop = Shop::query()->with('settings')->lockForUpdate()->findOrFail($context->shopId);

            if (! $lockedShop->isOperational()) {
                throw TenantContextException::inactiveShop();
            }

            $lockedActor = $this->lockAndValidateActor($lockedShop, $actor);
            $lockedPeriod = $this->businessPeriodService->resolveAndLockOpenPeriod($lockedShop);
            $lockedMerchant = $this->lockAndValidateMerchant($lockedShop, (int) $merchant->id, requireActive: true);

            $goldWeightMg = (int) ($data['gold_weight_mg'] ?? 0);
            $makingChargesPiasters = (int) ($data['making_charges_piasters'] ?? 0);
            $karat = (int) ($data['karat'] ?? ($lockedShop->settings?->default_karat ?? 21));

            if ($goldWeightMg <= 0 && $makingChargesPiasters <= 0) {
                throw LedgerException::invalidOperation('Purchase must specify a positive gold_weight_mg or making_charges_piasters.');
            }

            $systemAccounts = $this->ledgerAccountService->ensureSystemAccounts($lockedShop);
            $merchantAccounts = $this->ledgerAccountService->ensureMerchantPayableAccounts($lockedShop, $lockedMerchant);

            $purchaseNumber = $this->resolveDocumentNumber(
                modelClass: MerchantPurchase::class,
                shopId: $lockedShop->id,
                column: 'purchase_number',
                prefix: 'PUR',
                label: 'Purchase number',
                requested: $data['purchase_number'] ?? null,
            );

            $purchase = MerchantPurchase::query()->create([
                'shop_id' => $lockedShop->id,
                'merchant_id' => $lockedMerchant->id,
                'business_period_id' => $lockedPeriod->id,
                'purchase_number' => $purchaseNumber,
                'karat' => $karat,
                'gold_weight_mg' => $goldWeightMg,
                'making_charges_piasters' => $makingChargesPiasters,
                'status' => MerchantDocumentStatus::ACTIVE,
                'notes' => isset($data['notes']) ? trim((string) $data['notes']) : null,
                'created_by' => $lockedActor->id,
            ]);

            $lines = [];
            if ($goldWeightMg > 0) {
                $lines[] = [
                    'ledger_account_id' => (int) $systemAccounts[LedgerAccountRole::GOLD_INVENTORY_ASSET->value]->id,
                    'debit_mg' => $goldWeightMg,
                    'karat' => $karat,
                    'memo' => "Gold purchase {$purchaseNumber} ({$karat}k)",
                ];
                $lines[] = [
                    'ledger_account_id' => (int) $merchantAccounts['gold']->id,
                    'credit_mg' => $goldWeightMg,
                    'karat' => $karat,
                    'memo' => "Payable gold to {$lockedMerchant->code} ({$purchaseNumber})",
                ];
            }

            if ($makingChargesPiasters > 0) {
                $lines[] = [
                    'ledger_account_id' => (int) $systemAccounts[LedgerAccountRole::MAKING_CHARGES_EXPENSE->value]->id,
                    'debit_piasters' => $makingChargesPiasters,
                    'memo' => "Making charges {$purchaseNumber}",
                ];
                $lines[] = [
                    'ledger_account_id' => (int) $merchantAccounts['money']->id,
                    'credit_piasters' => $makingChargesPiasters,
                    'memo' => "Payable making charges to {$lockedMerchant->code} ({$purchaseNumber})",
                ];
            }

            $journal = $this->journalPostingService->postWithinTransaction(
                lockedShop: $lockedShop,
                lockedOpenPeriod: $lockedPeriod,
                entryType: JournalEntryType::MERCHANT_PURCHASE,
                description: "Merchant purchase {$purchaseNumber} from {$lockedMerchant->name}",
                lines: $lines,
                lockedActor: $lockedActor,
                merchantId: (int) $lockedMerchant->id,
                source: $purchase,
                metadata: [
                    'purchase_number' => $purchaseNumber,
                    'karat' => $karat,
                    'gold_weight_mg' => $goldWeightMg,
                    'making_charges_piasters' => $makingChargesPiasters,
                ],
            );

            $purchase->update(['journal_entry_id' => $journal->id]);

            $this->auditLogger->log(
                action: 'ledger.merchant_purchase.created',
                auditable: $purchase,
                shopId: $lockedShop->id,
                actor: $lockedActor,
                newValues: [
                    'purchase_number' => $purchaseNumber,
                    'merchant_id' => (int) $lockedMerchant->id,
                    'business_period_id' => (int) $lockedPeriod->id,
                    'karat' => $karat,
                    'gold_weight_mg' => $goldWeightMg,
                    'making_charges_piasters' => $makingChargesPiasters,
                    'journal_entry_id' => (int) $journal->id,
                ],
            );

            return $purchase->fresh(['merchant', 'businessPeriod', 'journalEntry.lines.ledgerAccount']);
        }, 5);
    }

    /**
     * Reverse an active merchant purchase in the current active open period (F-P3-01).
     *
     * Verifies merchant balances remain non-negative (per-karat unreserved gold payable and money payable)
     * before posting an exact mirror reversal journal and transitioning merchant_purchases to REVERSED.
     *
     * Canonical lock order: shops -> users -> business_periods -> merchants -> merchant_purchases -> gold_items -> journal_entries.
     *
     * @param  array<string, mixed>  $data
     */
    public function reversePurchase(
        OperatingContext $context,
        MerchantPurchase $purchase,
        array $data,
        User $actor,
    ): MerchantPurchase {
        return DB::transaction(function () use ($context, $purchase, $data, $actor): MerchantPurchase {
            /** @var Shop $lockedShop */
            $lockedShop = Shop::query()->lockForUpdate()->findOrFail($context->shopId);

            if (! $lockedShop->isOperational()) {
                throw TenantContextException::inactiveShop();
            }

            $lockedActor = $this->lockAndValidateActor($lockedShop, $actor);
            $lockedOpenPeriod = $this->businessPeriodService->resolveAndLockOpenPeriod($lockedShop);
            $lockedMerchant = $this->lockAndValidateMerchant($lockedShop, (int) $purchase->merchant_id, requireActive: false);

            /** @var MerchantPurchase|null $lockedPurchase */
            $lockedPurchase = MerchantPurchase::query()
                ->where('shop_id', $lockedShop->id)
                ->where('id', $purchase->id)
                ->lockForUpdate()
                ->first();

            if ($lockedPurchase === null) {
                throw LedgerException::invalidOperation('Merchant purchase does not exist in this shop.', 404);
            }

            if ($lockedPurchase->isReversed()) {
                throw LedgerException::alreadyReversed("Purchase '{$lockedPurchase->purchase_number}'");
            }

            $balances = $this->ledgerAccountService->deriveMerchantBalances($lockedShop->id, (int) $lockedMerchant->id);

            $purchaseGoldMg = (int) $lockedPurchase->gold_weight_mg;
            $purchaseKarat = (int) $lockedPurchase->karat;
            if ($purchaseGoldMg > 0) {
                $availableForKarat = $balances['gold_payable_by_karat'][$purchaseKarat] ?? 0;
                $reservedByKarat = $this->ledgerAccountService->derivePendingConsignmentGoldByKarat(
                    shopId: $lockedShop->id,
                    merchantId: (int) $lockedMerchant->id,
                    lockForUpdate: true,
                );
                $reservedForKarat = $reservedByKarat[$purchaseKarat] ?? 0;
                $unreservedForKarat = max(0, $availableForKarat - $reservedForKarat);

                if ($purchaseGoldMg > $unreservedForKarat) {
                    throw LedgerException::insufficientGoldForReversal(
                        karat: $purchaseKarat,
                        availableUnreservedMg: $unreservedForKarat,
                        requiredMg: $purchaseGoldMg,
                    );
                }
            }

            $purchaseMoneyPiasters = (int) $lockedPurchase->making_charges_piasters;
            if ($purchaseMoneyPiasters > 0 && $purchaseMoneyPiasters > $balances['money_payable_piasters']) {
                throw LedgerException::insufficientMoneyForReversal(
                    availablePiasters: $balances['money_payable_piasters'],
                    requiredPiasters: $purchaseMoneyPiasters,
                );
            }

            /** @var JournalEntry $originalJournal */
            $originalJournal = JournalEntry::query()
                ->where('shop_id', $lockedShop->id)
                ->where('id', $lockedPurchase->journal_entry_id)
                ->lockForUpdate()
                ->firstOrFail();

            $reason = trim((string) ($data['reason'] ?? 'Merchant purchase reversal'));

            $reversalJournal = $this->journalPostingService->reverseEntryWithinTransaction(
                lockedShop: $lockedShop,
                lockedOpenPeriod: $lockedOpenPeriod,
                lockedOriginal: $originalJournal,
                lockedActor: $lockedActor,
                reason: $reason,
                source: $lockedPurchase,
                extraMetadata: [
                    'purchase_number' => $lockedPurchase->purchase_number,
                    'karat' => $purchaseKarat,
                    'original_gold_weight_mg' => $purchaseGoldMg,
                    'original_making_charges_piasters' => $purchaseMoneyPiasters,
                ],
            );

            $lockedPurchase->update([
                'status' => MerchantDocumentStatus::REVERSED,
                'reversed_by_journal_id' => $reversalJournal->id,
                'reversed_at' => now(),
                'reversed_by' => $lockedActor->id,
                'reversal_reason' => $reason,
            ]);

            $this->auditLogger->log(
                action: 'ledger.merchant_purchase.reversed',
                auditable: $lockedPurchase,
                shopId: $lockedShop->id,
                actor: $lockedActor,
                newValues: [
                    'purchase_number' => $lockedPurchase->purchase_number,
                    'reversed_by_journal_id' => (int) $reversalJournal->id,
                    'reversal_period_id' => (int) $lockedOpenPeriod->id,
                    'karat' => $purchaseKarat,
                    'gold_weight_mg' => $purchaseGoldMg,
                    'making_charges_piasters' => $purchaseMoneyPiasters,
                    'reason' => $reason,
                ],
            );

            return $lockedPurchase->fresh([
                'merchant',
                'businessPeriod',
                'journalEntry.lines.ledgerAccount',
                'reversedByJournal.lines.ledgerAccount',
            ]);
        }, 5);
    }

    /**
     * Convert merchant gold payable (mg) to money payable (piasters) using exact HALF_UP arithmetic (LEDGER-003),
     * optionally settling sold consignment gold_items from pending_settlement -> settled.
     *
     * Canonical lock order: shops -> users -> branches (id ASC) -> branch_user -> business_periods -> merchants -> gold_items (PRIMARY id ASC).
     *
     * @param  array<string, mixed>  $data
     */
    public function createSettlement(
        OperatingContext $context,
        Merchant $merchant,
        array $data,
        User $actor,
    ): MerchantSettlement {
        return DB::transaction(function () use ($context, $merchant, $data, $actor): MerchantSettlement {
            /** @var Shop $lockedShop */
            $lockedShop = Shop::query()->with('settings')->lockForUpdate()->findOrFail($context->shopId);

            if (! $lockedShop->isOperational()) {
                throw TenantContextException::inactiveShop();
            }

            $lockedActor = $this->lockAndValidateActor($lockedShop, $actor);

            $goldItemIds = array_values(array_map('intval', $data['gold_item_ids'] ?? []));
            if ($goldItemIds !== []) {
                sort($goldItemIds, SORT_NUMERIC);
                if (count($goldItemIds) !== count(array_unique($goldItemIds))) {
                    throw LedgerException::invalidOperation('Duplicate gold_item_ids are not allowed in a settlement.');
                }
            }

            // Pre-resolve candidate item branch IDs inside Shop X-lock so branches & branch_user
            // lock strictly BEFORE business_periods in canonical lock order and BEFORE any item-code
            // validation error can leak unauthorized branch inventory (F-P3-07, F-P3-14).
            $candidateBranchIds = [];
            if ($goldItemIds !== [] && $lockedShop->has_branches) {
                $candidateItems = GoldItem::query()
                    ->whereIn('id', $goldItemIds)
                    ->where('shop_id', $lockedShop->id)
                    ->with([
                        'invoiceItem.invoice:id,branch_id',
                        'consignmentReceipt:id,branch_id',
                        'inTransitTransfer:id,from_branch_id,to_branch_id',
                        'workshopOrder:id,branch_id',
                        'sourceScrapLot:id,branch_id',
                    ])
                    ->get([
                        'id',
                        'branch_id',
                        'consignment_receipt_id',
                        'in_transit_transfer_id',
                        'workshop_order_id',
                        'source_scrap_lot_id',
                    ]);

                foreach ($candidateItems as $candidateItem) {
                    $candidateBranchIds = array_merge(
                        $candidateBranchIds,
                        LedgerBranchProvenance::resolveGoldItemAssociatedBranchIds($candidateItem)
                    );
                }
            }

            $verifiedBranchIds = $this->lockAndAssertBranchesAccess($lockedShop, $lockedActor, $candidateBranchIds);

            $lockedPeriod = $this->businessPeriodService->resolveAndLockOpenPeriod($lockedShop);
            $lockedMerchant = $this->lockAndValidateMerchant($lockedShop, (int) $merchant->id, requireActive: true);

            $lockedConsignmentItems = collect();
            $settledItemBranchIds = [];

            if ($goldItemIds !== []) {
                $lockedConsignmentItems = GoldItem::query()
                    ->whereIn('id', $goldItemIds)
                    ->where('shop_id', $lockedShop->id)
                    ->with([
                        'invoiceItem.invoice',
                        'consignmentReceipt',
                        'inTransitTransfer',
                        'workshopOrder',
                        'sourceScrapLot',
                    ])
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();

                if ($lockedConsignmentItems->count() !== count($goldItemIds)) {
                    throw LedgerException::invalidOperation('One or more requested consignment gold items do not exist in this shop.');
                }

                $itemsWeightMg = 0;
                $itemKarats = [];

                /** @var GoldItem $item */
                foreach ($lockedConsignmentItems as $item) {
                    // F-P3-14: Post-lock branch authorization MUST execute BEFORE ownership/status checks
                    // so unauthorized branch users never receive item codes or state validation oracles.
                    if ($lockedShop->has_branches && ! $lockedActor->hasAllBranchesAccess()) {
                        $associatedBranchIds = LedgerBranchProvenance::resolveGoldItemAssociatedBranchIds($item);
                        foreach ($associatedBranchIds as $associatedBranchId) {
                            if (! in_array($associatedBranchId, $verifiedBranchIds, true)) {
                                throw TenantContextException::unauthorizedBranch();
                            }
                        }
                    }

                    if ($item->ownership_type !== OwnershipType::CONSIGNMENT) {
                        throw LedgerException::consignmentItemNotSettlable($item->code, 'item is not a consigned item');
                    }

                    if ((int) $item->merchant_id !== (int) $lockedMerchant->id) {
                        throw LedgerException::consignmentItemNotSettlable($item->code, 'item does not belong to this merchant');
                    }

                    if ($item->status !== GoldItemStatus::SOLD) {
                        throw LedgerException::consignmentItemNotSettlable($item->code, "item status is '{$item->status->value}', must be 'sold'");
                    }

                    if ($item->consignment_settlement_status === 'settled') {
                        throw LedgerException::consignmentItemAlreadySettled($item->code);
                    }

                    if ($item->consignment_settlement_status !== 'pending_settlement') {
                        throw LedgerException::consignmentItemNotSettlable(
                            $item->code,
                            "consignment_settlement_status is '{$item->consignment_settlement_status}', expected 'pending_settlement'"
                        );
                    }

                    $itemBranchId = $item->invoiceItem?->invoice?->branch_id ?? $item->consignmentReceipt?->branch_id;
                    if ($itemBranchId !== null) {
                        $settledItemBranchIds[] = (int) $itemBranchId;
                    }

                    $itemsWeightMg += (int) $item->weight_mg;
                    $itemKarats[] = (int) $item->karat;
                }

                $uniqueKarats = array_values(array_unique($itemKarats));
                if (count($uniqueKarats) > 1) {
                    throw LedgerException::mixedKaratSettlement();
                }

                $itemsKarat = (int) $uniqueKarats[0];
                if (isset($data['karat']) && (int) $data['karat'] !== $itemsKarat) {
                    throw LedgerException::karatMismatch($itemsKarat, (int) $data['karat']);
                }

                if (isset($data['weight_mg']) && (int) $data['weight_mg'] !== $itemsWeightMg) {
                    throw LedgerException::invalidOperation(
                        "Provided weight_mg ({$data['weight_mg']}) does not match total weight of selected consignment items ({$itemsWeightMg} mg)."
                    );
                }

                $weightMg = $itemsWeightMg;
                $karat = $itemsKarat;
            } else {
                $weightMg = (int) ($data['weight_mg'] ?? 0);
                $karat = (int) ($data['karat'] ?? ($lockedShop->settings?->default_karat ?? 21));
            }

            if ($karat < 1 || $karat > 24) {
                throw LedgerException::invalidOperation('Settlement karat must be an integer between 1 and 24.');
            }

            $ratePiastersPerGram = (int) ($data['rate_piasters_per_gram'] ?? 0);

            if ($weightMg <= 0 || $ratePiastersPerGram <= 0) {
                throw LedgerException::invalidOperation('Settlement requires positive integer weight_mg and rate_piasters_per_gram.');
            }

            // Derive live per-karat gold payable balance strictly from journal_lines inside the Shop+Merchant X-lock (F-P3-05).
            $balances = $this->ledgerAccountService->deriveMerchantBalances($lockedShop->id, (int) $lockedMerchant->id);
            $availableForKarat = $balances['gold_payable_by_karat'][$karat] ?? 0;

            if ($weightMg > $availableForKarat) {
                throw LedgerException::insufficientMerchantGoldBalance(
                    availableMg: $availableForKarat,
                    requestedMg: $weightMg,
                    karat: $karat,
                );
            }

            // F-P3-06: Generic (non-item) settlements cannot consume gold payable reserved for sold pending_settlement consignment items.
            if ($goldItemIds === []) {
                $reservedByKarat = $this->ledgerAccountService->derivePendingConsignmentGoldByKarat(
                    shopId: $lockedShop->id,
                    merchantId: (int) $lockedMerchant->id,
                    lockForUpdate: true,
                );
                $reservedForKarat = $reservedByKarat[$karat] ?? 0;
                $unreservedForKarat = max(0, $availableForKarat - $reservedForKarat);

                if ($weightMg > $unreservedForKarat) {
                    throw LedgerException::goldReservedForConsignment(
                        karat: $karat,
                        availableGenericMg: $unreservedForKarat,
                        reservedConsignmentMg: $reservedForKarat,
                        requestedMg: $weightMg,
                    );
                }
            }

            // LEDGER-003 + F-P3-08: Exact integer HALF_UP conversion without floating-point arithmetic;
            // map integer-range overflows cleanly to HTTP 422 domain errors instead of HTTP 500.
            try {
                $totalPiasters = ExactIntegerMath::goldMilligramsToPiastersHalfUp($weightMg, $ratePiastersPerGram);
            } catch (InvalidArgumentException $e) {
                throw LedgerException::invalidOperation($e->getMessage(), 422);
            }

            if ($totalPiasters <= 0) {
                throw LedgerException::invalidOperation('Computed settlement amount must be at least 1 piaster.');
            }

            $systemAccounts = $this->ledgerAccountService->ensureSystemAccounts($lockedShop);
            $merchantAccounts = $this->ledgerAccountService->ensureMerchantPayableAccounts($lockedShop, $lockedMerchant);

            $settlementNumber = $this->resolveDocumentNumber(
                modelClass: MerchantSettlement::class,
                shopId: $lockedShop->id,
                column: 'settlement_number',
                prefix: 'SET',
                label: 'Settlement number',
                requested: $data['settlement_number'] ?? null,
            );

            $settlement = MerchantSettlement::query()->create([
                'shop_id' => $lockedShop->id,
                'merchant_id' => $lockedMerchant->id,
                'business_period_id' => $lockedPeriod->id,
                'settlement_number' => $settlementNumber,
                'karat' => $karat,
                'weight_mg' => $weightMg,
                'rate_piasters_per_gram' => $ratePiastersPerGram,
                'total_piasters' => $totalPiasters,
                'rounding_mode' => 'HALF_UP',
                'status' => MerchantDocumentStatus::ACTIVE,
                'notes' => isset($data['notes']) ? trim((string) $data['notes']) : null,
                'created_by' => $lockedActor->id,
            ]);

            $conversionClearingId = (int) $systemAccounts[LedgerAccountRole::GOLD_CONVERSION_CLEARING->value]->id;

            $lines = [
                [
                    'ledger_account_id' => (int) $merchantAccounts['gold']->id,
                    'debit_mg' => $weightMg,
                    'karat' => $karat,
                    'memo' => "Gold conversion {$settlementNumber} ({$weightMg} mg @ {$ratePiastersPerGram} piasters/g)",
                ],
                [
                    'ledger_account_id' => $conversionClearingId,
                    'credit_mg' => $weightMg,
                    'karat' => $karat,
                    'memo' => "Gold clearing {$settlementNumber}",
                ],
                [
                    'ledger_account_id' => $conversionClearingId,
                    'debit_piasters' => $totalPiasters,
                    'memo' => "Money clearing {$settlementNumber} (HALF_UP)",
                ],
                [
                    'ledger_account_id' => (int) $merchantAccounts['money']->id,
                    'credit_piasters' => $totalPiasters,
                    'memo' => "Converted money payable {$settlementNumber}",
                ],
            ];

            $uniqueSettledBranchIds = array_values(array_unique($settledItemBranchIds));
            sort($uniqueSettledBranchIds, SORT_NUMERIC);
            // F-P3-10: Preserve originating branch on single-branch consignment settlement journals;
            // multi-branch settlements keep branch_id=null and are enforced via LedgerBranchProvenance.
            $settlementBranchId = count($uniqueSettledBranchIds) === 1 ? $uniqueSettledBranchIds[0] : null;

            $journal = $this->journalPostingService->postWithinTransaction(
                lockedShop: $lockedShop,
                lockedOpenPeriod: $lockedPeriod,
                entryType: JournalEntryType::MERCHANT_SETTLEMENT,
                description: "Gold-to-money settlement {$settlementNumber} for {$lockedMerchant->name}",
                lines: $lines,
                lockedActor: $lockedActor,
                merchantId: (int) $lockedMerchant->id,
                branchId: $settlementBranchId,
                source: $settlement,
                metadata: [
                    'settlement_number' => $settlementNumber,
                    'karat' => $karat,
                    'weight_mg' => $weightMg,
                    'rate_piasters_per_gram' => $ratePiastersPerGram,
                    'total_piasters' => $totalPiasters,
                    'rounding_mode' => 'HALF_UP',
                    'consignment_gold_item_ids' => $goldItemIds,
                    'originating_branch_ids' => $uniqueSettledBranchIds,
                ],
            );

            $settlement->update(['journal_entry_id' => $journal->id]);

            /** @var GoldItem $item */
            foreach ($lockedConsignmentItems as $item) {
                MerchantSettlementItem::query()->create([
                    'shop_id' => $lockedShop->id,
                    'merchant_settlement_id' => $settlement->id,
                    'gold_item_id' => $item->id,
                    'active_gold_item_id' => $item->id,
                    'weight_mg' => (int) $item->weight_mg,
                    'karat' => (int) $item->karat,
                    'created_at' => now(),
                ]);

                $item->update([
                    'consignment_settlement_status' => 'settled',
                ]);
            }

            $this->auditLogger->log(
                action: 'ledger.merchant_settlement.created',
                auditable: $settlement,
                shopId: $lockedShop->id,
                branchId: $settlementBranchId,
                actor: $lockedActor,
                newValues: [
                    'settlement_number' => $settlementNumber,
                    'merchant_id' => (int) $lockedMerchant->id,
                    'business_period_id' => (int) $lockedPeriod->id,
                    'weight_mg' => $weightMg,
                    'rate_piasters_per_gram' => $ratePiastersPerGram,
                    'total_piasters' => $totalPiasters,
                    'journal_entry_id' => (int) $journal->id,
                    'settled_gold_item_ids' => $goldItemIds,
                    'originating_branch_ids' => $uniqueSettledBranchIds,
                ],
            );

            return $settlement->fresh(['merchant', 'businessPeriod', 'journalEntry.lines.ledgerAccount', 'settlementItems.goldItem']);
        }, 5);
    }

    /**
     * Record a money payment to a merchant (optionally linked to a settlement and/or treasury).
     *
     * Canonical lock order: shops -> users -> branches -> branch_user -> business_periods -> merchants -> merchant_settlements -> treasuries.
     *
     * @param  array<string, mixed>  $data
     */
    public function recordPayment(
        OperatingContext $context,
        Merchant $merchant,
        array $data,
        User $actor,
    ): MerchantPayment {
        return DB::transaction(function () use ($context, $merchant, $data, $actor): MerchantPayment {
            /** @var Shop $lockedShop */
            $lockedShop = Shop::query()->with('settings')->lockForUpdate()->findOrFail($context->shopId);

            if (! $lockedShop->isOperational()) {
                throw TenantContextException::inactiveShop();
            }

            $lockedActor = $this->lockAndValidateActor($lockedShop, $actor);

            // Pre-resolve candidate branch IDs from BOTH treasury_id AND settlement_id inside Shop X-lock
            // so branches & branch_user lock strictly BEFORE business_periods in canonical lock order (F-P3-07, F-P3-10).
            // Checking settlement branch access BEFORE reading remaining/status prevents cross-branch validation oracles.
            $candidateBranchIds = [];
            $activeRequiredBranchIds = [];
            if ($lockedShop->has_branches) {
                if (! empty($data['treasury_id'])) {
                    $candidateTreasuryBranchId = Treasury::withTrashed()
                        ->where('shop_id', $lockedShop->id)
                        ->where('id', (int) $data['treasury_id'])
                        ->value('branch_id');

                    if ($candidateTreasuryBranchId !== null) {
                        $candidateBranchIds[] = (int) $candidateTreasuryBranchId;
                        $activeRequiredBranchIds[] = (int) $candidateTreasuryBranchId;
                    }
                }

                if (! empty($data['settlement_id'])) {
                    $belongsToMerchant = MerchantSettlement::query()
                        ->where('shop_id', $lockedShop->id)
                        ->where('merchant_id', (int) $merchant->id)
                        ->where('id', (int) $data['settlement_id'])
                        ->exists();

                    if ($belongsToMerchant) {
                        $candidateBranchIds = array_merge(
                            $candidateBranchIds,
                            LedgerBranchProvenance::resolveSettlementBranchIds($lockedShop->id, (int) $data['settlement_id'])
                        );
                    }
                }
            }

            $verifiedBranchIds = $this->lockAndAssertBranchesAccess(
                lockedShop: $lockedShop,
                lockedActor: $lockedActor,
                branchIds: $candidateBranchIds,
                activeRequiredBranchIds: $activeRequiredBranchIds,
            );

            // LEDGER-010: Lock active business period FOR UPDATE to serialize against CloseBusinessPeriod.
            $requestedPeriodId = isset($data['business_period_id']) ? (int) $data['business_period_id'] : null;
            $lockedPeriod = $this->businessPeriodService->resolveAndLockOpenPeriod($lockedShop, $requestedPeriodId);

            $lockedMerchant = $this->lockAndValidateMerchant($lockedShop, (int) $merchant->id, requireActive: true);

            $amountPiasters = (int) ($data['amount_piasters'] ?? 0);
            if ($amountPiasters <= 0) {
                throw LedgerException::invalidOperation('Payment amount_piasters must be a positive integer.');
            }

            $lockedSettlement = null;
            $lockedSettlementBranchIds = [];
            if (! empty($data['settlement_id'])) {
                /** @var MerchantSettlement|null $lockedSettlement */
                $lockedSettlement = MerchantSettlement::query()
                    ->where('shop_id', $lockedShop->id)
                    ->where('merchant_id', $lockedMerchant->id)
                    ->where('id', (int) $data['settlement_id'])
                    ->lockForUpdate()
                    ->first();

                if ($lockedSettlement === null) {
                    throw LedgerException::invalidOperation('Referenced settlement does not exist for this merchant.', 422);
                }

                // F-P3-10: Post-lock branch authorization on settlement consignment provenance BEFORE any status/remaining check.
                $lockedSettlementBranchIds = LedgerBranchProvenance::resolveSettlementBranchIds(
                    $lockedShop->id,
                    (int) $lockedSettlement->id
                );

                if ($lockedShop->has_branches && ! $lockedActor->hasAllBranchesAccess()) {
                    foreach ($lockedSettlementBranchIds as $settlementBranchId) {
                        if (! in_array($settlementBranchId, $verifiedBranchIds, true)) {
                            throw TenantContextException::unauthorizedBranch();
                        }
                    }
                }

                if ($lockedSettlement->isReversed()) {
                    throw LedgerException::settlementAlreadyReversed($lockedSettlement->settlement_number);
                }

                $alreadyPaid = (int) MerchantPayment::query()
                    ->where('shop_id', $lockedShop->id)
                    ->where('settlement_id', $lockedSettlement->id)
                    ->where('status', MerchantDocumentStatus::ACTIVE)
                    ->lockForUpdate()
                    ->sum('amount_piasters');

                $remaining = (int) $lockedSettlement->total_piasters - $alreadyPaid;
                if ($amountPiasters > $remaining) {
                    throw LedgerException::paymentExceedsSettlementAmount(
                        settlementNumber: $lockedSettlement->settlement_number,
                        remainingPiasters: max(0, $remaining),
                        requestedPiasters: $amountPiasters,
                    );
                }
            }

            // Prevent over-paying merchant money payable balance derived strictly from journal_lines.
            $balances = $this->ledgerAccountService->deriveMerchantBalances($lockedShop->id, (int) $lockedMerchant->id);
            if ($amountPiasters > $balances['money_payable_piasters']) {
                throw LedgerException::insufficientMerchantMoneyBalance(
                    availablePiasters: $balances['money_payable_piasters'],
                    requestedPiasters: $amountPiasters,
                );
            }

            $lockedTreasury = null;
            $branchId = null;
            if (! empty($data['treasury_id'])) {
                /** @var Treasury|null $lockedTreasury */
                $lockedTreasury = Treasury::withTrashed()
                    ->where('shop_id', $lockedShop->id)
                    ->where('id', (int) $data['treasury_id'])
                    ->lockForUpdate()
                    ->first();

                if ($lockedTreasury === null) {
                    throw LedgerException::invalidOperation('Referenced treasury does not exist in this shop.', 422);
                }

                if ($lockedShop->has_branches && $lockedTreasury->branch_id !== null && ! $lockedActor->hasAllBranchesAccess()) {
                    if (! in_array((int) $lockedTreasury->branch_id, $verifiedBranchIds, true)) {
                        throw TenantContextException::unauthorizedBranch();
                    }
                }

                if ($lockedTreasury->trashed() || ! $lockedTreasury->is_active) {
                    throw LedgerException::treasuryInactive($lockedTreasury->code);
                }

                $branchId = $lockedTreasury->branch_id !== null ? (int) $lockedTreasury->branch_id : null;
            }

            $systemAccounts = $this->ledgerAccountService->ensureSystemAccounts($lockedShop);
            $merchantAccounts = $this->ledgerAccountService->ensureMerchantPayableAccounts($lockedShop, $lockedMerchant);

            $paymentNumber = $this->resolveDocumentNumber(
                modelClass: MerchantPayment::class,
                shopId: $lockedShop->id,
                column: 'payment_number',
                prefix: 'PAY',
                label: 'Payment number',
                requested: $data['payment_number'] ?? null,
            );

            $paymentMethod = PaymentMethod::from((string) ($data['payment_method'] ?? PaymentMethod::CASH->value));

            $payment = MerchantPayment::query()->create([
                'shop_id' => $lockedShop->id,
                'branch_id' => $branchId,
                'merchant_id' => $lockedMerchant->id,
                'business_period_id' => $lockedPeriod->id,
                'settlement_id' => $lockedSettlement?->id,
                'treasury_id' => $lockedTreasury?->id,
                'payment_number' => $paymentNumber,
                'amount_piasters' => $amountPiasters,
                'payment_method' => $paymentMethod,
                'status' => MerchantDocumentStatus::ACTIVE,
                'notes' => isset($data['notes']) ? trim((string) $data['notes']) : null,
                'created_by' => $lockedActor->id,
            ]);

            $lines = [
                [
                    'ledger_account_id' => (int) $merchantAccounts['money']->id,
                    'debit_piasters' => $amountPiasters,
                    'memo' => "Merchant payment {$paymentNumber}".($lockedSettlement ? " (settlement {$lockedSettlement->settlement_number})" : ''),
                ],
                [
                    'ledger_account_id' => (int) $systemAccounts[LedgerAccountRole::CASH_TREASURY_ASSET->value]->id,
                    'credit_piasters' => $amountPiasters,
                    'memo' => "Payment outflow {$paymentNumber} ({$paymentMethod->value})",
                ],
            ];

            // Preserve single originating branch on payment journal when treasury is shop-level but linked to a single-branch consignment settlement (F-P3-10).
            $journalBranchId = $branchId ?? (count($lockedSettlementBranchIds) === 1 ? $lockedSettlementBranchIds[0] : null);

            $journal = $this->journalPostingService->postWithinTransaction(
                lockedShop: $lockedShop,
                lockedOpenPeriod: $lockedPeriod,
                entryType: JournalEntryType::MERCHANT_PAYMENT,
                description: "Merchant payment {$paymentNumber} to {$lockedMerchant->name}",
                lines: $lines,
                lockedActor: $lockedActor,
                merchantId: (int) $lockedMerchant->id,
                branchId: $journalBranchId,
                source: $payment,
                metadata: [
                    'payment_number' => $paymentNumber,
                    'settlement_id' => $lockedSettlement?->id,
                    'treasury_id' => $lockedTreasury?->id,
                    'amount_piasters' => $amountPiasters,
                    'payment_method' => $paymentMethod->value,
                    'originating_branch_ids' => array_values(array_unique(array_filter(
                        array_merge($branchId !== null ? [$branchId] : [], $lockedSettlementBranchIds),
                        static fn ($id): bool => $id !== null
                    ))),
                ],
            );

            $treasuryMovement = null;
            if ($lockedTreasury !== null) {
                $treasuryMovement = $this->treasuryMovementRecorder->recordMerchantPaymentOutflow(
                    lockedTreasury: $lockedTreasury,
                    payment: $payment,
                    actor: $lockedActor,
                    metadata: [
                        'payment_number' => $paymentNumber,
                        'merchant_id' => (int) $lockedMerchant->id,
                        'settlement_id' => $lockedSettlement?->id,
                        'journal_entry_id' => (int) $journal->id,
                    ],
                );
            }

            $payment->update([
                'journal_entry_id' => $journal->id,
                'treasury_movement_id' => $treasuryMovement?->id,
            ]);

            $this->auditLogger->log(
                action: 'ledger.merchant_payment.created',
                auditable: $payment,
                shopId: $lockedShop->id,
                branchId: $branchId,
                actor: $lockedActor,
                newValues: [
                    'payment_number' => $paymentNumber,
                    'merchant_id' => (int) $lockedMerchant->id,
                    'business_period_id' => (int) $lockedPeriod->id,
                    'settlement_id' => $lockedSettlement?->id,
                    'treasury_id' => $lockedTreasury?->id,
                    'amount_piasters' => $amountPiasters,
                    'journal_entry_id' => (int) $journal->id,
                ],
            );

            return $payment->fresh([
                'merchant',
                'businessPeriod',
                'settlement',
                'treasury',
                'treasuryMovement',
                'journalEntry.lines.ledgerAccount',
            ]);
        }, 5);
    }

    /**
     * Reverse an active merchant payment in the current active open period (LEDGER-007, LEDGER-009).
     *
     * Canonical lock order: shops -> users -> branches -> branch_user -> business_periods -> merchants -> merchant_settlements -> merchant_payments -> treasuries -> journal_entries.
     *
     * @param  array<string, mixed>  $data
     */
    public function reversePayment(
        OperatingContext $context,
        MerchantPayment $payment,
        array $data,
        User $actor,
    ): MerchantPayment {
        return DB::transaction(function () use ($context, $payment, $data, $actor): MerchantPayment {
            /** @var Shop $lockedShop */
            $lockedShop = Shop::query()->lockForUpdate()->findOrFail($context->shopId);

            if (! $lockedShop->isOperational()) {
                throw TenantContextException::inactiveShop();
            }

            $lockedActor = $this->lockAndValidateActor($lockedShop, $actor);

            // F-P3-10: Pre-resolve BOTH payment.branch_id AND linked settlement consignment provenance BEFORE business_periods.
            $candidateBranchIds = [];
            if ($lockedShop->has_branches) {
                $candidatePaymentRow = MerchantPayment::query()
                    ->where('shop_id', $lockedShop->id)
                    ->where('id', $payment->id)
                    ->first(['branch_id', 'settlement_id']);

                if ($candidatePaymentRow !== null) {
                    if ($candidatePaymentRow->branch_id !== null) {
                        $candidateBranchIds[] = (int) $candidatePaymentRow->branch_id;
                    }

                    if ($candidatePaymentRow->settlement_id !== null) {
                        $candidateBranchIds = array_merge(
                            $candidateBranchIds,
                            LedgerBranchProvenance::resolveSettlementBranchIds($lockedShop->id, (int) $candidatePaymentRow->settlement_id)
                        );
                    }
                }
            }

            $verifiedBranchIds = $this->lockAndAssertBranchesAccess($lockedShop, $lockedActor, $candidateBranchIds);

            $lockedOpenPeriod = $this->businessPeriodService->resolveAndLockOpenPeriod($lockedShop);

            // Lock merchant -> settlement (if linked) -> payment -> treasury in canonical order before mutating!
            $this->lockAndValidateMerchant($lockedShop, (int) $payment->merchant_id, requireActive: false);

            if ($payment->settlement_id !== null) {
                MerchantSettlement::query()
                    ->where('shop_id', $lockedShop->id)
                    ->where('id', (int) $payment->settlement_id)
                    ->lockForUpdate()
                    ->first();
            }

            /** @var MerchantPayment|null $lockedPayment */
            $lockedPayment = MerchantPayment::query()
                ->where('shop_id', $lockedShop->id)
                ->where('id', $payment->id)
                ->lockForUpdate()
                ->first();

            if ($lockedPayment === null) {
                throw LedgerException::invalidOperation('Merchant payment does not exist in this shop.', 404);
            }

            // F-P3-10: Post-lock branch authorization across payment branch AND linked settlement consignment branches.
            if ($lockedShop->has_branches && ! $lockedActor->hasAllBranchesAccess()) {
                $requiredPaymentBranchIds = LedgerBranchProvenance::resolvePaymentBranchIds($lockedPayment);
                foreach ($requiredPaymentBranchIds as $requiredBranchId) {
                    if (! in_array($requiredBranchId, $verifiedBranchIds, true)) {
                        throw TenantContextException::unauthorizedBranch();
                    }
                }
            }

            if ($lockedPayment->isReversed()) {
                throw LedgerException::alreadyReversed("Payment '{$lockedPayment->payment_number}'");
            }

            // F-P3-07: Lock & validate treasury BEFORE posting reversal journal; block credit to inactive/deleted treasury.
            $lockedTreasury = null;
            if ($lockedPayment->treasury_id !== null) {
                /** @var Treasury|null $lockedTreasury */
                $lockedTreasury = Treasury::withTrashed()
                    ->where('shop_id', $lockedShop->id)
                    ->where('id', $lockedPayment->treasury_id)
                    ->lockForUpdate()
                    ->first();

                if ($lockedTreasury === null) {
                    throw LedgerException::invalidOperation('Referenced treasury does not exist in this shop.', 422);
                }

                if ($lockedTreasury->trashed() || ! $lockedTreasury->is_active) {
                    throw LedgerException::treasuryInactive($lockedTreasury->code);
                }
            }

            /** @var JournalEntry $originalJournal */
            $originalJournal = JournalEntry::query()
                ->where('shop_id', $lockedShop->id)
                ->where('id', $lockedPayment->journal_entry_id)
                ->lockForUpdate()
                ->firstOrFail();

            $reason = trim((string) ($data['reason'] ?? 'Merchant payment reversal'));

            $reversalJournal = $this->journalPostingService->reverseEntryWithinTransaction(
                lockedShop: $lockedShop,
                lockedOpenPeriod: $lockedOpenPeriod,
                lockedOriginal: $originalJournal,
                lockedActor: $lockedActor,
                reason: $reason,
                source: $lockedPayment,
                extraMetadata: [
                    'payment_number' => $lockedPayment->payment_number,
                    'original_amount_piasters' => (int) $lockedPayment->amount_piasters,
                ],
            );

            $reversalTreasuryMovement = null;
            if ($lockedTreasury !== null) {
                $reversalTreasuryMovement = $this->treasuryMovementRecorder->recordMerchantPaymentReversalInflow(
                    lockedTreasury: $lockedTreasury,
                    payment: $lockedPayment,
                    actor: $lockedActor,
                    metadata: [
                        'payment_number' => $lockedPayment->payment_number,
                        'reversal_journal_id' => (int) $reversalJournal->id,
                        'reason' => $reason,
                    ],
                );
            }

            $lockedPayment->update([
                'status' => MerchantDocumentStatus::REVERSED,
                'reversed_by_journal_id' => $reversalJournal->id,
                'reversed_at' => now(),
                'reversed_by' => $lockedActor->id,
                'reversal_reason' => $reason,
                'reversal_treasury_movement_id' => $reversalTreasuryMovement?->id,
            ]);

            $this->auditLogger->log(
                action: 'ledger.merchant_payment.reversed',
                auditable: $lockedPayment,
                shopId: $lockedShop->id,
                branchId: $lockedPayment->branch_id,
                actor: $lockedActor,
                newValues: [
                    'payment_number' => $lockedPayment->payment_number,
                    'reversed_by_journal_id' => (int) $reversalJournal->id,
                    'reversal_period_id' => (int) $lockedOpenPeriod->id,
                    'amount_piasters' => (int) $lockedPayment->amount_piasters,
                    'reason' => $reason,
                ],
            );

            return $lockedPayment->fresh([
                'merchant',
                'businessPeriod',
                'settlement',
                'treasury',
                'treasuryMovement',
                'reversalTreasuryMovement',
                'journalEntry.lines.ledgerAccount',
                'reversedByJournal.lines.ledgerAccount',
            ]);
        }, 5);
    }

    /**
     * Reverse an active merchant settlement in the current active open period (LEDGER-006, LEDGER-007).
     *
     * Rejects with 409 SETTLEMENT_HAS_ACTIVE_PAYMENTS if any linked payment is still active,
     * and rejects with 409 INSUFFICIENT_MONEY_PAYABLE_FOR_REVERSAL if unlinked payments have already
     * consumed the money payable created by this settlement (F-P3-06).
     * Copies exact original weight_mg and total_piasters verbatim regardless of market price changes.
     *
     * Canonical lock order: shops -> users -> branches (id ASC) -> branch_user -> business_periods -> merchants -> merchant_settlements -> merchant_payments -> gold_items -> journal_entries.
     *
     * @param  array<string, mixed>  $data
     */
    public function reverseSettlement(
        OperatingContext $context,
        MerchantSettlement $settlement,
        array $data,
        User $actor,
    ): MerchantSettlement {
        return DB::transaction(function () use ($context, $settlement, $data, $actor): MerchantSettlement {
            /** @var Shop $lockedShop */
            $lockedShop = Shop::query()->lockForUpdate()->findOrFail($context->shopId);

            if (! $lockedShop->isOperational()) {
                throw TenantContextException::inactiveShop();
            }

            $lockedActor = $this->lockAndValidateActor($lockedShop, $actor);

            // Pre-resolve consignment item branch IDs inside Shop X-lock so branches & branch_user
            // lock strictly BEFORE business_periods (F-P3-04, F-P3-07).
            $candidateBranchIds = [];
            if ($lockedShop->has_branches) {
                $candidateSettlementItems = MerchantSettlementItem::query()
                    ->where('shop_id', $lockedShop->id)
                    ->where('merchant_settlement_id', $settlement->id)
                    ->with(['goldItem.invoiceItem.invoice:id,branch_id', 'goldItem.consignmentReceipt:id,branch_id'])
                    ->get();

                foreach ($candidateSettlementItems as $candidateSettlementItem) {
                    $bId = $candidateSettlementItem->goldItem?->invoiceItem?->invoice?->branch_id
                        ?? $candidateSettlementItem->goldItem?->consignmentReceipt?->branch_id;
                    if ($bId !== null) {
                        $candidateBranchIds[] = (int) $bId;
                    }
                }
            }

            $verifiedBranchIds = $this->lockAndAssertBranchesAccess($lockedShop, $lockedActor, $candidateBranchIds);

            $lockedOpenPeriod = $this->businessPeriodService->resolveAndLockOpenPeriod($lockedShop);
            $lockedMerchant = $this->lockAndValidateMerchant($lockedShop, (int) $settlement->merchant_id, requireActive: false);

            /** @var MerchantSettlement|null $lockedSettlement */
            $lockedSettlement = MerchantSettlement::query()
                ->where('shop_id', $lockedShop->id)
                ->where('id', $settlement->id)
                ->lockForUpdate()
                ->first();

            if ($lockedSettlement === null) {
                throw LedgerException::invalidOperation('Merchant settlement does not exist in this shop.', 404);
            }

            if ($lockedSettlement->isReversed()) {
                throw LedgerException::alreadyReversed("Settlement '{$lockedSettlement->settlement_number}'");
            }

            // LEDGER-006: Block settlement reversal while any active linked payment exists.
            $activeLinkedPaymentsCount = MerchantPayment::query()
                ->where('shop_id', $lockedShop->id)
                ->where('settlement_id', $lockedSettlement->id)
                ->where('status', MerchantDocumentStatus::ACTIVE)
                ->lockForUpdate()
                ->count();

            if ($activeLinkedPaymentsCount > 0) {
                throw LedgerException::settlementHasActivePayments(
                    settlementNumber: $lockedSettlement->settlement_number,
                    activeCount: $activeLinkedPaymentsCount,
                );
            }

            // F-P3-06: Block settlement reversal if unlinked payments have already consumed the merchant's money payable balance.
            $balances = $this->ledgerAccountService->deriveMerchantBalances($lockedShop->id, (int) $lockedMerchant->id);
            if ((int) $lockedSettlement->total_piasters > $balances['money_payable_piasters']) {
                throw LedgerException::insufficientMoneyForReversal(
                    availablePiasters: $balances['money_payable_piasters'],
                    requiredPiasters: (int) $lockedSettlement->total_piasters,
                );
            }

            // Lock settlement items & gold items BEFORE journal posting and verify post-lock branch authorization (F-P3-04, F-P3-07).
            $settlementItems = MerchantSettlementItem::query()
                ->where('shop_id', $lockedShop->id)
                ->where('merchant_settlement_id', $lockedSettlement->id)
                ->orderBy('gold_item_id')
                ->lockForUpdate()
                ->get();

            $lockedItems = collect();
            $reversedItemBranchIds = [];
            if ($settlementItems->isNotEmpty()) {
                $itemIds = $settlementItems->pluck('gold_item_id')->map(static fn ($id): int => (int) $id)->all();
                sort($itemIds, SORT_NUMERIC);

                $lockedItems = GoldItem::query()
                    ->whereIn('id', $itemIds)
                    ->where('shop_id', $lockedShop->id)
                    ->with(['invoiceItem.invoice:id,branch_id', 'consignmentReceipt:id,branch_id'])
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();

                /** @var GoldItem $lockedItem */
                foreach ($lockedItems as $lockedItem) {
                    $itemBranchId = $lockedItem->invoiceItem?->invoice?->branch_id
                        ?? $lockedItem->consignmentReceipt?->branch_id;
                    if ($itemBranchId !== null) {
                        $reversedItemBranchIds[] = (int) $itemBranchId;
                    }

                    if ($lockedShop->has_branches && ! $lockedActor->hasAllBranchesAccess()) {
                        if ($itemBranchId !== null && ! in_array((int) $itemBranchId, $verifiedBranchIds, true)) {
                            throw TenantContextException::unauthorizedBranch();
                        }
                    }
                }
            }

            /** @var JournalEntry $originalJournal */
            $originalJournal = JournalEntry::query()
                ->where('shop_id', $lockedShop->id)
                ->where('id', $lockedSettlement->journal_entry_id)
                ->lockForUpdate()
                ->firstOrFail();

            $reason = trim((string) ($data['reason'] ?? 'Merchant settlement reversal'));

            // LEDGER-007: Mirror original lines verbatim (exact original weight_mg & total_piasters).
            $reversalJournal = $this->journalPostingService->reverseEntryWithinTransaction(
                lockedShop: $lockedShop,
                lockedOpenPeriod: $lockedOpenPeriod,
                lockedOriginal: $originalJournal,
                lockedActor: $lockedActor,
                reason: $reason,
                source: $lockedSettlement,
                extraMetadata: [
                    'settlement_number' => $lockedSettlement->settlement_number,
                    'original_weight_mg' => (int) $lockedSettlement->weight_mg,
                    'original_rate_piasters_per_gram' => (int) $lockedSettlement->rate_piasters_per_gram,
                    'original_total_piasters' => (int) $lockedSettlement->total_piasters,
                ],
            );

            $lockedSettlement->update([
                'status' => MerchantDocumentStatus::REVERSED,
                'reversed_by_journal_id' => $reversalJournal->id,
                'reversed_at' => now(),
                'reversed_by' => $lockedActor->id,
                'reversal_reason' => $reason,
            ]);

            // Release any linked consigned gold items back from 'settled' -> 'pending_settlement'.
            if ($settlementItems->isNotEmpty()) {
                foreach ($settlementItems as $settlementItem) {
                    $settlementItem->update(['active_gold_item_id' => null]);
                }

                /** @var GoldItem $item */
                foreach ($lockedItems as $item) {
                    if ($item->isConsignment() && $item->consignment_settlement_status === 'settled') {
                        $item->update(['consignment_settlement_status' => 'pending_settlement']);
                    }
                }
            }

            $uniqueReversedBranchIds = array_values(array_unique($reversedItemBranchIds));
            sort($uniqueReversedBranchIds, SORT_NUMERIC);
            $reversalAuditBranchId = count($uniqueReversedBranchIds) === 1 ? $uniqueReversedBranchIds[0] : null;

            $this->auditLogger->log(
                action: 'ledger.merchant_settlement.reversed',
                auditable: $lockedSettlement,
                shopId: $lockedShop->id,
                branchId: $reversalAuditBranchId,
                actor: $lockedActor,
                newValues: [
                    'settlement_number' => $lockedSettlement->settlement_number,
                    'reversed_by_journal_id' => (int) $reversalJournal->id,
                    'reversal_period_id' => (int) $lockedOpenPeriod->id,
                    'weight_mg' => (int) $lockedSettlement->weight_mg,
                    'total_piasters' => (int) $lockedSettlement->total_piasters,
                    'reason' => $reason,
                ],
            );

            return $lockedSettlement->fresh([
                'merchant',
                'businessPeriod',
                'journalEntry.lines.ledgerAccount',
                'reversedByJournal.lines.ledgerAccount',
                'settlementItems.goldItem',
            ]);
        }, 5);
    }

    /**
     * Post a single balanced gold-payable journal entry when a merchant-owned consignment item is sold (Ticket 04 INVENTORY-009).
     *
     * Called inside SaleService::createSale() atomic transaction (Shop -> User -> Branch -> BusinessPeriod -> Merchant -> Treasury -> GoldItem locked).
     * Protected by DB UNIQUE(shop_id, entry_type, source_type, source_id) so the payable is recorded strictly once.
     */
    public function postConsignmentSalePayableWithinTransaction(
        Shop $lockedShop,
        BusinessPeriod $lockedOpenPeriod,
        GoldItem $lockedItem,
        Merchant $lockedMerchant,
        Invoice $invoice,
        User $lockedActor,
        ?int $journalEntryIdOverride = null,
        ?string $entryNumberOverride = null,
        ?CarbonInterface $postedAtOverride = null,
    ): JournalEntry {
        $systemAccounts = $this->ledgerAccountService->ensureSystemAccounts($lockedShop);
        $merchantAccounts = $this->ledgerAccountService->ensureMerchantPayableAccounts($lockedShop, $lockedMerchant);

        $lines = [
            [
                'ledger_account_id' => (int) $systemAccounts[LedgerAccountRole::CONSIGNMENT_COST_CLEARING->value]->id,
                'debit_mg' => (int) $lockedItem->weight_mg,
                'karat' => (int) $lockedItem->karat,
                'memo' => "Consignment sale obligation for item {$lockedItem->code} (invoice {$invoice->invoice_number})",
            ],
            [
                'ledger_account_id' => (int) $merchantAccounts['gold']->id,
                'credit_mg' => (int) $lockedItem->weight_mg,
                'karat' => (int) $lockedItem->karat,
                'memo' => "Payable gold to {$lockedMerchant->code} for sold consignment {$lockedItem->code}",
            ],
        ];

        if ($journalEntryIdOverride !== null || $postedAtOverride !== null) {
            return $this->journalPostingService->postWithinTransactionForRecovery(
                lockedShop: $lockedShop,
                lockedOpenPeriod: $lockedOpenPeriod,
                entryType: JournalEntryType::CONSIGNMENT_SALE_PAYABLE,
                description: "Consignment sale payable for item {$lockedItem->code} (invoice {$invoice->invoice_number})",
                lines: $lines,
                lockedActor: $lockedActor,
                merchantId: (int) $lockedMerchant->id,
                branchId: $invoice->branch_id !== null ? (int) $invoice->branch_id : null,
                source: $lockedItem,
                requestedEntryNumber: $entryNumberOverride,
                metadata: [
                    'invoice_id' => (int) $invoice->id,
                    'invoice_number' => $invoice->invoice_number,
                    'gold_item_id' => (int) $lockedItem->id,
                    'item_code' => $lockedItem->code,
                    'weight_mg' => (int) $lockedItem->weight_mg,
                    'karat' => (int) $lockedItem->karat,
                    'sale_price_piasters' => (int) $lockedItem->price_piasters,
                ],
                journalEntryIdOverride: $journalEntryIdOverride,
                postedAtOverride: $postedAtOverride,
            );
        }

        return $this->journalPostingService->postWithinTransaction(
            lockedShop: $lockedShop,
            lockedOpenPeriod: $lockedOpenPeriod,
            entryType: JournalEntryType::CONSIGNMENT_SALE_PAYABLE,
            description: "Consignment sale payable for item {$lockedItem->code} (invoice {$invoice->invoice_number})",
            lines: $lines,
            lockedActor: $lockedActor,
            merchantId: (int) $lockedMerchant->id,
            branchId: $invoice->branch_id !== null ? (int) $invoice->branch_id : null,
            source: $lockedItem,
            requestedEntryNumber: $entryNumberOverride,
            metadata: [
                'invoice_id' => (int) $invoice->id,
                'invoice_number' => $invoice->invoice_number,
                'gold_item_id' => (int) $lockedItem->id,
                'item_code' => $lockedItem->code,
                'weight_mg' => (int) $lockedItem->weight_mg,
                'karat' => (int) $lockedItem->karat,
                'sale_price_piasters' => (int) $lockedItem->price_piasters,
            ],
        );
    }

    /**
     * Lock involved branches in deterministic ascending ID order and re-verify active branch_user membership
     * inside the transaction (canonical lock order: shops -> users -> branches -> branch_user) (F-P3-07, F-P3-10).
     *
     * @param  list<int>  $branchIds
     * @param  list<int>  $activeRequiredBranchIds  Branch IDs that must additionally have branches.is_active = true
     * @return list<int> Verified branch IDs
     */
    private function lockAndAssertBranchesAccess(
        Shop $lockedShop,
        User $lockedActor,
        array $branchIds,
        bool $requireActiveBranch = false,
        array $activeRequiredBranchIds = [],
    ): array {
        if (! $lockedShop->has_branches || $branchIds === []) {
            return [];
        }

        $uniqueIds = array_values(array_unique(array_map('intval', $branchIds)));
        sort($uniqueIds, SORT_NUMERIC);
        $activeRequiredSet = array_values(array_unique(array_map('intval', $activeRequiredBranchIds)));

        $lockedBranches = Branch::query()
            ->where('shop_id', $lockedShop->id)
            ->whereIn('id', $uniqueIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        foreach ($uniqueIds as $branchId) {
            /** @var Branch|null $branch */
            $branch = $lockedBranches->get($branchId);
            if ($branch === null) {
                throw TenantContextException::unauthorizedBranch();
            }

            // F-P3-14: Enforce active branch membership BEFORE checking $branch->is_active so unauthorized
            // branch users receive 403 BRANCH_ACCESS_DENIED without leaking unauthorized branch codes/state.
            if (! $lockedActor->hasAllBranchesAccess()) {
                $hasActiveMembership = BranchUser::query()
                    ->where('shop_id', $lockedShop->id)
                    ->where('branch_id', $branchId)
                    ->where('user_id', $lockedActor->id)
                    ->where('is_active', true)
                    ->lockForUpdate()
                    ->exists();

                if (! $hasActiveMembership) {
                    throw TenantContextException::unauthorizedBranch();
                }
            }

            $mustBeActive = $requireActiveBranch || in_array($branchId, $activeRequiredSet, true);
            if ($mustBeActive && ! $branch->is_active) {
                throw LedgerException::invalidOperation("Branch '{$branch->code}' is inactive.", 422);
            }
        }

        return $uniqueIds;
    }

    private function lockAndValidateActor(Shop $lockedShop, User $actor): User
    {
        /** @var User|null $lockedActor */
        $lockedActor = User::query()
            ->where('shop_id', $lockedShop->id)
            ->where('id', $actor->id)
            ->lockForUpdate()
            ->first();

        if ($lockedActor === null || ! $lockedActor->isTenantUser()) {
            throw TenantContextException::missingTenantEmployee();
        }

        if (! $lockedActor->is_active) {
            throw new InactiveAccountException('Your user account is inactive.');
        }

        return $lockedActor;
    }

    private function lockAndValidateMerchant(Shop $lockedShop, int $merchantId, bool $requireActive): Merchant
    {
        /** @var Merchant|null $lockedMerchant */
        $lockedMerchant = Merchant::query()
            ->where('shop_id', $lockedShop->id)
            ->where('id', $merchantId)
            ->lockForUpdate()
            ->first();

        if ($lockedMerchant === null) {
            throw LedgerException::merchantNotFound();
        }

        if ($requireActive && ! $lockedMerchant->is_active) {
            throw LedgerException::merchantInactive($lockedMerchant->code);
        }

        return $lockedMerchant;
    }

    /**
     * @param  class-string<Model>  $modelClass
     */
    private function resolveDocumentNumber(
        string $modelClass,
        int $shopId,
        string $column,
        string $prefix,
        string $label,
        ?string $requested,
    ): string {
        if ($requested !== null && trim($requested) !== '') {
            $normalized = strtoupper(trim($requested));
            $exists = $modelClass::query()
                ->where('shop_id', $shopId)
                ->where($column, $normalized)
                ->exists();

            if ($exists) {
                throw LedgerException::duplicateDocumentNumber($label, $normalized);
            }

            return $normalized;
        }

        $seq = $modelClass::query()->where('shop_id', $shopId)->count() + 1;

        do {
            $candidate = sprintf('%s-%06d', $prefix, $seq);
            $exists = $modelClass::query()
                ->where('shop_id', $shopId)
                ->where($column, $candidate)
                ->exists();
            $seq++;
        } while ($exists);

        return $candidate;
    }
}
