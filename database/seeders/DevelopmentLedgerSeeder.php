<?php

namespace Database\Seeders;

use App\Enums\OperatingScope;
use App\Models\BusinessPeriod;
use App\Models\Merchant;
use App\Models\Shop;
use App\Models\User;
use App\Services\Ledger\BusinessPeriodService;
use App\Services\Ledger\MerchantService;
use App\Support\Tenancy\OperatingContext;
use Illuminate\Database\Seeder;

class DevelopmentLedgerSeeder extends Seeder
{
    public function __construct(
        private readonly BusinessPeriodService $businessPeriodService,
        private readonly MerchantService $merchantService,
    ) {}

    public function run(): void
    {
        $shopA = Shop::query()->where('code', 'SHOP-A')->with('settings')->first();
        $shopB = Shop::query()->where('code', 'SHOP-B')->with('settings')->first();

        if ($shopA !== null) {
            $this->seedShopLedger($shopA, 'accountant.a@goldshop.local', 'Al-Fatah Wholesale Gold');
        }

        if ($shopB !== null) {
            $this->seedShopLedger($shopB, 'accountant.b@goldshop.local', 'Al-Amal Bullion Partner');
        }
    }

    private function seedShopLedger(Shop $shop, string $accountantEmail, string $merchantName): void
    {
        $accountant = User::query()
            ->where('shop_id', $shop->id)
            ->where('email', $accountantEmail)
            ->first();

        if ($accountant === null) {
            return;
        }

        $context = new OperatingContext(
            shopId: (int) $shop->id,
            shop: $shop,
            hasBranches: (bool) $shop->has_branches,
            scope: OperatingScope::SHOP,
            branchId: null,
            branch: null,
        );

        if (BusinessPeriod::query()->forShop($shop->id)->doesntExist()) {
            $this->businessPeriodService->openPeriod($context, [
                'notes' => 'Seeded initial open business period',
            ], $accountant);
        }

        if (Merchant::query()->forShop($shop->id)->where('code', 'MRC-SEED-01')->doesntExist()) {
            $this->merchantService->createMerchant($context, [
                'code' => 'MRC-SEED-01',
                'name' => $merchantName,
                'phone' => '+201000009901',
                'notes' => 'Seeded development wholesale bullion merchant',
            ], $accountant);
        }
    }
}
