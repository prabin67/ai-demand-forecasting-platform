<?php

namespace App\Services\Explanations;

use App\Models\ForecastRunProduct;
use App\Models\ReorderRecommendation;

/**
 * The only information an explanation may use. Every number here was
 * calculated by the application. No product, SKU or supplier names.
 */
class RecommendationFacts
{
    /**
     * @return array<string, mixed>
     */
    public static function from(ReorderRecommendation $r, ?ForecastRunProduct $item): array
    {
        return [
            'risk_level' => $r->risk_level->label(),
            'order_needed' => $r->recommended_quantity > 0,
            'lead_time_is_assumed' => (bool) $r->lead_time_assumed,
            'forecast_method' => $item === null ? null : str_replace('_', ' ', $item->selected_model),
            'forecast_miss_percent' => $item?->wape === null ? null : self::round((float) $item->wape * 100, 1),

            'position' => self::round($r->inventory_position),
            'on_hand' => self::round($r->on_hand),
            'reserved' => self::round($r->reserved),
            'on_order' => self::round($r->on_order),

            'weekly_demand' => self::round($r->weekly_demand, 1),
            'lead_time_days' => self::round($r->lead_time_days, 1),
            'lead_time_variation_days' => self::round($r->lead_time_std_days, 1),
            'service_level_percent' => self::round($r->service_level * 100, 1),

            'demand_over_lead_time' => self::round($r->lead_time_demand),
            'safety_stock' => self::round($r->safety_stock),
            'reorder_point' => self::round($r->reorder_point),
            'order_up_to_level' => self::round($r->order_up_to_level),
            'stockout_chance_percent' => self::round($r->stockout_risk * 100, 1),
            'days_of_cover' => $r->days_of_cover === null ? null : self::round($r->days_of_cover),
            'recommended_quantity' => self::round($r->recommended_quantity),
        ];
    }

    /**
     * Every number an explanation is allowed to contain.
     *
     * @param  array<string, mixed>  $facts
     * @return array<int, float>
     */
    public static function numbers(array $facts): array
    {
        return array_values(array_map(
            'floatval',
            array_filter($facts, fn ($v) => is_int($v) || is_float($v)),
        ));
    }

    private static function round(float $value, int $decimals = 0): int|float
    {
        return $decimals === 0 ? (int) round($value) : round($value, $decimals);
    }
}
