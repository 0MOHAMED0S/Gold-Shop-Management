<?php

namespace App\Models;

use App\Enums\MerchantDocumentStatus;
use App\Models\Concerns\BelongsToShop;
use App\Models\Concerns\GeneratesUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

class MerchantSettlement extends Model
{
    use BelongsToShop;
    use GeneratesUuid;

    private const IMMUTABLE_FIELDS = [
        'uuid',
        'shop_id',
        'merchant_id',
        'business_period_id',
        'settlement_number',
        'karat',
        'weight_mg',
        'rate_piasters_per_gram',
        'total_piasters',
        'rounding_mode',
        'created_by',
    ];

    protected $fillable = [
        'uuid',
        'shop_id',
        'merchant_id',
        'business_period_id',
        'settlement_number',
        'karat',
        'weight_mg',
        'rate_piasters_per_gram',
        'total_piasters',
        'rounding_mode',
        'status',
        'journal_entry_id',
        'reversed_by_journal_id',
        'reversed_at',
        'reversed_by',
        'reversal_reason',
        'notes',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'shop_id' => 'integer',
            'merchant_id' => 'integer',
            'business_period_id' => 'integer',
            'karat' => 'integer',
            'weight_mg' => 'integer',
            'rate_piasters_per_gram' => 'integer',
            'total_piasters' => 'integer',
            'status' => MerchantDocumentStatus::class,
            'journal_entry_id' => 'integer',
            'reversed_by_journal_id' => 'integer',
            'reversed_at' => 'datetime',
            'reversed_by' => 'integer',
            'created_by' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $settlement): void {
            foreach (self::IMMUTABLE_FIELDS as $field) {
                if ($settlement->isDirty($field)) {
                    throw new LogicException("Merchant settlement field '{$field}' is immutable.");
                }
            }

            if ($settlement->isDirty('journal_entry_id') && $settlement->getOriginal('journal_entry_id') !== null) {
                throw new LogicException('Merchant settlement journal_entry_id is immutable once linked.');
            }

            if ($settlement->getRawOriginal('status') === MerchantDocumentStatus::REVERSED->value) {
                throw new LogicException('Reversed merchant settlement cannot be modified.');
            }
        });

        static::deleting(function (): void {
            throw new LogicException('Merchant settlements cannot be deleted.');
        });
    }

    public function isReversed(): bool
    {
        return $this->status === MerchantDocumentStatus::REVERSED || $this->reversed_at !== null;
    }

    public function merchant(): BelongsTo
    {
        return $this->belongsTo(Merchant::class);
    }

    public function businessPeriod(): BelongsTo
    {
        return $this->belongsTo(BusinessPeriod::class);
    }

    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }

    public function reversedByJournal(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'reversed_by_journal_id');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(MerchantPayment::class, 'settlement_id');
    }

    public function settlementItems(): HasMany
    {
        return $this->hasMany(MerchantSettlementItem::class, 'merchant_settlement_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
