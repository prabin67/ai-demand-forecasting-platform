<?php

namespace App\Services\Forecasting;

use App\Enums\ForecastRunStatus;
use App\Models\ForecastRun;
use App\Services\Forecasting\Methods\ExponentialSmoothingMethod;
use App\Services\Forecasting\Methods\ForecastMethod;
use App\Services\Forecasting\Methods\MovingAverageMethod;
use App\Services\Forecasting\Methods\NaiveMethod;
use App\Services\Forecasting\Methods\SeasonalNaiveMethod;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

class ForecastEngine
{
    /** Training periods needed on top of the holdout. */
    private const MIN_TRAIN_PERIODS = 12;

    /** z-score for an 80% prediction interval. */
    private const Z_80 = 1.2816;

    public function __construct(private readonly DemandSeriesBuilder $builder)
    {
    }

    /**
     * Simplest first: on a tie, the simpler method wins.
     *
     * @return array<ForecastMethod>
     */
    public function methods(): array
    {
        return [
            new NaiveMethod(),
            new MovingAverageMethod(4),
            new ExponentialSmoothingMethod(),
            new SeasonalNaiveMethod(52),
        ];
    }

    public function run(ForecastRun $run, ?CarbonImmutable $asOf = null): void
    {
        $run->update([
            'status' => ForecastRunStatus::Processing,
            'started_at' => now(),
        ]);

        try {
            DB::transaction(fn () => $this->process($run, $asOf));
        } catch (Throwable $e) {
            // Outside the transaction, which has already rolled back.
            $run->update([
                'status' => ForecastRunStatus::Failed,
                'error_message' => $e->getMessage(),
                'completed_at' => now(),
            ]);

            throw $e;
        }
    }

    private function process(ForecastRun $run, ?CarbonImmutable $asOf): void
    {
        $series = $this->builder->build($run->organization_id, $asOf);

        $holdout = $run->holdout_periods;
        $horizon = $run->horizon_periods;
        $minHistory = $holdout + self::MIN_TRAIN_PERIODS;

        $productRows = [];
        $forecastRows = [];
        $skipped = 0;
        $wins = [];
        $absError = 0.0;
        $actualTotal = 0.0;
        $historyStart = null;
        $historyEnd = null;
        $now = now();

        foreach ($series as $productId => $weeks) {
            $values = array_values($weeks);

            if (count($values) < $minHistory) {
                $skipped++;

                continue;
            }

            $selection = $this->select($values, $holdout);

            if ($selection === null) {
                $skipped++;

                continue;
            }

            /** @var ForecastMethod $method */
            $method = $selection['method'];

            $forecast = $method->forecast($values, $horizon);

            $firstWeek = CarbonImmutable::parse(array_key_first($weeks));
            $lastWeek = CarbonImmutable::parse(array_key_last($weeks));

            $historyStart = $historyStart === null || $firstWeek->lt($historyStart) ? $firstWeek : $historyStart;
            $historyEnd = $historyEnd === null || $lastWeek->gt($historyEnd) ? $lastWeek : $historyEnd;

            $rmse = $selection['rmse'];

            for ($h = 0; $h < $horizon; $h++) {
                $periodStart = $lastWeek->addWeeks($h + 1);
                $quantity = max(0.0, $forecast[$h]);

                $forecastRows[] = [
                    'organization_id' => $run->organization_id,
                    'forecast_run_id' => $run->id,
                    'product_id' => $productId,
                    'warehouse_id' => null,
                    'period_start' => $periodStart->toDateString(),
                    'period_end' => $periodStart->addDays(6)->toDateString(),
                    'model' => $method->name(),
                    'forecast_quantity' => round($quantity, 3),
                    'lower_bound' => round(max(0.0, $quantity - self::Z_80 * $rmse), 3),
                    'upper_bound' => round($quantity + self::Z_80 * $rmse, 3),
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            $productRows[] = [
                'organization_id' => $run->organization_id,
                'forecast_run_id' => $run->id,
                'product_id' => $productId,
                'selected_model' => $method->name(),
                'history_periods' => count($values),
                'demand_mean' => round(array_sum($forecast) / $horizon, 3),
                'demand_std' => round($rmse, 3),
                'wape' => $selection['wape'] === null ? null : round(min($selection['wape'], 9999.9999), 4),
                'mae' => round($selection['mae'], 3),
                'bias' => round($selection['bias'], 3),
                'model_scores' => json_encode($selection['scores']),
                'created_at' => $now,
                'updated_at' => $now,
            ];

            $wins[$method->name()] = ($wins[$method->name()] ?? 0) + 1;
            $absError += $selection['abs_error'];
            $actualTotal += $selection['actual_total'];
        }

        foreach (array_chunk($productRows, 500) as $chunk) {
            DB::table('forecast_run_products')->insert($chunk);
        }

        foreach (array_chunk($forecastRows, 500) as $chunk) {
            DB::table('demand_forecasts')->insert($chunk);
        }

        $run->update([
            'status' => ForecastRunStatus::Completed,
            'products_forecasted' => count($productRows),
            'products_skipped' => $skipped,
            'history_start' => $historyStart?->toDateString(),
            'history_end' => $historyEnd?->toDateString(),
            'parameters' => [
                'methods' => array_map(fn (ForecastMethod $m) => $m->name(), $this->methods()),
                'interval' => 0.8,
                'selection' => 'lowest holdout MAE',
            ],
            'metrics' => [
                'overall_wape' => $actualTotal > 0 ? round($absError / $actualTotal, 4) : null,
                'model_wins' => $wins,
            ],
            'completed_at' => now(),
        ]);
    }

    /**
     * Backtest every method on the last $holdout periods and pick the best.
     *
     * @param  array<int, float>  $values
     * @return array<string, mixed>|null
     */
    private function select(array $values, int $holdout): ?array
    {
        $train = array_slice($values, 0, -$holdout);
        $actual = array_slice($values, -$holdout);

        $best = null;
        $scores = [];

        foreach ($this->methods() as $method) {
            if (count($train) < $method->minimumHistory()) {
                continue;
            }

            $predicted = $method->forecast($train, $holdout);

            $mae = ForecastAccuracy::mae($actual, $predicted);

            $scores[$method->name()] = [
                'mae' => round($mae, 3),
                'wape' => ($w = ForecastAccuracy::wape($actual, $predicted)) === null ? null : round($w, 4),
                'bias' => round(ForecastAccuracy::bias($actual, $predicted), 3),
            ];

            if ($best === null || $mae < $best['mae']) {
                $best = [
                    'method' => $method,
                    'mae' => $mae,
                    'wape' => ForecastAccuracy::wape($actual, $predicted),
                    'bias' => ForecastAccuracy::bias($actual, $predicted),
                    'rmse' => ForecastAccuracy::rmse($actual, $predicted),
                    'abs_error' => ForecastAccuracy::absoluteError($actual, $predicted),
                    'actual_total' => array_sum($actual),
                ];
            }
        }

        if ($best === null) {
            return null;
        }

        $best['scores'] = $scores;

        return $best;
    }
}