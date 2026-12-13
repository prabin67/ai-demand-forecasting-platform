<?php

namespace App\Services\Inventory;

use App\Enums\StockRisk;
use InvalidArgumentException;

/**
 * The single place where a forecast becomes reorder numbers.
 * Used by the planner (to store recommendations) and by the what-if screen.
 */
class ReorderCalculator
{
    /**
     * @param  array<int, float>  $weekly  forecast demand per week
     * @return array<string, mixed>
     */
    public static function calculate(
        array $weekly,
        float $weeklyStd,
        float $position,
        float $leadDays,
        float $leadStdDays,
        float $serviceLevel,
        int $coverWeeks,
        int $minimum = 1,
        ?int $multiple = null,
    ): array {
        if ($weekly === []) {
            throw new InvalidArgumentException('A forecast is needed to calculate reorder numbers.');
        }

        $serviceLevel = min(0.999, max(0.5, $serviceLevel));
        $leadDays = max(0.0, $leadDays);
        $leadStdDays = max(0.0, $leadStdDays);

        $leadWeeks = $leadDays / 7;
        $horizonMean = array_sum($weekly) / count($weekly);

        $leadTimeDemand = InventoryMath::demandOver($weekly, $leadWeeks);
        $weeklyMean = $leadWeeks > 0 ? $leadTimeDemand / $leadWeeks : $horizonMean;

        $sigma = InventoryMath::leadTimeStd($leadWeeks, $leadStdDays / 7, $weeklyMean, $weeklyStd);

        $safetyStock = Normal::quantile($serviceLevel) * $sigma;
        $reorderPoint = $leadTimeDemand + $safetyStock;
        $orderUpTo = $reorderPoint + $horizonMean * $coverWeeks;

        $risk = InventoryMath::stockoutRisk($position, $leadTimeDemand, $sigma);

        $quantity = $position <= $reorderPoint
            ? InventoryMath::orderQuantity($orderUpTo - $position, $minimum, $multiple)
            : 0;

        $cover = $weeklyMean > 0 ? min(9999.0, max(0.0, $position) / ($weeklyMean / 7)) : null;

        return [
            'service_level' => $serviceLevel,
            'weekly_demand' => $weeklyMean,
            'lead_time_demand' => $leadTimeDemand,
            'sigma' => $sigma,
            'safety_stock' => $safetyStock,
            'reorder_point' => $reorderPoint,
            'order_up_to_level' => $orderUpTo,
            'stockout_risk' => $risk,
            'risk_level' => self::classify($position, $reorderPoint, $risk),
            'days_of_cover' => $cover,
            'recommended_quantity' => $quantity,
        ];
    }

    private static function classify(float $position, float $reorderPoint, float $risk): StockRisk
    {
        if ($risk >= (float) config('inventory.critical_risk')) {
            return StockRisk::Critical;
        }

        if ($position <= $reorderPoint) {
            return StockRisk::Reorder;
        }

        if ($position <= $reorderPoint * (float) config('inventory.watch_threshold')) {
            return StockRisk::Watch;
        }

        return StockRisk::Healthy;
    }
}
