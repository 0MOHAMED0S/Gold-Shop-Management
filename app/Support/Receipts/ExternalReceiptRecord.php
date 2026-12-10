<?php

namespace App\Support\Receipts;

final readonly class ExternalReceiptRecord
{
    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        public int $shopId,
        public string $idempotencyKey,
        public string $externalReceiptRef,
        public string $invoiceNumber,
        public array $payload,
        public int $receivedCount,
        public string $firstReceivedAt,
        public string $lastReceivedAt,
    ) {}
}
