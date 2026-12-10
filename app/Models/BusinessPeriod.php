<?php

namespace App\Models;

use App\Enums\BusinessPeriodStatus;
use App\Models\Concerns\BelongsToShop;
use App\Models\Concerns\GeneratesUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use LogicException;

class BusinessPeriod extends Model
{
    use BelongsToShop;
    use GeneratesUuid;

    protected $fillable = [
        'uuid',
        'shop_id',
        'period_number',
        'business_date',
        'status',
        'opened_by',
        'opened_at',
        'closed_by',
        'closed_at',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'shop_id' => 'integer',
            'period_number' => 'integer',
            'business_date' => 'date:Y-m-d',
            'status' => BusinessPeriodStatus::class,
            'open_slot' => 'integer',
            'opened_by' => 'integer',
            'opened_at' => 'datetime',
            'closed_by' => 'integer',
            'closed_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::deleting(function (): void {
            throw new LogicException('Business periods cannot be deleted.');
        });
    }

    public function isOpen(): bool
    {
        return $this->status === BusinessPeriodStatus::OPEN;
    }

    public function isClosed(): bool
    {
        return $this->status === BusinessPeriodStatus::CLOSED;
    }

    public function openedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'opened_by');
    }

    public function closedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }

    public function journalEntries(): HasMany
    {
        return $this->hasMany(JournalEntry::class);
    }

    public function dailyClosing(): HasOne
    {
        return $this->hasOne(DailyClosing::class);
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
    }
}
