<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use App\Models\Concerns\GeneratesUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class DailyClosing extends Model
{
    use BelongsToShop;
    use GeneratesUuid;

    public $timestamps = false;

    protected $fillable = [
        'uuid',
        'shop_id',
        'business_period_id',
        'period_number',
        'business_date',
        'journal_entries_count',
        'invoices_count',
        'invoices_total_piasters',
        'total_merchant_payable_gold_mg',
        'total_merchant_payable_money_piasters',
        'merchant_statements',
        'summary_payload',
        'snapshot_checksum',
        'closed_by',
        'closed_at',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'shop_id' => 'integer',
            'business_period_id' => 'integer',
            'period_number' => 'integer',
            'business_date' => 'date:Y-m-d',
            'journal_entries_count' => 'integer',
            'invoices_count' => 'integer',
            'invoices_total_piasters' => 'integer',
            'total_merchant_payable_gold_mg' => 'integer',
            'total_merchant_payable_money_piasters' => 'integer',
            'merchant_statements' => 'array',
            'summary_payload' => 'array',
            'closed_by' => 'integer',
            'closed_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $closing): void {
            if ($closing->closed_at === null) {
                $closing->closed_at = now();
            }

            if ($closing->created_at === null) {
                $closing->created_at = $closing->closed_at;
            }
        });

        static::updating(function (): void {
            throw new LogicException('Daily closing snapshots are strictly immutable and cannot be updated.');
        });

        static::deleting(function (): void {
            throw new LogicException('Daily closing snapshots are strictly immutable and cannot be deleted.');
        });
    }

    public function businessPeriod(): BelongsTo
    {
        return $this->belongsTo(BusinessPeriod::class);
    }

    public function closedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }
}
