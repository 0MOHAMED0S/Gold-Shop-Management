<?php

namespace App\Models;

use App\Enums\BranchTransferStatus;
use App\Models\Concerns\BelongsToShop;
use App\Models\Concerns\GeneratesUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BranchTransfer extends Model
{
    use BelongsToShop;
    use GeneratesUuid;

    protected $fillable = [
        'uuid',
        'shop_id',
        'transfer_number',
        'from_branch_id',
        'to_branch_id',
        'status',
        'notes',
        'created_by',
        'dispatched_at',
        'cancelled_by',
        'cancelled_at',
        'cancellation_reason',
    ];

    protected function casts(): array
    {
        return [
            'shop_id' => 'integer',
            'from_branch_id' => 'integer',
            'to_branch_id' => 'integer',
            'status' => BranchTransferStatus::class,
            'created_by' => 'integer',
            'dispatched_at' => 'datetime',
            'cancelled_by' => 'integer',
            'cancelled_at' => 'datetime',
        ];
    }

    public function fromBranch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'from_branch_id');
    }

    public function toBranch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'to_branch_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(BranchTransferItem::class);
    }

    public function receipts(): HasMany
    {
        return $this->hasMany(BranchTransferReceipt::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
