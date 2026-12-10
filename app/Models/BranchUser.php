<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\Pivot;

class BranchUser extends Pivot
{
    protected $table = 'branch_user';

    public $incrementing = true;

    protected $fillable = [
        'shop_id',
        'branch_id',
        'user_id',
        'is_default',
        'is_active',
        'assigned_by',
    ];

    protected function casts(): array
    {
        return [
            'shop_id' => 'integer',
            'branch_id' => 'integer',
            'user_id' => 'integer',
            'is_default' => 'boolean',
            'is_active' => 'boolean',
            'assigned_by' => 'integer',
        ];
    }

    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
