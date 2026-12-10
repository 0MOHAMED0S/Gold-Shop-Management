<?php

namespace App\Models;

use App\Enums\MerchantDocumentStatus;
use App\Enums\PaymentMethod;
use App\Models\Concerns\BelongsToShop;
use App\Models\Concerns\GeneratesUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class MerchantPayment extends Model
{
    use BelongsToShop;
    use GeneratesUuid;

    private const IMMUTABLE_FIELDS = [
        'uuid',
        'shop_id',
        'branch_id',
        'merchant_id',
        'business_period_id',
        'settlement_id',
        'treasury_id',
        'payment_number',
        'amount_piasters',
        'payment_method',
        'created_by',
    ];

    protected $fillable = [
        'uuid',
        'shop_id',
        'branch_id',
        'merchant_id',
        'business_period_id',
        'settlement_id',
        'treasury_id',
        'treasury_movement_id',
        'reversal_treasury_movement_id',
        'payment_number',
        'amount_piasters',
        'payment_method',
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
            'branch_id' => 'integer',
            'merchant_id' => 'integer',
            'business_period_id' => 'integer',
            'settlement_id' => 'integer',
            'treasury_id' => 'integer',
            'treasury_movement_id' => 'integer',
            'reversal_treasury_movement_id' => 'integer',
            'amount_piasters' => 'integer',
            'payment_method' => PaymentMethod::class,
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
        static::updating(function (self $payment): void {
            foreach (self::IMMUTABLE_FIELDS as $field) {
                if ($payment->isDirty($field)) {
                    throw new LogicException("Merchant payment field '{$field}' is immutable.");
                }
            }

            if ($payment->isDirty('journal_entry_id') && $payment->getOriginal('journal_entry_id') !== null) {
                throw new LogicException('Merchant payment journal_entry_id is immutable once linked.');
            }

            if ($payment->isDirty('treasury_movement_id') && $payment->getOriginal('treasury_movement_id') !== null) {
                throw new LogicException('Merchant payment treasury_movement_id is immutable once linked.');
            }

            if ($payment->getRawOriginal('status') === MerchantDocumentStatus::REVERSED->value) {
                throw new LogicException('Reversed merchant payment cannot be modified.');
            }
        });

        static::deleting(function (): void {
            throw new LogicException('Merchant payments cannot be deleted.');
        });
    }

    public function isReversed(): bool
    {
        return $this->status === MerchantDocumentStatus::REVERSED || $this->reversed_at !== null;
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function merchant(): BelongsTo
    {
        return $this->belongsTo(Merchant::class);
    }

    public function businessPeriod(): BelongsTo
    {
        return $this->belongsTo(BusinessPeriod::class);
    }

    public function settlement(): BelongsTo
    {
        return $this->belongsTo(MerchantSettlement::class, 'settlement_id');
    }

    public function treasury(): BelongsTo
    {
        return $this->belongsTo(Treasury::class);
    }

    public function treasuryMovement(): BelongsTo
    {
        return $this->belongsTo(TreasuryMovement::class, 'treasury_movement_id');
    }

    public function reversalTreasuryMovement(): BelongsTo
    {
        return $this->belongsTo(TreasuryMovement::class, 'reversal_treasury_movement_id');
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
