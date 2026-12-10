<?php

namespace App\Models;

use App\Enums\TreasuryMovementDirection;
use App\Enums\TreasuryMovementType;
use App\Models\Concerns\BelongsToShop;
use App\Models\Concerns\GeneratesUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class TreasuryMovement extends Model
{
    use BelongsToShop;
    use GeneratesUuid;

    public $timestamps = false;

    protected $fillable = [
        'uuid',
        'shop_id',
        'branch_id',
        'treasury_id',
        'movement_key',
        'movement_type',
        'direction',
        'amount_piasters',
        'balance_before_piasters',
        'balance_after_piasters',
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
            'branch_id' => 'integer',
            'treasury_id' => 'integer',
            'movement_type' => TreasuryMovementType::class,
            'direction' => TreasuryMovementDirection::class,
            'amount_piasters' => 'integer',
            'balance_before_piasters' => 'integer',
            'balance_after_piasters' => 'integer',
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
            throw new LogicException('Treasury movements are immutable and cannot be updated.');
        });

        static::deleting(function (): void {
            throw new LogicException('Treasury movements are immutable and cannot be deleted.');
        });
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function treasury(): BelongsTo
    {
        return $this->belongsTo(Treasury::class);
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }

    public static function buildMovementKey(
        string $sourceType,
        int $sourceId,
        TreasuryMovementType $movementType,
        int $treasuryId,
    ): string {
        return hash(
            'sha256',
            sprintf('%s:%d:%s:%d', $sourceType, $sourceId, $movementType->value, $treasuryId)
        );
    }
}
