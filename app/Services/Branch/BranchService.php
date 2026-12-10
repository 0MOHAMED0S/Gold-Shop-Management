<?php

namespace App\Services\Branch;

use App\Exceptions\BranchesNotEnabledForShopException;
use App\Models\Branch;
use App\Models\Shop;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use Illuminate\Support\Facades\DB;

class BranchService
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
    ) {}

    public function createBranch(Shop $shop, array $data, ?User $actor = null): Branch
    {
        return DB::transaction(function () use ($shop, $data, $actor): Branch {
            /** @var Shop $lockedShop */
            $lockedShop = Shop::query()->lockForUpdate()->findOrFail($shop->id);

            if (! $lockedShop->has_branches) {
                throw new BranchesNotEnabledForShopException;
            }

            $isMain = (bool) ($data['is_main'] ?? false);
            if ($isMain) {
                Branch::query()
                    ->where('shop_id', $lockedShop->id)
                    ->where('is_main', true)
                    ->update(['is_main' => false]);
            }

            $branch = Branch::query()->create([
                'shop_id' => $lockedShop->id,
                'code' => strtoupper(trim($data['code'])),
                'name' => trim($data['name']),
                'phone' => $data['phone'] ?? null,
                'address' => $data['address'] ?? null,
                'is_main' => $isMain,
                'is_active' => (bool) ($data['is_active'] ?? true),
            ]);

            $this->auditLogger->log(
                action: 'branch.created',
                auditable: $branch,
                shopId: $lockedShop->id,
                branchId: $branch->id,
                actor: $actor,
                newValues: $branch->only(['code', 'name', 'is_main', 'is_active']),
            );

            return $branch;
        }, 3);
    }

    public function updateBranch(Branch $branch, array $data, ?User $actor = null): Branch
    {
        return DB::transaction(function () use ($branch, $data, $actor): Branch {
            // Lock parent shop before branch to serialize concurrent is_main toggles and prevent deadlocks.
            Shop::query()->lockForUpdate()->findOrFail($branch->shop_id);

            /** @var Branch $lockedBranch */
            $lockedBranch = Branch::query()->lockForUpdate()->findOrFail($branch->id);
            $oldValues = $lockedBranch->only(['code', 'name', 'phone', 'address', 'is_main', 'is_active']);

            if (! empty($data['is_main'])) {
                Branch::query()
                    ->where('shop_id', $lockedBranch->shop_id)
                    ->where('id', '!=', $lockedBranch->id)
                    ->where('is_main', true)
                    ->update(['is_main' => false]);
            }

            $updatable = array_intersect_key($data, array_flip([
                'code',
                'name',
                'phone',
                'address',
                'is_main',
                'is_active',
            ]));

            if (isset($updatable['code'])) {
                $updatable['code'] = strtoupper(trim($updatable['code']));
            }

            if (isset($updatable['name'])) {
                $updatable['name'] = trim($updatable['name']);
            }

            $lockedBranch->update($updatable);

            $this->auditLogger->log(
                action: 'branch.updated',
                auditable: $lockedBranch,
                shopId: $lockedBranch->shop_id,
                branchId: $lockedBranch->id,
                actor: $actor,
                oldValues: $oldValues,
                newValues: $lockedBranch->only(['code', 'name', 'phone', 'address', 'is_main', 'is_active']),
            );

            return $lockedBranch->fresh();
        }, 3);
    }
}
