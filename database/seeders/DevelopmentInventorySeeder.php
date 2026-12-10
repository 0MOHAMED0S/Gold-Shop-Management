<?php

namespace Database\Seeders;

use App\Enums\OperatingScope;
use App\Models\Branch;
use App\Models\ConsignmentReceipt;
use App\Models\GoldItem;
use App\Models\ScrapGoldLot;
use App\Models\Shop;
use App\Models\Treasury;
use App\Models\User;
use App\Services\Inventory\ConsignmentService;
use App\Services\Inventory\ScrapGoldService;
use App\Services\Inventory\WorkshopService;
use App\Support\Tenancy\OperatingContext;
use Illuminate\Database\Seeder;

class DevelopmentInventorySeeder extends Seeder
{
    public function __construct(
        private readonly ScrapGoldService $scrapGoldService,
        private readonly ConsignmentService $consignmentService,
        private readonly WorkshopService $workshopService,
    ) {}

    public function run(): void
    {
        $shopA = Shop::query()->where('code', 'SHOP-A')->with('settings')->first();
        $shopB = Shop::query()->where('code', 'SHOP-B')->with('settings')->first();

        if ($shopA !== null) {
            $this->seedShopA($shopA);
        }

        if ($shopB !== null) {
            $this->seedShopB($shopB);
        }
    }

    private function seedShopA(Shop $shopA): void
    {
        $branch1 = Branch::query()->where('shop_id', $shopA->id)->where('code', 'BR-01')->first();
        $branch2 = Branch::query()->where('shop_id', $shopA->id)->where('code', 'BR-02')->first();
        $keeperA = User::query()->where('shop_id', $shopA->id)->where('email', 'warehouse.a@goldshop.local')->first();

        if ($branch1 === null || $keeperA === null) {
            return;
        }

        Treasury::query()->firstOrCreate(
            ['shop_id' => $shopA->id, 'code' => 'TRS-BR-01'],
            [
                'branch_id' => $branch1->id,
                'name' => $branch1->name.' Treasury',
                'currency_code' => $shopA->currency_code,
                'balance_piasters' => 0,
                'is_active' => true,
            ]
        );

        if ($branch2 !== null) {
            Treasury::query()->firstOrCreate(
                ['shop_id' => $shopA->id, 'code' => 'TRS-BR-02'],
                [
                    'branch_id' => $branch2->id,
                    'name' => $branch2->name.' Treasury',
                    'currency_code' => $shopA->currency_code,
                    'balance_piasters' => 0,
                    'is_active' => true,
                ]
            );
        }

        $contextA = new OperatingContext(
            shopId: (int) $shopA->id,
            shop: $shopA,
            hasBranches: true,
            scope: OperatingScope::BRANCH,
            branchId: (int) $branch1->id,
            branch: $branch1,
        );

        $scrapLotA = ScrapGoldLot::query()->forShop($shopA->id)->where('lot_code', 'SCRAP-SEED-A1')->first();
        if ($scrapLotA === null) {
            $scrapLotA = $this->scrapGoldService->receiveScrap($contextA, [
                'lot_code' => 'SCRAP-SEED-A1',
                'karat' => 21,
                'weight_mg' => 50_000,
                'notes' => 'Seeded 21k scrap gold lot for Branch 1',
            ], $keeperA);
        }

        if (GoldItem::query()->forShop($shopA->id)->whereIn('code', ['P1', 'P2'])->doesntExist()) {
            $orderA = $this->workshopService->dispatchToWorkshop($contextA, $scrapLotA, [
                'order_number' => 'WO-SEED-A1',
                'workshop_name' => 'Al-Noor Craft Workshop',
                'sent_weight_mg' => 25_000,
                'notes' => 'Seeded workshop order producing Ticket 01 items P1 and P2',
            ], $keeperA);

            $this->workshopService->receiveFromWorkshop($contextA, $orderA, [
                'receipt_number' => 'WR-SEED-A1',
                'notes' => 'Zero-wastage craft receipt for P1 and P2',
                'items' => [
                    [
                        'code' => 'P1',
                        'name' => '21k Gold Ring P1',
                        'karat' => 21,
                        'weight_mg' => 10_000,
                        'price_piasters' => 1_200_000,
                    ],
                    [
                        'code' => 'P2',
                        'name' => '21k Gold Necklace P2',
                        'karat' => 21,
                        'weight_mg' => 15_000,
                        'price_piasters' => 1_800_000,
                    ],
                ],
            ], $keeperA);
        }

        if (ConsignmentReceipt::query()->forShop($shopA->id)->doesntExist()) {
            $this->consignmentService->receiveConsignment($contextA, [
                'receipt_number' => 'CON-SEED-A1',
                'merchant_code' => 'MRC-SEED-01',
                'merchant_name' => 'Al-Fatah Wholesale Gold',
                'notes' => 'Seeded consignment gold',
                'items' => [
                    [
                        'code' => 'CON-ITEM-A1',
                        'name' => 'Consigned 21k Bracelet',
                        'karat' => 21,
                        'weight_mg' => 10_000,
                        'price_piasters' => 1_500_000,
                    ],
                ],
            ], $keeperA);
        }
    }

    private function seedShopB(Shop $shopB): void
    {
        $ownerB = User::query()->where('shop_id', $shopB->id)->where('email', 'owner.b@goldshop.local')->first();
        if ($ownerB === null) {
            return;
        }

        Treasury::query()->firstOrCreate(
            ['shop_id' => $shopB->id, 'code' => 'TRS-MAIN'],
            [
                'branch_id' => null,
                'name' => $shopB->name.' Main Treasury',
                'currency_code' => $shopB->currency_code,
                'balance_piasters' => 0,
                'is_active' => true,
            ]
        );

        $contextB = new OperatingContext(
            shopId: (int) $shopB->id,
            shop: $shopB,
            hasBranches: false,
            scope: OperatingScope::SHOP,
            branchId: null,
            branch: null,
        );

        $scrapLotB = ScrapGoldLot::query()->forShop($shopB->id)->where('lot_code', 'SCRAP-SEED-B1')->first();
        if ($scrapLotB === null) {
            $scrapLotB = $this->scrapGoldService->receiveScrap($contextB, [
                'lot_code' => 'SCRAP-SEED-B1',
                'karat' => 21,
                'weight_mg' => 30_000,
                'notes' => 'Seeded 21k scrap gold lot for Shop B (branchless)',
            ], $ownerB);
        }

        if (GoldItem::query()->forShop($shopB->id)->whereIn('code', ['P1', 'P2'])->doesntExist()) {
            $orderB = $this->workshopService->dispatchToWorkshop($contextB, $scrapLotB, [
                'order_number' => 'WO-SEED-B1',
                'workshop_name' => 'Al-Amal Craft Workshop',
                'sent_weight_mg' => 25_000,
                'notes' => 'Seeded workshop order producing Ticket 01 items P1 and P2',
            ], $ownerB);

            $this->workshopService->receiveFromWorkshop($contextB, $orderB, [
                'receipt_number' => 'WR-SEED-B1',
                'notes' => 'Zero-wastage craft receipt for P1 and P2',
                'items' => [
                    [
                        'code' => 'P1',
                        'name' => '21k Gold Ring P1',
                        'karat' => 21,
                        'weight_mg' => 10_000,
                        'price_piasters' => 1_200_000,
                    ],
                    [
                        'code' => 'P2',
                        'name' => '21k Gold Necklace P2',
                        'karat' => 21,
                        'weight_mg' => 15_000,
                        'price_piasters' => 1_800_000,
                    ],
                ],
            ], $ownerB);
        }
    }
}
