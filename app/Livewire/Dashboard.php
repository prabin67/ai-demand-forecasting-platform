<?php

namespace App\Livewire;

use App\Enums\ForecastRunStatus;
use App\Enums\Permission;
use App\Enums\RecommendationStatus;
use App\Models\ForecastRun;
use App\Models\Product;
use App\Models\ReorderRecommendation;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Component;
use App\Support\Money;

#[Layout('layouts.app')]
class Dashboard extends Component
{
    public function render(): View
    {
        $user = auth()->user();

        $run = ForecastRun::query()
            ->where('status', ForecastRunStatus::Completed->value)
            ->latest('id')
            ->first();

        $counts = [];
        $pendingCount = 0;
        $pendingValue = 0.0;
        $urgent = collect();

        if ($run !== null && $user->hasPermission(Permission::ReorderView)) {
            $counts = ReorderRecommendation::query()
                ->where('forecast_run_id', $run->id)
                ->selectRaw('risk_level, count(*) as n')
                ->groupBy('risk_level')
                ->pluck('n', 'risk_level')
                ->all();

                $pending = ReorderRecommendation::query()
                ->join('products', 'products.id', '=', 'reorder_recommendations.product_id')
                ->leftJoin('supplier_products as sp', function ($join) {
                    $join->on('sp.supplier_id', '=', 'reorder_recommendations.supplier_id')
                        ->on('sp.product_id', '=', 'reorder_recommendations.product_id');
                })
                ->where('reorder_recommendations.forecast_run_id', $run->id)
                ->where('reorder_recommendations.status', RecommendationStatus::Pending->value)
                ->selectRaw('count(*) as n, coalesce(sum(reorder_recommendations.recommended_quantity * coalesce(sp.unit_cost, products.unit_cost, 0)), 0) as total_value')
                ->first();

            $pendingCount = (int) $pending->n;
            $pendingValue = (float) $pending->total_value;

            $urgent = ReorderRecommendation::query()
                ->with('product')
                ->where('forecast_run_id', $run->id)
                ->where('status', RecommendationStatus::Pending->value)
                ->orderByRaw("case risk_level when 'critical' then 1 when 'reorder' then 2 when 'watch' then 3 else 4 end")
                ->orderByDesc('stockout_risk')
                ->limit(5)
                ->get();
        }

        return view('livewire.dashboard', [
            'run' => $run,
            'counts' => $counts,
            'pendingCount' => $pendingCount,
            'pendingValue' => $pendingValue,
            'urgent' => $urgent,
            'activeProducts' => Product::query()->where('is_active', true)->count(),
            'canSeeRecommendations' => $user->hasPermission(Permission::ReorderView),
            'pendingValueLabel' => Money::format($pendingValue),
        ]);
    }
}