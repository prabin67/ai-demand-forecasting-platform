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

    /**
     * How much a series moves from one week to the next: the mean absolute
     * one-step change of the training data. This is the yardstick MASE divides
     * by. Null when there are fewer than two weeks or the series never changes.
     *
     * @param  array<int, float>  $train
     */
    public static function naiveScale(array $train): ?float
    {
        $train = array_values($train);
        $count = count($train);

        if ($count < 2) {
            return null;
        }

        $sum = 0.0;

        for ($i = 1; $i < $count; $i++) {
            $sum += abs($train[$i] - $train[$i - 1]);
        }

        $scale = $sum / ($count - 1);

        return $scale > 0 ? $scale : null;
    }

    /**
     * Mean absolute scaled error: the forecast's mean absolute error divided by
     * the training data's naive one-step error (see naiveScale). Below 1 beats
     * "next week equals this week". Unlike WAPE it stays meaningful when a
     * product sells rarely. Null when there is no scale to divide by.
     *
     * @param  array<int, float>  $actual
     * @param  array<int, float>  $forecast
     */
    public static function mase(array $actual, array $forecast, ?float $scale): ?float
    {
        if ($scale === null || $scale <= 0) {
            return null;
        }

        return self::mae($actual, $forecast) / $scale;
    }
}
