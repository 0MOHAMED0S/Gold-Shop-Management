<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use App\Models\Concerns\GeneratesUuid;
use Database\Factories\TreasuryFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Treasury extends Model
{
    use BelongsToShop;
    use GeneratesUuid;

    /** @use HasFactory<TreasuryFactory> */
    use HasFactory;

    use SoftDeletes;

    protected $fillable = [
        'uuid',
        'shop_id',
        'branch_id',
        'code',
        'name',
        'currency_code',
        'balance_piasters',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'shop_id' => 'integer',
            'branch_id' => 'integer',
            'branch_scope_id' => 'integer',
            'balance_piasters' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function movements(): HasMany
    {
        return $this->hasMany(TreasuryMovement::class);
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
    }
}
