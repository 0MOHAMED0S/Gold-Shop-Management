<?php

namespace Database\Factories;

use App\Models\Shop;
use App\Models\Treasury;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Treasury>
 */
class TreasuryFactory extends Factory
{
    public function definition(): array
    {
        return [
            'uuid' => (string) Str::uuid(),
            'shop_id' => Shop::factory()->branchless(),
            'branch_id' => null,
            'code' => 'TRS-'.strtoupper(Str::random(6)),
            'name' => 'Main Treasury',
            'currency_code' => 'EGP',
            'balance_piasters' => 0,
            'is_active' => true,
        ];
    }

    public function forBranch(int $shopId, int $branchId, string $code = 'TRS-BR'): static
    {
        return $this->state(fn (): array => [
            'shop_id' => $shopId,
            'branch_id' => $branchId,
            'code' => $code,
            'name' => 'Branch Treasury',
        ]);
    }
}
