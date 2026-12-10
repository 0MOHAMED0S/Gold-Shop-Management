<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use App\Models\Concerns\GeneratesUuid;
use Database\Factories\MerchantFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Merchant extends Model
{
    use BelongsToShop;
    use GeneratesUuid;

    /** @use HasFactory<MerchantFactory> */
    use HasFactory;

    use SoftDeletes;

    protected $fillable = [
        'uuid',
        'shop_id',
        'code',
        'name',
        'phone',
        'email',
        'address',
        'notes',
        'is_active',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'shop_id' => 'integer',
            'is_active' => 'boolean',
            'created_by' => 'integer',
        ];
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function ledgerAccounts(): HasMany
    {
        return $this->hasMany(LedgerAccount::class);
    }

    public function purchases(): HasMany
    {
        return $this->hasMany(MerchantPurchase::class);
    }

    public function settlements(): HasMany
    {
        return $this->hasMany(MerchantSettlement::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(MerchantPayment::class);
    }

    public function journalEntries(): HasMany
    {
        return $this->hasMany(JournalEntry::class);
    }

    public function consignmentReceipts(): HasMany
    {
        return $this->hasMany(ConsignmentReceipt::class);
    }

    public function goldItems(): HasMany
    {
        return $this->hasMany(GoldItem::class);
    }
}
