<?php

namespace App\Models;

use App\Enums\RecoveryStepName;
use App\Enums\RecoveryStepStatus;
use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RecoveryRunStep extends Model
{
    use BelongsToShop;

    protected $fillable = [
        'shop_id',
        'recovery_run_id',
        'step_name',
        'item_key',
        'status',
        'attempt_count',
        'result_json',
        'error_message',
        'started_at',
        'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'shop_id' => 'integer',
            'recovery_run_id' => 'integer',
            'step_name' => RecoveryStepName::class,
            'status' => RecoveryStepStatus::class,
            'attempt_count' => 'integer',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function decodedResult(): ?array
    {
        if ($this->result_json === null || $this->result_json === '') {
            return null;
        }

        $decoded = json_decode((string) $this->result_json, true);

        return is_array($decoded) ? $decoded : null;
    }

    public function recoveryRun(): BelongsTo
    {
        return $this->belongsTo(RecoveryRun::class);
    }
}
