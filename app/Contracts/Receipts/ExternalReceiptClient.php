<?php

namespace App\Contracts\Receipts;

use App\Support\Receipts\ExternalReceiptRecord;
use App\Support\Receipts\ExternalReceiptResponse;

interface ExternalReceiptClient
{
    /**
     * Deliver a receipt payload idempotently using the deterministic X-Idempotency-Key.
     *
     * Must NEVER be invoked inside an open database transaction.
     *
     * @param  array<string, mixed>  $receiptPayload
     */
    public function deliver(array $receiptPayload, string $idempotencyKey): ExternalReceiptResponse;

    /**
     * Query the external receipt service by tenant shop ID and idempotency key (Phase 5 reconciliation ready).
     */
    public function findByIdempotencyKey(int $shopId, string $idempotencyKey): ?ExternalReceiptRecord;

    /**
     * List all receipts persisted externally for a given tenant shop (Phase 5 reconciliation ready).
     *
     * @return list<ExternalReceiptRecord>
     */
    public function listForShop(int $shopId): array;
}
