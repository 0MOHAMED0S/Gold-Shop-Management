<?php

namespace App\Models;

use App\Enums\ReceiptDeliveryStatus;
use App\Models\Concerns\BelongsToShop;
use App\Models\Concerns\GeneratesUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ReceiptDelivery extends Model
{
    use BelongsToShop;
    use GeneratesUuid;

    protected $fillable = [
        'uuid',
        'shop_id',
        'branch_id',
        'invoice_id',
        'idempotency_key',
        'status',
        'payload_json',
        'attempt_count',
        'max_attempts',
        'lease_token',
        'leased_until',
        'next_retry_at',
        'external_receipt_ref',
        'last_http_status',
        'last_error',
        'delivered_at',
    ];

    protected function casts(): array
    {
        return [
            'shop_id' => 'integer',
            'branch_id' => 'integer',
            'invoice_id' => 'integer',
            'status' => ReceiptDeliveryStatus::class,
            'attempt_count' => 'integer',
            'max_attempts' => 'integer',
            'leased_until' => 'datetime',
            'next_retry_at' => 'datetime',
            'last_http_status' => 'integer',
            'delivered_at' => 'datetime',
        ];
    }

    public static function buildIdempotencyKey(int $shopId, string $invoiceNumber): string
    {
        return sprintf('rcpt:v1:%d:%s', $shopId, strtoupper(trim($invoiceNumber)));
    }

    /**
     * @return array<string, mixed>
     */
    public function decodedPayload(): array
    {
        $decoded = json_decode((string) $this->payload_json, true);

        return is_array($decoded) ? $decoded : [];
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }
}
