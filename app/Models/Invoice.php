<?php

namespace App\Models;

use App\Enums\InvoiceStatus;
use App\Enums\PaymentMethod;
use App\Models\Concerns\BelongsToShop;
use App\Models\Concerns\GeneratesUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Invoice extends Model
{
    use BelongsToShop;
    use GeneratesUuid;

    protected $fillable = [
        'uuid',
        'shop_id',
        'branch_id',
        'treasury_id',
        'business_period_id',
        'invoice_number',
        'operation_number',
        'status',
        'currency_code',
        'subtotal_piasters',
        'total_piasters',
        'total_weight_mg',
        'payment_method',
        'customer_name',
        'customer_phone',
        'notes',
        'sold_by',
        'sold_at',
    ];

    protected function casts(): array
    {
        return [
            'shop_id' => 'integer',
            'branch_id' => 'integer',
            'treasury_id' => 'integer',
            'business_period_id' => 'integer',
            'status' => InvoiceStatus::class,
            'subtotal_piasters' => 'integer',
            'total_piasters' => 'integer',
            'total_weight_mg' => 'integer',
            'payment_method' => PaymentMethod::class,
            'sold_by' => 'integer',
            'sold_at' => 'datetime',
        ];
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function treasury(): BelongsTo
    {
        return $this->belongsTo(Treasury::class);
    }

    public function businessPeriod(): BelongsTo
    {
        return $this->belongsTo(BusinessPeriod::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(InvoiceItem::class);
    }

    public function soldBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sold_by');
    }

    public function treasuryMovements(): HasMany
    {
        return $this->hasMany(TreasuryMovement::class, 'source_id')
            ->where('source_type', $this->getMorphClass());
    }

    public function inventoryMovements(): HasMany
    {
        return $this->hasMany(InventoryMovement::class, 'source_id')
            ->where('source_type', $this->getMorphClass());
    }

    public function receiptDelivery(): HasOne
    {
        return $this->hasOne(ReceiptDelivery::class);
    }
}
