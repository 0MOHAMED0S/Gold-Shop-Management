<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class MerchantSettlementItem extends Model
{
    use BelongsToShop;

    public $timestamps = false;

    protected $fillable = [
        'shop_id',
        'merchant_settlement_id',
        'gold_item_id',
        'active_gold_item_id',
        'weight_mg',
        'karat',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'shop_id' => 'integer',
            'merchant_settlement_id' => 'integer',
            'gold_item_id' => 'integer',
            'active_gold_item_id' => 'integer',
            'weight_mg' => 'integer',
            'karat' => 'integer',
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

        static::updating(function (self $item): void {
            $dirty = array_keys($item->getDirty());
            if ($dirty !== ['active_gold_item_id'] || $item->active_gold_item_id !== null) {
                throw new LogicException('Merchant settlement items may only release active_gold_item_id on settlement reversal.');
            }
        });

        static::deleting(function (): void {
            throw new LogicException('Merchant settlement items cannot be deleted.');
        });
    }

    public function settlement(): BelongsTo
    {
        return $this->belongsTo(MerchantSettlement::class, 'merchant_settlement_id');
    }

    public function goldItem(): BelongsTo
    {
        return $this->belongsTo(GoldItem::class);
    }
}
