<?php

namespace App\Models;

use App\Enums\OwnershipType;
use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class InvoiceItem extends Model
{
    use BelongsToShop;

    public $timestamps = false;

    protected $fillable = [
        'shop_id',
        'invoice_id',
        'gold_item_id',
        'item_code',
        'item_name',
        'karat',
        'weight_mg',
        'ownership_type',
        'unit_price_piasters',
        'line_total_piasters',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'shop_id' => 'integer',
            'invoice_id' => 'integer',
            'gold_item_id' => 'integer',
            'karat' => 'integer',
            'weight_mg' => 'integer',
            'ownership_type' => OwnershipType::class,
            'unit_price_piasters' => 'integer',
            'line_total_piasters' => 'integer',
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

        static::updating(function (): void {
            throw new LogicException('Invoice items are immutable and cannot be updated.');
        });

        static::deleting(function (): void {
            throw new LogicException('Invoice items are immutable and cannot be deleted.');
        });
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function goldItem(): BelongsTo
    {
        return $this->belongsTo(GoldItem::class);
    }
}
