<?php

namespace App\Models;

use App\Enums\WorkshopReceiptStatus;
use App\Models\Concerns\BelongsToShop;
use App\Models\Concerns\GeneratesUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class WorkshopReceipt extends Model
{
    use BelongsToShop;
    use GeneratesUuid;

    protected $fillable = [
        'uuid',
        'shop_id',
        'branch_id',
        'workshop_order_id',
        'receipt_number',
        'returned_weight_mg',
        'wastage_mg',
        'status',
        'received_by',
        'received_at',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'shop_id' => 'integer',
            'branch_id' => 'integer',
            'workshop_order_id' => 'integer',
            'returned_weight_mg' => 'integer',
            'wastage_mg' => 'integer',
            'status' => WorkshopReceiptStatus::class,
            'received_by' => 'integer',
            'received_at' => 'datetime',
        ];
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function workshopOrder(): BelongsTo
    {
        return $this->belongsTo(WorkshopOrder::class);
    }

    public function wastageRecord(): HasOne
    {
        return $this->hasOne(WastageRecord::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(GoldItem::class);
    }

    public function receiver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by');
    }
}
