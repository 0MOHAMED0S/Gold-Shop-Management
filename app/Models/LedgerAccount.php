<?php

namespace App\Models;

use App\Enums\LedgerAccountRole;
use App\Enums\LedgerAccountType;
use App\Enums\LedgerNormalBalance;
use App\Enums\LedgerUnit;
use App\Models\Concerns\BelongsToShop;
use App\Models\Concerns\GeneratesUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class LedgerAccount extends Model
{
    use BelongsToShop;
    use GeneratesUuid;

    protected $fillable = [
        'uuid',
        'shop_id',
        'merchant_id',
        'code',
        'name',
        'account_type',
        'account_role',
        'unit',
        'normal_balance',
        'karat',
        'is_system',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'shop_id' => 'integer',
            'merchant_id' => 'integer',
            'merchant_scope_id' => 'integer',
            'account_type' => LedgerAccountType::class,
            'account_role' => LedgerAccountRole::class,
            'unit' => LedgerUnit::class,
            'normal_balance' => LedgerNormalBalance::class,
            'karat' => 'integer',
            'is_system' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    public function merchant(): BelongsTo
    {
        return $this->belongsTo(Merchant::class);
    }

    public function journalLines(): HasMany
    {
        return $this->hasMany(JournalLine::class);
    }
}
