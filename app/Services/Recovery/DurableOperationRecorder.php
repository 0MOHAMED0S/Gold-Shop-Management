<?php

namespace App\Services\Recovery;

use App\Contracts\Recovery\DurableOperationStore;
use App\Enums\DurableOperationType;
use App\Enums\InvoiceStatus;
use App\Enums\JournalEntryType;
use App\Exceptions\RecoveryException;
use App\Models\BusinessPeriod;
use App\Models\DailyClosing;
use App\Models\GoldItem;
use App\Models\IdempotencyKey;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\JournalEntry;
use App\Models\ReceiptDelivery;
use App\Models\SyncOperation;
use App\Support\Recovery\DurableClosingRecord;
use App\Support\Recovery\DurableOperationRecord;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Records committed approved cashier sales (online & offline-synced, shop-owned & consigned)
 * and daily period closings into the separate SQLite WAL DurableOperationStore (DR-Q1, DR-Q6).
 *
 * Transaction boundary & non-XA crash-window semantics:
 * 1. NEVER writes before the primary InnoDB transaction commits — live recording executes strictly
 *    inside Laravel `DB::afterCommit()`, so any InnoDB rollback produces ZERO durable log rows.
 * 2. Because MySQL/MariaDB and SQLite do NOT share an XA two-phase commit protocol, a crash or
 *    transient SQLite I/O fault strictly AFTER MySQL `COMMIT` and BEFORE SQLite commit leaves the
 *    sale committed in MySQL without a durable log row. Recovery handles this window explicitly:
 *    - If primary MySQL is still available, `backfillMissingForShop()` idempotently backfills any
 *      committed invoices/closings absent from SQLite.
 *    - If primary MySQL is lost before backfill runs while External Receipt Service received the
 *      receipt, CrossSourceReconciler surfaces `orphaned_external_receipt` (`MANUAL_REVIEW_REQUIRED`)
 *      without fabricating financial records.
 */
class DurableOperationRecorder
{
    public function __construct(
        private readonly DurableOperationStore $store,
    ) {}

    public function isCaptureEnabled(): bool
    {
        // Never allow disabling durable capture outside the testing environment.
        if (! app()->environment('testing')) {
            return true;
        }

        return (bool) config('recovery.durable.capture_enabled', true);
    }

    /**
     * Schedule durable capture of an approved sale strictly AFTER the active InnoDB transaction commits.
     *
     * @param  array<string, mixed>  $captureContext
     */
    public function scheduleApprovedSaleCapture(
        int $shopId,
        int $invoiceId,
        array $captureContext = [],
    ): void {
        if (! $this->isCaptureEnabled()) {
            return;
        }

        DB::afterCommit(function () use ($shopId, $invoiceId, $captureContext): void {
            try {
                $this->recordCommittedSaleById($shopId, $invoiceId, $captureContext);
            } catch (Throwable $e) {
                // Primary InnoDB transaction already committed; never roll back or lose visibility.
                // Operator / periodic catch-up can invoke backfillMissingForShop($shopId); if DB is lost
                // before backfill while external receipt exists, Step 3 reconciliation flags MANUAL_REVIEW_REQUIRED.
                Log::critical('Durable cashier operation capture failed in post-commit window.', [
                    'shop_id' => $shopId,
                    'invoice_id' => $invoiceId,
                    'source_channel' => $captureContext['source_channel'] ?? 'online_sale',
                    'error' => $e->getMessage(),
                ]);
            }
        });
    }

    /**
     * Schedule durable capture of a committed daily closing strictly AFTER the active InnoDB transaction commits.
     */
    public function scheduleDailyClosingCapture(int $shopId, int $dailyClosingId): void
    {
        if (! $this->isCaptureEnabled()) {
            return;
        }

        DB::afterCommit(function () use ($shopId, $dailyClosingId): void {
            try {
                $this->recordCommittedDailyClosingById($shopId, $dailyClosingId);
            } catch (Throwable $e) {
                Log::critical('Durable daily closing capture failed in post-commit window.', [
                    'shop_id' => $shopId,
                    'daily_closing_id' => $dailyClosingId,
                    'error' => $e->getMessage(),
                ]);
            }
        });
    }

    /**
     * Build and durably append an already-committed sale invoice record to the SQLite WAL store.
     * Throws on durable store I/O/corruption errors when called directly (e.g. during explicit backfill).
     *
     * @param  array<string, mixed>  $captureContext
     */
    public function recordCommittedSaleById(
        int $shopId,
        int $invoiceId,
        array $captureContext = [],
    ): ?DurableOperationRecord {
        /** @var Invoice|null $invoice */
        $invoice = Invoice::query()
            ->with(['items.goldItem', 'businessPeriod', 'receiptDelivery'])
            ->where('shop_id', $shopId)
            ->where('id', $invoiceId)
            ->first();

        if ($invoice === null) {
            return null;
        }

        $record = $this->buildOperationRecordFromCommittedInvoice($invoice, $captureContext);

        return $this->store->appendOperation($record);
    }

    /**
     * Build and durably append an already-committed daily closing record to the SQLite WAL store.
     */
    public function recordCommittedDailyClosingById(int $shopId, int $dailyClosingId): ?DurableClosingRecord
    {
        /** @var DailyClosing|null $closing */
        $closing = DailyClosing::query()
            ->with('businessPeriod')
            ->where('shop_id', $shopId)
            ->where('id', $dailyClosingId)
            ->first();

        if ($closing === null) {
            return null;
        }

        $record = $this->buildClosingRecordFromCommittedClosing($closing);

        return $this->store->appendDailyClosing($record);
    }

    /**
     * Explicit crash-window catch-up: idempotently backfill any committed invoices and daily closings
     * in MySQL/MariaDB for a shop that are missing from the separate SQLite WAL durable store.
     *
     * Preserves original return shape for backward compatibility while failing closed on
     * structural or record-level errors.
     *
     * @return array{operations_backfilled: int, operations_already_present: int, closings_backfilled: int, closings_already_present: int}
     */
    public function backfillMissingForShop(int $shopId): array
    {
        $detailed = $this->backfillShopDetailed(
            shopId: $shopId,
            dryRun: false,
            branchId: null,
            continueOnRecordError: false,
        );

        return [
            'operations_backfilled' => $detailed['operations_backfilled'],
            'operations_already_present' => $detailed['operations_skipped'],
            'closings_backfilled' => $detailed['closings_backfilled'],
            'closings_already_present' => $detailed['closings_skipped'],
        ];
    }

    /**
     * Detailed, tenant- and optional branch-scoped operational backfill for committed invoices and daily closings.
     *
     * Guarantees:
     * - Strictly read-only against MySQL/MariaDB financial tables (zero mutations to invoices, inventory, treasury, or ledger).
     * - In dry-run mode, never writes to or creates the SQLite durable store file.
     * - Fails closed on structurally corrupted SQLite durable store in both real and dry-run modes.
     * - Never overwrites or silently ignores tampered existing durable records (records explicit failure).
     * - Preserves per-record idempotency via SQLite UNIQUE + canonical SHA-256 checks.
     *
     * @return array{
     *     shop_id: int,
     *     branch_id: ?int,
     *     dry_run: bool,
     *     durable_store_exists: bool,
     *     operations_examined: int,
     *     operations_missing: int,
     *     operations_backfilled: int,
     *     operations_skipped: int,
     *     operations_failed: int,
     *     closings_examined: int,
     *     closings_missing: int,
     *     closings_backfilled: int,
     *     closings_skipped: int,
     *     closings_failed: int,
     *     records_examined: int,
     *     missing_records_detected: int,
     *     records_backfilled: int,
     *     records_skipped: int,
     *     records_failed: int,
     *     failures: list<array<string, mixed>>
     * }
     */
    public function backfillShopDetailed(
        int $shopId,
        bool $dryRun = false,
        ?int $branchId = null,
        bool $continueOnRecordError = true,
    ): array {
        $storePath = $this->store->getStoragePath();
        $storeFileExists = $storePath !== '' && is_file($storePath) && filesize($storePath) > 0;

        if ($storeFileExists) {
            $integrity = $this->store->verifyIntegrity($shopId);
            if (! ($integrity['structurally_valid'] ?? false)) {
                throw RecoveryException::durableStoreUnavailableOrCorrupted(
                    (string) ($integrity['error'] ?? 'SQLite durable store failed structural integrity check.')
                );
            }
        }

        if (! $dryRun) {
            $this->store->initialize();
            $storeFileExists = true;
        }

        $validOps = [];
        $corruptedOps = [];
        $validClosings = [];
        $corruptedClosings = [];

        if ($storeFileExists) {
            foreach ($this->store->listOperationsForShop($shopId) as $entry) {
                $opKey = strtoupper(trim($entry['record']->operationNumber));
                if ($entry['checksum_valid'] && $entry['hmac_valid']) {
                    $validOps[$opKey] = true;
                } else {
                    $corruptedOps[$opKey] = 'Existing durable operation record failed SHA-256/HMAC integrity verification; refusing to overwrite or ignore.';
                }
            }

            foreach ($this->store->listDailyClosingsForShop($shopId) as $entry) {
                $periodKey = (int) $entry['record']->businessPeriodId;
                if ($entry['checksum_valid'] && $entry['hmac_valid']) {
                    $validClosings[$periodKey] = true;
                } else {
                    $corruptedClosings[$periodKey] = 'Existing durable daily closing record failed SHA-256/HMAC integrity verification; refusing to overwrite or ignore.';
                }
            }
        }

        $opsExamined = 0;
        $opsMissing = 0;
        $opsBackfilled = 0;
        $opsSkipped = 0;
        $opsFailed = 0;
        $failures = [];

        $invoiceQuery = Invoice::query()
            ->with(['items.goldItem', 'businessPeriod', 'receiptDelivery'])
            ->where('shop_id', $shopId)
            ->where('status', InvoiceStatus::COMPLETED->value);

        if ($branchId !== null) {
            $invoiceQuery->where('branch_id', $branchId);
        }

        $invoiceQuery->chunkById(200, function ($invoices) use (
            $shopId,
            $dryRun,
            $continueOnRecordError,
            &$validOps,
            $corruptedOps,
            &$opsExamined,
            &$opsMissing,
            &$opsBackfilled,
            &$opsSkipped,
            &$opsFailed,
            &$failures
        ): void {
            /** @var Invoice $invoice */
            foreach ($invoices as $invoice) {
                $opsExamined++;
                $opNum = strtoupper(trim((string) ($invoice->operation_number ?? $invoice->invoice_number)));

                if (isset($corruptedOps[$opNum])) {
                    $reason = $corruptedOps[$opNum];
                    if (! $continueOnRecordError) {
                        throw RecoveryException::durableLogCorrupted($reason, [
                            'shop_id' => $shopId,
                            'operation_number' => $opNum,
                            'invoice_id' => (int) $invoice->id,
                        ]);
                    }

                    $opsFailed++;
                    $failure = [
                        'type' => 'operation',
                        'shop_id' => $shopId,
                        'branch_id' => $invoice->branch_id !== null ? (int) $invoice->branch_id : null,
                        'invoice_id' => (int) $invoice->id,
                        'operation_number' => $opNum,
                        'reason' => $reason,
                    ];
                    $failures[] = $failure;
                    Log::error('Durable backfill encountered corrupted existing operation record.', $failure);

                    continue;
                }

                if (isset($validOps[$opNum])) {
                    $opsSkipped++;

                    continue;
                }

                $opsMissing++;

                if ($dryRun) {
                    continue;
                }

                try {
                    $record = $this->buildOperationRecordFromCommittedInvoice($invoice);
                    $this->store->appendOperation($record);
                    $validOps[$opNum] = true;
                    $opsBackfilled++;
                } catch (Throwable $e) {
                    if (! $continueOnRecordError) {
                        throw $e;
                    }

                    $opsFailed++;
                    $failure = [
                        'type' => 'operation',
                        'shop_id' => $shopId,
                        'branch_id' => $invoice->branch_id !== null ? (int) $invoice->branch_id : null,
                        'invoice_id' => (int) $invoice->id,
                        'operation_number' => $opNum,
                        'reason' => $e->getMessage(),
                    ];
                    $failures[] = $failure;
                    Log::error('Durable operation backfill failed for committed invoice.', $failure);
                }
            }
        });

        $closingsExamined = 0;
        $closingsMissing = 0;
        $closingsBackfilled = 0;
        $closingsSkipped = 0;
        $closingsFailed = 0;

        // Daily closings are shop-level accounting snapshots; skip when explicitly filtering to a single branch.
        if ($branchId === null) {
            DailyClosing::query()
                ->with('businessPeriod')
                ->where('shop_id', $shopId)
                ->chunkById(100, function ($closings) use (
                    $shopId,
                    $dryRun,
                    $continueOnRecordError,
                    &$validClosings,
                    $corruptedClosings,
                    &$closingsExamined,
                    &$closingsMissing,
                    &$closingsBackfilled,
                    &$closingsSkipped,
                    &$closingsFailed,
                    &$failures
                ): void {
                    /** @var DailyClosing $closing */
                    foreach ($closings as $closing) {
                        $closingsExamined++;
                        $periodId = (int) $closing->business_period_id;

                        if (isset($corruptedClosings[$periodId])) {
                            $reason = $corruptedClosings[$periodId];
                            if (! $continueOnRecordError) {
                                throw RecoveryException::durableLogCorrupted($reason, [
                                    'shop_id' => $shopId,
                                    'business_period_id' => $periodId,
                                    'period_number' => (int) $closing->period_number,
                                ]);
                            }

                            $closingsFailed++;
                            $failure = [
                                'type' => 'daily_closing',
                                'shop_id' => $shopId,
                                'business_period_id' => $periodId,
                                'period_number' => (int) $closing->period_number,
                                'reason' => $reason,
                            ];
                            $failures[] = $failure;
                            Log::error('Durable backfill encountered corrupted existing daily closing record.', $failure);

                            continue;
                        }

                        if (isset($validClosings[$periodId])) {
                            $closingsSkipped++;

                            continue;
                        }

                        $closingsMissing++;

                        if ($dryRun) {
                            continue;
                        }

                        try {
                            $record = $this->buildClosingRecordFromCommittedClosing($closing);
                            $this->store->appendDailyClosing($record);
                            $validClosings[$periodId] = true;
                            $closingsBackfilled++;
                        } catch (Throwable $e) {
                            if (! $continueOnRecordError) {
                                throw $e;
                            }

                            $closingsFailed++;
                            $failure = [
                                'type' => 'daily_closing',
                                'shop_id' => $shopId,
                                'business_period_id' => $periodId,
                                'period_number' => (int) $closing->period_number,
                                'reason' => $e->getMessage(),
                            ];
                            $failures[] = $failure;
                            Log::error('Durable daily closing backfill failed for committed period.', $failure);
                        }
                    }
                });
        }

        return [
            'shop_id' => $shopId,
            'branch_id' => $branchId,
            'dry_run' => $dryRun,
            'durable_store_exists' => $storeFileExists,
            'operations_examined' => $opsExamined,
            'operations_missing' => $opsMissing,
            'operations_backfilled' => $opsBackfilled,
            'operations_skipped' => $opsSkipped,
            'operations_failed' => $opsFailed,
            'closings_examined' => $closingsExamined,
            'closings_missing' => $closingsMissing,
            'closings_backfilled' => $closingsBackfilled,
            'closings_skipped' => $closingsSkipped,
            'closings_failed' => $closingsFailed,
            'records_examined' => $opsExamined + $closingsExamined,
            'missing_records_detected' => $opsMissing + $closingsMissing,
            'records_backfilled' => $opsBackfilled + $closingsBackfilled,
            'records_skipped' => $opsSkipped + $closingsSkipped,
            'records_failed' => $opsFailed + $closingsFailed,
            'failures' => $failures,
        ];
    }

    /**
     * @param  array<string, mixed>  $captureContext
     */
    private function buildOperationRecordFromCommittedInvoice(
        Invoice $invoice,
        array $captureContext = [],
    ): DurableOperationRecord {
        $shopId = (int) $invoice->shop_id;
        $operationNumber = strtoupper(trim((string) ($invoice->operation_number ?? $invoice->invoice_number)));
        $invoiceNumber = strtoupper(trim((string) $invoice->invoice_number));
        $receiptIdempotencyKey = $invoice->receiptDelivery?->idempotency_key
            ?? ReceiptDelivery::buildIdempotencyKey($shopId, $invoiceNumber);

        // Locate matching completed IdempotencyKey (for online sales) to preserve post-recovery cashier resend parity.
        $idempotencyMeta = null;
        $idempotencyKeyValue = isset($captureContext['idempotency_key']) && is_string($captureContext['idempotency_key'])
            ? $captureContext['idempotency_key']
            : null;

        /** @var IdempotencyKey|null $idemRow */
        $idemRow = null;
        if ($idempotencyKeyValue !== null && $idempotencyKeyValue !== '') {
            $idemRow = IdempotencyKey::query()
                ->where('shop_id', $shopId)
                ->where('operation_type', (string) ($captureContext['idempotency_operation_type'] ?? 'sales.invoice.create'))
                ->where('idempotency_key', $idempotencyKeyValue)
                ->where('status', 'completed')
                ->first();
        } else {
            $idemRow = IdempotencyKey::query()
                ->where('shop_id', $shopId)
                ->where('operation_type', 'sales.invoice.create')
                ->where('resource_type', $invoice->getMorphClass())
                ->where('resource_id', (int) $invoice->id)
                ->where('status', 'completed')
                ->first();
        }

        if ($idemRow !== null) {
            $idempotencyKeyValue = (string) $idemRow->idempotency_key;
            $idempotencyMeta = [
                'operation_type' => (string) $idemRow->operation_type,
                'idempotency_key' => (string) $idemRow->idempotency_key,
                'request_hash' => (string) $idemRow->request_hash,
                'response_status' => (int) $idemRow->response_status,
                'response_body' => $idemRow->decodedResponseBody(),
            ];
        }

        // Locate linked SyncOperation (if sale originated via Phase 4 offline sync).
        $syncMeta = null;
        /** @var SyncOperation|null $syncOp */
        $syncOp = SyncOperation::query()
            ->with('device')
            ->where('shop_id', $shopId)
            ->where('result_invoice_id', (int) $invoice->id)
            ->first();

        $sourceChannel = (string) ($captureContext['source_channel'] ?? ($syncOp !== null ? 'offline_sync' : 'online_sale'));
        if ($syncOp !== null) {
            $syncMeta = [
                'sync_operation_id' => (int) $syncOp->id,
                'device_id' => (int) $syncOp->device_id,
                'device_code' => $syncOp->device?->device_code,
                'sequence_number' => (int) $syncOp->sequence_number,
                'operation_type' => $syncOp->operation_type->value,
                'payload_hash' => (string) $syncOp->payload_hash,
                'payload_json' => (string) $syncOp->payload_json,
                'client_operation_id' => $syncOp->client_operation_id,
                'client_created_at' => $syncOp->client_created_at?->utc()->toIso8601String(),
                'intended_business_date' => $syncOp->intended_business_date?->toDateString(),
                'received_at' => $syncOp->received_at?->utc()->toIso8601String(),
                'processed_at' => $syncOp->processed_at?->utc()->toIso8601String(),
                'attempt_count' => (int) $syncOp->attempt_count,
                'submitted_by_user_id' => (int) $syncOp->submitted_by_user_id,
                'resolution_type' => $syncOp->resolution_type?->value,
                'blocked_business_period_id' => $syncOp->blocked_business_period_id !== null ? (int) $syncOp->blocked_business_period_id : null,
                'posted_business_period_id' => $syncOp->posted_business_period_id !== null ? (int) $syncOp->posted_business_period_id : null,
                'blocked_treasury_id' => $syncOp->blocked_treasury_id !== null ? (int) $syncOp->blocked_treasury_id : null,
                'selected_treasury_id' => $syncOp->selected_treasury_id !== null ? (int) $syncOp->selected_treasury_id : null,
                'resolution_action' => $syncOp->resolution_action,
                'resolved_by_user_id' => $syncOp->resolved_by_user_id !== null ? (int) $syncOp->resolved_by_user_id : null,
                'resolution_reason' => $syncOp->resolution_reason,
                'resolved_at' => $syncOp->resolved_at?->utc()->toIso8601String(),
                'result_payload' => $syncOp->decodedResultPayload(),
            ];
        }

        $itemSnapshots = $invoice->items->map(static fn (InvoiceItem $item): array => [
            'gold_item_id' => (int) $item->gold_item_id,
            'item_code' => (string) $item->item_code,
            'item_name' => (string) $item->item_name,
            'karat' => (int) $item->karat,
            'weight_mg' => (int) $item->weight_mg,
            'ownership_type' => $item->ownership_type->value,
            'unit_price_piasters' => (int) $item->unit_price_piasters,
            'line_total_piasters' => (int) $item->line_total_piasters,
            'merchant_id' => $item->goldItem?->merchant_id !== null ? (int) $item->goldItem->merchant_id : null,
        ])->values()->all();

        $itemCodes = array_values(array_map(
            static fn (array $row): string => (string) $row['item_code'],
            $itemSnapshots
        ));
        $itemIds = array_values(array_map(
            static fn (array $row): int => (int) $row['gold_item_id'],
            $itemSnapshots
        ));

        // Capture committed CONSIGNMENT_SALE_PAYABLE journal metadata (source is GoldItem, metadata holds invoice_id).
        $consignmentJournals = $itemIds !== []
            ? JournalEntry::query()
                ->with('lines')
                ->where('shop_id', $shopId)
                ->where('entry_type', JournalEntryType::CONSIGNMENT_SALE_PAYABLE->value)
                ->where('source_type', (new GoldItem)->getMorphClass())
                ->whereIn('source_id', $itemIds)
                ->orderBy('id')
                ->get()
                ->map(static fn (JournalEntry $je): array => [
                    'journal_entry_id' => (int) $je->id,
                    'entry_number' => (string) $je->entry_number,
                    'gold_item_id' => (int) $je->source_id,
                    'merchant_id' => $je->merchant_id !== null ? (int) $je->merchant_id : null,
                    'business_period_id' => (int) $je->business_period_id,
                    'posted_at' => $je->posted_at?->utc()->toIso8601String(),
                    'description' => (string) $je->description,
                ])
                ->values()
                ->all()
            : [];

        /** @var BusinessPeriod|null $period */
        $period = $invoice->businessPeriod;

        $payload = [
            'sale_input' => [
                'item_codes' => $itemCodes,
                'item_ids' => $itemIds,
                'payment_method' => $invoice->payment_method->value,
                'invoice_number' => $invoiceNumber,
                'operation_number' => $operationNumber,
                'customer_name' => $invoice->customer_name,
                'customer_phone' => $invoice->customer_phone,
                'notes' => $invoice->notes,
                'sold_at' => $invoice->sold_at?->utc()->toIso8601String(),
            ],
            'items' => $itemSnapshots,
            'consignment_journals' => $consignmentJournals,
            'idempotency' => $idempotencyMeta,
            'offline_sync' => $syncMeta,
            'receipt_delivery_enabled' => $invoice->receiptDelivery !== null,
        ];

        return new DurableOperationRecord(
            shopId: $shopId,
            branchId: $invoice->branch_id !== null ? (int) $invoice->branch_id : null,
            operationNumber: $operationNumber,
            operationUuid: (string) ($invoice->uuid ?: Str::uuid()),
            operationType: DurableOperationType::SALE,
            sourceChannel: $sourceChannel,
            idempotencyKey: $idempotencyKeyValue,
            requestHash: $idemRow?->request_hash !== null ? (string) $idemRow->request_hash : null,
            originalInvoiceId: (int) $invoice->id,
            invoiceNumber: $invoiceNumber,
            invoiceUuid: (string) $invoice->uuid,
            receiptIdempotencyKey: $receiptIdempotencyKey,
            businessPeriodId: $invoice->business_period_id !== null ? (int) $invoice->business_period_id : null,
            businessDate: $period?->business_date?->toDateString(),
            actorUserId: $invoice->sold_by !== null ? (int) $invoice->sold_by : null,
            treasuryId: (int) $invoice->treasury_id,
            totalPiasters: (int) $invoice->total_piasters,
            totalWeightMg: (int) $invoice->total_weight_mg,
            payload: $payload,
            committedAt: ($invoice->created_at ?? now())->utc()->toIso8601String(),
        );
    }

    private function buildClosingRecordFromCommittedClosing(DailyClosing $closing): DurableClosingRecord
    {
        $closing->loadMissing('businessPeriod');
        $rawNotes = $closing->businessPeriod?->notes;
        $notes = is_string($rawNotes) && trim($rawNotes) !== '' ? trim($rawNotes) : null;

        return new DurableClosingRecord(
            shopId: (int) $closing->shop_id,
            businessPeriodId: (int) $closing->business_period_id,
            periodNumber: (int) $closing->period_number,
            businessDate: $closing->business_date->toDateString(),
            closedBy: $closing->closed_by !== null ? (int) $closing->closed_by : null,
            closedAt: $closing->closed_at->utc()->toIso8601String(),
            journalEntriesCount: (int) $closing->journal_entries_count,
            invoicesCount: (int) $closing->invoices_count,
            invoicesTotalPiasters: (int) $closing->invoices_total_piasters,
            totalMerchantPayableGoldMg: (int) $closing->total_merchant_payable_gold_mg,
            totalMerchantPayableMoneyPiasters: (int) $closing->total_merchant_payable_money_piasters,
            summaryPayload: is_array($closing->summary_payload) ? $closing->summary_payload : [],
            merchantStatements: is_array($closing->merchant_statements) ? $closing->merchant_statements : [],
            snapshotChecksum: (string) $closing->snapshot_checksum,
            notes: $notes,
            committedAt: ($closing->created_at ?? $closing->closed_at)->utc()->toIso8601String(),
        );
    }
}
