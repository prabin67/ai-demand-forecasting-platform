<?php

namespace App\Services\Inventory;

use InvalidArgumentException;

/**
 * Standard normal distribution.
 */
class Normal
{
    public static function cdf(float $x): float
    {
        return 0.5 * (1 + self::erf($x / M_SQRT2));
    }

    /**
     * The z-score with the given cumulative probability.
     * Found by bisection on the cdf, so it stays in step with it.
     */
    public static function quantile(float $p): float
    {
        if ($p <= 0.0 || $p >= 1.0) {
            throw new InvalidArgumentException('Probability must be strictly between 0 and 1.');
        }

        $low = -10.0;
        $high = 10.0;

        for ($i = 0; $i < 80; $i++) {
            $mid = ($low + $high) / 2;

            if (self::cdf($mid) < $p) {
                $low = $mid;
            } else {
                $high = $mid;
            }
        }

        return ($low + $high) / 2;
    }

    /**
     * Abramowitz and Stegun 7.1.26, absolute error below 1.5e-7.
     */
    private static function erf(float $x): float
    {
        $sign = $x < 0 ? -1.0 : 1.0;
        $x = abs($x);

        $t = 1.0 / (1.0 + 0.3275911 * $x);

        $poly = ((((1.061405429 * $t - 1.453152027) * $t + 1.421413741) * $t - 0.284496736) * $t + 0.254829592) * $t;

        return $sign * (1.0 - $poly * exp(-$x * $x));
    }
}
