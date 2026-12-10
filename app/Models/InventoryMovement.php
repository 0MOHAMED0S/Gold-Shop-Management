<?php

namespace App\Models;

use App\Enums\InventoryLocationType;
use App\Enums\InventoryMovementType;
use App\Enums\OwnershipType;
use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class InventoryMovement extends Model
{
    use BelongsToShop;

    public $timestamps = false;

    protected $fillable = [
        'shop_id',
        'movement_key',
        'movement_type',
        'ownership_type',
        'karat',
        'weight_mg',
        'gold_item_id',
        'scrap_lot_id',
        'from_location_type',
        'from_branch_id',
        'to_location_type',
        'to_branch_id',
        'source_type',
        'source_id',
        'actor_user_id',
        'metadata',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'shop_id' => 'integer',
            'movement_type' => InventoryMovementType::class,
            'ownership_type' => OwnershipType::class,
            'karat' => 'integer',
            'weight_mg' => 'integer',
            'gold_item_id' => 'integer',
            'scrap_lot_id' => 'integer',
            'from_location_type' => InventoryLocationType::class,
            'from_branch_id' => 'integer',
            'to_location_type' => InventoryLocationType::class,
            'to_branch_id' => 'integer',
            'source_id' => 'integer',
            'actor_user_id' => 'integer',
            'metadata' => 'array',
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $movement): void {
            if ($movement->created_at === null) {
                $movement->created_at = now();
            }
        });

        static::updating(function (): void {
            throw new LogicException('Inventory movements are immutable and cannot be updated.');
        });

        static::deleting(function (): void {
            throw new LogicException('Inventory movements are immutable and cannot be deleted.');
        });
    }

    public function goldItem(): BelongsTo
    {
        return $this->belongsTo(GoldItem::class);
    }

    public function scrapLot(): BelongsTo
    {
        return $this->belongsTo(ScrapGoldLot::class, 'scrap_lot_id');
    }

    public function fromBranch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'from_branch_id');
    }

    public function toBranch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'to_branch_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }

    public static function buildMovementKey(
        string $sourceType,
        int $sourceId,
        InventoryMovementType $movementType,
        ?int $goldItemId = null,
        ?int $scrapLotId = null,
    ): string {
        return hash(
            'sha256',
            sprintf('%s:%d:%s:%d:%d', $sourceType, $sourceId, $movementType->value, $goldItemId ?? 0, $scrapLotId ?? 0)
        );
    }
}
