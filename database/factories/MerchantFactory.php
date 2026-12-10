<?php

namespace Database\Factories;

use App\Models\Merchant;
use App\Models\Shop;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Merchant>
 */
class MerchantFactory extends Factory
{
    protected $model = Merchant::class;

    public function definition(): array
    {
        return [
            'shop_id' => Shop::factory(),
            'code' => 'MRC-'.strtoupper(Str::random(6)),
            'name' => fake()->company().' Bullion',
            'phone' => '+2010'.fake()->numerify('########'),
            'email' => fake()->unique()->safeEmail(),
            'address' => fake()->address(),
            'notes' => null,
            'is_active' => true,
        ];
    }

    public function forShop(Shop $shop): static
    {
        return $this->state(fn (): array => [
            'shop_id' => $shop->id,
        ]);
    }
}
