<?php

namespace App\Services\Forecasting;

use App\Services\Forecasting\Methods\ForecastMethod;
use App\Services\Forecasting\Methods\MethodUnavailable;
use Closure;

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
 *     choices: array<string, string>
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
    public const Z_80 = IntervalCurve::Z_80;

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
     * Each selector is a rule for choosing one method per product. At every origin
     * the rule sees only the weeks before it, chooses, and the chosen method's
     * forecast is stored under the rule's name, so a rule is scored like a method.
     * With no selectors given, the app's current rule is replayed as APP_SELECTION.
     * $calibration is also the holdout the rules leave untouched, as in the engine.
     *
     * The same forecast is asked for many times (by the origin, the sigma and every
     * rule's windows), so answers are kept for the duration of the call.
     *
     * @param  array<int, array<int|string, float>>  $series  product id => weekly demand, oldest first
     * @param  array<ForecastMethod>  $methods  simplest first
     * @param  array<string, MethodSelector>|null  $selectors  row name => rule
     * @return list<BacktestCase>
     */
    public function cases(array $series, array $methods, int $origins, int $step, int $horizon, int $calibration = 8, ?array $selectors = null): array
    {
        $selectors ??= [self::APP_SELECTION => new MethodSelector];
        $cases = [];

        foreach ($series as $productId => $weeks) {
            $values = array_values($weeks);
            $count = count($values);
            $remembered = [];
            $forecast = $this->rememberingForecast($productId, $remembered);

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
                    $predicted = $forecast($method, $train, $horizon);

                    if ($predicted === null) {
                        continue;
                    }

                    $forecasts[$method->name()] = $predicted;
                    $sigmas[$method->name()] = $this->sigma($forecast, $method, $calibrationTrain, $calibrationActual, $calibration);
                }

                if ($forecasts === []) {
                    continue;
                }

                $choices = [];

                foreach ($selectors as $row => $selector) {
                    $choice = $selector->choose($train, $methods, $calibration, $forecast);
                    $name = $choice === null ? null : $choice['method']->name();

                    if ($name !== null && isset($forecasts[$name])) {
                        $forecasts[$row] = $forecasts[$name];
                        $sigmas[$row] = $sigmas[$name];
                        $choices[$row] = $name;
                    }
                }

                $cases[] = [
                    'product' => (int) $productId,
                    'origin' => $k,
                    'actual' => $actual,
                    'scale' => ForecastAccuracy::naiveScale($train),
                    'forecasts' => $forecasts,
                    'sigmas' => $sigmas,
                    'choices' => $choices,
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
     * caller should fall back to the flat z. The curve is smoothed across weeks and
     * never narrows with distance, so what is checked here is what would be used.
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

            if (isset($result[$name])) {
                $result[$name] = $this->shape($result[$name]);
            }
        }

        return $result;
    }

    /**
     * A measured curve is noisy from one week to the next, and an interval should
     * not get narrower with distance. Each week is averaged with its neighbours,
     * then held at the widest value seen so far.
     *
     * @param  array<int, float>  $curve  week ahead => multiple of sigma
     * @return array<int, float>
     */
    private function shape(array $curve): array
    {
        ksort($curve);
        $weeks = array_keys($curve);
        $values = array_values($curve);
        $last = count($values) - 1;
        $widest = 0.0;
        $shaped = [];

        foreach ($weeks as $i => $week) {
            $near = array_slice($values, max(0, $i - 1), min($last, $i + 1) - max(0, $i - 1) + 1);
            $widest = max($widest, array_sum($near) / count($near));
            $shaped[$week] = $widest;
        }

        return $shaped;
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
        $split = $this->split($cases, $step, $horizon);

        if ($split === null) {
            return null;
        }

        $test = $split['test'];
        $older = $split['older'];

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
            'test_origins' => $split['test_origins'],
            'calibration_origins' => $split['last'] + 1 - $split['first_older'],
            'test_cases' => count($test),
            'calibration_cases' => count($older),
            'methods' => $result,
        ];
    }

    /**
     * A final test that nothing was chosen or learned from. The newest origins are
     * kept aside. Each candidate (a single method, or a rule for choosing a method
     * per product) is scored on the older origins only, the best one is picked, and
     * only then are the newest origins scored, once. Origins between the two groups
     * are skipped, so no week that the newest origins forecast was seen when choosing.
     * This is the same split the interval calibration uses.
     *
     * The references (other single methods, the rule the app uses) are scored on the
     * newest origins next to the chosen candidate, for comparison. They play no part
     * in the choice. On a tie the candidate listed first is chosen.
     *
     * Returns null when the origins cannot be split that way, or no candidate has a score.
     *
     * @param  list<BacktestCase>  $cases  already restricted to comparable cases
     * @param  list<string>  $candidates  rows to choose from, in order of preference
     * @param  list<string>  $references  rows also reported on the newest origins
     * @return array{test_origins: int, choice_origins: int, skipped_origins: int, test_cases: int, choice_cases: int, candidates: array<string, array{wape: Spread, mase: Spread, coverage: float|null}>, chosen: string, test: array<string, array{wape: Spread, mase: Spread, coverage: float|null}>}|null
     */
    public function finalTest(array $cases, array $candidates, array $references, int $step, int $horizon): ?array
    {
        $split = $this->split($cases, $step, $horizon);

        if ($split === null || $candidates === []) {
            return null;
        }

        $choice = $this->summarise($split['older'], $candidates);
        $chosen = null;
        $best = INF;

        foreach ($candidates as $name) {
            $error = $choice[$name]['wape']['mean'];

            // Strictly lower, so on a tie the candidate listed first keeps the win.
            if ($error !== null && $error < $best) {
                $chosen = $name;
                $best = $error;
            }
        }

        if ($chosen === null) {
            return null;
        }

        // Scored only now that the choice is made.
        $rows = array_values(array_unique([$chosen, ...$references]));

        return [
            'test_origins' => $split['test_origins'],
            'choice_origins' => $split['last'] + 1 - $split['first_older'],
            'skipped_origins' => $split['first_older'] - $split['test_origins'],
            'test_cases' => count($split['test']),
            'choice_cases' => count($split['older']),
            'candidates' => $choice,
            'chosen' => $chosen,
            'test' => $this->summarise($split['test'], $rows),
        ];
    }

    /**
     * The newest third of the origins are for scoring; the older ones may be learned
     * from or chosen on. Origin k forecasts weeks that end k x step weeks before the
     * data ends. The oldest scoring origin starts its forecast window $horizon weeks
     * further back than the newest one's end, so the older origins must lie at least
     * ceil(horizon / step) origins beyond the scoring ones.
     *
     * @param  list<BacktestCase>  $cases
     * @return array{last: int, test_origins: int, first_older: int, test: list<BacktestCase>, older: list<BacktestCase>}|null
     */
    private function split(array $cases, int $step, int $horizon): ?array
    {
        if ($cases === []) {
            return null;
        }

        $last = max(array_column($cases, 'origin'));
        $testOrigins = max(1, intdiv($last + 1, 3));
        $firstOlder = $testOrigins - 1 + intdiv($horizon + $step - 1, $step);

        $test = array_values(array_filter($cases, fn (array $case): bool => $case['origin'] < $testOrigins));
        $older = array_values(array_filter($cases, fn (array $case): bool => $case['origin'] >= $firstOlder));

        if ($test === [] || $older === []) {
            return null;
        }

        return [
            'last' => $last,
            'test_origins' => $testOrigins,
            'first_older' => $firstOlder,
            'test' => $test,
            'older' => $older,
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
     * A forecast function that answers from memory when the same method has
     * already forecast the same weeks of the same product. A training series is
     * always a prefix of the product's history, so its length identifies it.
     *
     * @param  array<string, array<int, float>|null>  $remembered
     * @return Closure(ForecastMethod, array<int, float>, int): (array<int, float>|null)
     */
    private function rememberingForecast(int|string $productId, array &$remembered): Closure
    {
        return function (ForecastMethod $method, array $train, int $weeks) use ($productId, &$remembered): ?array {
            $key = $productId.'|'.$method->name().'|'.count($train).'|'.$weeks;

            if (! array_key_exists($key, $remembered)) {
                $remembered[$key] = $this->attempt($method, $train, $weeks);
            }

            return $remembered[$key];
        };
    }

    /**
     * @param  array<int, float>  $train
     * @return array<int, float>|null
     */
    private function attempt(ForecastMethod $method, array $train, int $weeks): ?array
    {
        if (count($train) < $method->minimumHistory()) {
            return null;
        }

        try {
            return array_values($method->forecast($train, $weeks));
        } catch (MethodUnavailable) {
            return null;
        }
    }

    /**
     * RMSE of the method's forecast of the weeks just before the origin, which is
     * the sigma the forecast run puts around its forecasts.
     *
     * @param  Closure(ForecastMethod, array<int, float>, int): (array<int, float>|null)  $forecast
     * @param  array<int, float>  $train
     * @param  array<int, float>  $actual
     */
    private function sigma(Closure $forecast, ForecastMethod $method, array $train, array $actual, int $weeks): ?float
    {
        $predicted = $forecast($method, $train, $weeks);

        return $predicted === null ? null : ForecastAccuracy::rmse($actual, $predicted);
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
