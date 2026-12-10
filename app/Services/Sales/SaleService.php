<?php

namespace App\Services\Sales;

use App\Enums\BusinessPeriodStatus;
use App\Enums\GoldItemStatus;
use App\Enums\InventoryLocationType;
use App\Enums\InventoryMovementType;
use App\Enums\InvoiceStatus;
use App\Enums\OperatingScope;
use App\Enums\PaymentMethod;
use App\Exceptions\InactiveAccountException;
use App\Exceptions\InventoryException;
use App\Exceptions\LedgerException;
use App\Exceptions\RecoveryException;
use App\Exceptions\SaleException;
use App\Exceptions\TenantContextException;
use App\Models\Branch;
use App\Models\BranchUser;
use App\Models\BusinessPeriod;
use App\Models\GoldItem;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Merchant;
use App\Models\Shop;
use App\Models\Treasury;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Inventory\InventoryMovementRecorder;
use App\Services\Ledger\MerchantLedgerOperationService;
use App\Services\Receipts\ReceiptOutboxRecorder;
use App\Services\Recovery\DurableOperationRecorder;
use App\Services\Treasury\TreasuryMovementRecorder;
use App\Support\Tenancy\OperatingContext;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\DB;

class SaleService
{
    private readonly DurableOperationRecorder $durableOperationRecorder;

    public function __construct(
        private readonly InventoryMovementRecorder $inventoryMovementRecorder,
        private readonly TreasuryMovementRecorder $treasuryMovementRecorder,
        private readonly MerchantLedgerOperationService $merchantLedgerOperationService,
        private readonly ReceiptOutboxRecorder $receiptOutboxRecorder,
        private readonly AuditLogger $auditLogger,
        ?DurableOperationRecorder $durableOperationRecorder = null,
    ) {
        $this->durableOperationRecorder = $durableOperationRecorder ?? app(DurableOperationRecorder::class);
    }

    /**
     * Execute a multi-item gold sale in a single atomic InnoDB transaction.
     *
     * Canonical lock order (aligned across Phase 0, Phase 1, Phase 2, and Phase 3):
     * 1. shops (FOR UPDATE)
     * 2. users (FOR UPDATE — revalidates actor active status & tenant membership post-lock)
     * 3. branches (FOR UPDATE, when branched — revalidates branch active status post-lock)
     * 4. branch_user (FOR UPDATE, when branched & actor lacks all-branches access)
     * 5. business_periods (FOR UPDATE — enforces closed-day setting & period linkage)
     * 6. merchants (FOR UPDATE in id ASC, when consigned items link to registered merchants)
     * 7. treasuries (FOR UPDATE via withTrashed — blocks inactive or soft-deleted treasury)
     * 8. gold_items (resolved to sorted IDs first, locked strictly via PRIMARY id ASC FOR UPDATE)
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $durableCaptureContext
     */
    public function createSale(
        OperatingContext $context,
        array $data,
        User $actor,
        array $durableCaptureContext = [],
    ): Invoice {
        return DB::transaction(function () use ($context, $data, $actor, $durableCaptureContext): Invoice {
            /** @var Shop $lockedShop */
            $lockedShop = Shop::query()->with('settings')->lockForUpdate()->findOrFail($context->shopId);

            if (! $lockedShop->isOperational()) {
                throw TenantContextException::inactiveShop();
            }

            if ((bool) $lockedShop->has_branches !== $context->hasBranches) {
                throw InventoryException::invalidBranchForOperation(
                    'Operating branch configuration changed. Please retry the request.'
                );
            }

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

            $lockedBranch = null;
            if ($lockedShop->has_branches) {
                if ($context->branchId === null) {
                    throw InventoryException::invalidBranchForOperation(
                        'Active operating branch is required to create a sale invoice.'
                    );
                }

                /** @var Branch|null $lockedBranch */
                $lockedBranch = Branch::query()
                    ->where('shop_id', $lockedShop->id)
                    ->where('id', $context->branchId)
                    ->lockForUpdate()
                    ->first();

                if ($lockedBranch === null || ! $lockedBranch->is_active) {
                    throw InventoryException::invalidBranchForOperation(
                        'Operating branch is inactive or does not belong to this shop.'
                    );
                }

                if (! $lockedActor->hasAllBranchesAccess()) {
                    $hasActiveMembership = BranchUser::query()
                        ->where('shop_id', $lockedShop->id)
                        ->where('branch_id', $lockedBranch->id)
                        ->where('user_id', $lockedActor->id)
                        ->where('is_active', true)
                        ->lockForUpdate()
                        ->exists();

                    if (! $hasActiveMembership) {
                        throw TenantContextException::unauthorizedBranch();
                    }
                }
            } elseif ($context->branchId !== null) {
                throw InventoryException::invalidBranchForOperation(
                    'Branchless shops cannot create branch-scoped sale invoices.'
                );
            }

            // Step 5-8 + atomic persistence delegated to shared locked-transaction engine.
            return $this->createSaleWithinLockedTenantTransaction(
                lockedShop: $lockedShop,
                lockedActor: $lockedActor,
                lockedBranch: $lockedBranch,
                data: $data,
                durableCaptureContext: $durableCaptureContext,
            );
        }, 5);
    }

    /**
     * Execute a multi-item gold sale inside an ALREADY-LOCKED canonical tenant transaction.
     *
     * Caller MUST have already locked (in strict top-down canonical order):
     * 1. shops (FOR UPDATE, with 'settings' loaded and operational verified)
     * 2. users (FOR UPDATE — active tenant user verified)
     * 3. branches (FOR UPDATE, when branched — active branch verified)
     * 4. branch_user (FOR UPDATE, when branched & actor lacks all-branches access)
     * (Optionally pos_devices -> sync_operations for Phase 4 offline sync.)
     *
     * This method preserves exact canonical lock order:
     * - business_periods (unless $periodResolvedExplicitly = true, meaning caller already locked periods)
     * - merchants (id ASC FOR UPDATE)
     * - treasuries (via $resolveAndLockTreasury callback or default branch/shop treasury resolver)
     * - gold_items (PRIMARY id ASC FOR UPDATE)
     * - transactional receipt outbox insert (rolls back entire sale on any failure)
     *
     * @param  array<string, mixed>  $data
     * @param  (Closure(Shop, ?Branch): Treasury)|null  $resolveAndLockTreasury
     * @param  array<string, mixed>  $auditMetadata
     * @param  array<string, mixed>  $durableCaptureContext
     * @param  array<int, array{journal_entry_id?: ?int, entry_number?: ?string, posted_at?: ?CarbonInterface}>  $consignmentJournalOverridesByItemId
     */
    public function createSaleWithinLockedTenantTransaction(
        Shop $lockedShop,
        User $lockedActor,
        ?Branch $lockedBranch,
        array $data,
        ?CarbonInterface $soldAtOverride = null,
        bool $periodResolvedExplicitly = false,
        ?BusinessPeriod $explicitActivePeriod = null,
        ?BusinessPeriod $explicitLatestPeriod = null,
        ?Closure $resolveAndLockTreasury = null,
        array $auditMetadata = [],
        bool $suppressDurableLogAppend = false,
        array $durableCaptureContext = [],
        ?string $invoiceUuidOverride = null,
        ?int $invoiceIdOverride = null,
        array $consignmentJournalOverridesByItemId = [],
    ): Invoice {
        // Step 5: Lock latest business period (unless already resolved/locked by caller, e.g. Phase 4 sync period check).
        if ($periodResolvedExplicitly) {
            $latestPeriod = $explicitLatestPeriod;
            $activePeriod = $explicitActivePeriod;
        } else {
            /** @var BusinessPeriod|null $latestPeriod */
            $latestPeriod = BusinessPeriod::query()
                ->where('shop_id', $lockedShop->id)
                ->orderByDesc('period_number')
                ->lockForUpdate()
                ->first();

            $activePeriod = null;
            if ($latestPeriod !== null) {
                if ($latestPeriod->status === BusinessPeriodStatus::OPEN) {
                    $activePeriod = $latestPeriod;
                } elseif (! (bool) ($lockedShop->settings?->allow_sale_on_closed_day ?? false)) {
                    throw LedgerException::businessPeriodClosed();
                }
            }
        }

        // Step 6: Resolve requested item IDs & candidate consignment merchants so merchants lock BEFORE treasuries & gold_items.
        [$sortedItemIds, $requestedCodes, $candidateMerchantIds] = $this->resolveRequestedItemIdsAndMerchants($lockedShop->id, $data);

        /** @var Collection<int, Merchant> $lockedMerchants */
        $lockedMerchants = $candidateMerchantIds !== []
            ? Merchant::query()
                ->where('shop_id', $lockedShop->id)
                ->whereIn('id', $candidateMerchantIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id')
            : collect();

        // Step 7: Lock operating location treasury (or explicitly authorized override treasury strictly after merchants).
        $lockedTreasury = $resolveAndLockTreasury !== null
            ? $resolveAndLockTreasury($lockedShop, $lockedBranch)
            : $this->treasuryMovementRecorder->resolveAndLockTreasury($lockedShop, $lockedBranch);

        // Step 8: Lock requested gold items strictly via PRIMARY key (id ASC).
        $lockedItems = $this->lockItemsBySortedIds($lockedShop->id, $sortedItemIds, $requestedCodes);

        $lockedContext = new OperatingContext(
            shopId: (int) $lockedShop->id,
            shop: $lockedShop,
            hasBranches: (bool) $lockedShop->has_branches,
            scope: $lockedBranch !== null ? OperatingScope::BRANCH : OperatingScope::SHOP,
            branchId: $lockedBranch?->id,
            branch: $lockedBranch,
        );

        $subtotalPiasters = 0;
        $totalWeightMg = 0;

        /** @var GoldItem $item */
        foreach ($lockedItems as $item) {
            $item->assertAvailableForSaleOrTransfer($lockedContext);

            if ($item->price_piasters === null || (int) $item->price_piasters <= 0) {
                throw SaleException::itemPriceNotSet($item->code);
            }

            if ($item->isConsignment() && $item->merchant_id !== null) {
                if ($activePeriod === null) {
                    throw $latestPeriod !== null
                        ? LedgerException::businessPeriodClosed('Cannot sell merchant-linked consigned gold while the business period is closed.')
                        : LedgerException::noOpenBusinessPeriod('Open a business period before selling merchant-linked consigned gold.');
                }

                if (! $lockedMerchants->has((int) $item->merchant_id)) {
                    throw LedgerException::merchantNotFound();
                }
            }

            $subtotalPiasters += (int) $item->price_piasters;
            $totalWeightMg += (int) $item->weight_mg;
        }

        $totalPiasters = $subtotalPiasters;
        $invoiceNumber = $this->resolveInvoiceNumber($lockedShop->id, $data['invoice_number'] ?? null);
        $operationNumber = $this->resolveOperationNumber($lockedShop->id, $data['operation_number'] ?? null, $invoiceNumber);
        $paymentMethod = PaymentMethod::from((string) ($data['payment_method'] ?? PaymentMethod::CASH->value));

        $now = now();
        $soldAt = $soldAtOverride ?? $now;

        $invoiceAttributes = [
            'shop_id' => $lockedShop->id,
            'branch_id' => $lockedBranch?->id,
            'treasury_id' => $lockedTreasury->id,
            'business_period_id' => $activePeriod?->id,
            'invoice_number' => $invoiceNumber,
            'operation_number' => $operationNumber,
            'status' => InvoiceStatus::COMPLETED,
            'currency_code' => $lockedShop->currency_code,
            'subtotal_piasters' => $subtotalPiasters,
            'total_piasters' => $totalPiasters,
            'total_weight_mg' => $totalWeightMg,
            'payment_method' => $paymentMethod,
            'customer_name' => $data['customer_name'] ?? null,
            'customer_phone' => $data['customer_phone'] ?? null,
            'notes' => $data['notes'] ?? null,
            'sold_by' => $lockedActor->id,
            'sold_at' => $soldAt,
        ];

        if ($invoiceUuidOverride !== null && $invoiceUuidOverride !== '') {
            $invoiceAttributes['uuid'] = $invoiceUuidOverride;
        }

        if ($invoiceIdOverride !== null && $invoiceIdOverride > 0) {
            $invoice = new Invoice;
            $invoice->forceFill(array_merge(['id' => $invoiceIdOverride], $invoiceAttributes));
            $invoice->save();
        } else {
            $invoice = Invoice::query()->create($invoiceAttributes);
        }

        $fromLocationType = $lockedBranch !== null
            ? InventoryLocationType::BRANCH
            : InventoryLocationType::SHOP;

        $soldItemCodes = [];
        $consignmentJournalEntryIds = [];
        $createdInvoiceItems = new EloquentCollection;

        /** @var GoldItem $item */
        foreach ($lockedItems as $item) {
            $unitPrice = (int) $item->price_piasters;
            $soldItemCodes[] = $item->code;

            $invoiceItem = InvoiceItem::query()->create([
                'shop_id' => $lockedShop->id,
                'invoice_id' => $invoice->id,
                'gold_item_id' => $item->id,
                'item_code' => $item->code,
                'item_name' => $item->name,
                'karat' => (int) $item->karat,
                'weight_mg' => (int) $item->weight_mg,
                'ownership_type' => $item->ownership_type,
                'unit_price_piasters' => $unitPrice,
                'line_total_piasters' => $unitPrice,
                'created_at' => $now,
            ]);
            $createdInvoiceItems->push($invoiceItem);

            $itemUpdates = [
                'status' => GoldItemStatus::SOLD,
                'location_type' => InventoryLocationType::SOLD,
                'branch_id' => null,
                'in_transit_transfer_id' => null,
            ];

            if ($item->isConsignment()) {
                $itemUpdates['consignment_settlement_status'] = 'pending_settlement';
            }

            $item->update($itemUpdates);

            $this->inventoryMovementRecorder->record(
                shopId: $lockedShop->id,
                type: InventoryMovementType::SALE,
                ownership: $item->ownership_type,
                karat: (int) $item->karat,
                weightMg: (int) $item->weight_mg,
                source: $invoice,
                actor: $lockedActor,
                goldItemId: (int) $item->id,
                fromType: $fromLocationType,
                fromBranchId: $lockedBranch?->id,
                toType: InventoryLocationType::SOLD,
                toBranchId: null,
                metadata: [
                    'invoice_number' => $invoice->invoice_number,
                    'item_code' => $item->code,
                    'unit_price_piasters' => $unitPrice,
                ],
            );

            // Phase 3 integration (Ticket 04 INVENTORY-009): Atomically post merchant gold payable journal once on consignment sale.
            if ($item->isConsignment() && $item->merchant_id !== null && $activePeriod !== null) {
                /** @var Merchant $consignmentMerchant */
                $consignmentMerchant = $lockedMerchants->get((int) $item->merchant_id);
                $journalOverride = $consignmentJournalOverridesByItemId[(int) $item->id] ?? [];

                $consignmentJournal = $this->merchantLedgerOperationService->postConsignmentSalePayableWithinTransaction(
                    lockedShop: $lockedShop,
                    lockedOpenPeriod: $activePeriod,
                    lockedItem: $item,
                    lockedMerchant: $consignmentMerchant,
                    invoice: $invoice,
                    lockedActor: $lockedActor,
                    journalEntryIdOverride: isset($journalOverride['journal_entry_id']) ? (int) $journalOverride['journal_entry_id'] : null,
                    entryNumberOverride: isset($journalOverride['entry_number']) ? (string) $journalOverride['entry_number'] : null,
                    postedAtOverride: $journalOverride['posted_at'] ?? null,
                );
                $consignmentJournalEntryIds[] = (int) $consignmentJournal->id;
            }
        }

        $treasuryMovement = $this->treasuryMovementRecorder->recordSaleInflow(
            lockedTreasury: $lockedTreasury,
            invoice: $invoice,
            actor: $lockedActor,
            metadata: array_merge([
                'invoice_number' => $invoice->invoice_number,
                'payment_method' => $paymentMethod->value,
                'item_count' => $lockedItems->count(),
                'item_codes' => $soldItemCodes,
            ], $auditMetadata !== [] ? ['sync_context' => $auditMetadata] : []),
        );

        // Phase 4 integration (Ticket 03 SYNC-005): Enqueue receipt outbox job inside exact same InnoDB transaction.
        $receiptDelivery = $this->receiptOutboxRecorder->enqueueForInvoiceWithinTransaction(
            lockedShop: $lockedShop,
            lockedBranch: $lockedBranch,
            invoice: $invoice,
            invoiceItems: $createdInvoiceItems,
        );

        $this->auditLogger->log(
            action: 'sales.invoice.created',
            auditable: $invoice,
            shopId: $lockedShop->id,
            branchId: $lockedBranch?->id,
            actor: $lockedActor,
            newValues: [
                'invoice_number' => $invoice->invoice_number,
                'operation_number' => $invoice->operation_number,
                'currency_code' => $invoice->currency_code,
                'total_piasters' => (int) $invoice->total_piasters,
                'total_weight_mg' => (int) $invoice->total_weight_mg,
                'payment_method' => $paymentMethod->value,
                'item_codes' => $soldItemCodes,
                'treasury_id' => (int) $lockedTreasury->id,
                'treasury_movement_id' => (int) $treasuryMovement->id,
                'business_period_id' => $activePeriod?->id,
                'consignment_journal_entry_ids' => $consignmentJournalEntryIds,
                'receipt_delivery_id' => $receiptDelivery?->id,
                'sold_at' => $soldAt->toIso8601String(),
            ],
            metadata: $auditMetadata,
        );

        // Phase 5 (DR-Q1, DR-Q6): Schedule durable cashier operation capture STRICTLY AFTER InnoDB commit.
        if (! $suppressDurableLogAppend) {
            $this->durableOperationRecorder->scheduleApprovedSaleCapture(
                shopId: (int) $lockedShop->id,
                invoiceId: (int) $invoice->id,
                captureContext: $durableCaptureContext,
            );
        }

        return $invoice->load([
            'branch',
            'treasury',
            'items',
            'soldBy',
            'treasuryMovements',
            'receiptDelivery',
        ]);
    }

    /**
     * Resolve requested items to deterministic sorted primary-key IDs plus candidate consignment merchant IDs
     * so merchants can be locked strictly BEFORE treasuries and gold_items (canonical lock hierarchy).
     *
     * @param  array<string, mixed>  $data
     * @return array{0: list<int>, 1: list<string>|null, 2: list<int>}
     */
    private function resolveRequestedItemIdsAndMerchants(int $shopId, array $data): array
    {
        $requestedCodes = null;

        if (! empty($data['item_codes'])) {
            $codes = array_values(array_map(
                static fn (string $code): string => strtoupper(trim($code)),
                $data['item_codes']
            ));

            if (count($codes) !== count(array_unique($codes))) {
                throw SaleException::duplicateItemsInRequest();
            }

            // Step 1: Unlocked code -> ID & merchant resolution.
            $resolved = GoldItem::query()
                ->where('shop_id', $shopId)
                ->whereIn('code', $codes)
                ->get(['id', 'code', 'merchant_id']);

            $foundCodes = $resolved->pluck('code')->map(static fn (string $c): string => strtoupper($c))->all();
            $missing = array_values(array_diff($codes, $foundCodes));

            if ($missing !== []) {
                throw SaleException::itemsNotFound($missing);
            }

            $requestedCodes = $codes;
            $ids = $resolved->pluck('id')->map(static fn ($id): int => (int) $id)->all();
            $merchantIds = $resolved->pluck('merchant_id')->filter()->map(static fn ($id): int => (int) $id)->unique()->values()->all();
        } else {
            $ids = array_values(array_map('intval', $data['item_ids'] ?? []));
            if ($ids === []) {
                throw SaleException::itemsNotFound([]);
            }

            if (count($ids) !== count(array_unique($ids))) {
                throw SaleException::duplicateItemsInRequest();
            }

            $merchantIds = GoldItem::query()
                ->where('shop_id', $shopId)
                ->whereIn('id', $ids)
                ->whereNotNull('merchant_id')
                ->pluck('merchant_id')
                ->map(static fn ($id): int => (int) $id)
                ->unique()
                ->values()
                ->all();
        }

        // Step 2: Deterministic ascending primary-key sort before locking.
        sort($ids, SORT_NUMERIC);
        sort($merchantIds, SORT_NUMERIC);

        return [$ids, $requestedCodes, $merchantIds];
    }

    /**
     * Acquire InnoDB row locks strictly via PRIMARY key (id ASC) without secondary-index filesort (AUD-P2-02).
     *
     * @param  list<int>  $ids
     * @param  list<string>|null  $requestedCodes
     * @return EloquentCollection<int, GoldItem>
     */
    private function lockItemsBySortedIds(int $shopId, array $ids, ?array $requestedCodes): EloquentCollection
    {
        /** @var EloquentCollection<int, GoldItem> $items */
        $items = GoldItem::query()
            ->whereIn('id', $ids)
            ->where('shop_id', $shopId)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $foundIds = $items->pluck('id')->map(static fn ($id): int => (int) $id)->all();
        $missingIds = array_values(array_diff($ids, $foundIds));

        if ($missingIds !== []) {
            throw SaleException::itemsNotFound($missingIds);
        }

        if ($requestedCodes !== null) {
            $lockedCodes = $items->pluck('code')->map(static fn (string $c): string => strtoupper($c))->all();
            $missingCodes = array_values(array_diff($requestedCodes, $lockedCodes));
            if ($missingCodes !== []) {
                throw SaleException::itemsNotFound($missingCodes);
            }
        }

        return $items;
    }

    private function resolveInvoiceNumber(int $shopId, ?string $requestedInvoiceNumber): string
    {
        if ($requestedInvoiceNumber !== null && trim($requestedInvoiceNumber) !== '') {
            $normalized = strtoupper(trim($requestedInvoiceNumber));

            $exists = Invoice::query()
                ->where('shop_id', $shopId)
                ->where('invoice_number', $normalized)
                ->exists();

            if ($exists) {
                throw SaleException::invoiceNumberAlreadyExists($normalized);
            }

            return $normalized;
        }

        $seq = Invoice::query()->where('shop_id', $shopId)->count() + 1;

        do {
            $candidate = sprintf('INV-%06d', $seq);
            $exists = Invoice::query()
                ->where('shop_id', $shopId)
                ->where('invoice_number', $candidate)
                ->exists();
            $seq++;
        } while ($exists);

        return $candidate;
    }

    private function resolveOperationNumber(int $shopId, ?string $requestedOperationNumber, string $invoiceNumber): string
    {
        $normalized = ($requestedOperationNumber !== null && trim($requestedOperationNumber) !== '')
            ? strtoupper(trim($requestedOperationNumber))
            : $invoiceNumber;

        $exists = Invoice::query()
            ->where('shop_id', $shopId)
            ->where('operation_number', $normalized)
            ->exists();

        if ($exists) {
            throw RecoveryException::operationNumberAlreadyExists($normalized);
        }

        return $normalized;
    }
}
