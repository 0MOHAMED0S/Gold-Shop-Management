<?php

namespace Database\Factories;

use App\Models\Branch;
use App\Models\Shop;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Branch>
 */
class BranchFactory extends Factory
{
    public function definition(): array
    {
        return [
            'uuid' => (string) Str::uuid(),
            'shop_id' => Shop::factory()->branched(),
            'code' => 'BR-'.strtoupper(Str::random(5)),
            'name' => fake()->city().' Branch',
            'phone' => fake()->phoneNumber(),
            'address' => fake()->address(),
            'is_main' => false,
            'is_active' => true,
        ];
    }

    public function main(): static
    {
        return $this->state(fn (): array => ['is_main' => true]);
    }

    public function inactive(): static
    {
        return $this->state(fn (): array => ['is_active' => false]);
    }
}
