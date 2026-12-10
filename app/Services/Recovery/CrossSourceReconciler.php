<?php

namespace App\Services\Recovery;

use App\Contracts\Receipts\ExternalReceiptClient;
use App\Contracts\Recovery\DurableOperationStore;
use App\Enums\GoldItemStatus;
use App\Enums\InventoryLocationType;
use App\Enums\InventoryMovementType;
use App\Enums\JournalEntryType;
use App\Enums\OperatingScope;
use App\Enums\ReceiptDeliveryStatus;
use App\Enums\RecoveryDiscrepancyCategory;
use App\Enums\RecoveryDiscrepancyStatus;
use App\Enums\RecoveryDiscrepancyType;
use App\Enums\RecoveryVerdict;
use App\Models\Branch;
use App\Models\BusinessPeriod;
use App\Models\GoldItem;
use App\Models\IdempotencyKey;
use App\Models\InventoryMovement;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\ReceiptDelivery;
use App\Models\RecoveryDiscrepancy;
use App\Models\RecoveryRun;
use App\Models\Shop;
use App\Models\SyncOperation;
use App\Models\Treasury;
use App\Models\TreasuryMovement;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Inventory\InventoryReconciliationService;
use App\Services\Ledger\BusinessPeriodService;
use App\Services\Ledger\LedgerAccountService;
use App\Support\Receipts\ExternalReceiptRecord;
use App\Support\Recovery\ClosingSemanticComparator;
use App\Support\Recovery\DurableClosingRecord;
use App\Support\Recovery\DurableOperationRecord;
use App\Support\Recovery\IdRemapRegistry;
use App\Support\Recovery\RecoveryReconciliationReport;
use App\Support\Tenancy\OperatingContext;
use Illuminate\Support\Facades\DB;
use LogicException;
use Throwable;

/**
 * 3-Way Cross-Source Reconciler (Ticket 05, DR-Q1, DR-Q3, Mandatory Invariants #5 & #6).
 *
 * Reconciles:
 *  1. Separate SQLite WAL Durable Operation & Closing Store
 *  2. Primary MariaDB/MySQL InnoDB Tenant State (strictly shop_id = target)
 *  3. External Receipt Service (strictly outside DB transactions, fail-closed)
 *
 * Explicitly classifies EVERY anomaly into one of 4 categories:
 *   - missing
 *   - duplicated
 *   - conflicting
 *   - unverifiable
 *
 * Enforces Mandatory Invariant #6: NEVER marks an unverifiable recovery as matched/completed.
 * Enforces DR-Q3: Verifies holistic semantic parity across financial totals, inventory conservation,
 * dual-unit trial balance, daily closing integrity + business facts, dependent FKs/polymorphic links,
 * and external receipt 1:1 parity — never relying on surrogate PK equality alone.
 */
class CrossSourceReconciler
{
    public function __construct(
        private readonly DurableOperationStore $durableStore,
        private readonly ExternalReceiptClient $externalReceiptClient,
        private readonly InventoryReconciliationService $inventoryReconciliationService,
        private readonly LedgerAccountService $ledgerAccountService,
        private readonly BusinessPeriodService $businessPeriodService,
        private readonly AuditLogger $auditLogger,
    ) {}

    public function reconcile(
        int $shopId,
        ?RecoveryRun $run = null,
        ?IdRemapRegistry $idMap = null,
        ?User $actor = null,
        bool $persistDiscrepancies = true,
        bool $recordAudit = true,
    ): RecoveryReconciliationReport {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('CrossSourceReconciler::reconcile() must execute strictly outside any database transaction.');
        }

        /** @var Shop $shop */
        $shop = Shop::query()->with('settings')->findOrFail($shopId);
        $effectiveIdMap = $idMap ?? ($run !== null ? IdRemapRegistry::fromCheckpoint($run->decodedCheckpoint()) : new IdRemapRegistry);

        /** @var array<string, array<string, mixed>> $discrepanciesByFingerprint */
        $discrepanciesByFingerprint = [];

        $addDiscrepancy = static function (
            RecoveryDiscrepancyType $type,
            ?int $branchId,
            ?string $operationNumber,
            ?string $invoiceNumber,
            ?string $receiptIdempotencyKey,
            ?string $externalReceiptRef,
            array $details,
        ) use ($shopId, &$discrepanciesByFingerprint): void {
            $fingerprint = RecoveryDiscrepancy::buildFingerprint(
                shopId: $shopId,
                type: $type,
                operationNumber: $operationNumber,
                invoiceNumber: $invoiceNumber,
                receiptIdempotencyKey: $receiptIdempotencyKey,
                externalReceiptRef: $externalReceiptRef,
            );

            if (! isset($discrepanciesByFingerprint[$fingerprint])) {
                $discrepanciesByFingerprint[$fingerprint] = [
                    'fingerprint' => $fingerprint,
                    'category' => $type->category()->value,
                    'discrepancy_type' => $type->value,
                    'status' => RecoveryDiscrepancyStatus::MANUAL_REVIEW_REQUIRED->value,
                    'branch_id' => $branchId,
                    'operation_number' => $operationNumber,
                    'invoice_number' => $invoiceNumber,
                    'receipt_idempotency_key' => $receiptIdempotencyKey,
                    'external_receipt_ref' => $externalReceiptRef,
                    'details' => $details,
                ];
            }
        };

        // ---------------------------------------------------------------------
        // SOURCE 1: Separate SQLite WAL Durable Operation & Closing Store
        // ---------------------------------------------------------------------
        $durableStoreHealthy = false;
        /** @var array<string, DurableOperationRecord> $validOpsByOpNum */
        $validOpsByOpNum = [];
        /** @var array<string, DurableOperationRecord> $validOpsByInvNum */
        $validOpsByInvNum = [];
        /** @var list<DurableClosingRecord> $validClosings */
        $validClosings = [];
        $corruptOpsCount = 0;
        $corruptClosingsCount = 0;

        $storeHealth = $this->durableStore->verifyIntegrity($shopId);
        // F-P5-03: Distinguish whole-store structural corruption (missing/empty/PRAGMA failure/missing tables)
        // from individual tampered rows so valid rows are still inspected in Reconciliation A while every
        // invalid row is individually reported as DURABLE_LOG_CHECKSUM_INVALID (never trusted or replayed).
        if (
            ! $storeHealth['exists']
            || $storeHealth['integrity_check'] !== 'ok'
            || ! (bool) ($storeHealth['structurally_valid'] ?? true)
        ) {
            $addDiscrepancy(
                RecoveryDiscrepancyType::DURABLE_STORE_CORRUPTED,
                null,
                null,
                null,
                null,
                null,
                [
                    'reason' => 'Separate SQLite durable store is missing, unreadable, or failed PRAGMA integrity_check.',
                    'exists' => $storeHealth['exists'],
                    'integrity_check' => $storeHealth['integrity_check'],
                    'error' => $storeHealth['error'],
                ],
            );
        } else {
            $durableStoreHealthy = true;

            try {
                foreach ($this->durableStore->listOperationsForShop($shopId) as $entry) {
                    /** @var DurableOperationRecord $record */
                    $record = $entry['record'];
                    $opNum = strtoupper(trim($record->operationNumber));
                    $invNum = strtoupper(trim($record->invoiceNumber));

                    if (! $entry['checksum_valid'] || ! $entry['hmac_valid']) {
                        $corruptOpsCount++;
                        $addDiscrepancy(
                            RecoveryDiscrepancyType::DURABLE_LOG_CHECKSUM_INVALID,
                            $this->safeExistingBranchId($shopId, $record->branchId, $effectiveIdMap),
                            $opNum,
                            $invNum,
                            $record->receiptIdempotencyKey,
                            null,
                            [
                                'reason' => 'Durable cashier operation row failed SHA-256 or HMAC integrity verification.',
                                'checksum_valid' => $entry['checksum_valid'],
                                'hmac_valid' => $entry['hmac_valid'],
                            ],
                        );

                        continue;
                    }

                    $validOpsByOpNum[$opNum] = $record;
                    $validOpsByInvNum[$invNum] = $record;
                }

                foreach ($this->durableStore->listDailyClosingsForShop($shopId) as $entry) {
                    /** @var DurableClosingRecord $closing */
                    $closing = $entry['record'];
                    if (! $entry['checksum_valid'] || ! $entry['hmac_valid']) {
                        $corruptClosingsCount++;
                        $addDiscrepancy(
                            RecoveryDiscrepancyType::DURABLE_LOG_CHECKSUM_INVALID,
                            null,
                            'PERIOD-'.$closing->periodNumber,
                            null,
                            null,
                            null,
                            [
                                'reason' => 'Durable daily closing row failed SHA-256 or HMAC integrity verification.',
                                'period_number' => $closing->periodNumber,
                                'business_date' => $closing->businessDate,
                                'checksum_valid' => $entry['checksum_valid'],
                                'hmac_valid' => $entry['hmac_valid'],
                            ],
                        );

                        continue;
                    }

                    $validClosings[] = $closing;
                }
            } catch (Throwable $e) {
                $durableStoreHealthy = false;
                $addDiscrepancy(
                    RecoveryDiscrepancyType::DURABLE_STORE_CORRUPTED,
                    null,
                    null,
                    null,
                    null,
                    null,
                    [
                        'reason' => 'Failed to read durable operation store cleanly.',
                        'error' => $e->getMessage(),
                    ],
                );
            }
        }

        // ---------------------------------------------------------------------
        // SOURCE 2: Primary MariaDB/MySQL InnoDB State (strictly shop_id = $shopId)
        // ---------------------------------------------------------------------
        $invoices = Invoice::query()
            ->with(['items.goldItem', 'treasuryMovements', 'receiptDelivery'])
            ->where('shop_id', $shopId)
            ->orderBy('id')
            ->get();

        /** @var array<string, Invoice> $invoicesByOpNum */
        $invoicesByOpNum = [];
        /** @var array<string, Invoice> $invoicesByInvNum */
        $invoicesByInvNum = [];
        /** @var array<int, Invoice> $invoicesById */
        $invoicesById = [];

        foreach ($invoices as $invoice) {
            $opKey = strtoupper(trim((string) ($invoice->operation_number ?? $invoice->invoice_number)));
            $invKey = strtoupper(trim((string) $invoice->invoice_number));
            $invoicesByOpNum[$opKey] = $invoice;
            $invoicesByInvNum[$invKey] = $invoice;
            $invoicesById[(int) $invoice->id] = $invoice;
        }

        $saleInventoryMovements = InventoryMovement::query()
            ->where('shop_id', $shopId)
            ->where('movement_type', InventoryMovementType::SALE->value)
            ->where('source_type', (new Invoice)->getMorphClass())
            ->orderBy('id')
            ->get()
            ->groupBy('source_id');

        $consignmentJournalsByItemId = JournalEntry::query()
            ->with('lines')
            ->where('shop_id', $shopId)
            ->where('entry_type', JournalEntryType::CONSIGNMENT_SALE_PAYABLE->value)
            ->where('source_type', (new GoldItem)->getMorphClass())
            ->orderBy('id')
            ->get()
            ->groupBy('source_id');

        // ---------------------------------------------------------------------
        // SOURCE 3: External Receipt Service (strictly outside TX, fail-closed)
        // ---------------------------------------------------------------------
        $externalReachable = true;
        /** @var array<string, ExternalReceiptRecord> $externalByKey */
        $externalByKey = [];

        try {
            $externalList = $this->externalReceiptClient->listForShop($shopId);
            foreach ($externalList as $ext) {
                if ((int) $ext->shopId !== $shopId) {
                    continue;
                }
                $externalByKey[$ext->idempotencyKey] = $ext;
            }
        } catch (Throwable $e) {
            $externalReachable = false;
            $addDiscrepancy(
                RecoveryDiscrepancyType::EXTERNAL_RECEIPT_SERVICE_UNVERIFIABLE,
                null,
                null,
                null,
                null,
                null,
                [
                    'reason' => 'External receipt service is unreachable or returned an invalid response during reconciliation.',
                    'error' => $e->getMessage(),
                ],
            );
        }

        // ---------------------------------------------------------------------
        // RECONCILIATION A: Durable Operations <-> Primary DB Invoices
        // ---------------------------------------------------------------------
        if ($durableStoreHealthy) {
            foreach ($validOpsByOpNum as $opNum => $op) {
                $invNum = strtoupper(trim($op->invoiceNumber));
                $byOp = $invoicesByOpNum[$opNum] ?? null;
                $byInv = $invoicesByInvNum[$invNum] ?? null;

                if ($byOp !== null && $byInv !== null && (int) $byOp->id !== (int) $byInv->id) {
                    $addDiscrepancy(
                        RecoveryDiscrepancyType::OPERATION_INVOICE_IDENTITY_CONFLICT,
                        $this->safeExistingBranchId($shopId, $op->branchId, $effectiveIdMap),
                        $opNum,
                        $invNum,
                        $op->receiptIdempotencyKey,
                        null,
                        [
                            'reason' => 'operation_number and invoice_number resolve to two distinct database invoices.',
                            'invoice_id_by_operation' => (int) $byOp->id,
                            'invoice_id_by_invoice_number' => (int) $byInv->id,
                        ],
                    );

                    continue;
                }

                $invoice = $byOp ?? $byInv;
                if ($invoice === null) {
                    $addDiscrepancy(
                        RecoveryDiscrepancyType::MISSING_DATABASE_INVOICE,
                        $this->safeExistingBranchId($shopId, $op->branchId, $effectiveIdMap),
                        $opNum,
                        $invNum,
                        $op->receiptIdempotencyKey,
                        $externalByKey[$op->receiptIdempotencyKey]->externalReceiptRef ?? null,
                        [
                            'reason' => 'Approved durable cashier operation is missing from primary database invoices.',
                            'expected_total_piasters' => $op->totalPiasters,
                            'expected_total_weight_mg' => $op->totalWeightMg,
                            'source_channel' => $op->sourceChannel,
                        ],
                    );

                    continue;
                }

                $actualOpNum = strtoupper(trim((string) ($invoice->operation_number ?? $invoice->invoice_number)));
                $actualInvNum = strtoupper(trim((string) $invoice->invoice_number));
                if ($actualOpNum !== $opNum || $actualInvNum !== $invNum) {
                    $addDiscrepancy(
                        RecoveryDiscrepancyType::OPERATION_INVOICE_IDENTITY_CONFLICT,
                        $invoice->branch_id !== null ? (int) $invoice->branch_id : null,
                        $opNum,
                        $invNum,
                        $op->receiptIdempotencyKey,
                        $invoice->receiptDelivery?->external_receipt_ref,
                        [
                            'expected_operation_number' => $opNum,
                            'actual_operation_number' => $actualOpNum,
                            'expected_invoice_number' => $invNum,
                            'actual_invoice_number' => $actualInvNum,
                        ],
                    );
                }

                // Compare amounts, weights, and item codes.
                $amountDiffs = [];
                if ((int) $invoice->total_piasters !== $op->totalPiasters) {
                    $amountDiffs[] = ['field' => 'total_piasters', 'expected' => $op->totalPiasters, 'actual' => (int) $invoice->total_piasters];
                }
                if ((int) $invoice->total_weight_mg !== $op->totalWeightMg) {
                    $amountDiffs[] = ['field' => 'total_weight_mg', 'expected' => $op->totalWeightMg, 'actual' => (int) $invoice->total_weight_mg];
                }
                $expectedCodes = array_values(array_map(
                    static fn (string $c): string => strtoupper(trim($c)),
                    is_array($op->payload['sale_input']['item_codes'] ?? null) ? $op->payload['sale_input']['item_codes'] : []
                ));
                sort($expectedCodes, SORT_STRING);
                $actualCodes = $invoice->items->pluck('item_code')->map(static fn (string $c): string => strtoupper(trim($c)))->all();
                sort($actualCodes, SORT_STRING);
                if ($expectedCodes !== [] && $expectedCodes !== $actualCodes) {
                    $amountDiffs[] = ['field' => 'item_codes', 'expected' => $expectedCodes, 'actual' => $actualCodes];
                }

                if ($amountDiffs !== []) {
                    $addDiscrepancy(
                        RecoveryDiscrepancyType::AMOUNT_OR_WEIGHT_MISMATCH,
                        $invoice->branch_id !== null ? (int) $invoice->branch_id : null,
                        $opNum,
                        $invNum,
                        $op->receiptIdempotencyKey,
                        $invoice->receiptDelivery?->external_receipt_ref,
                        [
                            'invoice_id' => (int) $invoice->id,
                            'diffs' => $amountDiffs,
                        ],
                    );
                }

                // Verify exactly 1 treasury movement matching total_piasters.
                $tmCount = $invoice->treasuryMovements->count();
                if ($tmCount > 1) {
                    $addDiscrepancy(
                        RecoveryDiscrepancyType::DUPLICATE_FINANCIAL_POSTING,
                        $invoice->branch_id !== null ? (int) $invoice->branch_id : null,
                        $opNum,
                        $invNum,
                        $op->receiptIdempotencyKey,
                        null,
                        [
                            'reason' => 'Duplicate treasury_movements detected for invoice.',
                            'invoice_id' => (int) $invoice->id,
                            'treasury_movements_count' => $tmCount,
                        ],
                    );
                } elseif ($tmCount === 0 || (int) $invoice->treasuryMovements->first()->amount_piasters !== $op->totalPiasters) {
                    $addDiscrepancy(
                        RecoveryDiscrepancyType::AMOUNT_OR_WEIGHT_MISMATCH,
                        $invoice->branch_id !== null ? (int) $invoice->branch_id : null,
                        $opNum,
                        $invNum,
                        $op->receiptIdempotencyKey,
                        null,
                        [
                            'reason' => 'Invoice treasury movement is missing or amount differs from durable operation.',
                            'invoice_id' => (int) $invoice->id,
                            'treasury_movements_count' => $tmCount,
                            'expected_piasters' => $op->totalPiasters,
                            'actual_piasters' => $tmCount > 0 ? (int) $invoice->treasuryMovements->first()->amount_piasters : null,
                        ],
                    );
                }

                // Verify inventory SALE movements & gold_item status parity.
                $invMovements = $saleInventoryMovements->get((int) $invoice->id, collect());
                $expectedItemCount = $invoice->items->count();
                if ($invMovements->count() > $expectedItemCount) {
                    $addDiscrepancy(
                        RecoveryDiscrepancyType::DUPLICATE_FINANCIAL_POSTING,
                        $invoice->branch_id !== null ? (int) $invoice->branch_id : null,
                        $opNum,
                        $invNum,
                        $op->receiptIdempotencyKey,
                        null,
                        [
                            'reason' => 'Duplicate SALE inventory_movements detected for invoice.',
                            'invoice_id' => (int) $invoice->id,
                            'expected_count' => $expectedItemCount,
                            'actual_count' => $invMovements->count(),
                        ],
                    );
                } elseif ($invMovements->count() < $expectedItemCount) {
                    $addDiscrepancy(
                        RecoveryDiscrepancyType::INVENTORY_OR_LEDGER_UNBALANCED,
                        $invoice->branch_id !== null ? (int) $invoice->branch_id : null,
                        $opNum,
                        $invNum,
                        $op->receiptIdempotencyKey,
                        null,
                        [
                            'reason' => 'Missing SALE inventory_movements for invoice items.',
                            'invoice_id' => (int) $invoice->id,
                            'expected_count' => $expectedItemCount,
                            'actual_count' => $invMovements->count(),
                        ],
                    );
                }

                foreach ($invoice->items as $invItem) {
                    $goldItem = $invItem->goldItem;
                    if (
                        $goldItem === null
                        || $goldItem->status !== GoldItemStatus::SOLD
                        || $goldItem->location_type !== InventoryLocationType::SOLD
                    ) {
                        $addDiscrepancy(
                            RecoveryDiscrepancyType::INVENTORY_OR_LEDGER_UNBALANCED,
                            $invoice->branch_id !== null ? (int) $invoice->branch_id : null,
                            $opNum,
                            $invNum,
                            $op->receiptIdempotencyKey,
                            null,
                            [
                                'reason' => "Sold item '{$invItem->item_code}' is not in sold status/location.",
                                'item_code' => $invItem->item_code,
                                'actual_status' => $goldItem?->status?->value,
                                'actual_location_type' => $goldItem?->location_type?->value,
                            ],
                        );
                    }

                    if ($goldItem !== null && $goldItem->isConsignment() && $goldItem->merchant_id !== null) {
                        $jeGroup = $consignmentJournalsByItemId->get((int) $goldItem->id, collect());
                        if ($jeGroup->count() > 1) {
                            $addDiscrepancy(
                                RecoveryDiscrepancyType::DUPLICATE_FINANCIAL_POSTING,
                                $invoice->branch_id !== null ? (int) $invoice->branch_id : null,
                                $opNum,
                                $invNum,
                                $op->receiptIdempotencyKey,
                                null,
                                [
                                    'reason' => "Duplicate CONSIGNMENT_SALE_PAYABLE journal entries for consigned item '{$goldItem->code}'.",
                                    'gold_item_id' => (int) $goldItem->id,
                                    'journal_entries_count' => $jeGroup->count(),
                                ],
                            );
                        } elseif ($jeGroup->count() === 0) {
                            $addDiscrepancy(
                                RecoveryDiscrepancyType::INVENTORY_OR_LEDGER_UNBALANCED,
                                $invoice->branch_id !== null ? (int) $invoice->branch_id : null,
                                $opNum,
                                $invNum,
                                $op->receiptIdempotencyKey,
                                null,
                                [
                                    'reason' => "Missing CONSIGNMENT_SALE_PAYABLE journal entry for sold consigned item '{$goldItem->code}'.",
                                    'gold_item_id' => (int) $goldItem->id,
                                ],
                            );
                        }
                    }
                }
            }

            // Detect DB invoices missing a durable cashier operation log entry (e.g., non-XA crash window or deleted log).
            foreach ($invoices as $invoice) {
                $opKey = strtoupper(trim((string) ($invoice->operation_number ?? $invoice->invoice_number)));
                $invKey = strtoupper(trim((string) $invoice->invoice_number));

                if (! isset($validOpsByOpNum[$opKey]) && ! isset($validOpsByInvNum[$invKey])) {
                    // Skip flagging MISSING_DURABLE_OPERATION_LOG if the row WAS present in durable store but failed checksum
                    // (already flagged as DURABLE_LOG_CHECKSUM_INVALID).
                    $alreadyCorrupt = false;
                    foreach ($discrepanciesByFingerprint as $existingDisc) {
                        if (
                            $existingDisc['discrepancy_type'] === RecoveryDiscrepancyType::DURABLE_LOG_CHECKSUM_INVALID->value
                            && ($existingDisc['operation_number'] === $opKey || $existingDisc['invoice_number'] === $invKey)
                        ) {
                            $alreadyCorrupt = true;
                            break;
                        }
                    }

                    if (! $alreadyCorrupt) {
                        $addDiscrepancy(
                            RecoveryDiscrepancyType::MISSING_DURABLE_OPERATION_LOG,
                            $invoice->branch_id !== null ? (int) $invoice->branch_id : null,
                            $opKey,
                            $invKey,
                            $invoice->receiptDelivery?->idempotency_key,
                            $invoice->receiptDelivery?->external_receipt_ref,
                            [
                                'reason' => 'Committed database invoice has no corresponding approved entry in the separate durable cashier store.',
                                'invoice_id' => (int) $invoice->id,
                                'total_piasters' => (int) $invoice->total_piasters,
                            ],
                        );
                    }
                }
            }
        }

        // ---------------------------------------------------------------------
        // RECONCILIATION B: DB Receipt Outbox <-> External Receipt Service
        // ---------------------------------------------------------------------
        $localDeliveries = ReceiptDelivery::query()
            ->with('invoice')
            ->where('shop_id', $shopId)
            ->orderBy('id')
            ->get();

        $localDeliveriesByKey = $localDeliveries->keyBy('idempotency_key');
        $externalReceiptCheckPassed = $externalReachable;

        if ($externalReachable) {
            foreach ($localDeliveries as $delivery) {
                $key = (string) $delivery->idempotency_key;
                $ext = $externalByKey[$key] ?? null;
                $invNum = $delivery->invoice?->invoice_number;
                $opNum = $delivery->invoice?->operation_number ?? $invNum;

                if ($ext === null) {
                    $externalReceiptCheckPassed = false;
                    $addDiscrepancy(
                        RecoveryDiscrepancyType::MISSING_EXTERNAL_RECEIPT,
                        $delivery->branch_id !== null ? (int) $delivery->branch_id : null,
                        $opNum !== null ? strtoupper($opNum) : null,
                        $invNum !== null ? strtoupper($invNum) : null,
                        $key,
                        $delivery->external_receipt_ref,
                        [
                            'reason' => $delivery->status === ReceiptDeliveryStatus::DELIVERED
                                ? 'Local receipt outbox is delivered, but external receipt service has no record.'
                                : 'Local receipt outbox is still not delivered externally.',
                            'local_status' => $delivery->status->value,
                            'receipt_delivery_id' => (int) $delivery->id,
                        ],
                    );

                    continue;
                }

                if ($delivery->status !== ReceiptDeliveryStatus::DELIVERED) {
                    $externalReceiptCheckPassed = false;
                    $addDiscrepancy(
                        RecoveryDiscrepancyType::RECEIPT_STATUS_MISMATCH,
                        $delivery->branch_id !== null ? (int) $delivery->branch_id : null,
                        $opNum !== null ? strtoupper($opNum) : null,
                        $invNum !== null ? strtoupper($invNum) : null,
                        $key,
                        $ext->externalReceiptRef,
                        [
                            'reason' => 'External receipt service has persisted this receipt, but local receipt_deliveries status is not delivered.',
                            'local_status' => $delivery->status->value,
                            'external_receipt_ref' => $ext->externalReceiptRef,
                            'external_received_count' => $ext->receivedCount,
                        ],
                    );
                }

                if ($ext->receivedCount > 1) {
                    $externalReceiptCheckPassed = false;
                    $addDiscrepancy(
                        RecoveryDiscrepancyType::DUPLICATE_EXTERNAL_RECEIPT_DELIVERY,
                        $delivery->branch_id !== null ? (int) $delivery->branch_id : null,
                        $opNum !== null ? strtoupper($opNum) : null,
                        $invNum !== null ? strtoupper($invNum) : null,
                        $key,
                        $ext->externalReceiptRef,
                        [
                            'reason' => 'External receipt service recorded duplicate deliveries (received_count > 1).',
                            'received_count' => $ext->receivedCount,
                            'external_receipt_ref' => $ext->externalReceiptRef,
                        ],
                    );
                }

                // Corroborate external payload vs local invoice.
                $extPayloadDiffs = $this->compareInvoiceAndExternalReceipt($delivery, $ext);
                if ($extPayloadDiffs !== []) {
                    $externalReceiptCheckPassed = false;
                    $addDiscrepancy(
                        RecoveryDiscrepancyType::RECEIPT_PAYLOAD_CONFLICT,
                        $delivery->branch_id !== null ? (int) $delivery->branch_id : null,
                        $opNum !== null ? strtoupper($opNum) : null,
                        $invNum !== null ? strtoupper($invNum) : null,
                        $key,
                        $ext->externalReceiptRef,
                        [
                            'reason' => 'External receipt payload conflicts with local database invoice.',
                            'diffs' => $extPayloadDiffs,
                        ],
                    );
                }
            }

            // Detect orphaned external receipts with no DB delivery/invoice.
            foreach ($externalByKey as $key => $ext) {
                $extInvNum = strtoupper(trim($ext->invoiceNumber));
                if ($localDeliveriesByKey->has($key) || ($extInvNum !== '' && isset($invoicesByInvNum[$extInvNum]))) {
                    continue;
                }

                $externalReceiptCheckPassed = false;
                $extOpNum = isset($ext->payload['operation_number']) && is_string($ext->payload['operation_number'])
                    ? strtoupper(trim($ext->payload['operation_number']))
                    : ($extInvNum !== '' ? $extInvNum : null);

                $addDiscrepancy(
                    RecoveryDiscrepancyType::ORPHANED_EXTERNAL_RECEIPT,
                    $this->safeExistingBranchIdFromExternalPayload($shopId, $ext->payload),
                    $extOpNum,
                    $extInvNum !== '' ? $extInvNum : null,
                    $key,
                    $ext->externalReceiptRef,
                    [
                        'reason' => 'External receipt exists without a corresponding database invoice or approved durable cashier log record. Zero financial records were fabricated.',
                        'external_receipt_ref' => $ext->externalReceiptRef,
                        'received_count' => $ext->receivedCount,
                        'external_total_piasters' => isset($ext->payload['total_piasters']) ? (int) $ext->payload['total_piasters'] : null,
                    ],
                );
            }
        }

        // ---------------------------------------------------------------------
        // HOLISTIC POST-RECOVERY SEMANTIC CHECKS (DR-Q3 Section 5.3 — ALL 6)
        // ---------------------------------------------------------------------

        // 1. Financial Totals & Contiguous Treasury Chain Check
        $treasuryChainIssues = $this->verifyTreasuryContiguity($shopId);
        foreach ($treasuryChainIssues as $issue) {
            $addDiscrepancy(
                RecoveryDiscrepancyType::AMOUNT_OR_WEIGHT_MISMATCH,
                $issue['branch_id'] ?? null,
                'TREASURY-'.($issue['treasury_id'] ?? '0'),
                null,
                null,
                null,
                $issue,
            );
        }

        // 2. Inventory Conservation Check (InventoryReconciliationService)
        $shopContext = new OperatingContext(
            shopId: $shopId,
            shop: $shop,
            hasBranches: (bool) $shop->has_branches,
            scope: OperatingScope::SHOP,
            branchId: null,
            branch: null,
        );
        $systemShopViewer = new User;
        $systemShopViewer->forceFill([
            'shop_id' => $shopId,
            'is_platform_admin' => false,
            'all_branches_access' => true,
        ]);

        $inventoryReport = $this->inventoryReconciliationService->generate($shopContext, $systemShopViewer);
        $inventoryBalanced = (bool) ($inventoryReport['is_balanced'] ?? false);
        if (! $inventoryBalanced) {
            $addDiscrepancy(
                RecoveryDiscrepancyType::INVENTORY_OR_LEDGER_UNBALANCED,
                null,
                'INVENTORY-CONSERVATION',
                null,
                null,
                null,
                [
                    'reason' => 'Shop inventory conservation reconciliation reported discrepancies.',
                    'inventory_discrepancies' => $inventoryReport['discrepancies'] ?? [],
                ],
            );
        }

        // 3. Dual-Unit & Per-Karat Ledger Trial Balance Check
        $trialBalance = $this->ledgerAccountService->verifyShopTrialBalance($shopId);
        $ledgerBalanced = (bool) ($trialBalance['is_balanced'] ?? false);
        if (! $ledgerBalanced) {
            $addDiscrepancy(
                RecoveryDiscrepancyType::INVENTORY_OR_LEDGER_UNBALANCED,
                null,
                'LEDGER-TRIAL-BALANCE',
                null,
                null,
                null,
                [
                    'reason' => 'Shop dual-unit / per-karat ledger trial balance is unbalanced.',
                    'trial_balance' => $trialBalance,
                ],
            );
        }

        // 4. Daily Closing Live Integrity & Semantic Parity Check
        $closingsVerified = true;
        $periods = BusinessPeriod::query()
            ->where('shop_id', $shopId)
            ->orderBy('period_number')
            ->get()
            ->keyBy('period_number');

        /** @var BusinessPeriod $period */
        foreach ($periods as $period) {
            if (! $period->isClosed()) {
                continue;
            }
            $statement = $this->businessPeriodService->getPeriodStatement($shopContext, $period);
            if (! (bool) ($statement['integrity_verified'] ?? false)) {
                $closingsVerified = false;
                $addDiscrepancy(
                    RecoveryDiscrepancyType::CLOSING_INTEGRITY_UNVERIFIED,
                    null,
                    'PERIOD-'.$period->period_number,
                    null,
                    null,
                    null,
                    [
                        'reason' => "Closed business period #{$period->period_number} failed live ledger integrity checksum verification.",
                        'period_number' => (int) $period->period_number,
                        'daily_closing_id' => $statement['daily_closing_id'] ?? null,
                    ],
                );
            }
        }

        foreach ($validClosings as $expectedClosing) {
            /** @var BusinessPeriod|null $targetPeriod */
            $targetPeriod = $periods->get($expectedClosing->periodNumber);
            if ($targetPeriod === null || ! $targetPeriod->isClosed()) {
                $closingsVerified = false;
                $addDiscrepancy(
                    RecoveryDiscrepancyType::CLOSING_STATEMENT_MISMATCH,
                    null,
                    'PERIOD-'.$expectedClosing->periodNumber,
                    null,
                    null,
                    null,
                    [
                        'reason' => "Durable daily closing exists for period #{$expectedClosing->periodNumber}, but database period is missing or still open.",
                        'period_number' => $expectedClosing->periodNumber,
                        'business_date' => $expectedClosing->businessDate,
                        'actual_status' => $targetPeriod?->status?->value,
                    ],
                );

                continue;
            }

            $liveSnapshot = $this->businessPeriodService->buildPeriodSnapshot($shopId, $targetPeriod);
            $closingDiffs = ClosingSemanticComparator::compare($expectedClosing, $liveSnapshot, $effectiveIdMap);
            if ($closingDiffs !== []) {
                $closingsVerified = false;
                $addDiscrepancy(
                    RecoveryDiscrepancyType::CLOSING_STATEMENT_MISMATCH,
                    null,
                    'PERIOD-'.$expectedClosing->periodNumber,
                    null,
                    null,
                    null,
                    [
                        'reason' => "Recovered daily closing statement for period #{$expectedClosing->periodNumber} disagrees semantically with durable closing record.",
                        'period_number' => $expectedClosing->periodNumber,
                        'business_date' => $expectedClosing->businessDate,
                        'diffs' => $closingDiffs,
                    ],
                );
            }
        }

        // 5. Dependent Relationship Integrity Check (Polymorphic & Remapped FK pointers)
        $relationshipIssues = $this->verifyDependentRelationships($shopId, $invoicesById);
        foreach ($relationshipIssues as $relIssue) {
            $addDiscrepancy(
                RecoveryDiscrepancyType::INVENTORY_OR_LEDGER_UNBALANCED,
                null,
                $relIssue['ref'] ?? 'DEPENDENT-RELATIONSHIP',
                null,
                null,
                null,
                $relIssue,
            );
        }

        // ---------------------------------------------------------------------
        // CATEGORIZED COUNTS & MANDATORY INVARIANT #6 VERDICT
        // ---------------------------------------------------------------------
        $discrepancies = array_values($discrepanciesByFingerprint);

        $countsByCategory = [
            RecoveryDiscrepancyCategory::MISSING->value => 0,
            RecoveryDiscrepancyCategory::DUPLICATED->value => 0,
            RecoveryDiscrepancyCategory::CONFLICTING->value => 0,
            RecoveryDiscrepancyCategory::UNVERIFIABLE->value => 0,
        ];

        foreach ($discrepancies as $disc) {
            $cat = (string) $disc['category'];
            if (isset($countsByCategory[$cat])) {
                $countsByCategory[$cat]++;
            }
        }

        // Mandatory Invariant #6: Any unverifiable finding forces UNVERIFIABLE verdict (NEVER matched!).
        if ($countsByCategory[RecoveryDiscrepancyCategory::UNVERIFIABLE->value] > 0) {
            $verdict = RecoveryVerdict::UNVERIFIABLE;
        } elseif ($discrepancies !== []) {
            $verdict = RecoveryVerdict::DISCREPANCIES_DETECTED;
        } else {
            $verdict = RecoveryVerdict::MATCHED;
        }

        $matched = $verdict === RecoveryVerdict::MATCHED && $discrepancies === [];

        $semanticChecks = [
            'durable_store_healthy' => $durableStoreHealthy && $corruptOpsCount === 0 && $corruptClosingsCount === 0,
            'financial_totals_balanced' => $treasuryChainIssues === [],
            'inventory_conserved' => $inventoryBalanced,
            'ledger_trial_balance_balanced' => $ledgerBalanced,
            'daily_closings_verified' => $closingsVerified,
            'dependent_relationships_valid' => $relationshipIssues === [],
            'external_receipts_reconciled' => $externalReceiptCheckPassed,
        ];

        $summary = [
            'durable_operations_count' => count($validOpsByOpNum),
            'corrupted_durable_operations_count' => $corruptOpsCount,
            'durable_closings_count' => count($validClosings),
            'corrupted_durable_closings_count' => $corruptClosingsCount,
            'db_invoices_count' => $invoices->count(),
            'db_invoices_total_piasters' => (int) $invoices->sum('total_piasters'),
            'db_treasury_movements_count' => TreasuryMovement::query()->where('shop_id', $shopId)->count(),
            'db_receipt_deliveries_count' => $localDeliveries->count(),
            'db_receipt_deliveries_delivered_count' => $localDeliveries->where('status', ReceiptDeliveryStatus::DELIVERED)->count(),
            'external_receipts_reachable' => $externalReachable,
            'external_receipts_count' => count($externalByKey),
            'id_remaps_count' => array_sum(array_map('count', $effectiveIdMap->remappedOnly())),
        ];

        $report = new RecoveryReconciliationReport(
            shopId: $shopId,
            shopCode: (string) $shop->code,
            verdict: $verdict,
            matched: $matched,
            countsByCategory: $countsByCategory,
            summary: $summary,
            semanticChecks: $semanticChecks,
            discrepancies: $discrepancies,
            idRemaps: $effectiveIdMap->remappedOnly(),
            checkedAt: now()->utc()->toIso8601String(),
        );

        // Persist discrepancies onto the target RecoveryRun if requested.
        if ($run !== null && $persistDiscrepancies && $discrepancies !== []) {
            DB::transaction(function () use ($shopId, $run, $discrepancies): void {
                Shop::query()->lockForUpdate()->findOrFail($shopId);
                foreach ($discrepancies as $disc) {
                    RecoveryDiscrepancy::query()->firstOrCreate(
                        [
                            'shop_id' => $shopId,
                            'recovery_run_id' => (int) $run->id,
                            'discrepancy_fingerprint' => (string) $disc['fingerprint'],
                        ],
                        [
                            'branch_id' => $disc['branch_id'],
                            'category' => RecoveryDiscrepancyCategory::from((string) $disc['category']),
                            'discrepancy_type' => RecoveryDiscrepancyType::from((string) $disc['discrepancy_type']),
                            'status' => RecoveryDiscrepancyStatus::MANUAL_REVIEW_REQUIRED,
                            'operation_number' => $disc['operation_number'],
                            'invoice_number' => $disc['invoice_number'],
                            'receipt_idempotency_key' => $disc['receipt_idempotency_key'],
                            'external_receipt_ref' => $disc['external_receipt_ref'],
                            'details_json' => json_encode($disc['details'], JSON_THROW_ON_ERROR),
                        ],
                    );
                }
            }, 5);
        }

        if ($recordAudit) {
            $this->auditLogger->log(
                action: 'recovery.reconciliation.completed',
                auditable: $run ?? $shop,
                shopId: $shopId,
                actor: $actor,
                newValues: [
                    'recovery_run_id' => $run?->id,
                    'verdict' => $report->verdict->value,
                    'matched' => $report->matched,
                    'counts_by_category' => $report->countsByCategory,
                    'semantic_checks' => $report->semanticChecks,
                ],
            );
        }

        return $report;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function compareInvoiceAndExternalReceipt(ReceiptDelivery $delivery, ExternalReceiptRecord $ext): array
    {
        $diffs = [];
        $localPayload = $delivery->decodedPayload();
        $localInvNum = strtoupper(trim((string) ($delivery->invoice?->invoice_number ?? $localPayload['invoice_number'] ?? '')));
        $extInvNum = strtoupper(trim($ext->invoiceNumber));

        if ($localInvNum !== '' && $extInvNum !== '' && $localInvNum !== $extInvNum) {
            $diffs[] = ['field' => 'invoice_number', 'expected' => $localInvNum, 'actual' => $extInvNum];
        }

        $localOpNum = strtoupper(trim((string) ($delivery->invoice?->operation_number ?? $localPayload['operation_number'] ?? '')));
        $extOpNum = isset($ext->payload['operation_number']) && is_string($ext->payload['operation_number'])
            ? strtoupper(trim($ext->payload['operation_number']))
            : '';
        if ($localOpNum !== '' && $extOpNum !== '' && $localOpNum !== $extOpNum) {
            $diffs[] = ['field' => 'operation_number', 'expected' => $localOpNum, 'actual' => $extOpNum];
        }

        $localTotal = $delivery->invoice !== null
            ? (int) $delivery->invoice->total_piasters
            : (isset($localPayload['total_piasters']) ? (int) $localPayload['total_piasters'] : null);
        $extTotal = isset($ext->payload['total_piasters']) ? (int) $ext->payload['total_piasters'] : null;

        if ($localTotal !== null && $extTotal !== null && $localTotal !== $extTotal) {
            $diffs[] = ['field' => 'total_piasters', 'expected' => $localTotal, 'actual' => $extTotal];
        }

        return $diffs;
    }

    /**
     * Verify every treasury balance matches its contiguous movement chain with zero piaster drift.
     *
     * @return list<array<string, mixed>>
     */
    private function verifyTreasuryContiguity(int $shopId): array
    {
        $issues = [];
        $treasuries = Treasury::withTrashed()->where('shop_id', $shopId)->orderBy('id')->get();

        foreach ($treasuries as $treasury) {
            $movements = TreasuryMovement::query()
                ->where('shop_id', $shopId)
                ->where('treasury_id', $treasury->id)
                ->orderBy('id')
                ->get();

            $running = 0;
            foreach ($movements as $m) {
                if ((int) $m->balance_before_piasters !== $running) {
                    $issues[] = [
                        'reason' => 'Non-contiguous treasury movement balance_before_piasters detected.',
                        'treasury_id' => (int) $treasury->id,
                        'branch_id' => $treasury->branch_id !== null ? (int) $treasury->branch_id : null,
                        'movement_id' => (int) $m->id,
                        'expected_before' => $running,
                        'actual_before' => (int) $m->balance_before_piasters,
                    ];
                }
                $running = (int) $m->balance_after_piasters;
            }

            if ($movements->isNotEmpty() && (int) $treasury->balance_piasters !== $running) {
                $issues[] = [
                    'reason' => 'Treasury balance_piasters does not match final movement balance_after_piasters.',
                    'treasury_id' => (int) $treasury->id,
                    'branch_id' => $treasury->branch_id !== null ? (int) $treasury->branch_id : null,
                    'expected_balance_piasters' => $running,
                    'actual_balance_piasters' => (int) $treasury->balance_piasters,
                ];
            }
        }

        return $issues;
    }

    /**
     * Verify polymorphic & dependent pointers (inventory_movements, treasury_movements, receipt_deliveries,
     * sync_operations, idempotency_keys) reference existing same-shop Invoices cleanly (DR-Q3).
     *
     * @param  array<int, Invoice>  $invoicesById
     * @return list<array<string, mixed>>
     */
    private function verifyDependentRelationships(int $shopId, array $invoicesById): array
    {
        $issues = [];
        $invoiceMorph = (new Invoice)->getMorphClass();

        // Check polymorphic inventory_movements -> invoices
        $invMovements = InventoryMovement::query()
            ->where('shop_id', $shopId)
            ->where('source_type', $invoiceMorph)
            ->get(['id', 'source_id']);
        foreach ($invMovements as $m) {
            if (! isset($invoicesById[(int) $m->source_id])) {
                $issues[] = [
                    'ref' => 'INV-MOV-'.$m->id,
                    'reason' => 'Inventory movement references a non-existent invoice.',
                    'inventory_movement_id' => (int) $m->id,
                    'source_id' => (int) $m->source_id,
                ];
            }
        }

        // Check polymorphic treasury_movements -> invoices
        $tmMovements = TreasuryMovement::query()
            ->where('shop_id', $shopId)
            ->where('source_type', $invoiceMorph)
            ->get(['id', 'source_id']);
        foreach ($tmMovements as $tm) {
            if (! isset($invoicesById[(int) $tm->source_id])) {
                $issues[] = [
                    'ref' => 'TM-'.$tm->id,
                    'reason' => 'Treasury movement references a non-existent invoice.',
                    'treasury_movement_id' => (int) $tm->id,
                    'source_id' => (int) $tm->source_id,
                ];
            }
        }

        // Check completed idempotency_keys -> invoices
        $idemRows = IdempotencyKey::query()
            ->where('shop_id', $shopId)
            ->where('resource_type', $invoiceMorph)
            ->whereNotNull('resource_id')
            ->get(['id', 'idempotency_key', 'resource_id']);
        foreach ($idemRows as $idem) {
            if (! isset($invoicesById[(int) $idem->resource_id])) {
                $issues[] = [
                    'ref' => 'IDEM-'.$idem->id,
                    'reason' => 'Completed idempotency key references a non-existent invoice.',
                    'idempotency_key' => $idem->idempotency_key,
                    'resource_id' => (int) $idem->resource_id,
                ];
            }
        }

        // Check succeeded sync_operations -> invoices
        $syncRows = SyncOperation::query()
            ->where('shop_id', $shopId)
            ->whereNotNull('result_invoice_id')
            ->get(['id', 'result_invoice_id']);
        foreach ($syncRows as $sync) {
            if (! isset($invoicesById[(int) $sync->result_invoice_id])) {
                $issues[] = [
                    'ref' => 'SYNC-'.$sync->id,
                    'reason' => 'Sync operation result_invoice_id references a non-existent invoice.',
                    'sync_operation_id' => (int) $sync->id,
                    'result_invoice_id' => (int) $sync->result_invoice_id,
                ];
            }
        }

        return $issues;
    }

    private function safeExistingBranchId(int $shopId, ?int $branchId, IdRemapRegistry $idMap): ?int
    {
        if ($branchId === null) {
            return null;
        }

        $mapped = $idMap->resolve('branches', $branchId);

        return Branch::query()->where('shop_id', $shopId)->where('id', $mapped)->exists() ? $mapped : null;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function safeExistingBranchIdFromExternalPayload(int $shopId, array $payload): ?int
    {
        if (! isset($payload['branch_id']) || $payload['branch_id'] === null) {
            return null;
        }

        $candidate = (int) $payload['branch_id'];

        return $candidate > 0 && Branch::query()->where('shop_id', $shopId)->where('id', $candidate)->exists()
            ? $candidate
            : null;
    }
}
