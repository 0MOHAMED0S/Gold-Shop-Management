<?php

namespace Database\Factories;

use App\Models\Shop;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    protected static ?string $password;

    public function definition(): array
    {
        return [
            'uuid' => (string) Str::uuid(),
            'shop_id' => Shop::factory(),
            'employee_code' => 'EMP-'.strtoupper(Str::random(6)),
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'phone' => fake()->phoneNumber(),
            'email_verified_at' => now(),
            'password' => static::$password ??= Hash::make('Password123!'),
            'is_platform_admin' => false,
            'is_active' => true,
            'all_branches_access' => false,
            'otp_enabled' => false,
            'otp_channel' => null,
            'otp_verified_at' => null,
            'remember_token' => Str::random(10),
        ];
    }

    public function platformAdmin(): static
    {
        return $this->state(fn (): array => [
            'shop_id' => null,
            'employee_code' => null,
            'is_platform_admin' => true,
            'all_branches_access' => false,
        ]);
    }

    public function forShop(Shop $shop): static
    {
        return $this->state(fn (): array => [
            'shop_id' => $shop->id,
            'is_platform_admin' => false,
        ]);
    }

    public function allBranches(): static
    {
        return $this->state(fn (): array => ['all_branches_access' => true]);
    }

    public function inactive(): static
    {
        return $this->state(fn (): array => ['is_active' => false]);
    }

    public function unverified(): static
    {
        return $this->state(fn (): array => ['email_verified_at' => null]);
    }
}
