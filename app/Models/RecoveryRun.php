<?php

namespace App\Models;

use App\Enums\RecoveryRunStatus;
use App\Enums\RecoveryVerdict;
use App\Models\Concerns\BelongsToShop;
use App\Models\Concerns\GeneratesUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class RecoveryRun extends Model
{
    use BelongsToShop;
    use GeneratesUuid;

    protected $fillable = [
        'uuid',
        'shop_id',
        'run_key',
        'backup_snapshot_id',
        'status',
        'verdict',
        'lease_token',
        'leased_until',
        'checkpoint_json',
        'summary_json',
        'failure_code',
        'failure_reason',
        'triggered_by',
        'started_at',
        'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'shop_id' => 'integer',
            'status' => RecoveryRunStatus::class,
            'verdict' => RecoveryVerdict::class,
            'active_slot' => 'integer',
            'leased_until' => 'datetime',
            'triggered_by' => 'integer',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function decodedCheckpoint(): array
    {
        $decoded = json_decode((string) $this->checkpoint_json, true);

        return is_array($decoded) ? $decoded : [];
    }

    public function isSelectiveRestoreRun(): bool
    {
        if (str_starts_with(strtolower((string) $this->run_key), 'restore:')) {
            return true;
        }

        $checkpoint = $this->decodedCheckpoint();

        return ($checkpoint['mode'] ?? null) === 'selective_restore';
    }

    public function isCrossSourceRecoveryRun(): bool
    {
        if ($this->isSelectiveRestoreRun()) {
            return false;
        }

        $checkpoint = $this->decodedCheckpoint();
        $mode = $checkpoint['mode'] ?? null;

        return $mode === null || $mode === 'cross_source_recovery';
    }

    /**
     * @return array<string, mixed>|null
     */
    public function decodedSummary(): ?array
    {
        if ($this->summary_json === null || $this->summary_json === '') {
            return null;
        }

        $decoded = json_decode((string) $this->summary_json, true);

        return is_array($decoded) ? $decoded : null;
    }

    public function steps(): HasMany
    {
        return $this->hasMany(RecoveryRunStep::class);
    }

    public function discrepancies(): HasMany
    {
        return $this->hasMany(RecoveryDiscrepancy::class);
    }

    public function triggeredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'triggered_by');
    }
}
