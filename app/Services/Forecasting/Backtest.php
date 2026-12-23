<?php

namespace App\Services\Forecasting;

use App\Services\Forecasting\Methods\ForecastMethod;
use App\Services\Forecasting\Methods\MethodUnavailable;

/**
 * Rolling-origin evaluation.
 *
 * Instead of one test window, forecast from several points in the past and
 * compare each forecast with what really happened. For every origin the
 * methods see only the weeks before it, so nothing leaks from the future.
 *
 * @phpstan-type BacktestCase array{
 *     product: int,
 *     origin: int,
 *     actual: array<int, float>,
 *     scale: float|null,
 *     forecasts: array<string, array<int, float>>,
 *     sigmas: array<string, float|null>
 * }
 * @phpstan-type Spread array{mean: float|null, sd: float|null}
 */
class Backtest
{
    /** Training weeks a method needs before the calibration window (same rule as the engine). */
    public const MIN_TRAIN = 12;

    /** z-score for an 80% interval (same value the engine uses). */
    private const Z_80 = 1.2816;

    /**
     * Forecast from several past origins and keep every forecast next to the
     * actual demand. Origin 0 is the most recent one that still leaves
     * $horizon weeks to check against; each later origin steps back $step weeks.
     *
     * For the interval check, sigma is measured the way the engine measures it:
     * the RMSE of the method's forecast for the $calibration weeks before the origin.
     *
     * @param  array<int, array<int|string, float>>  $series  product id => weekly demand, oldest first
     * @param  array<ForecastMethod>  $methods
     * @return list<BacktestCase>
     */
    public function cases(array $series, array $methods, int $origins, int $step, int $horizon, int $calibration = 8): array
    {
        $cases = [];

        foreach ($series as $productId => $weeks) {
            $values = array_values($weeks);
            $count = count($values);

            for ($k = 0; $k < $origins; $k++) {
                $origin = $count - $horizon - $k * $step;

                if ($origin < self::MIN_TRAIN + $calibration) {
                    break;
                }

                $train = array_slice($values, 0, $origin);
                $actual = array_slice($values, $origin, $horizon);
                $calibrationTrain = array_slice($train, 0, $origin - $calibration);
                $calibrationActual = array_slice($train, $origin - $calibration);

                $forecasts = [];
                $sigmas = [];

                foreach ($methods as $method) {
                    if ($origin < $method->minimumHistory()) {
                        continue;
                    }

                    try {
                        $forecasts[$method->name()] = array_values($method->forecast($train, $horizon));
                    } catch (MethodUnavailable) {
                        continue;
                    }

                    $sigmas[$method->name()] = $this->sigma($method, $calibrationTrain, $calibrationActual, $calibration);
                }

                if ($forecasts === []) {
                    continue;
                }

                $cases[] = [
                    'product' => (int) $productId,
                    'origin' => $k,
                    'actual' => $actual,
                    'scale' => ForecastAccuracy::naiveScale($train),
                    'forecasts' => $forecasts,
                    'sigmas' => $sigmas,
                ];
            }
        }

        return $cases;
    }

    /**
     * The methods that can be compared fairly: those that produced a forecast
     * for the very same cases. A method that lacks the history for most cases
     * (Holt-Winters with a 52-week season needs two full years) is dropped from
     * the comparison and reported, instead of being scored on easier cases.
     *
     * @param  list<BacktestCase>  $cases
     * @param  list<string>  $names  in display order
     * @return array{methods: list<string>, dropped: list<string>, cases: list<BacktestCase>}
     */
    public function comparable(array $cases, array $names): array
    {
        $counts = array_fill_keys($names, 0);

        foreach ($cases as $case) {
            foreach (array_keys($case['forecasts']) as $name) {
                if (isset($counts[$name])) {
                    $counts[$name]++;
                }
            }
        }

        // Fewest cases first to go.
        arsort($counts);
        $kept = array_keys($counts);
        $dropped = [];
        $common = [];

        while (true) {
            $common = array_values(array_filter(
                $cases,
                fn (array $case): bool => array_diff($kept, array_keys($case['forecasts'])) === [],
            ));

            if ($common !== [] || count($kept) <= 1) {
                break;
            }

            $dropped[] = (string) array_pop($kept);
        }

        return [
            'methods' => array_values(array_filter($names, fn (string $name): bool => in_array($name, $kept, true))),
            'dropped' => array_values(array_filter($names, fn (string $name): bool => in_array($name, $dropped, true))),
            'cases' => $common,
        ];
    }

    /**
     * One row per method: pooled WAPE and mean MASE across the origins (mean and
     * spread), and how often actual demand fell inside the 80% interval.
     *
     * @param  list<BacktestCase>  $cases  already restricted to comparable cases
     * @param  list<string>  $methods
     * @return array<string, array{wape: Spread, mase: Spread, coverage: float|null}>
     */
    public function summarise(array $cases, array $methods): array
    {
        $summary = [];

        foreach ($methods as $name) {
            $absolute = [];
            $demand = [];
            $scaled = [];
            $inside = 0;
            $checked = 0;

            foreach ($cases as $case) {
                $forecast = $case['forecasts'][$name];
                $origin = $case['origin'];

                $absolute[$origin] = ($absolute[$origin] ?? 0.0) + ForecastAccuracy::absoluteError($case['actual'], $forecast);
                $demand[$origin] = ($demand[$origin] ?? 0.0) + array_sum($case['actual']);

                $mase = ForecastAccuracy::mase($case['actual'], $forecast, $case['scale']);

                if ($mase !== null) {
                    $scaled[$origin][] = $mase;
                }

                $sigma = $case['sigmas'][$name] ?? null;

                if ($sigma !== null) {
                    foreach ($case['actual'] as $h => $value) {
                        $checked++;

                        if ($this->within($value, $forecast[$h], $sigma)) {
                            $inside++;
                        }
                    }
                }
            }

            $wape = [];

            foreach ($absolute as $origin => $total) {
                if ($demand[$origin] > 0) {
                    $wape[] = $total / $demand[$origin];
                }
            }

            $mase = array_values(array_map(
                fn (array $values): float => array_sum($values) / count($values),
                $scaled,
            ));

            $summary[$name] = [
                'wape' => $this->spread($wape),
                'mase' => $this->spread($mase),
                'coverage' => $checked > 0 ? $inside / $checked : null,
            ];
        }

        return $summary;
    }

    /**
     * Error and interval coverage at each forecast horizon, 1 to $horizon weeks
     * ahead, pooled over every product and origin. Errors normally grow with the
     * horizon, and a flat interval is too narrow far ahead.
     *
     * @param  list<BacktestCase>  $cases  already restricted to comparable cases
     * @param  list<string>  $methods
     * @return array<string, array<int, array{wape: float|null, coverage: float|null}>>
     */
    public function byHorizon(array $cases, array $methods, int $horizon): array
    {
        $result = [];

        foreach ($methods as $name) {
            $rows = [];

            for ($h = 0; $h < $horizon; $h++) {
                $absolute = 0.0;
                $demand = 0.0;
                $inside = 0;
                $checked = 0;

                foreach ($cases as $case) {
                    if (! isset($case['actual'][$h], $case['forecasts'][$name][$h])) {
                        continue;
                    }

                    $value = $case['actual'][$h];
                    $forecast = $case['forecasts'][$name][$h];

                    $absolute += abs($value - $forecast);
                    $demand += $value;

                    $sigma = $case['sigmas'][$name] ?? null;

                    if ($sigma !== null) {
                        $checked++;

                        if ($this->within($value, $forecast, $sigma)) {
                            $inside++;
                        }
                    }
                }

                $rows[$h + 1] = [
                    'wape' => $demand > 0 ? $absolute / $demand : null,
                    'coverage' => $checked > 0 ? $inside / $checked : null,
                ];
            }

            $result[$name] = $rows;
        }

        return $result;
    }

    /**
     * @param  array<int, float>  $train
     * @param  array<int, float>  $actual
     */
    private function sigma(ForecastMethod $method, array $train, array $actual, int $weeks): ?float
    {
        if (count($train) < $method->minimumHistory()) {
            return null;
        }

        try {
            return ForecastAccuracy::rmse($actual, array_values($method->forecast($train, $weeks)));
        } catch (MethodUnavailable) {
            return null;
        }
    }

    /** The engine's interval: the clipped forecast plus or minus z times sigma, never below zero. */
    private function within(float $actual, float $forecast, float $sigma): bool
    {
        $centre = max(0.0, $forecast);

        return $actual >= max(0.0, $centre - self::Z_80 * $sigma)
            && $actual <= $centre + self::Z_80 * $sigma;
    }

    /**
     * @param  array<int, float>  $values
     * @return Spread
     */
    private function spread(array $values): array
    {
        $count = count($values);

        if ($count === 0) {
            return ['mean' => null, 'sd' => null];
        }

        $mean = array_sum($values) / $count;

        if ($count === 1) {
            return ['mean' => $mean, 'sd' => null];
        }

        $squares = 0.0;

        foreach ($values as $value) {
            $squares += ($value - $mean) ** 2;
        }

        return ['mean' => $mean, 'sd' => sqrt($squares / ($count - 1))];
    }
}
