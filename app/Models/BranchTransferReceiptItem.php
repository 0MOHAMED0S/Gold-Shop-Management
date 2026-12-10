<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BranchTransferReceiptItem extends Model
{
    use BelongsToShop;

    public $timestamps = false;

    protected $fillable = [
        'shop_id',
        'branch_transfer_receipt_id',
        'branch_transfer_id',
        'branch_transfer_item_id',
        'gold_item_id',
        'weight_mg',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'shop_id' => 'integer',
            'branch_transfer_receipt_id' => 'integer',
            'branch_transfer_id' => 'integer',
            'branch_transfer_item_id' => 'integer',
            'gold_item_id' => 'integer',
            'weight_mg' => 'integer',
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $item): void {
            if ($item->created_at === null) {
                $item->created_at = now();
            }
        });
    }

    public function receipt(): BelongsTo
    {
        return $this->belongsTo(BranchTransferReceipt::class, 'branch_transfer_receipt_id');
    }

    public function transferItem(): BelongsTo
    {
        return $this->belongsTo(BranchTransferItem::class, 'branch_transfer_item_id');
    }

    public function goldItem(): BelongsTo
    {
        return $this->belongsTo(GoldItem::class);
    }
}
