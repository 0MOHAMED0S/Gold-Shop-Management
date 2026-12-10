<?php

namespace App\Http\Controllers\Concerns;

use App\Models\User;
use App\Support\Tenancy\OperatingContext;
use Illuminate\Database\Eloquent\Builder;

trait ScopesInventoryQueries
{
    /**
     * Scope queries with a single `branch_id` column by active user authorization or X-Branch-Id header.
     */
    protected function applyDirectBranchScope(Builder $query, OperatingContext $context, User $user): void
    {
        if (! $context->hasBranches) {
            return;
        }

        if (! $user->hasAllBranchesAccess()) {
            $authorizedBranchIds = $this->authorizedBranchIds($user, $context->shopId);
            $query->whereIn('branch_id', $authorizedBranchIds);

            return;
        }

        if ($context->isBranchScoped()) {
            $query->where('branch_id', $context->branchId);
        }
    }

    /**
     * Scope queries whose rows connect two branch columns (e.g. from_branch_id / to_branch_id).
     */
    protected function applyBranchPairScope(
        Builder $query,
        OperatingContext $context,
        User $user,
        string $fromColumn,
        string $toColumn,
    ): void {
        if (! $context->hasBranches) {
            return;
        }

        if (! $user->hasAllBranchesAccess()) {
            $authorizedBranchIds = $this->authorizedBranchIds($user, $context->shopId);
            $query->where(function (Builder $builder) use ($fromColumn, $toColumn, $authorizedBranchIds): void {
                $builder->whereIn($fromColumn, $authorizedBranchIds)
                    ->orWhereIn($toColumn, $authorizedBranchIds);
            });

            return;
        }

        if ($context->isBranchScoped()) {
            $branchId = $context->branchId;
            $query->where(function (Builder $builder) use ($fromColumn, $toColumn, $branchId): void {
                $builder->where($fromColumn, $branchId)
                    ->orWhere($toColumn, $branchId);
            });
        }
    }

    /**
     * @return array<int, int>
     */
    protected function authorizedBranchIds(User $user, int $shopId): array
    {
        return $user->activeBranches()
            ->wherePivot('shop_id', $shopId)
            ->pluck('branches.id')
            ->map(static fn ($id): int => (int) $id)
            ->all();
    }
}
