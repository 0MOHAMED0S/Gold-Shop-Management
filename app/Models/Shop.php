<?php

namespace App\Models;

use App\Enums\ShopStatus;
use App\Models\Concerns\GeneratesUuid;
use Database\Factories\ShopFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class Shop extends Model
{
    use GeneratesUuid;

    /** @use HasFactory<ShopFactory> */
    use HasFactory;

    use SoftDeletes;

    protected $fillable = [
        'uuid',
        'code',
        'name',
        'slug',
        'has_branches',
        'status',
        'currency_code',
        'timezone',
        'owner_user_id',
    ];

    protected function casts(): array
    {
        return [
            'has_branches' => 'boolean',
            'status' => ShopStatus::class,
            'owner_user_id' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $shop): void {
            if (empty($shop->slug)) {
                $shop->slug = Str::slug($shop->name).'-'.Str::lower(Str::random(6));
            }
        });
    }

    public function settings(): HasOne
    {
        return $this->hasOne(ShopSetting::class);
    }

    public function branches(): HasMany
    {
        return $this->hasMany(Branch::class);
    }

    public function activeBranches(): HasMany
    {
        return $this->hasMany(Branch::class)->where('is_active', true);
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_user_id');
    }

    public function auditLogs(): HasMany
    {
        return $this->hasMany(AuditLog::class);
    }

    public function scrapGoldLots(): HasMany
    {
        return $this->hasMany(ScrapGoldLot::class);
    }

    public function goldItems(): HasMany
    {
        return $this->hasMany(GoldItem::class);
    }

    public function workshopOrders(): HasMany
    {
        return $this->hasMany(WorkshopOrder::class);
    }

    public function branchTransfers(): HasMany
    {
        return $this->hasMany(BranchTransfer::class);
    }

    public function consignmentReceipts(): HasMany
    {
        return $this->hasMany(ConsignmentReceipt::class);
    }

    public function inventoryMovements(): HasMany
    {
        return $this->hasMany(InventoryMovement::class);
    }

    public function treasuries(): HasMany
    {
        return $this->hasMany(Treasury::class);
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
    }

    public function treasuryMovements(): HasMany
    {
        return $this->hasMany(TreasuryMovement::class);
    }

    public function isOperational(): bool
    {
        return $this->status === ShopStatus::ACTIVE;
    }

    public function supportsBranches(): bool
    {
        return (bool) $this->has_branches;
    }
}
