<?php

namespace App\Services\Shop;

use App\Enums\PermissionName;
use App\Enums\RoleName;
use App\Enums\ShopStatus;
use App\Enums\WastageLimitMode;
use App\Exceptions\ActiveBranchesExistException;
use App\Exceptions\BranchesNotEnabledForShopException;
use App\Exceptions\CrossTenantAccessException;
use App\Exceptions\InvalidDomainOperationException;
use App\Models\Branch;
use App\Models\Shop;
use App\Models\ShopSetting;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;

class ShopService
{
    private const SHOP_AUDIT_FIELDS = [
        'name',
        'has_branches',
        'status',
        'currency_code',
        'timezone',
    ];

    private const SETTINGS_FIELDS = [
        'default_karat',
        'allowed_wastage_mg',
        'wastage_limit_mode',
        'require_owner_approval_above_wastage',
        'allow_sale_on_closed_day',
        'auto_open_next_period_on_close',
        'receipt_delivery_enabled',
        'extra_settings',
    ];

    public function __construct(
        private readonly AuditLogger $auditLogger,
    ) {}

    public function createShop(array $data, ?User $actor = null): Shop
    {
        $hasBranches = (bool) ($data['has_branches'] ?? false);

        if (! $hasBranches && ! empty($data['initial_branch'])) {
            throw new BranchesNotEnabledForShopException;
        }

        return DB::transaction(function () use ($data, $actor, $hasBranches): Shop {
            $shop = Shop::query()->create([
                'code' => strtoupper(trim($data['code'])),
                'name' => trim($data['name']),
                'slug' => $data['slug'] ?? Str::slug($data['name']).'-'.Str::lower(Str::random(5)),
                'has_branches' => $hasBranches,
                'status' => $data['status'] ?? ShopStatus::ACTIVE,
                'currency_code' => strtoupper($data['currency_code'] ?? 'EGP'),
                'timezone' => $data['timezone'] ?? 'Africa/Cairo',
            ]);

            $settingsInput = $data['settings'] ?? [];
            $settings = $shop->settings()->create([
                'default_karat' => $settingsInput['default_karat'] ?? 21,
                'allowed_wastage_mg' => $settingsInput['allowed_wastage_mg'] ?? 200,
                'wastage_limit_mode' => $settingsInput['wastage_limit_mode'] ?? WastageLimitMode::FIXED_MG,
                'require_owner_approval_above_wastage' => $settingsInput['require_owner_approval_above_wastage'] ?? true,
                'allow_sale_on_closed_day' => $settingsInput['allow_sale_on_closed_day'] ?? false,
                'auto_open_next_period_on_close' => $settingsInput['auto_open_next_period_on_close'] ?? false,
                'receipt_delivery_enabled' => $settingsInput['receipt_delivery_enabled'] ?? true,
                'extra_settings' => $settingsInput['extra_settings'] ?? null,
            ]);

            if (! empty($data['owner'])) {
                $ownerData = $data['owner'];
                $owner = User::query()->create([
                    'shop_id' => $shop->id,
                    'employee_code' => strtoupper(trim((string) ($ownerData['employee_code'] ?? 'OWN-001'))),
                    'name' => trim($ownerData['name']),
                    'email' => strtolower(trim($ownerData['email'])),
                    'phone' => $ownerData['phone'] ?? null,
                    'password' => $ownerData['password'],
                    'is_platform_admin' => false,
                    'is_active' => true,
                    'all_branches_access' => $hasBranches,
                    'email_verified_at' => now(),
                ]);

                $owner->assignRole(RoleName::OWNER->value);
                if ($hasBranches) {
                    $owner->givePermissionTo(PermissionName::BRANCHES_ACCESS_ALL->value);
                }
                $shop->update(['owner_user_id' => $owner->id]);
            }

            $createdBranch = null;
            if ($hasBranches && ! empty($data['initial_branch'])) {
                $branchData = $data['initial_branch'];
                $createdBranch = Branch::query()->create([
                    'shop_id' => $shop->id,
                    'code' => strtoupper(trim($branchData['code'])),
                    'name' => trim($branchData['name']),
                    'phone' => $branchData['phone'] ?? null,
                    'address' => $branchData['address'] ?? null,
                    'is_main' => (bool) ($branchData['is_main'] ?? true),
                    'is_active' => true,
                ]);
            }

            $newValues = array_merge(
                $this->normalizeShopAttributes($shop),
                [
                    'code' => $shop->code,
                    'owner_user_id' => $shop->owner_user_id,
                    'settings' => $this->normalizeSettingsAttributes($settings),
                ]
            );

            if ($createdBranch !== null) {
                $newValues['initial_branch'] = $createdBranch->only(['id', 'code', 'name', 'is_main']);
            }

            $this->auditLogger->log(
                action: 'shop.created',
                auditable: $shop,
                shopId: $shop->id,
                actor: $actor,
                newValues: $newValues,
            );

            return $shop->fresh(['settings', 'owner', 'branches']);
        }, 3);
    }

    public function updateShop(Shop $shop, array $data, ?User $actor = null): Shop
    {
        return DB::transaction(function () use ($shop, $data, $actor): Shop {
            /** @var Shop $lockedShop */
            $lockedShop = Shop::query()->lockForUpdate()->findOrFail($shop->id);
            $oldValues = $this->normalizeShopAttributes($lockedShop);

            if (array_key_exists('has_branches', $data)) {
                $targetHasBranches = (bool) $data['has_branches'];
                if ($lockedShop->has_branches && ! $targetHasBranches && $lockedShop->branches()->exists()) {
                    throw new ActiveBranchesExistException;
                }
            }

            $updatable = array_intersect_key($data, array_flip(self::SHOP_AUDIT_FIELDS));

            if (isset($updatable['currency_code'])) {
                $updatable['currency_code'] = strtoupper($updatable['currency_code']);
            }

            if ($updatable !== []) {
                $lockedShop->update($updatable);
            }

            if (! $lockedShop->isOperational()) {
                $userIds = User::query()->where('shop_id', $lockedShop->id)->pluck('id');
                if ($userIds->isNotEmpty()) {
                    PersonalAccessToken::query()
                        ->where('tokenable_type', User::class)
                        ->whereIn('tokenable_id', $userIds)
                        ->delete();
                }
            }

            $newValues = $this->normalizeShopAttributes($lockedShop->fresh());

            if (! empty($data['settings'])) {
                /** @var ShopSetting|null $lockedSettings */
                $lockedSettings = ShopSetting::query()
                    ->where('shop_id', $lockedShop->id)
                    ->lockForUpdate()
                    ->first();

                $oldValues['settings'] = $lockedSettings
                    ? $this->normalizeSettingsAttributes($lockedSettings)
                    : null;

                $updatedSettings = $lockedShop->settings()->updateOrCreate(
                    ['shop_id' => $lockedShop->id],
                    array_intersect_key($data['settings'], array_flip(self::SETTINGS_FIELDS))
                );

                $newValues['settings'] = $this->normalizeSettingsAttributes($updatedSettings->fresh());
            }

            $this->auditLogger->log(
                action: 'shop.updated',
                auditable: $lockedShop,
                shopId: $lockedShop->id,
                actor: $actor,
                oldValues: $oldValues,
                newValues: $newValues,
            );

            return $lockedShop->fresh(['settings', 'owner']);
        }, 3);
    }

    public function transferOwnership(Shop $shop, int $newOwnerUserId, ?User $actor = null): Shop
    {
        return DB::transaction(function () use ($shop, $newOwnerUserId, $actor): Shop {
            /** @var Shop $lockedShop */
            $lockedShop = Shop::query()->lockForUpdate()->findOrFail($shop->id);

            /** @var User|null $newOwner */
            $newOwner = User::query()->lockForUpdate()->find($newOwnerUserId);

            if (! $newOwner || ! $newOwner->isTenantUser() || (int) $newOwner->shop_id !== (int) $lockedShop->id) {
                throw new CrossTenantAccessException('Target user is not a valid employee of this shop.');
            }

            if (! $newOwner->is_active) {
                throw InvalidDomainOperationException::inactiveTargetUser('Cannot transfer shop ownership to an inactive user.');
            }

            $previousOwnerId = $lockedShop->owner_user_id;

            $lockedShop->update(['owner_user_id' => $newOwner->id]);

            if ($lockedShop->has_branches && ! $newOwner->all_branches_access) {
                $newOwner->update(['all_branches_access' => true]);
            }

            if (! $newOwner->hasRole(RoleName::OWNER->value)) {
                $newOwner->assignRole(RoleName::OWNER->value);
            }

            if ($lockedShop->has_branches && ! $newOwner->hasPermissionTo(PermissionName::BRANCHES_ACCESS_ALL->value)) {
                $newOwner->givePermissionTo(PermissionName::BRANCHES_ACCESS_ALL->value);
            }

            $this->auditLogger->log(
                action: 'shop.ownership_transferred',
                auditable: $lockedShop,
                shopId: $lockedShop->id,
                actor: $actor,
                oldValues: ['owner_user_id' => $previousOwnerId],
                newValues: ['owner_user_id' => $newOwner->id],
            );

            return $lockedShop->fresh(['settings', 'owner']);
        }, 3);
    }

    /**
     * @return array<string, mixed>
     */
    private function normalizeShopAttributes(Shop $shop): array
    {
        return [
            'name' => $shop->name,
            'has_branches' => (bool) $shop->has_branches,
            'status' => $shop->status instanceof ShopStatus ? $shop->status->value : $shop->status,
            'currency_code' => $shop->currency_code,
            'timezone' => $shop->timezone,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function normalizeSettingsAttributes(ShopSetting $settings): array
    {
        return [
            'default_karat' => (int) $settings->default_karat,
            'allowed_wastage_mg' => (int) $settings->allowed_wastage_mg,
            'wastage_limit_mode' => $settings->wastage_limit_mode instanceof WastageLimitMode
                ? $settings->wastage_limit_mode->value
                : $settings->wastage_limit_mode,
            'require_owner_approval_above_wastage' => (bool) $settings->require_owner_approval_above_wastage,
            'allow_sale_on_closed_day' => (bool) $settings->allow_sale_on_closed_day,
            'auto_open_next_period_on_close' => (bool) $settings->auto_open_next_period_on_close,
            'receipt_delivery_enabled' => (bool) $settings->receipt_delivery_enabled,
            'extra_settings' => $settings->extra_settings,
        ];
    }
}
