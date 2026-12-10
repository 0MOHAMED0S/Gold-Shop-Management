<?php

namespace Tests\Feature;

use App\Enums\RoleName;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\BranchUser;
use App\Models\Shop;
use App\Models\User;
use App\Services\Auth\OtpChannelContract;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Tests\TestCase;

class AuthenticationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
    }

    public function test_branched_and_branchless_employees_and_super_admin_can_login_and_fetch_profile(): void
    {
        $admin = User::factory()->platformAdmin()->create([
            'email' => 'admin@test.local',
            'password' => Hash::make('SecretPass1!'),
        ]);
        $admin->assignRole(RoleName::SUPER_ADMIN->value);

        $shopA = Shop::factory()->branched()->create(['code' => 'SHP-A']);
        $branch1 = Branch::factory()->main()->create(['shop_id' => $shopA->id, 'code' => 'BR-1']);
        $cashierA = User::factory()->forShop($shopA)->create([
            'email' => 'cashier.a@test.local',
            'password' => Hash::make('SecretPass1!'),
        ]);
        $cashierA->assignRole(RoleName::CASHIER->value);
        BranchUser::query()->create([
            'shop_id' => $shopA->id,
            'branch_id' => $branch1->id,
            'user_id' => $cashierA->id,
            'is_default' => true,
            'is_active' => true,
        ]);

        $shopB = Shop::factory()->branchless()->create(['code' => 'SHP-B']);
        $cashierB = User::factory()->forShop($shopB)->create([
            'email' => 'cashier.b@test.local',
            'password' => Hash::make('SecretPass1!'),
        ]);
        $cashierB->assignRole(RoleName::CASHIER->value);

        // Super Admin login
        $adminLogin = $this->postJson('/api/auth/login', [
            'email' => 'admin@test.local',
            'password' => 'SecretPass1!',
        ]);
        $adminLogin->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.operating_context', null)
            ->assertJsonPath('data.user.is_platform_admin', true);

        // Branched Shop A Cashier login
        $loginA = $this->postJson('/api/auth/login', [
            'email' => 'cashier.a@test.local',
            'password' => 'SecretPass1!',
        ]);
        $loginA->assertOk()
            ->assertJsonPath('data.operating_context.shop_id', $shopA->id)
            ->assertJsonPath('data.operating_context.branch_id', $branch1->id)
            ->assertJsonPath('data.operating_context.scope', 'branch');

        $tokenA = $loginA->json('data.token');
        $loginA->assertJsonCount(1, 'data.user.branches')
            ->assertJsonPath('data.user.branches.0.id', $branch1->id);

        $this->withToken($tokenA)
            ->getJson('/api/auth/me')
            ->assertOk()
            ->assertJsonPath('data.operating_context.branch_id', $branch1->id)
            ->assertJsonCount(1, 'data.user.branches')
            ->assertJsonPath('data.user.branches.0.id', $branch1->id);

        // Branchless Shop B Cashier login
        $loginB = $this->postJson('/api/auth/login', [
            'email' => 'cashier.b@test.local',
            'password' => 'SecretPass1!',
        ]);
        $loginB->assertOk()
            ->assertJsonPath('data.operating_context.shop_id', $shopB->id)
            ->assertJsonPath('data.operating_context.branch_id', null)
            ->assertJsonPath('data.operating_context.scope', 'shop');

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'auth.login',
            'actor_user_id' => $cashierA->id,
            'shop_id' => $shopA->id,
        ]);
    }

    public function test_logout_revokes_current_sanctum_token(): void
    {
        $shop = Shop::factory()->branchless()->create();
        $user = User::factory()->forShop($shop)->create([
            'email' => 'user@test.local',
            'password' => Hash::make('SecretPass1!'),
        ]);
        $user->assignRole(RoleName::CASHIER->value);

        $token = $user->createToken('test-device')->plainTextToken;

        $this->withToken($token)->postJson('/api/auth/logout')->assertOk();

        // Clear cached auth guard between requests in same test lifecycle
        app('auth')->forgetGuards();

        $this->withToken($token)->getJson('/api/auth/me')->assertUnauthorized();
    }

    public function test_invalid_credentials_and_inactive_user_or_shop_are_rejected(): void
    {
        $activeShop = Shop::factory()->branchless()->create();
        $inactiveUser = User::factory()->forShop($activeShop)->inactive()->create([
            'email' => 'inactive@test.local',
            'password' => Hash::make('SecretPass1!'),
        ]);

        $suspendedShop = Shop::factory()->branchless()->suspended()->create();
        User::factory()->forShop($suspendedShop)->create([
            'email' => 'suspended@test.local',
            'password' => Hash::make('SecretPass1!'),
        ]);

        $this->postJson('/api/auth/login', [
            'email' => $inactiveUser->email,
            'password' => 'WrongPassword',
        ])->assertUnauthorized();

        $this->postJson('/api/auth/login', [
            'email' => $inactiveUser->email,
            'password' => 'SecretPass1!',
        ])->assertForbidden()->assertJsonPath('error_code', 'ACCOUNT_INACTIVE');

        $this->postJson('/api/auth/login', [
            'email' => 'suspended@test.local',
            'password' => 'SecretPass1!',
        ])->assertForbidden()->assertJsonPath('error_code', 'ACCOUNT_INACTIVE');
    }

    public function test_password_reset_updates_password_and_revokes_existing_tokens(): void
    {
        $shop = Shop::factory()->branchless()->create();
        $user = User::factory()->forShop($shop)->create([
            'email' => 'reset@test.local',
            'password' => Hash::make('OldPassword1!'),
        ]);
        $user->assignRole(RoleName::OWNER->value);

        $oldToken = $user->createToken('old-session')->plainTextToken;

        $this->postJson('/api/auth/forgot-password', [
            'email' => 'reset@test.local',
        ])->assertOk();

        $resetToken = Password::broker()->createToken($user);

        $this->postJson('/api/auth/reset-password', [
            'token' => $resetToken,
            'email' => 'reset@test.local',
            'password' => 'NewPassword123!',
            'password_confirmation' => 'NewPassword123!',
        ])->assertOk();

        app('auth')->forgetGuards();

        $this->withToken($oldToken)->getJson('/api/auth/me')->assertUnauthorized();

        $this->postJson('/api/auth/login', [
            'email' => 'reset@test.local',
            'password' => 'NewPassword123!',
        ])->assertOk();

        $this->assertTrue(AuditLog::query()->where('action', 'auth.password_reset_completed')->where('actor_user_id', $user->id)->exists());
    }

    public function test_login_endpoint_is_rate_limited(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->postJson('/api/auth/login', [
                'email' => 'bruteforce@test.local',
                'password' => 'wrong',
            ])->assertUnauthorized();
        }

        $this->postJson('/api/auth/login', [
            'email' => 'bruteforce@test.local',
            'password' => 'wrong',
        ])->assertStatus(429)->assertJsonPath('error_code', 'RATE_LIMITED');
    }

    public function test_otp_extension_contract_and_columns_exist_without_fake_otp_implementation(): void
    {
        $this->assertTrue(interface_exists(OtpChannelContract::class));

        $shop = Shop::factory()->branchless()->create();
        $user = User::factory()->forShop($shop)->create();

        $this->assertFalse($user->otp_enabled);
        $this->assertNull($user->otp_channel);
        $this->assertNull($user->otp_verified_at);
    }

    public function test_deactivated_super_admin_is_blocked_on_all_authenticated_endpoints(): void
    {
        $admin = User::factory()->platformAdmin()->create([
            'email' => 'super.deactivate@test.local',
            'password' => Hash::make('SecretPass1!'),
        ]);
        $admin->assignRole(RoleName::SUPER_ADMIN->value);

        $token = $admin->createToken('admin-device')->plainTextToken;

        $this->withToken($token)->getJson('/api/auth/me')->assertOk();

        $admin->update(['is_active' => false]);
        app('auth')->forgetGuards();

        $this->withToken($token)->getJson('/api/auth/me')
            ->assertForbidden()
            ->assertJsonPath('error_code', 'ACCOUNT_INACTIVE');

        $this->withToken($token)->getJson('/api/v1/admin/shops')
            ->assertForbidden()
            ->assertJsonPath('error_code', 'ACCOUNT_INACTIVE');

        $this->withToken($token)->postJson('/api/auth/logout')
            ->assertForbidden()
            ->assertJsonPath('error_code', 'ACCOUNT_INACTIVE');
    }

    public function test_expired_sanctum_token_is_rejected(): void
    {
        $this->assertNotNull(config('sanctum.expiration'));
        $expirationMinutes = (int) config('sanctum.expiration');

        $shop = Shop::factory()->branchless()->create();
        $user = User::factory()->forShop($shop)->create();
        $user->assignRole(RoleName::CASHIER->value);

        $newToken = $user->createToken('expiring-device');
        $newToken->accessToken->forceFill([
            'created_at' => now()->subMinutes($expirationMinutes + 5),
        ])->save();

        $this->withToken($newToken->plainTextToken)
            ->getJson('/api/auth/me')
            ->assertUnauthorized();
    }
}
