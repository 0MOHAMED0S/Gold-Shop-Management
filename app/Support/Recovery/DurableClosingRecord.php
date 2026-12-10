<?php

namespace App\Support\Recovery;

final readonly class DurableClosingRecord
{
    /**
     * @param  array<string, mixed>  $summaryPayload
     * @param  list<array<string, mixed>>  $merchantStatements
     */
    public function __construct(
        public int $shopId,
        public int $businessPeriodId,
        public int $periodNumber,
        public string $businessDate,
        public ?int $closedBy,
        public string $closedAt,
        public int $journalEntriesCount,
        public int $invoicesCount,
        public int $invoicesTotalPiasters,
        public int $totalMerchantPayableGoldMg,
        public int $totalMerchantPayableMoneyPiasters,
        public array $summaryPayload,
        public array $merchantStatements,
        public string $snapshotChecksum,
        public ?string $notes,
        public string $committedAt,
        public string $recordChecksumSha256 = '',
        public ?string $hmacSha256 = null,
    ) {}

    public function canonicalChecksumInput(): string
    {
        return json_encode([
            'schema_version' => 1,
            'shop_id' => $this->shopId,
            'business_period_id' => $this->businessPeriodId,
            'period_number' => $this->periodNumber,
            'business_date' => $this->businessDate,
            'closed_by' => $this->closedBy,
            'closed_at' => $this->closedAt,
            'journal_entries_count' => $this->journalEntriesCount,
            'invoices_count' => $this->invoicesCount,
            'invoices_total_piasters' => $this->invoicesTotalPiasters,
            'total_merchant_payable_gold_mg' => $this->totalMerchantPayableGoldMg,
            'total_merchant_payable_money_piasters' => $this->totalMerchantPayableMoneyPiasters,
            'summary_payload' => self::canonicalize($this->summaryPayload),
            'merchant_statements' => self::canonicalize($this->merchantStatements),
            'snapshot_checksum' => $this->snapshotChecksum,
            'notes' => $this->notes,
            'committed_at' => $this->committedAt,
        ], JSON_THROW_ON_ERROR);
    }

    public function computeRecordChecksumSha256(): string
    {
        return hash('sha256', $this->canonicalChecksumInput());
    }

    public function computeHmacSha256(string $secretKey): string
    {
        return hash_hmac('sha256', $this->canonicalChecksumInput(), $secretKey);
    }

    public function withComputedIntegrity(?string $hmacKey = null): self
    {
        $checksum = $this->computeRecordChecksumSha256();
        $hmac = ($hmacKey !== null && $hmacKey !== '') ? $this->computeHmacSha256($hmacKey) : null;

        return new self(
            shopId: $this->shopId,
            businessPeriodId: $this->businessPeriodId,
            periodNumber: $this->periodNumber,
            businessDate: $this->businessDate,
            closedBy: $this->closedBy,
            closedAt: $this->closedAt,
            journalEntriesCount: $this->journalEntriesCount,
            invoicesCount: $this->invoicesCount,
            invoicesTotalPiasters: $this->invoicesTotalPiasters,
            totalMerchantPayableGoldMg: $this->totalMerchantPayableGoldMg,
            totalMerchantPayableMoneyPiasters: $this->totalMerchantPayableMoneyPiasters,
            summaryPayload: $this->summaryPayload,
            merchantStatements: $this->merchantStatements,
            snapshotChecksum: $this->snapshotChecksum,
            notes: $this->notes,
            committedAt: $this->committedAt,
            recordChecksumSha256: $checksum,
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
