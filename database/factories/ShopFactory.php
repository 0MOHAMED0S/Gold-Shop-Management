<?php

namespace Database\Factories;

use App\Enums\ShopStatus;
use App\Models\Shop;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Shop>
 */
class ShopFactory extends Factory
{
    public function definition(): array
    {
        $name = fake()->company().' Gold';

        return [
            'uuid' => (string) Str::uuid(),
            'code' => 'SHP-'.strtoupper(Str::random(6)),
            'name' => $name,
            'slug' => Str::slug($name).'-'.Str::lower(Str::random(5)),
            'has_branches' => false,
            'status' => ShopStatus::ACTIVE,
            'currency_code' => 'EGP',
            'timezone' => 'Africa/Cairo',
            'owner_user_id' => null,
        ];
    }

    public function branched(): static
    {
        return $this->state(fn (): array => ['has_branches' => true]);
    }

    public function branchless(): static
    {
        return $this->state(fn (): array => ['has_branches' => false]);
    }

    public function suspended(): static
    {
        return $this->state(fn (): array => ['status' => ShopStatus::SUSPENDED]);
    }
}
