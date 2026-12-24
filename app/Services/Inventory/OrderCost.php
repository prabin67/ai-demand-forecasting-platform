<?php

namespace App\Services\Inventory;

/**
 * The cost side of ordering: how big one order should be, and what a year of
 * ordering and holding stock costs. Pure arithmetic, no database.
 *
 * Costs are per year. Holding cost per unit is the yearly holding rate times
 * the unit cost (for example 20% of 50 = 10 per unit per year).
 * There is no stock-out cost in this model, so the service level stays a
 * business choice; serviceTable() shows what each choice costs to hold.
 */
final class OrderCost
{
    /** Economic order quantity: sqrt(2 x yearly demand x cost per order / holding cost per unit per year). */
    public static function eoq(float $annualDemand, float $orderCost, float $holdingPerUnit): ?float
    {
        if ($annualDemand <= 0 || $orderCost <= 0 || $holdingPerUnit <= 0) {
            return null;
        }

        return sqrt(2 * $annualDemand * $orderCost / $holdingPerUnit);
    }

    /**
     * Yearly cost of buying in lots of $lot: orders placed, plus holding half a lot on average
     * and the safety stock all year.
     *
     * @return array{ordering: float, holding: float, total: float}
     */
    public static function annualCosts(
        float $annualDemand,
        float $lot,
        float $orderCost,
        float $holdingPerUnit,
        float $safetyStock = 0.0,
    ): array {
        $ordering = $lot > 0 ? $annualDemand / $lot * $orderCost : 0.0;
        $holding = ($lot / 2 + max(0.0, $safetyStock)) * $holdingPerUnit;

        return ['ordering' => $ordering, 'holding' => $holding, 'total' => $ordering + $holding];
    }

    /**
     * What each service level costs to hold, for the same lot size.
     *
     * @param  list<float>  $levels
     * @return list<array{service_level: float, safety_stock: float, ordering: float, holding: float, total: float}>
     */
    public static function serviceTable(
        float $sigma,
        float $annualDemand,
        float $lot,
        float $orderCost,
        float $holdingPerUnit,
        array $levels = [0.90, 0.95, 0.99],
    ): array {
        $rows = [];

        foreach ($levels as $level) {
            $level = min(0.999, max(0.5, $level));
            $safety = Normal::quantile($level) * max(0.0, $sigma);
            $costs = self::annualCosts($annualDemand, $lot, $orderCost, $holdingPerUnit, $safety);

            $rows[] = ['service_level' => $level, 'safety_stock' => $safety] + $costs;
        }

        return $rows;
    }
}
