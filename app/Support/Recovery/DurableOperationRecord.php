<?php

namespace App\Support\Recovery;

use App\Enums\DurableOperationType;

final readonly class DurableOperationRecord
{
    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        public int $shopId,
        public ?int $branchId,
        public string $operationNumber,
        public string $operationUuid,
        public DurableOperationType $operationType,
        public string $sourceChannel,
        public ?string $idempotencyKey,
        public ?string $requestHash,
        public ?int $originalInvoiceId,
        public string $invoiceNumber,
        public string $invoiceUuid,
        public string $receiptIdempotencyKey,
        public ?int $businessPeriodId,
        public ?string $businessDate,
        public ?int $actorUserId,
        public int $treasuryId,
        public int $totalPiasters,
        public int $totalWeightMg,
        public array $payload,
        public string $committedAt,
        public string $checksumSha256 = '',
        public ?string $hmacSha256 = null,
    ) {}

    public function canonicalChecksumInput(): string
    {
        return json_encode([
            'schema_version' => 1,
            'shop_id' => $this->shopId,
            'branch_id' => $this->branchId,
            'operation_number' => strtoupper(trim($this->operationNumber)),
            'operation_uuid' => $this->operationUuid,
            'operation_type' => $this->operationType->value,
            'source_channel' => $this->sourceChannel,
            'idempotency_key' => $this->idempotencyKey,
            'request_hash' => $this->requestHash,
            'original_invoice_id' => $this->originalInvoiceId,
            'invoice_number' => strtoupper(trim($this->invoiceNumber)),
            'invoice_uuid' => $this->invoiceUuid,
            'receipt_idempotency_key' => $this->receiptIdempotencyKey,
            'business_period_id' => $this->businessPeriodId,
            'business_date' => $this->businessDate,
            'actor_user_id' => $this->actorUserId,
            'treasury_id' => $this->treasuryId,
            'total_piasters' => $this->totalPiasters,
            'total_weight_mg' => $this->totalWeightMg,
            'payload' => self::canonicalize($this->payload),
            'committed_at' => $this->committedAt,
        ], JSON_THROW_ON_ERROR);
    }

    public function computeChecksumSha256(): string
    {
        return hash('sha256', $this->canonicalChecksumInput());
    }

    public function computeHmacSha256(string $secretKey): string
    {
        return hash_hmac('sha256', $this->canonicalChecksumInput(), $secretKey);
    }

    public function withComputedIntegrity(?string $hmacKey = null): self
    {
        $checksum = $this->computeChecksumSha256();
        $hmac = ($hmacKey !== null && $hmacKey !== '') ? $this->computeHmacSha256($hmacKey) : null;

        return new self(
            shopId: $this->shopId,
            branchId: $this->branchId,
            operationNumber: strtoupper(trim($this->operationNumber)),
            operationUuid: $this->operationUuid,
            operationType: $this->operationType,
            sourceChannel: $this->sourceChannel,
            idempotencyKey: $this->idempotencyKey,
            requestHash: $this->requestHash,
            originalInvoiceId: $this->originalInvoiceId,
            invoiceNumber: strtoupper(trim($this->invoiceNumber)),
            invoiceUuid: $this->invoiceUuid,
            receiptIdempotencyKey: $this->receiptIdempotencyKey,
            businessPeriodId: $this->businessPeriodId,
            businessDate: $this->businessDate,
            actorUserId: $this->actorUserId,
            treasuryId: $this->treasuryId,
            totalPiasters: $this->totalPiasters,
            totalWeightMg: $this->totalWeightMg,
            payload: $this->payload,
            committedAt: $this->committedAt,
            checksumSha256: $checksum,
            hmacSha256: $hmac,
        );
    }

    private static function canonicalize(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (array_is_list($value)) {
            return array_map(self::canonicalize(...), $value);
        }

        ksort($value);
        foreach ($value as $k => $v) {
            $value[$k] = self::canonicalize($v);
        }

        return $value;
    }
}
