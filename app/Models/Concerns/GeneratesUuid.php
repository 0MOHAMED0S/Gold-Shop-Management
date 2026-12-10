<?php

namespace App\Models\Concerns;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

trait GeneratesUuid
{
    protected static function bootGeneratesUuid(): void
    {
        static::creating(function ($model): void {
            if (empty($model->uuid)) {
                $model->uuid = (string) Str::uuid();
            }
        });
    }

    protected function performInsert(Builder $query): bool
    {
        if (empty($this->uuid)) {
            $this->uuid = (string) Str::uuid();
        }

        return parent::performInsert($query);
    }
}
