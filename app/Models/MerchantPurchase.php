<?php

namespace App\Models;

use App\Enums\MerchantDocumentStatus;
use App\Models\Concerns\BelongsToShop;
use App\Models\Concerns\GeneratesUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class MerchantPurchase extends Model
{
    use BelongsToShop;
    use GeneratesUuid;

    private const IMMUTABLE_FIELDS = [
        'uuid',
        'shop_id',
        'merchant_id',
        'business_period_id',
        'purchase_number',
        'karat',
        'gold_weight_mg',
        'making_charges_piasters',
        'created_by',
    ];

    protected $fillable = [
        'uuid',
        'shop_id',
        'merchant_id',
        'business_period_id',
        'purchase_number',
        'karat',
        'gold_weight_mg',
        'making_charges_piasters',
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
            'gold_weight_mg' => 'integer',
            'making_charges_piasters' => 'integer',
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
        static::updating(function (self $purchase): void {
            foreach (self::IMMUTABLE_FIELDS as $field) {
                if ($purchase->isDirty($field)) {
                    throw new LogicException("Merchant purchase field '{$field}' is immutable.");
                }
            }

            if ($purchase->isDirty('journal_entry_id') && $purchase->getOriginal('journal_entry_id') !== null) {
                throw new LogicException('Merchant purchase journal_entry_id is immutable once linked.');
            }

            if ($purchase->getRawOriginal('status') === MerchantDocumentStatus::REVERSED->value) {
                throw new LogicException('Reversed merchant purchase cannot be modified.');
            }
        });

        static::deleting(function (): void {
            throw new LogicException('Merchant purchases cannot be deleted.');
        });
    }

    public function isReversed(): bool
    {
        return $this->status === MerchantDocumentStatus::REVERSED;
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

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
