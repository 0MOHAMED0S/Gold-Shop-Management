<?php

namespace App\Models;

use App\Enums\RecoveryDiscrepancyCategory;
use App\Enums\RecoveryDiscrepancyStatus;
use App\Enums\RecoveryDiscrepancyType;
use App\Models\Concerns\BelongsToShop;
use App\Models\Concerns\GeneratesUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class RecoveryDiscrepancy extends Model
{
    use BelongsToShop;
    use GeneratesUuid;

    protected $fillable = [
        'uuid',
        'shop_id',
        'recovery_run_id',
        'branch_id',
        'category',
        'discrepancy_type',
        'status',
        'discrepancy_fingerprint',
        'operation_number',
        'invoice_number',
        'receipt_idempotency_key',
        'external_receipt_ref',
        'details_json',
        'reviewed_by',
        'reviewed_at',
        'review_reason',
        'review_notes',
    ];

    protected function casts(): array
    {
        return [
            'shop_id' => 'integer',
            'recovery_run_id' => 'integer',
            'branch_id' => 'integer',
            'category' => RecoveryDiscrepancyCategory::class,
            'discrepancy_type' => RecoveryDiscrepancyType::class,
            'status' => RecoveryDiscrepancyStatus::class,
            'reviewed_by' => 'integer',
            'reviewed_at' => 'datetime',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function decodedDetails(): array
    {
        $decoded = json_decode((string) $this->details_json, true);

        return is_array($decoded) ? $decoded : [];
    }

    public static function buildFingerprint(
        int $shopId,
        RecoveryDiscrepancyType $type,
        ?string $operationNumber,
        ?string $invoiceNumber,
        ?string $receiptIdempotencyKey,
        ?string $externalReceiptRef,
    ): string {
        return hash('sha256', implode('|', [
            'disc:v1',
            (string) $shopId,
            $type->value,
            strtoupper(trim((string) ($operationNumber ?? ''))),
            strtoupper(trim((string) ($invoiceNumber ?? ''))),
            trim((string) ($receiptIdempotencyKey ?? '')),
            trim((string) ($externalReceiptRef ?? '')),
        ]));
    }

    public function recoveryRun(): BelongsTo
    {
        return $this->belongsTo(RecoveryRun::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function reviewedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function reviews(): HasMany
    {
        return $this->hasMany(RecoveryDiscrepancyReview::class)->orderBy('id');
    }
}
