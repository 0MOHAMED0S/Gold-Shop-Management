<?php

namespace App\Services\Auth;

use App\Exceptions\InactiveAccountException;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Tenancy\OperatingContextResolver;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;

class AuthService
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
        private readonly OperatingContextResolver $contextResolver,
    ) {}

    /**
     * @return array{user: User, token: string, operating_context: array<string, mixed>|null}
     *
     * @throws AuthenticationException
     */
    public function login(string $email, string $password, string $deviceName = 'api-token'): array
    {
        /** @var User|null $user */
        $user = User::query()
            ->with([
                'shop.settings',
                'roles',
                'permissions',
                'branches' => static function ($query): void {
                    $query->wherePivot('is_active', true)->where('branches.is_active', true);
                },
            ])
            ->where('email', $email)
            ->first();

        if (! $user || ! Hash::check($password, $user->password)) {
            throw new AuthenticationException('Invalid email or password.');
        }

        if (! $user->is_active) {
            throw new InactiveAccountException('Your user account is inactive.');
        }

        $operatingContext = null;

        if ($user->isTenantUser()) {
            $shop = $user->shop;
            if (! $shop || ! $shop->isOperational()) {
                throw new InactiveAccountException('Your shop is currently suspended or archived.');
            }
            $operatingContext = $this->contextResolver->resolve($user)->toArray();
        }

        $plainTextToken = DB::transaction(function () use ($user, $deviceName): string {
            $token = $user->createToken($deviceName)->plainTextToken;

            $this->auditLogger->log(
                action: 'auth.login',
                auditable: $user,
                shopId: $user->shop_id,
                actor: $user,
                metadata: ['device_name' => $deviceName],
            );

            return $token;
        });

        return [
            'user' => $user,
            'token' => $plainTextToken,
            'operating_context' => $operatingContext,
        ];
    }

    public function logout(User $user): void
    {
        DB::transaction(function () use ($user): void {
            $token = $user->currentAccessToken();
            if ($token !== null) {
                $token->delete();
            }

            $this->auditLogger->log(
                action: 'auth.logout',
                auditable: $user,
                shopId: $user->shop_id,
                actor: $user,
            );
        });
    }

    public function sendPasswordResetLink(string $email): string
    {
        $status = Password::broker()->sendResetLink(['email' => $email]);

        $user = User::query()->where('email', $email)->first();

        $this->auditLogger->log(
            action: 'auth.password_reset_requested',
            auditable: $user,
            shopId: $user?->shop_id,
            actor: $user,
            metadata: ['status' => $status],
        );

        return $status;
    }

    /**
     * @param  array{token: string, email: string, password: string, password_confirmation: string}  $credentials
     */
    public function resetPassword(array $credentials): string
    {
        return Password::broker()->reset(
            $credentials,
            function (User $user, string $password): void {
                DB::transaction(function () use ($user, $password): void {
                    $user->forceFill([
                        'password' => $password,
                        'remember_token' => Str::random(60),
                    ])->save();

                    // Revoke all Sanctum tokens after password reset.
                    $user->tokens()->delete();

                    $this->auditLogger->log(
                        action: 'auth.password_reset_completed',
                        auditable: $user,
                        shopId: $user->shop_id,
                        actor: $user,
                    );
                });
            }
        );
    }
}
