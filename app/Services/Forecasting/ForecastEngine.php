<?php

namespace App\Services\Forecasting;

use App\Enums\ForecastRunStatus;
use App\Models\ForecastRun;
use App\Services\Forecasting\Methods\ExponentialSmoothingMethod;
use App\Services\Forecasting\Methods\ForecastMethod;
use App\Services\Forecasting\Methods\MethodUnavailable;
use App\Services\Forecasting\Methods\MovingAverageMethod;
use App\Services\Forecasting\Methods\NaiveMethod;
use App\Services\Forecasting\Methods\RemoteMethod;
use App\Services\Forecasting\Methods\SeasonalNaiveMethod;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class ForecastEngine
{
    /** Training periods needed on top of the holdout. */
    private const MIN_TRAIN_PERIODS = 12;

    /** @var array<ForecastMethod>|null */
    private ?array $resolved = null;

    private string $pythonStatus = 'disabled';

    public function __construct(
        private readonly DemandSeriesBuilder $builder,
        private readonly PythonForecastClient $python,
    ) {}

    /**
     * Simplest first: on a tie, the simpler method wins.
     * Python methods come last, so they must beat the PHP ones outright.
     *
     * @return array<ForecastMethod>
     */
    public function methods(): array
    {
        if ($this->resolved !== null) {
            return $this->resolved;
        }

        $methods = [
            new NaiveMethod,
            new MovingAverageMethod(4),
            new ExponentialSmoothingMethod,
            new SeasonalNaiveMethod(52),
        ];

        $this->pythonStatus = 'disabled';

        if ($this->python->enabled()) {
            $offered = $this->python->health();

            if ($offered === null) {
                $this->pythonStatus = 'unreachable';
                Log::warning('Forecasting service is enabled but unreachable; using PHP methods only.');
            } else {
                $this->pythonStatus = 'available';

                foreach (RemoteMethod::catalogue() as $name => $minimum) {
                    if (in_array($name, $offered, true)) {
                        $methods[] = new RemoteMethod($name, $minimum, $this->python);
                    }
                }
            }
        }

        return $this->resolved = $methods;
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
        // Decide the method list once per run, so one run never mixes two lists.
        $this->resolved = null;
        $this->methods();
        $series = $this->builder->build($run->organization_id, $asOf);

        $holdout = $run->holdout_periods;
        $horizon = $run->horizon_periods;
        // Selection window + test window + enough training before them.
        $minHistory = 2 * $holdout + self::MIN_TRAIN_PERIODS;
        $curve = $this->curve($run->organization_id, $holdout);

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

            try {
                $forecast = $method->forecast($values, $horizon);
            } catch (MethodUnavailable) {
                $skipped++;

                continue;
            }

            $firstWeek = CarbonImmutable::parse(array_key_first($weeks));
            $lastWeek = CarbonImmutable::parse(array_key_last($weeks));

            $historyStart = $historyStart === null || $firstWeek->lt($historyStart) ? $firstWeek : $historyStart;
            $historyEnd = $historyEnd === null || $lastWeek->gt($historyEnd) ? $lastWeek : $historyEnd;

            $rmse = $selection['rmse'];

            for ($h = 0; $h < $horizon; $h++) {
                $periodStart = $lastWeek->addWeeks($h + 1);
                $quantity = max(0.0, $forecast[$h]);
                $z = $curve->z($h + 1);

                $forecastRows[] = [
                    'organization_id' => $run->organization_id,
                    'forecast_run_id' => $run->id,
                    'product_id' => $productId,
                    'warehouse_id' => null,
                    'period_start' => $periodStart->toDateString(),
                    'period_end' => $periodStart->addDays(6)->toDateString(),
                    'model' => $method->name(),
                    'forecast_quantity' => round($quantity, 3),
                    'lower_bound' => round(max(0.0, $quantity - $z * $rmse), 3),
                    'upper_bound' => round($quantity + $z * $rmse, 3),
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
                'interval_calibration_id' => $curve->calibrationId,
                'python_service' => $this->pythonStatus,
                'selection' => 'lowest mean MAE over '.config('forecasting.selection.windows', 3).' windows of '.config('forecasting.selection.length', 12).' weeks, '.config('forecasting.selection.step', 4).' weeks apart, all before the latest 8',
                'evaluation' => 'latest 8 weeks, never used to choose the method',
            ],
            'metrics' => [
                'overall_wape' => $actualTotal > 0 ? round($absError / $actualTotal, 4) : null,
                'model_wins' => $wins,
            ],
            'completed_at' => now(),
        ]);
    }

    /**
     * Choose a method on one window, then score the winner on a later window
     * that played no part in the choice.
     *
     * @param  array<int, float>  $values
     * @return array<string, mixed>|null
     */
    private function select(array $values, int $holdout): ?array
    {
        $n = count($values);

        // Test window: the latest weeks. Trained on everything before them.
        $testActual = array_slice($values, -$holdout);
        $testTrain = array_slice($values, 0, $n - $holdout);

        // Choose on windows that all end before the test window.
        $choice = $this->selector()->choose($values, $this->methods(), $holdout);

        if ($choice === null) {
            return null;
        }

        $winner = $choice['method'];

        // Honest accuracy: the winner against weeks it was not chosen on.
        try {
            $predicted = $winner->forecast($testTrain, $holdout);
        } catch (MethodUnavailable) {
            return null;
        }

        return [
            'method' => $winner,
            'mae' => ForecastAccuracy::mae($testActual, $predicted),
            'wape' => ForecastAccuracy::wape($testActual, $predicted),
            'bias' => ForecastAccuracy::bias($testActual, $predicted),
            'rmse' => ForecastAccuracy::rmse($testActual, $predicted),
            'abs_error' => ForecastAccuracy::absoluteError($testActual, $predicted),
            'actual_total' => array_sum($testActual),
            'scores' => $choice['scores'],
        ];
    }

    public function selector(): MethodSelector
    {
        return new MethodSelector(
            (int) config('forecasting.selection.windows', 3),
            (int) config('forecasting.selection.length', 12),
            (int) config('forecasting.selection.step', 4),
        );
    }

    private function curve(int $organizationId, int $holdout): IntervalCurve
    {
        $row = DB::table('interval_calibrations')
            ->where('organization_id', $organizationId)
            ->where('holdout_periods', $holdout)
            ->orderByDesc('id')
            ->first();

        if ($row === null) {
            return IntervalCurve::flat();
        }

        $stored = json_decode((string) $row->multipliers, true);

        return is_array($stored) ? IntervalCurve::from($stored, (int) $row->id) : IntervalCurve::flat();
    }
}
