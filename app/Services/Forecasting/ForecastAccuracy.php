<?php

namespace App\Services\Forecasting;

class ForecastAccuracy
{
    /** @param array<float> $actual @param array<float> $forecast */
    public static function mae(array $actual, array $forecast): float
    {
        return self::absoluteError($actual, $forecast) / count($actual);
    }

    /** Weighted absolute percentage error. Null when there was no demand at all. */
    public static function wape(array $actual, array $forecast): ?float
    {
        $total = array_sum($actual);

        return $total > 0 ? self::absoluteError($actual, $forecast) / $total : null;
    }

    /** Positive means the method over-forecasts. */
    public static function bias(array $actual, array $forecast): float
    {
        return (array_sum($forecast) - array_sum($actual)) / count($actual);
    }

    public static function rmse(array $actual, array $forecast): float
    {
        $sum = 0.0;

        foreach ($actual as $i => $value) {
            $sum += ($value - $forecast[$i]) ** 2;
        }

        return sqrt($sum / count($actual));
    }

    public static function absoluteError(array $actual, array $forecast): float
    {
        $sum = 0.0;

        foreach ($actual as $i => $value) {
            $sum += abs($value - $forecast[$i]);
        }

        return $sum;
    }
}
