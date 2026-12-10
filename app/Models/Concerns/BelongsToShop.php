<?php

namespace App\Models\Concerns;

use App\Models\Shop;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

trait BelongsToShop
{
    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }

    public function scopeForShop(Builder $query, int|Shop $shop): Builder
    {
        $shopId = $shop instanceof Shop ? $shop->getKey() : $shop;

        return $query->where($this->qualifyColumn('shop_id'), $shopId);
    }
}
