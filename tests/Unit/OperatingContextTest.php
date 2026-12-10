<?php

namespace Tests\Unit;

use App\Enums\OperatingScope;
use App\Models\Branch;
use App\Models\Shop;
use App\Support\Tenancy\OperatingContext;
use LogicException;
use PHPUnit\Framework\TestCase;

class OperatingContextTest extends TestCase
{
    public function test_branchless_context_has_zero_scope_key_and_null_branch(): void
    {
        $shop = new Shop(['code' => 'SHOP-B', 'has_branches' => false]);
        $shop->id = 2;

        $context = new OperatingContext(
            shopId: 2,
            shop: $shop,
            hasBranches: false,
            scope: OperatingScope::SHOP,
        );

        $this->assertTrue($context->isShopScoped());
        $this->assertFalse($context->isBranchScoped());
        $this->assertSame(0, $context->branchScopeKey());
    }

    public function test_branchless_shop_cannot_carry_branch_id(): void
    {
        $shop = new Shop(['code' => 'SHOP-B', 'has_branches' => false]);
        $shop->id = 2;

        $branch = new Branch(['shop_id' => 2, 'code' => 'BR-1']);
        $branch->id = 10;

        $this->expectException(LogicException::class);
        new OperatingContext(
            shopId: 2,
            shop: $shop,
            hasBranches: false,
            scope: OperatingScope::BRANCH,
            branchId: 10,
            branch: $branch,
        );
    }

    public function test_foreign_branch_cannot_be_bound_to_operating_context(): void
    {
        $shop = new Shop(['code' => 'SHOP-A', 'has_branches' => true]);
        $shop->id = 1;

        $foreignBranch = new Branch(['shop_id' => 99, 'code' => 'BR-X']);
        $foreignBranch->id = 5;

        $this->expectException(LogicException::class);
        new OperatingContext(
            shopId: 1,
            shop: $shop,
            hasBranches: true,
            scope: OperatingScope::BRANCH,
            branchId: 5,
            branch: $foreignBranch,
        );
    }
}
