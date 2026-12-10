<?php

namespace App\Support\Tenancy;

use App\Enums\OperatingScope;
use App\Models\Branch;
use App\Models\Shop;
use LogicException;

final readonly class OperatingContext
{
    public function __construct(
        public int $shopId,
        public Shop $shop,
        public bool $hasBranches,
        public OperatingScope $scope,
        public ?int $branchId = null,
        public ?Branch $branch = null,
    ) {
        if ($this->shopId !== (int) $this->shop->getKey()) {
            throw new LogicException('OperatingContext shopId does not match Shop model.');
        }

        if ($this->branch !== null && (int) $this->branch->shop_id !== $this->shopId) {
            throw new LogicException('OperatingContext branch belongs to another shop.');
        }

        if ($this->branchId !== null && $this->branch === null) {
            throw new LogicException('OperatingContext branch model must be provided when branchId is set.');
        }

        if (! $this->hasBranches && $this->branchId !== null) {
            throw new LogicException('Branchless shop cannot carry a branchId in OperatingContext.');
        }
    }

    public function isBranchScoped(): bool
    {
        return $this->scope === OperatingScope::BRANCH && $this->branchId !== null;
    }

    public function isShopScoped(): bool
    {
        return $this->scope === OperatingScope::SHOP && $this->branchId === null;
    }

    /**
     * Normalized location key matching DB generated column `COALESCE(branch_id, 0)`.
     */
    public function branchScopeKey(): int
    {
        return $this->branchId ?? 0;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'shop_id' => $this->shopId,
            'shop_code' => $this->shop->code,
            'has_branches' => $this->hasBranches,
            'scope' => $this->scope->value,
            'branch_id' => $this->branchId,
            'branch_code' => $this->branch?->code,
        ];
    }
}
