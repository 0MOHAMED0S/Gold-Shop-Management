<?php

namespace Tests\Unit;

use App\Support\Math\ExactIntegerMath;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class ExactIntegerMathTest extends TestCase
{
    public function test_ticket_02_gold_to_money_settlement_uses_exact_half_up_rounding(): void
    {
        // 37.125g = 37,125 mg @ 4,200.04 EGP/g = 420,004 piasters/g
        // Exact value = 15,592,648.5 piasters -> HALF_UP = 15,592,649 piasters (155,926 EGP 49 piasters)
        $result = ExactIntegerMath::goldMilligramsToPiastersHalfUp(37_125, 420_004);

        $this->assertSame(15_592_649, $result);
    }

    public function test_half_up_tie_breaking_boundaries(): void
    {
        $this->assertSame(1, ExactIntegerMath::multiplyDivideHalfUp(1, 1, 2));
        $this->assertSame(2, ExactIntegerMath::multiplyDivideHalfUp(3, 1, 2));
        $this->assertSame(0, ExactIntegerMath::multiplyDivideHalfUp(499, 1, 1000));
        $this->assertSame(1, ExactIntegerMath::multiplyDivideHalfUp(500, 1, 1000));
        $this->assertSame(1, ExactIntegerMath::multiplyDivideHalfUp(501, 1, 1000));
    }

    public function test_invalid_inputs_throw_exceptions(): void
    {
        $this->expectException(InvalidArgumentException::class);
        ExactIntegerMath::multiplyDivideHalfUp(100, 100, 0);
    }
}
