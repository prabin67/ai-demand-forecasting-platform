<?php

namespace App\Livewire\Forecasts;

use App\Enums\ForecastRunStatus;
use App\Models\DemandForecast;
use App\Models\ForecastRun;
use App\Models\ForecastRunProduct;
use App\Models\Product;
use App\Models\ReorderRecommendation;
use App\Services\Forecasting\ChartGeometry;
use App\Services\Forecasting\DemandSeriesBuilder;
use App\Support\Quantity;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

#[Layout('layouts.app')]
class ProductForecast extends Component
{
    use AuthorizesRequests;

    #[Locked]
    public int $productId;

    public function mount(Product $product): void
    {
        $this->authorize('forecasts.view');

        $this->productId = $product->id;
    }

    public function render(DemandSeriesBuilder $builder): View
    {
        $product = Product::with('category')->findOrFail($this->productId);

        $run = ForecastRun::query()
            ->where('status', ForecastRunStatus::Completed->value)
            ->latest('id')
            ->first();

        $item = $run === null ? null : ForecastRunProduct::query()
            ->where('forecast_run_id', $run->id)
            ->where('product_id', $product->id)
            ->first();

        $forecasts = $item === null ? collect() : DemandForecast::query()
            ->where('forecast_run_id', $run->id)
            ->where('product_id', $product->id)
            ->orderBy('period_start')
            ->get();

        $chart = null;
        $tips = [];
        $labels = [];

        if ($forecasts->isNotEmpty()) {
            $firstForecast = $forecasts->first()->period_start->toDateString();

            // Only weeks before the forecast, so the two lines meet without overlap.
            $history = collect($builder->build($product->organization_id, null, [$product->id])[$product->id] ?? [])
                ->filter(fn ($value, $week) => $week < $firstForecast)
                ->slice(-52, null, true)
                ->all();

            $chart = ChartGeometry::build(
                array_values($history),
                $forecasts->map(fn ($f) => [
                    'forecast' => (float) $f->forecast_quantity,
                    'lower' => (float) $f->lower_bound,
                    'upper' => (float) $f->upper_bound,
                ])->all(),
            );

            foreach ($history as $week => $value) {
                $tips[] = CarbonImmutable::parse($week)->format('d M Y').': '.Quantity::format($value).' units sold';
            }

            foreach ($forecasts as $f) {
                $tips[] = $f->period_start->format('d M Y').': forecast '.number_format((float) $f->forecast_quantity, 1)
                    .' (80% range '.number_format((float) $f->lower_bound, 1).' to '.number_format((float) $f->upper_bound, 1).')';
            }

            $labels = [
                'start' => $history === [] ? null : CarbonImmutable::parse(array_key_first($history))->format('d M Y'),
                'split' => $forecasts->first()->period_start->format('d M Y'),
                'end' => $forecasts->last()->period_start->format('d M Y'),
            ];
        }

        $recommendation = $run === null ? null : ReorderRecommendation::query()
            ->where('forecast_run_id', $run->id)
            ->where('product_id', $product->id)
            ->first();

        return view('livewire.forecasts.product-forecast', [
            'product' => $product,
            'run' => $run,
            'item' => $item,
            'forecasts' => $forecasts,
            'chart' => $chart,
            'labels' => $labels,
            'recommendation' => $recommendation,
            'tips' => $tips,
        ]);
    }
}
