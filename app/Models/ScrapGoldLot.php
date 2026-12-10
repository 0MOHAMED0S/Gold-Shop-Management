<?php

namespace App\Models;

use App\Enums\OwnershipType;
use App\Enums\ScrapLotStatus;
use App\Models\Concerns\BelongsToShop;
use App\Models\Concerns\GeneratesUuid;
use Database\Factories\ScrapGoldLotFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class ScrapGoldLot extends Model
{
    use BelongsToShop;
    use GeneratesUuid;

    /** @use HasFactory<ScrapGoldLotFactory> */
    use HasFactory;

    use SoftDeletes;

    protected $fillable = [
        'uuid',
        'shop_id',
        'branch_id',
        'lot_code',
        'karat',
        'initial_weight_mg',
        'available_weight_mg',
        'in_workshop_weight_mg',
        'ownership_type',
        'status',
        'notes',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'shop_id' => 'integer',
            'branch_id' => 'integer',
            'karat' => 'integer',
            'initial_weight_mg' => 'integer',
            'available_weight_mg' => 'integer',
            'in_workshop_weight_mg' => 'integer',
            'ownership_type' => OwnershipType::class,
            'status' => ScrapLotStatus::class,
            'created_by' => 'integer',
        ];
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function workshopOrders(): HasMany
    {
        return $this->hasMany(WorkshopOrder::class, 'scrap_lot_id');
    }
}
