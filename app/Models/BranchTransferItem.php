<?php

namespace App\Models;

use App\Enums\BranchTransferItemStatus;
use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BranchTransferItem extends Model
{
    use BelongsToShop;

    protected $fillable = [
        'shop_id',
        'branch_transfer_id',
        'gold_item_id',
        'weight_mg',
        'status',
        'accepted_by',
        'accepted_at',
        'cancelled_at',
    ];

    protected function casts(): array
    {
        return [
            'shop_id' => 'integer',
            'branch_transfer_id' => 'integer',
            'gold_item_id' => 'integer',
            'weight_mg' => 'integer',
            'status' => BranchTransferItemStatus::class,
            'accepted_by' => 'integer',
            'accepted_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    public function transfer(): BelongsTo
    {
        return $this->belongsTo(BranchTransfer::class, 'branch_transfer_id');
    }

    public function goldItem(): BelongsTo
    {
        return $this->belongsTo(GoldItem::class);
    }
}
