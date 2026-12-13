<?php

namespace App\Services\Inventory;

/**
 * Pure inventory formulas. No database, no configuration.
 */
class InventoryMath
{
    /**
     * Demand over a number of weeks, from a weekly forecast.
     * A fractional last week is pro-rated. Beyond the forecast horizon
     * the forecast mean is assumed.
     *
     * @param  array<int, float>  $weekly
     */
    public static function demandOver(array $weekly, float $weeks): float
    {
        if ($weekly === [] || $weeks <= 0) {
            return 0.0;
        }

        $mean = array_sum($weekly) / count($weekly);
        $remaining = $weeks;
        $total = 0.0;

        foreach ($weekly as $value) {
            if ($remaining <= 0) {
                break;
            }

            $take = min(1.0, $remaining);
            $total += $value * $take;
            $remaining -= $take;
        }

        return $total + max(0.0, $remaining) * $mean;
    }

    /**
     * Standard deviation of demand over the lead time, combining
     * forecast error and lead time variability.
     */
    public static function leadTimeStd(
        float $leadWeeks,
        float $leadStdWeeks,
        float $weeklyDemand,
        float $weeklyStd,
    ): float {
        return sqrt($leadWeeks * $weeklyStd ** 2 + ($weeklyDemand * $leadStdWeeks) ** 2);
    }

    /**
     * Probability that demand over the lead time exceeds the stock position.
     */
    public static function stockoutRisk(float $position, float $leadTimeDemand, float $sigma): float
    {
        if ($sigma <= 0.0) {
            return $position < $leadTimeDemand ? 1.0 : 0.0;
        }

        return 1.0 - Normal::cdf(($position - $leadTimeDemand) / $sigma);
    }

    /**
     * Round an order up to the supplier's minimum, then to its order multiple.
     */
    public static function orderQuantity(float $needed, int $minimum, ?int $multiple): int
    {
        if ($needed <= 0) {
            return 0;
        }

        $quantity = max($needed, (float) $minimum);

        if ($multiple !== null && $multiple > 1) {
            $quantity = ceil($quantity / $multiple) * $multiple;
        }

        return (int) ceil($quantity);
    }
}
