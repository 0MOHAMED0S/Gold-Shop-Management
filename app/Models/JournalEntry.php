<?php

namespace App\Models;

use App\Enums\JournalEntryType;
use App\Models\Concerns\BelongsToShop;
use App\Models\Concerns\GeneratesUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use LogicException;

class JournalEntry extends Model
{
    use BelongsToShop;
    use GeneratesUuid;

    public $timestamps = false;

    protected $fillable = [
        'uuid',
        'shop_id',
        'branch_id',
        'business_period_id',
        'entry_number',
        'entry_type',
        'merchant_id',
        'source_type',
        'source_id',
        'reversed_entry_id',
        'description',
        'total_debit_piasters',
        'total_credit_piasters',
        'total_debit_mg',
        'total_credit_mg',
        'posted_by',
        'posted_at',
        'metadata',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'shop_id' => 'integer',
            'branch_id' => 'integer',
            'business_period_id' => 'integer',
            'entry_type' => JournalEntryType::class,
            'merchant_id' => 'integer',
            'source_id' => 'integer',
            'reversed_entry_id' => 'integer',
            'total_debit_piasters' => 'integer',
            'total_credit_piasters' => 'integer',
            'total_debit_mg' => 'integer',
            'total_credit_mg' => 'integer',
            'posted_by' => 'integer',
            'posted_at' => 'datetime',
            'metadata' => 'array',
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $entry): void {
            if ($entry->posted_at === null) {
                $entry->posted_at = now();
            }

            if ($entry->created_at === null) {
                $entry->created_at = $entry->posted_at;
            }
        });

        static::updating(function (): void {
            throw new LogicException('Journal entries are strictly immutable and cannot be updated.');
        });

        static::deleting(function (): void {
            throw new LogicException('Journal entries are strictly immutable and cannot be deleted.');
        });
    }

    public function businessPeriod(): BelongsTo
    {
        return $this->belongsTo(BusinessPeriod::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function merchant(): BelongsTo
    {
        return $this->belongsTo(Merchant::class);
    }

    public function lines(): HasMany
    {
        return $this->hasMany(JournalLine::class)->orderBy('line_number');
    }

    public function reversedEntry(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reversed_entry_id');
    }

    public function reversalEntry(): HasOne
    {
        return $this->hasOne(self::class, 'reversed_entry_id');
    }

    public function postedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'posted_by');
    }
}
