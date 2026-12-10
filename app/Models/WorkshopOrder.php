<?php

namespace App\Models;

use App\Enums\WorkshopOrderStatus;
use App\Models\Concerns\BelongsToShop;
use App\Models\Concerns\GeneratesUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class WorkshopOrder extends Model
{
    use BelongsToShop;
    use GeneratesUuid;

    protected $fillable = [
        'uuid',
        'shop_id',
        'branch_id',
        'scrap_lot_id',
        'order_number',
        'workshop_name',
        'karat',
        'sent_weight_mg',
        'allowed_wastage_mg',
        'status',
        'dispatched_by',
        'dispatched_at',
        'completed_at',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'shop_id' => 'integer',
            'branch_id' => 'integer',
            'scrap_lot_id' => 'integer',
            'karat' => 'integer',
            'sent_weight_mg' => 'integer',
            'allowed_wastage_mg' => 'integer',
            'status' => WorkshopOrderStatus::class,
            'dispatched_by' => 'integer',
            'dispatched_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function scrapLot(): BelongsTo
    {
        return $this->belongsTo(ScrapGoldLot::class, 'scrap_lot_id');
    }

    public function receipt(): HasOne
    {
        return $this->hasOne(WorkshopReceipt::class);
    }

    public function wastageRecord(): HasOne
    {
        return $this->hasOne(WastageRecord::class);
    }

    public function returnedItems(): HasMany
    {
        return $this->hasMany(GoldItem::class);
    }

    public function dispatcher(): BelongsTo
    {
        return $this->belongsTo(User::class, 'dispatched_by');
    }
}
