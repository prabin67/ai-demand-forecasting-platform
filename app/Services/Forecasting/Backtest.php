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
 *     sigmas: array<string, float|null>,
 *     selected: string|null
 * }
 * @phpstan-type Spread array{mean: float|null, sd: float|null}
 * @phpstan-type Calibration array{
 *     multipliers: array<int, float>,
 *     flat: float|null,
 *     calibrated: float|null,
 *     flat_by_horizon: array<int, float|null>,
 *     calibrated_by_horizon: array<int, float|null>
 * }
 */
class Backtest
{
    /** Training weeks a method needs before the calibration window (same rule as the engine). */
    public const MIN_TRAIN = 12;

    /** z-score for an 80% interval (same value the engine uses). */
    public const Z_80 = 1.2816;

    /** The name under which the app's own per-product choice is scored next to the single methods. */
    public const APP_SELECTION = 'app_selection';

    /**
     * Forecast from several past origins and keep every forecast next to the
     * actual demand. Origin 0 is the most recent one that still leaves
     * $horizon weeks to check against; each later origin steps back $step weeks.
     *
     * For the interval check, sigma is measured the way the engine measures it:
     * the RMSE of the method's forecast for the $calibration weeks before the origin.
     *
     * The app's own rule is replayed too: at each origin it picks, per product, the
     * method with the lowest error on the $calibration weeks before that window, then
     * uses that method's forecast. That forecast is scored as APP_SELECTION.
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
                // The window the app compares methods on needs its own training weeks before it.
                $canSelect = $origin >= self::MIN_TRAIN + 2 * $calibration;
                $selectionTrain = $canSelect ? array_slice($train, 0, $origin - 2 * $calibration) : [];
                $selectionActual = $canSelect ? array_slice($train, $origin - 2 * $calibration, $calibration) : [];

                $forecasts = [];
                $sigmas = [];
                $selectionError = [];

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

                    if ($canSelect) {
                        $selectionError[$method->name()] = $this->selectionError($method, $selectionTrain, $selectionActual, $calibration);
                    }
                }

                if ($forecasts === []) {
                    continue;
                }

                // Strictly lower, so on a tie the method listed first wins.
                $selected = null;
                $lowest = INF;

                foreach ($methods as $method) {
                    $error = $selectionError[$method->name()] ?? null;

                    if ($error !== null && $error < $lowest) {
                        $selected = $method->name();
                        $lowest = $error;
                    }
                }

                if ($selected !== null) {
                    $forecasts[self::APP_SELECTION] = $forecasts[$selected];
                    $sigmas[self::APP_SELECTION] = $sigmas[$selected];
                }

                $cases[] = [
                    'product' => (int) $productId,
                    'origin' => $k,
                    'actual' => $actual,
                    'scale' => ForecastAccuracy::naiveScale($train),
                    'forecasts' => $forecasts,
                    'sigmas' => $sigmas,
                    'selected' => $selected,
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
     * How far apart the interval should be at each horizon. For every method and
     * every week ahead it takes the errors the backtest actually saw, divides each
     * by its sigma, and keeps the $level quantile (split-conformal rank). Multiplying
     * sigma by that number gives an interval that caught $level of the past errors.
     * A method or horizon with fewer than $minimum errors gets no entry, and the
     * caller should fall back to the flat z.
     *
     * @param  list<BacktestCase>  $cases
     * @param  list<string>  $methods
     * @return array<string, array<int, float>> method => week ahead (from 1) => multiplier of sigma
     */
    public function calibrate(array $cases, array $methods, int $horizon, float $level = 0.8, int $minimum = 20): array
    {
        $result = [];

        foreach ($methods as $name) {
            for ($h = 0; $h < $horizon; $h++) {
                $scores = [];

                foreach ($cases as $case) {
                    $sigma = $case['sigmas'][$name] ?? null;

                    if ($sigma === null || $sigma <= 0 || ! isset($case['actual'][$h], $case['forecasts'][$name][$h])) {
                        continue;
                    }

                    $scores[] = abs($case['actual'][$h] - max(0.0, $case['forecasts'][$name][$h])) / $sigma;
                }

                if (count($scores) >= $minimum) {
                    $result[$name][$h + 1] = $this->quantile($scores, $level);
                }
            }
        }

        return $result;
    }

    /**
     * Does calibrating help on weeks the calibration never saw? The newest origins
     * are only used to score; the multipliers come from older origins whose whole
     * forecast window ended before the earliest scoring origin, so nothing the
     * calibration learned from lies in the scored period. Coverage is reported
     * with the flat rule and with the calibrated one.
     *
     * Returns null when the origins cannot be split that way.
     *
     * @param  list<BacktestCase>  $cases
     * @param  list<string>  $methods
     * @return array{test_origins: int, calibration_origins: int, test_cases: int, calibration_cases: int, methods: array<string, Calibration>}|null
     */
    public function calibrationCheck(array $cases, array $methods, int $step, int $horizon, float $level = 0.8): ?array
    {
        if ($cases === []) {
            return null;
        }

        $last = max(array_column($cases, 'origin'));
        $testOrigins = max(1, intdiv($last + 1, 3));
        // Origin k forecasts weeks that end k x step weeks before the data ends. The
        // oldest scoring origin starts its forecast window $horizon weeks further
        // back than the newest one's end, so calibration origins must lie at least
        // ceil(horizon / step) origins beyond the scoring ones.
        $firstCalibration = $testOrigins - 1 + intdiv($horizon + $step - 1, $step);

        $test = array_values(array_filter($cases, fn (array $case): bool => $case['origin'] < $testOrigins));
        $older = array_values(array_filter($cases, fn (array $case): bool => $case['origin'] >= $firstCalibration));

        if ($test === [] || $older === []) {
            return null;
        }

        $multipliers = $this->calibrate($older, $methods, $horizon, $level);
        $result = [];

        foreach ($methods as $name) {
            $own = $multipliers[$name] ?? [];

            [$flatByHorizon, $flat] = $this->coverage($test, $name, $horizon, []);
            [$calibratedByHorizon, $calibrated] = $this->coverage($test, $name, $horizon, $own);

            $result[$name] = [
                'multipliers' => $own,
                'flat' => $flat,
                'calibrated' => $calibrated,
                'flat_by_horizon' => $flatByHorizon,
                'calibrated_by_horizon' => $calibratedByHorizon,
            ];
        }

        return [
            'test_origins' => $testOrigins,
            'calibration_origins' => $last + 1 - $firstCalibration,
            'test_cases' => count($test),
            'calibration_cases' => count($older),
            'methods' => $result,
        ];
    }

    /**
     * Share of actual weeks inside the interval, by week ahead and overall.
     *
     * @param  list<BacktestCase>  $cases
     * @param  array<int, float>  $multipliers  week ahead => multiplier; missing weeks use the flat z
     * @return array{0: array<int, float|null>, 1: float|null}
     */
    private function coverage(array $cases, string $name, int $horizon, array $multipliers): array
    {
        $byHorizon = [];
        $insideAll = 0;
        $checkedAll = 0;

        for ($h = 0; $h < $horizon; $h++) {
            $inside = 0;
            $checked = 0;

            foreach ($cases as $case) {
                $sigma = $case['sigmas'][$name] ?? null;

                if ($sigma === null || ! isset($case['actual'][$h], $case['forecasts'][$name][$h])) {
                    continue;
                }

                $checked++;

                if ($this->within($case['actual'][$h], $case['forecasts'][$name][$h], $sigma, $multipliers[$h + 1] ?? self::Z_80)) {
                    $inside++;
                }
            }

            $byHorizon[$h + 1] = $checked > 0 ? $inside / $checked : null;
            $insideAll += $inside;
            $checkedAll += $checked;
        }

        return [$byHorizon, $checkedAll > 0 ? $insideAll / $checkedAll : null];
    }

    /**
     * The value below which $level of the scores fall, using the finite-sample
     * rank ceil((n + 1) x level) that split-conformal prediction uses.
     *
     * @param  array<int, float>  $scores
     */
    private function quantile(array $scores, float $level): float
    {
        sort($scores);
        $count = count($scores);
        $rank = (int) ceil(($count + 1) * $level);

        return $scores[min($rank, $count) - 1];
    }

    /**
     * Mean absolute error of the method on the selection window, or null when it
     * cannot run there. This is the number the engine compares to pick a method.
     *
     * @param  array<int, float>  $train
     * @param  array<int, float>  $actual
     */
    private function selectionError(ForecastMethod $method, array $train, array $actual, int $weeks): ?float
    {
        if (count($train) < $method->minimumHistory()) {
            return null;
        }

        try {
            return ForecastAccuracy::mae($actual, array_values($method->forecast($train, $weeks)));
        } catch (MethodUnavailable) {
            return null;
        }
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
    private function within(float $actual, float $forecast, float $sigma, float $z = self::Z_80): bool
    {
        $centre = max(0.0, $forecast);

        return $actual >= max(0.0, $centre - $z * $sigma)
            && $actual <= $centre + $z * $sigma;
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
