<?php

namespace App\Http\Requests\Admin;

use App\Http\Requests\User\StoreEmployeeRequest;
use App\Models\Shop;

class StoreShopEmployeeRequest extends StoreEmployeeRequest
{
    public function rules(): array
    {
        /** @var Shop $shop */
        $shop = $this->route('shop');

        return self::rulesForShop((int) $shop->id);
    }
}
