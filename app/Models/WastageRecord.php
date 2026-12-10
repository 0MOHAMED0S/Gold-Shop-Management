<?php

namespace App\Models;

use App\Enums\WastageStatus;
use App\Models\Concerns\BelongsToShop;
use App\Models\Concerns\GeneratesUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WastageRecord extends Model
{
    use BelongsToShop;
    use GeneratesUuid;

    protected $fillable = [
        'uuid',
        'shop_id',
        'branch_id',
        'workshop_order_id',
        'workshop_receipt_id',
        'karat',
        'wastage_mg',
        'allowed_wastage_mg',
        'status',
        'approved_by',
        'approved_at',
        'approval_notes',
    ];

    protected function casts(): array
    {
        return [
            'shop_id' => 'integer',
            'branch_id' => 'integer',
            'workshop_order_id' => 'integer',
            'workshop_receipt_id' => 'integer',
            'karat' => 'integer',
            'wastage_mg' => 'integer',
            'allowed_wastage_mg' => 'integer',
            'status' => WastageStatus::class,
            'approved_by' => 'integer',
            'approved_at' => 'datetime',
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

    public function workshopReceipt(): BelongsTo
    {
        return $this->belongsTo(WorkshopReceipt::class);
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
}
