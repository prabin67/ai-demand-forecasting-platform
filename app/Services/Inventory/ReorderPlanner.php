<?php

namespace App\Services\Inventory;

use App\Enums\ForecastRunStatus;
use App\Enums\RecommendationStatus;
use App\Enums\StockRisk;
use App\Models\DemandForecast;
use App\Models\ForecastRun;
use App\Models\ForecastRunProduct;
use App\Models\ReorderRecommendation;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class ReorderPlanner
{
    /**
     * Compute a recommendation for every product in a completed forecast run.
     * Recommendations a person has already approved or rejected are kept.
     *
     * @return array<string, int> products per risk level
     */
    public function generate(ForecastRun $run): array
    {
        if ($run->status !== ForecastRunStatus::Completed) {
            throw new InvalidArgumentException('Recommendations need a completed forecast run.');
        }

        return DB::transaction(function () use ($run): array {
            $orgId = $run->organization_id;
            $now = now();

            $decided = ReorderRecommendation::withoutGlobalScopes()
                ->where('forecast_run_id', $run->id)
                ->whereIn('status', [RecommendationStatus::Approved->value, RecommendationStatus::Rejected->value])
                ->pluck('product_id')
                ->flip();

            ReorderRecommendation::withoutGlobalScopes()
                ->where('forecast_run_id', $run->id)
                ->whereIn('status', [RecommendationStatus::Pending->value, RecommendationStatus::NotRequired->value])
                ->delete();

            $products = ForecastRunProduct::withoutGlobalScopes()
                ->where('forecast_run_id', $run->id)
                ->get();

            $forecasts = DemandForecast::withoutGlobalScopes()
                ->where('forecast_run_id', $run->id)
                ->orderBy('period_start')
                ->get(['product_id', 'forecast_quantity'])
                ->groupBy('product_id')
                ->map(fn ($rows) => $rows->map(fn ($r) => (float) $r->forecast_quantity)->all());

            $stock = DB::table('inventory_balances')
                ->where('organization_id', $orgId)
                ->groupBy('product_id')
                ->selectRaw('product_id, SUM(quantity_on_hand) as on_hand, SUM(quantity_reserved) as reserved, SUM(quantity_on_order) as on_order')
                ->get()
                ->keyBy('product_id');

            // Approved drafts are supply on its way, even before the order is marked as sent.
            // Sent orders are already in the balance's on-order quantity, so only drafts are added here.
            $drafted = DB::table('purchase_order_items as i')
                ->join('purchase_orders as p', 'p.id', '=', 'i.purchase_order_id')
                ->where('p.organization_id', $orgId)
                ->where('p.status', 'draft')
                ->groupBy('i.product_id')
                ->selectRaw('i.product_id, SUM(i.quantity) as quantity')
                ->pluck('quantity', 'product_id');

            // Preferred supplier first, then fastest, then cheapest.
            $sourcing = DB::table('supplier_products as sp')
                ->join('suppliers as s', 's.id', '=', 'sp.supplier_id')
                ->where('sp.organization_id', $orgId)
                ->where('sp.is_active', true)
                ->where('s.is_active', true)
                ->whereNull('s.deleted_at')
                ->orderByDesc('sp.is_preferred')
                ->orderBy('sp.lead_time_days')
                ->orderBy('sp.unit_cost')
                ->get([
                    'sp.product_id', 'sp.supplier_id', 'sp.lead_time_days',
                    'sp.lead_time_std_dev_days', 'sp.minimum_order_quantity', 'sp.order_multiple',
                    'sp.unit_cost', 'sp.order_cost',
                ])
                ->unique('product_id')
                ->keyBy('product_id');

            $rules = DB::table('reorder_rules')
                ->where('organization_id', $orgId)
                ->get()
                ->keyBy('product_id');

            $unitCosts = DB::table('products')
                ->where('organization_id', $orgId)
                ->pluck('unit_cost', 'id');

            // Cost-based ordering is off until an order cost is known (here or per supplier).
            $defaultOrderCost = is_numeric(config('inventory.default_order_cost'))
                ? (float) config('inventory.default_order_cost')
                : null;
            $defaultHoldingRate = (float) config('inventory.default_holding_rate', 0.2);

            $counts = array_fill_keys(array_map(fn (StockRisk $r) => $r->value, StockRisk::cases()), 0);
            $rows = [];

            foreach ($products as $item) {
                $productId = (int) $item->product_id;

                if ($decided->has($productId)) {
                    continue;
                }

                $weekly = $forecasts->get($productId, []);

                if ($weekly === []) {
                    continue;
                }

                $rule = $rules->get($productId);
                $source = $sourcing->get($productId);
                $level = $stock->get($productId);

                $serviceLevel = min(0.999, max(0.5, (float) ($rule?->service_level ?? config('inventory.default_service_level'))));
                $coverWeeks = (int) ($rule?->cover_weeks ?? config('inventory.default_cover_weeks'));

                $assumed = $source === null;
                $leadDays = $assumed ? (float) config('inventory.default_lead_time_days') : (float) $source->lead_time_days;
                $leadStdDays = $source?->lead_time_std_dev_days !== null
                    ? (float) $source->lead_time_std_dev_days
                    : $leadDays * (float) config('inventory.default_lead_time_variation');

                $minimum = (int) ($source?->minimum_order_quantity ?? 1);
                $multiple = $source?->order_multiple !== null ? (int) $source->order_multiple : null;

                $onHand = (float) ($level?->on_hand ?? 0);
                $reserved = (float) ($level?->reserved ?? 0);
                $onOrder = (float) ($level?->on_order ?? 0) + (float) $drafted->get($productId, 0);
                $position = $onHand - $reserved + $onOrder;

                $orderCost = $source?->order_cost !== null ? (float) $source->order_cost : $defaultOrderCost;
                $holdingRate = $rule?->holding_cost_rate !== null ? (float) $rule->holding_cost_rate : $defaultHoldingRate;
                $unitCost = $source?->unit_cost !== null
                    ? (float) $source->unit_cost
                    : (float) ($unitCosts->get($productId) ?? 0);

                $calc = ReorderCalculator::calculate(
                    weekly: $weekly,
                    weeklyStd: (float) $item->demand_std,
                    position: $position,
                    leadDays: $leadDays,
                    leadStdDays: $leadStdDays,
                    serviceLevel: $serviceLevel,
                    coverWeeks: $coverWeeks,
                    minimum: $minimum,
                    multiple: $multiple,
                    orderCost: $orderCost,
                    holdingPerUnit: $holdingRate * $unitCost,
                );

                $weeklyStd = (float) $item->demand_std;
                $leadTimeDemand = $calc['lead_time_demand'];
                $weeklyMean = $calc['weekly_demand'];
                $safetyStock = $calc['safety_stock'];
                $reorderPoint = $calc['reorder_point'];
                $orderUpTo = $calc['order_up_to_level'];
                $risk = $calc['stockout_risk'];
                $riskLevel = $calc['risk_level'];
                $quantity = $calc['recommended_quantity'];
                $cover = $calc['days_of_cover'];
                $counts[$riskLevel->value]++;

                $rows[] = [
                    'organization_id' => $orgId,
                    'forecast_run_id' => $run->id,
                    'product_id' => $productId,
                    'supplier_id' => $source?->supplier_id,
                    'status' => ($quantity > 0 ? RecommendationStatus::Pending : RecommendationStatus::NotRequired)->value,
                    'risk_level' => $riskLevel->value,
                    'lead_time_assumed' => $assumed,
                    'on_hand' => round($onHand, 3),
                    'reserved' => round($reserved, 3),
                    'on_order' => round($onOrder, 3),
                    'inventory_position' => round($position, 3),
                    'weekly_demand' => round($weeklyMean, 3),
                    'demand_std' => round($weeklyStd, 3),
                    'lead_time_days' => round($leadDays, 1),
                    'lead_time_std_days' => round($leadStdDays, 1),
                    'service_level' => round($serviceLevel, 4),
                    'lead_time_demand' => round($leadTimeDemand, 3),
                    'safety_stock' => round($safetyStock, 3),
                    'reorder_point' => round($reorderPoint, 3),
                    'order_up_to_level' => round($orderUpTo, 3),
                    'stockout_risk' => round($risk, 4),
                    'days_of_cover' => $cover === null ? null : round($cover, 1),
                    'recommended_quantity' => $quantity,
                    'economic_order_quantity' => $calc['economic_order_quantity'] === null ? null : round($calc['economic_order_quantity'], 3),
                    'order_cost' => $calc['economic_order_quantity'] === null ? null : round((float) $orderCost, 2),
                    'holding_cost_rate' => $calc['economic_order_quantity'] === null ? null : round($holdingRate, 4),
                    'annual_ordering_cost' => $calc['annual_ordering_cost'] === null ? null : round($calc['annual_ordering_cost'], 2),
                    'annual_holding_cost' => $calc['annual_holding_cost'] === null ? null : round($calc['annual_holding_cost'], 2),
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            foreach (array_chunk($rows, 500) as $chunk) {
                DB::table('reorder_recommendations')->insert($chunk);
            }

            return $counts;
        });
    }
}
