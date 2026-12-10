<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use App\Models\Concerns\GeneratesUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class PosDevice extends Model
{
    use BelongsToShop;
    use GeneratesUuid;
    use SoftDeletes;

    protected $fillable = [
        'uuid',
        'shop_id',
        'branch_id',
        'device_code',
        'name',
        'is_active',
        'registered_by',
        'revoked_at',
        'revoked_by',
        'revocation_reason',
        'last_processed_sequence',
        'processing_lock_owner',
        'processing_lock_until',
        'last_synced_at',
    ];

    protected function casts(): array
    {
        return [
            'shop_id' => 'integer',
            'branch_id' => 'integer',
            'is_active' => 'boolean',
            'registered_by' => 'integer',
            'revoked_at' => 'datetime',
            'revoked_by' => 'integer',
            'last_processed_sequence' => 'integer',
            'processing_lock_until' => 'datetime',
            'last_synced_at' => 'datetime',
        ];
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function registeredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'registered_by');
    }

    public function revokedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'revoked_by');
    }

    public function syncOperations(): HasMany
    {
        return $this->hasMany(SyncOperation::class, 'device_id');
    }

    public function isRevoked(): bool
    {
        return ! $this->is_active || $this->revoked_at !== null || $this->trashed();
    }
}
