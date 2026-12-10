<?php

namespace App\Jobs\Concerns;

use App\Enums\OperatingScope;
use App\Exceptions\TenantContextException;
use App\Models\Branch;
use App\Models\Shop;
use App\Support\Tenancy\OperatingContext;

trait InteractsWithTenantContext
{
    public int $tenantShopId;

    public ?int $tenantBranchId = null;

    protected function initializeTenantContext(int $shopId, ?int $branchId = null): void
    {
        $this->tenantShopId = $shopId;
        $this->tenantBranchId = $branchId;
    }

    protected function resolveValidatedTenantContext(): OperatingContext
    {
        $shop = Shop::query()->with('settings')->find($this->tenantShopId);

        if (! $shop || ! $shop->isOperational()) {
            throw TenantContextException::inactiveShop();
        }

        if (! $shop->has_branches) {
            if ($this->tenantBranchId !== null) {
                throw TenantContextException::branchNotAllowedForBranchlessShop();
            }

            return new OperatingContext(
                shopId: (int) $shop->id,
                shop: $shop,
                hasBranches: false,
                scope: OperatingScope::SHOP,
                branchId: null,
                branch: null,
            );
        }

        if ($this->tenantBranchId === null) {
            return new OperatingContext(
                shopId: (int) $shop->id,
                shop: $shop,
                hasBranches: true,
                scope: OperatingScope::SHOP,
                branchId: null,
                branch: null,
            );
        }

        $branch = Branch::query()
            ->where('id', $this->tenantBranchId)
            ->where('shop_id', $shop->id)
            ->where('is_active', true)
            ->first();

        if (! $branch) {
            throw TenantContextException::unauthorizedBranch();
        }

        return new OperatingContext(
            shopId: (int) $shop->id,
            shop: $shop,
            hasBranches: true,
            scope: OperatingScope::BRANCH,
            branchId: (int) $branch->id,
            branch: $branch,
        );
    }
}
