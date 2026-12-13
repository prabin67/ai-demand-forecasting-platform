<?php

namespace App\Services\Explanations;

/**
 * A deterministic explanation. Always available, and always correct,
 * because it only restates the fact sheet.
 */
class TemplateExplanation
{
    /**
     * @param  array<string, mixed>  $f
     */
    public static function write(array $f): string
    {
        $parts = [];

        $parts[] = "Stock position is {$f['position']} units ({$f['on_hand']} on hand, {$f['reserved']} reserved, {$f['on_order']} on order).";

        $demand = "Demand is forecast at about {$f['weekly_demand']} units a week";

        if ($f['forecast_method'] !== null) {
            $demand .= " using the {$f['forecast_method']} method";

            if ($f['forecast_miss_percent'] !== null) {
                $demand .= ", which was off by about {$f['forecast_miss_percent']}% when tested on recent weeks it had not seen";
            }
        }

        $parts[] = $demand.'.';

        $lead = "Replenishment takes {$f['lead_time_days']} days, give or take {$f['lead_time_variation_days']}, so about "
            .self::n($f['demand_over_lead_time'])
            ." units are expected to sell before an order arrives. Safety stock of {$f['safety_stock']} units, for a "
            ."{$f['service_level_percent']}% service level, makes the reorder point ".self::n($f['reorder_point']).'.';

        if ($f['lead_time_is_assumed']) {
            $lead .= ' The lead time is an assumption, because no supplier is linked to this product.';
        }

        $parts[] = $lead;

        if ($f['order_needed']) {
            $parts[] = 'The position is at or below the reorder point, so an order of '.self::n($f['recommended_quantity'])
                .' units is recommended, which brings stock up to '.self::n($f['order_up_to_level'])
                ." units. The chance of running out before it arrives is {$f['stockout_chance_percent']}%.";
        } else {
            $cover = $f['days_of_cover'] === null ? '' : " That is about {$f['days_of_cover']} days of cover.";

            $parts[] = 'The position is above the reorder point, so no order is needed now. '
                ."The chance of running out while a new order would be on its way is {$f['stockout_chance_percent']}%.".$cover;
        }

        return implode(' ', $parts);
    }

    private static function n(int|float $value): string
    {
        return number_format($value, 0);
    }
}
