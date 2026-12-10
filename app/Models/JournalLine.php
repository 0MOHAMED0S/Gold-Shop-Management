<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class JournalLine extends Model
{
    use BelongsToShop;

    public $timestamps = false;

    protected $fillable = [
        'shop_id',
        'journal_entry_id',
        'line_number',
        'ledger_account_id',
        'merchant_id',
        'karat',
        'debit_piasters',
        'credit_piasters',
        'debit_mg',
        'credit_mg',
        'memo',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'shop_id' => 'integer',
            'journal_entry_id' => 'integer',
            'line_number' => 'integer',
            'ledger_account_id' => 'integer',
            'merchant_id' => 'integer',
            'karat' => 'integer',
            'debit_piasters' => 'integer',
            'credit_piasters' => 'integer',
            'debit_mg' => 'integer',
            'credit_mg' => 'integer',
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $line): void {
            if ($line->created_at === null) {
                $line->created_at = now();
            }
        });

        static::updating(function (): void {
            throw new LogicException('Journal lines are strictly immutable and cannot be updated.');
        });

        static::deleting(function (): void {
            throw new LogicException('Journal lines are strictly immutable and cannot be deleted.');
        });
    }

    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }

    public function ledgerAccount(): BelongsTo
    {
        return $this->belongsTo(LedgerAccount::class);
    }

    public function merchant(): BelongsTo
    {
        return $this->belongsTo(Merchant::class);
    }
}
