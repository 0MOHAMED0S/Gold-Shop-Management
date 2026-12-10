<?php

namespace App\Models;

use App\Enums\RecoveryDiscrepancyStatus;
use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * DR-Q5 & Mandatory Invariant #7: Strictly immutable append-only history of manual discrepancy reviews.
 */
class RecoveryDiscrepancyReview extends Model
{
    use BelongsToShop;

    public $timestamps = false;

    protected $fillable = [
        'shop_id',
        'recovery_discrepancy_id',
        'previous_status',
        'new_status',
        'reason',
        'notes',
        'actor_user_id',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'shop_id' => 'integer',
            'recovery_discrepancy_id' => 'integer',
            'previous_status' => RecoveryDiscrepancyStatus::class,
            'new_status' => RecoveryDiscrepancyStatus::class,
            'actor_user_id' => 'integer',
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $review): void {
            if ($review->created_at === null) {
                $review->created_at = now();
            }
        });

        static::updating(function (): void {
            throw new LogicException('Recovery discrepancy review records are strictly immutable and cannot be updated.');
        });

        static::deleting(function (): void {
            throw new LogicException('Recovery discrepancy review records are strictly immutable and cannot be deleted.');
        });
    }

    public function discrepancy(): BelongsTo
    {
        return $this->belongsTo(RecoveryDiscrepancy::class, 'recovery_discrepancy_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }
}
