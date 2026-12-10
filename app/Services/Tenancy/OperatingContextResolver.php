<?php

namespace App\Services\Tenancy;

use App\Enums\OperatingScope;
use App\Exceptions\InactiveAccountException;
use App\Exceptions\TenantContextException;
use App\Models\Branch;
use App\Models\User;
use App\Support\Tenancy\OperatingContext;
use Illuminate\Http\Request;

class OperatingContextResolver
{
    public function resolveForRequest(User $user, Request $request): OperatingContext
    {
        $rawBranchHeader = $request->header('X-Branch-Id');
        $requestedBranchId = null;

        if ($rawBranchHeader !== null && $rawBranchHeader !== '') {
            if (! ctype_digit((string) $rawBranchHeader)) {
                throw TenantContextException::unauthorizedBranch();
            }
            $requestedBranchId = (int) $rawBranchHeader;
        }

        return $this->resolve($user, $requestedBranchId);
    }

    public function resolve(User $user, ?int $requestedBranchId = null): OperatingContext
    {
        if (! $user->isTenantUser()) {
            throw TenantContextException::missingTenantEmployee();
        }

        if (! $user->is_active) {
            throw new InactiveAccountException('Your user account has been deactivated.');
        }

        $shop = $user->shop()->with('settings')->first();

        if (! $shop || ! $shop->isOperational()) {
            throw TenantContextException::inactiveShop();
        }

        if (! $shop->has_branches) {
            if ($requestedBranchId !== null) {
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

        if ($requestedBranchId !== null) {
            $branch = $this->resolveAuthorizedBranch($user, (int) $shop->id, $requestedBranchId);

            return new OperatingContext(
                shopId: (int) $shop->id,
                shop: $shop,
                hasBranches: true,
                scope: OperatingScope::BRANCH,
                branchId: (int) $branch->id,
                branch: $branch,
            );
        }

        $defaultBranch = $this->resolveDefaultOrSoleBranch($user, (int) $shop->id);

        if ($defaultBranch !== null) {
            return new OperatingContext(
                shopId: (int) $shop->id,
                shop: $shop,
                hasBranches: true,
                scope: OperatingScope::BRANCH,
                branchId: (int) $defaultBranch->id,
                branch: $defaultBranch,
            );
        }

        return new OperatingContext(
            shopId: (int) $shop->id,
            shop: $shop,
            hasBranches: true,
            scope: OperatingScope::SHOP,
            branchId: null,
            branch: null,
        );
    }

    private function resolveAuthorizedBranch(User $user, int $shopId, int $branchId): Branch
    {
        $branch = Branch::query()
            ->where('id', $branchId)
            ->where('shop_id', $shopId)
            ->where('is_active', true)
            ->first();

        if (! $branch || ! $user->hasBranchAccess($branchId)) {
            throw TenantContextException::unauthorizedBranch();
        }

        return $branch;
    }

    private function resolveDefaultOrSoleBranch(User $user, int $shopId): ?Branch
    {
        $defaultBranch = $user->activeBranches()
            ->wherePivot('shop_id', $shopId)
            ->wherePivot('is_default', true)
            ->first();

        if ($defaultBranch !== null) {
            return $defaultBranch;
        }

        if (! $user->hasAllBranchesAccess()) {
            $assigned = $user->activeBranches()
                ->wherePivot('shop_id', $shopId)
                ->limit(2)
                ->get();

            if ($assigned->count() === 1) {
                return $assigned->first();
            }
        }

        return null;
    }
}
