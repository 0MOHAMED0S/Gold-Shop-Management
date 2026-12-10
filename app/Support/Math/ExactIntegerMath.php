<?php

namespace App\Support\Math;

use InvalidArgumentException;

final class ExactIntegerMath
{
    /**
     * Multiply two non-negative integers and divide by a positive integer using exact HALF_UP rounding.
     *
     * Avoids IEEE-754 floating-point conversions by operating purely on integer/BCMath arithmetic.
     */
    public static function multiplyDivideHalfUp(int $multiplicand, int $multiplier, int $divisor): int
    {
        if ($divisor <= 0) {
            throw new InvalidArgumentException('Divisor must be a positive integer.');
        }

        if ($multiplicand < 0 || $multiplier < 0) {
            throw new InvalidArgumentException('Negative values are not supported by multiplyDivideHalfUp.');
        }

        if (function_exists('bcmul')) {
            $product = bcmul((string) $multiplicand, (string) $multiplier, 0);
            $divisorStr = (string) $divisor;
            $quotient = bcdiv($product, $divisorStr, 0);
            $remainder = bcmod($product, $divisorStr);
            $doubleRemainder = bcmul($remainder, '2', 0);

            if (bccomp($doubleRemainder, $divisorStr, 0) >= 0) {
                $quotient = bcadd($quotient, '1', 0);
            }

            if (bccomp($quotient, (string) PHP_INT_MAX, 0) > 0) {
                throw new InvalidArgumentException('Result exceeds PHP integer range.');
            }

            return (int) $quotient;
        }

        // Exact integer fallback without BCMath if product stays within integer bounds.
        if ($multiplicand > 0 && $multiplier > intdiv(PHP_INT_MAX, $multiplicand)) {
            throw new InvalidArgumentException('Multiplication overflows PHP_INT_MAX without BCMath.');
        }

        $product = $multiplicand * $multiplier;
        $quotient = intdiv($product, $divisor);
        $remainder = $product % $divisor;

        if ($remainder * 2 >= $divisor) {
            $quotient++;
        }

        return $quotient;
    }

    /**
     * Convert gold weight in milligrams and rate in piasters/gram into integer piasters using HALF_UP.
     */
    public static function goldMilligramsToPiastersHalfUp(int $weightMg, int $ratePiastersPerGram): int
    {
        return self::multiplyDivideHalfUp($weightMg, $ratePiastersPerGram, 1000);
    }
}
