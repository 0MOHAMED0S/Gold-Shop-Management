<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use App\Models\Concerns\GeneratesUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BranchTransferReceipt extends Model
{
    use BelongsToShop;
    use GeneratesUuid;

    protected $fillable = [
        'uuid',
        'shop_id',
        'branch_transfer_id',
        'branch_id',
        'receipt_number',
        'notes',
        'received_by',
        'received_at',
    ];

    protected function casts(): array
    {
        return [
            'shop_id' => 'integer',
            'branch_transfer_id' => 'integer',
            'branch_id' => 'integer',
            'received_by' => 'integer',
            'received_at' => 'datetime',
        ];
    }

    public function transfer(): BelongsTo
    {
        return $this->belongsTo(BranchTransfer::class, 'branch_transfer_id');
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(BranchTransferReceiptItem::class);
    }
}
