<?php

namespace App\Models;

use App\Enums\SyncOperationStatus;
use App\Enums\SyncOperationType;
use App\Enums\SyncResolutionType;
use App\Models\Concerns\BelongsToShop;
use App\Models\Concerns\GeneratesUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SyncOperation extends Model
{
    use BelongsToShop;
    use GeneratesUuid;

    protected $fillable = [
        'uuid',
        'shop_id',
        'branch_id',
        'device_id',
        'sequence_number',
        'operation_type',
        'client_operation_id',
        'payload_hash',
        'payload_json',
        'status',
        'resolution_type',
        'processing_lease_token',
        'processing_started_at',
        'attempt_count',
        'next_retry_at',
        'submitted_by_user_id',
        'result_invoice_id',
        'result_payload',
        'error_code',
        'error_message',
        'client_created_at',
        'intended_business_date',
        'blocked_business_period_id',
        'posted_business_period_id',
        'blocked_treasury_id',
        'selected_treasury_id',
        'resolution_action',
        'resolved_by_user_id',
        'resolution_reason',
        'resolved_at',
        'received_at',
        'processed_at',
    ];

    protected function casts(): array
    {
        return [
            'shop_id' => 'integer',
            'branch_id' => 'integer',
            'device_id' => 'integer',
            'sequence_number' => 'integer',
            'operation_type' => SyncOperationType::class,
            'status' => SyncOperationStatus::class,
            'resolution_type' => SyncResolutionType::class,
            'processing_started_at' => 'datetime',
            'attempt_count' => 'integer',
            'next_retry_at' => 'datetime',
            'submitted_by_user_id' => 'integer',
            'result_invoice_id' => 'integer',
            'client_created_at' => 'datetime',
            'intended_business_date' => 'date',
            'blocked_business_period_id' => 'integer',
            'posted_business_period_id' => 'integer',
            'blocked_treasury_id' => 'integer',
            'selected_treasury_id' => 'integer',
            'resolved_by_user_id' => 'integer',
            'resolved_at' => 'datetime',
            'received_at' => 'datetime',
            'processed_at' => 'datetime',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function decodedPayload(): array
    {
        $decoded = json_decode((string) $this->payload_json, true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function decodedResultPayload(): ?array
    {
        if ($this->result_payload === null || $this->result_payload === '') {
            return null;
        }

        $decoded = json_decode((string) $this->result_payload, true);

        return is_array($decoded) ? $decoded : null;
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(PosDevice::class, 'device_id');
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function submittedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by_user_id');
    }

    public function resultInvoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class, 'result_invoice_id');
    }

    public function blockedBusinessPeriod(): BelongsTo
    {
        return $this->belongsTo(BusinessPeriod::class, 'blocked_business_period_id');
    }

    public function postedBusinessPeriod(): BelongsTo
    {
        return $this->belongsTo(BusinessPeriod::class, 'posted_business_period_id');
    }

    public function blockedTreasury(): BelongsTo
    {
        return $this->belongsTo(Treasury::class, 'blocked_treasury_id')->withTrashed();
    }

    public function selectedTreasury(): BelongsTo
    {
        return $this->belongsTo(Treasury::class, 'selected_treasury_id')->withTrashed();
    }

    public function resolvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by_user_id');
    }
}
