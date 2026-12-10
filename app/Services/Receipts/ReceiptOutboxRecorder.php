<?php

namespace App\Services\Receipts;

use App\Enums\ReceiptDeliveryStatus;
use App\Models\Branch;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\ReceiptDelivery;
use App\Models\Shop;
use Illuminate\Database\Eloquent\Collection;

class ReceiptOutboxRecorder
{
    /**
     * Enqueue a transactional outbox receipt delivery row inside the active sale InnoDB transaction.
     *
     * Any failure here rolls back the entire sale transaction (invoice, items, movements, ledger, treasury).
     *
     * @param  Collection<int, InvoiceItem>  $invoiceItems
     */
    public function enqueueForInvoiceWithinTransaction(
        Shop $lockedShop,
        ?Branch $lockedBranch,
        Invoice $invoice,
        Collection $invoiceItems,
    ): ?ReceiptDelivery {
        if (! (bool) ($lockedShop->settings?->receipt_delivery_enabled ?? true)) {
            return null;
        }

        $idempotencyKey = ReceiptDelivery::buildIdempotencyKey((int) $lockedShop->id, (string) $invoice->invoice_number);
        $maxAttempts = max(1, (int) config('receipts.max_attempts', 10));

        $payload = [
            'schema_version' => 1,
            'shop_id' => (int) $lockedShop->id,
            'shop_code' => (string) $lockedShop->code,
            'shop_name' => (string) $lockedShop->name,
            'branch_id' => $lockedBranch?->id !== null ? (int) $lockedBranch->id : null,
            'branch_code' => $lockedBranch?->code,
            'branch_name' => $lockedBranch?->name,
            'invoice_id' => (int) $invoice->id,
            'invoice_uuid' => (string) $invoice->uuid,
            'invoice_number' => (string) $invoice->invoice_number,
            'operation_number' => (string) ($invoice->operation_number ?? $invoice->invoice_number),
            'currency_code' => (string) $invoice->currency_code,
            'subtotal_piasters' => (int) $invoice->subtotal_piasters,
            'total_piasters' => (int) $invoice->total_piasters,
            'total_weight_mg' => (int) $invoice->total_weight_mg,
            'payment_method' => $invoice->payment_method->value,
            'customer_name' => $invoice->customer_name,
            'customer_phone' => $invoice->customer_phone,
            'sold_at' => $invoice->sold_at?->toIso8601String(),
            'items' => $invoiceItems->map(static fn ($item): array => [
                'gold_item_id' => (int) $item->gold_item_id,
                'item_code' => (string) $item->item_code,
                'item_name' => (string) $item->item_name,
                'karat' => (int) $item->karat,
                'weight_mg' => (int) $item->weight_mg,
                'unit_price_piasters' => (int) $item->unit_price_piasters,
                'line_total_piasters' => (int) $item->line_total_piasters,
            ])->values()->all(),
        ];

        return ReceiptDelivery::query()->create([
            'shop_id' => (int) $lockedShop->id,
            'branch_id' => $lockedBranch?->id !== null ? (int) $lockedBranch->id : null,
            'invoice_id' => (int) $invoice->id,
            'idempotency_key' => $idempotencyKey,
            'status' => ReceiptDeliveryStatus::PENDING,
            'payload_json' => json_encode($payload, JSON_THROW_ON_ERROR),
            'attempt_count' => 0,
            'max_attempts' => $maxAttempts,
            'lease_token' => null,
            'leased_until' => null,
            'next_retry_at' => null,
        ]);
    }
}
