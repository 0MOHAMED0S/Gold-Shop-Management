<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use App\Models\Concerns\GeneratesUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ConsignmentReceipt extends Model
{
    use BelongsToShop;
    use GeneratesUuid;

    protected $fillable = [
        'uuid',
        'shop_id',
        'branch_id',
        'receipt_number',
        'merchant_id',
        'merchant_code',
        'merchant_name',
        'total_weight_mg',
        'notes',
        'received_by',
        'received_at',
    ];

    protected function casts(): array
    {
        return [
            'shop_id' => 'integer',
            'branch_id' => 'integer',
            'merchant_id' => 'integer',
            'total_weight_mg' => 'integer',
            'received_by' => 'integer',
            'received_at' => 'datetime',
        ];
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function merchant(): BelongsTo
    {
        return $this->belongsTo(Merchant::class);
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
