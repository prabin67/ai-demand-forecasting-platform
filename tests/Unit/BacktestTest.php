<?php

use App\Services\Forecasting\Backtest;
use App\Services\Forecasting\ForecastAccuracy;
use App\Services\Forecasting\Methods\NaiveMethod;
use App\Services\Forecasting\Methods\SeasonalNaiveMethod;
use App\Services\Forecasting\MethodSelector;

test('naive scale and MASE are computed from the training data', function () {
    $scale = ForecastAccuracy::naiveScale([1.0, 3.0, 2.0, 4.0]);

    expect($scale)->toEqualWithDelta(5 / 3, 1e-9)
        ->and(ForecastAccuracy::mase([2.0], [3.0], $scale))->toEqualWithDelta(0.6, 1e-9)
        ->and(ForecastAccuracy::naiveScale([5.0, 5.0, 5.0]))->toBeNull()
        ->and(ForecastAccuracy::naiveScale([5.0]))->toBeNull()
        ->and(ForecastAccuracy::mase([1.0], [2.0], null))->toBeNull();
});

test('a backtest forecasts from several origins and never uses weeks after the origin', function () {
    $series = [1 => array_map('floatval', range(1, 40))];

    $cases = (new Backtest)->cases($series, [new NaiveMethod], origins: 3, step: 4, horizon: 12);

    expect($cases)->toHaveCount(3)
        ->and($cases[0]['origin'])->toBe(0)
        // Origin 0: trained on weeks 1..28, so naive repeats 28 and the first actual week is 29.
        ->and($cases[0]['forecasts']['naive'][0])->toBe(28.0)
        ->and($cases[0]['actual'][0])->toBe(29.0)
        // Origin 1 steps back four weeks: trained on 1..24.
        ->and($cases[1]['forecasts']['naive'][0])->toBe(24.0);
});

test('backtest metrics match a hand calculation', function () {
    $backtest = new Backtest;
    $series = [7 => array_map('floatval', range(1, 40))];
    $cases = $backtest->cases($series, [new NaiveMethod], origins: 1, step: 4, horizon: 12);

    $summary = $backtest->summarise($cases, ['naive']);
    $byHorizon = $backtest->byHorizon($cases, ['naive'], 12);

    // Naive repeats 28 while demand climbs to 40: absolute errors 1..12 (sum 78) over demand 29..40 (sum 414).
    expect($summary['naive']['wape']['mean'])->toEqualWithDelta(78 / 414, 1e-9)
        // MASE: mean error 6.5 over a one-step change of 1.
        ->and($summary['naive']['mase']['mean'])->toEqualWithDelta(6.5, 1e-9)
        ->and($byHorizon['naive'][1]['wape'])->toEqualWithDelta(1 / 29, 1e-9)
        ->and($byHorizon['naive'][12]['wape'])->toEqualWithDelta(12 / 40, 1e-9)
        ->and($byHorizon['naive'][12]['wape'])->toBeGreaterThan($byHorizon['naive'][1]['wape']);
});

test('the interval coverage check uses the same rule as the forecast run', function () {
    $backtest = new Backtest;
    $series = [7 => array_map('floatval', range(1, 40))];
    $cases = $backtest->cases($series, [new NaiveMethod], origins: 1, step: 4, horizon: 12);

    // Sigma is the RMSE of the naive forecast for the eight weeks before the origin: errors 1..8.
    $sigma = sqrt((1 + 4 + 9 + 16 + 25 + 36 + 49 + 64) / 8);
    $inside = count(array_filter(range(1, 12), fn (int $h): bool => 28 + $h <= 28 + 1.2816 * $sigma));

    expect($cases[0]['sigmas']['naive'])->toEqualWithDelta($sigma, 1e-9)
        ->and($backtest->summarise($cases, ['naive'])['naive']['coverage'])->toEqualWithDelta($inside / 12, 1e-9);
});

test('a method without enough history for the same cases is left out and reported', function () {
    $backtest = new Backtest;
    $series = [1 => array_fill(0, 40, 10.0)];

    $cases = $backtest->cases($series, [new NaiveMethod, new SeasonalNaiveMethod(100)], origins: 3, step: 2, horizon: 4);
    $set = $backtest->comparable($cases, ['naive', 'seasonal_naive']);

    expect($set['methods'])->toBe(['naive'])
        ->and($set['dropped'])->toBe(['seasonal_naive']);
});

test('a series that is too short produces no cases', function () {
    $cases = (new Backtest)->cases([1 => array_fill(0, 25, 3.0)], [new NaiveMethod], origins: 3, step: 2, horizon: 12);

    expect($cases)->toBe([]);
});

test('the backtest replays the per-product choice the forecast run makes', function () {
    $backtest = new Backtest;
    $cycle = [3 => array_map(fn (int $i): float => [10.0, 20.0, 30.0, 40.0][$i % 4], range(0, 59))];

    $cases = $backtest->cases($cycle, [new NaiveMethod, new SeasonalNaiveMethod(4)], origins: 1, step: 4, horizon: 8);
    $summary = $backtest->summarise($cases, ['naive', 'seasonal_naive', Backtest::APP_SELECTION]);

    // A repeating four-week pattern: seasonal naive is exact on the selection window, naive is not.
    expect($cases[0]['choices'][Backtest::APP_SELECTION])->toBe('seasonal_naive')
        ->and($cases[0]['forecasts'][Backtest::APP_SELECTION])->toBe($cases[0]['forecasts']['seasonal_naive'])
        ->and($summary[Backtest::APP_SELECTION]['wape']['mean'])->toEqualWithDelta(0.0, 1e-9)
        ->and($summary['naive']['wape']['mean'])->toBeGreaterThan(0.1);
});

test('on a tie the method listed first is chosen, and short series skip the replay', function () {
    $backtest = new Backtest;

    $tie = $backtest->cases([1 => array_fill(0, 40, 10.0)], [new NaiveMethod, new SeasonalNaiveMethod(4)], origins: 1, step: 4, horizon: 8);
    $short = $backtest->cases([1 => array_fill(0, 30, 5.0)], [new NaiveMethod], origins: 1, step: 2, horizon: 4);

    expect($tie[0]['choices'][Backtest::APP_SELECTION])->toBe('naive')
        ->and($short)->toHaveCount(1)
        ->and($short[0]['choices'])->toBe([])
        ->and($short[0]['forecasts'])->not->toHaveKey(Backtest::APP_SELECTION);
});

/** One-week forecast of 10 for demand of 10 + $error, with sigma 1. */
function syntheticBacktestCase(int $origin, int $product, float $error): array
{
    return [
        'product' => $product,
        'origin' => $origin,
        'actual' => [10.0 + $error],
        'scale' => null,
        'forecasts' => ['m' => [10.0]],
        'sigmas' => ['m' => 1.0],
        'choices' => [],
    ];
}

test('the calibrated width is the 80% rank of the standardised errors seen', function () {
    $backtest = new Backtest;
    $cases = array_map(fn (int $i): array => syntheticBacktestCase(0, $i, (float) $i), range(1, 20));

    // 20 errors: the finite-sample rank is ceil(21 x 0.8) = 17, so the 17th smallest error.
    expect($backtest->calibrate($cases, ['m'], 1)['m'][1])->toEqualWithDelta(17.0, 1e-9)
        ->and($backtest->calibrate(array_slice($cases, 0, 19), ['m'], 1))->toBe([]);
});

test('calibration learns only from origins older than the ones it is checked on', function () {
    $backtest = new Backtest;
    $cases = [];

    // Origins 0-3 hold huge errors (two scoring origins, two in the gap); 4-7 hold small ones.
    foreach (range(0, 7) as $origin) {
        foreach (range(1, 5) as $product) {
            $cases[] = syntheticBacktestCase($origin, $product, $origin < 4 ? 100.0 : 2.0);
        }
    }

    $check = $backtest->calibrationCheck($cases, ['m'], step: 4, horizon: 12);

    expect($check['test_origins'])->toBe(2)
        ->and($check['calibration_origins'])->toBe(4)
        ->and($check['test_cases'])->toBe(10)
        ->and($check['calibration_cases'])->toBe(20)
        ->and($check['methods']['m']['multipliers'][1])->toEqualWithDelta(2.0, 1e-9);
});

test('a calibrated interval can cover what the flat one misses', function () {
    $backtest = new Backtest;
    $cases = [];

    foreach (range(0, 7) as $origin) {
        foreach (range(1, 5) as $product) {
            $cases[] = syntheticBacktestCase($origin, $product, 2.0);
        }
    }

    $check = $backtest->calibrationCheck($cases, ['m'], step: 4, horizon: 12);

    // An error of 2 sigma is outside 1.28 sigma, inside the learned 2 sigma.
    expect($check['methods']['m']['flat'])->toEqualWithDelta(0.0, 1e-9)
        ->and($check['methods']['m']['calibrated'])->toEqualWithDelta(1.0, 1e-9)
        ->and($backtest->calibrationCheck([syntheticBacktestCase(0, 1, 1.0)], ['m'], step: 4, horizon: 12))->toBeNull();
});

test('each selection rule is scored as a row of its own, on the forecast of the method it chose', function () {
    $backtest = new Backtest;
    $cycle = [1 => array_map(fn (int $i): float => [10.0, 20.0, 30.0, 40.0][$i % 4], range(0, 79))];
    $methods = [new NaiveMethod, new SeasonalNaiveMethod(4)];
    $rules = [Backtest::APP_SELECTION => new MethodSelector, 'select_3x8' => new MethodSelector(3, 8, 4)];

    $cases = $backtest->cases($cycle, $methods, origins: 2, step: 4, horizon: 8, selectors: $rules);

    expect($cases[0]['choices'])->toBe([Backtest::APP_SELECTION => 'seasonal_naive', 'select_3x8' => 'seasonal_naive'])
        ->and($cases[0]['forecasts']['select_3x8'])->toBe($cases[0]['forecasts']['seasonal_naive'])
        ->and($cases[0]['sigmas']['select_3x8'])->toBe($cases[0]['sigmas']['seasonal_naive']);
});

/** One forecast of 10 for demand of 10, with two methods that are off by the given amounts. */
function twoMethodBacktestCase(int $origin, int $product, float $errorA, float $errorB): array
{
    return [
        'product' => $product,
        'origin' => $origin,
        'actual' => [10.0],
        'scale' => null,
        'forecasts' => ['a' => [10.0 + $errorA], 'b' => [10.0 + $errorB]],
        'sigmas' => ['a' => 1.0, 'b' => 1.0],
        'choices' => [],
    ];
}

/** Ten origins: "a" is the better candidate on the older ones, "b" on the newest and in between. */
function finalTestCases(): array
{
    $cases = [];

    foreach (range(0, 9) as $origin) {
        foreach (range(1, 5) as $product) {
            [$a, $b] = match (true) {
                $origin <= 2 => [5.0, 1.0],
                $origin <= 4 => [9.0, 1.0],
                default => [1.0, 5.0],
            };

            $cases[] = twoMethodBacktestCase($origin, $product, $a, $b);
        }
    }

    return $cases;
}

test('the final test chooses on the older origins and scores the newest ones afterwards', function () {
    $result = (new Backtest)->finalTest(finalTestCases(), ['a', 'b'], ['b'], step: 4, horizon: 12);

    // Origins 0-2 are scored, 3-4 are skipped, 5-9 decide.
    expect($result['test_origins'])->toBe(3)
        ->and($result['skipped_origins'])->toBe(2)
        ->and($result['choice_origins'])->toBe(5)
        ->and($result['test_cases'])->toBe(15)
        ->and($result['choice_cases'])->toBe(25)
        ->and($result['chosen'])->toBe('a')
        ->and($result['candidates']['a']['wape']['mean'])->toEqualWithDelta(0.1, 1e-9)
        ->and($result['candidates']['b']['wape']['mean'])->toEqualWithDelta(0.5, 1e-9)
        // On the newest origins the chosen candidate is worse than the reference, and it is reported as it is.
        ->and($result['test']['a']['wape']['mean'])->toEqualWithDelta(0.5, 1e-9)
        ->and($result['test']['b']['wape']['mean'])->toEqualWithDelta(0.1, 1e-9)
        ->and(array_keys($result['test']))->toBe(['a', 'b']);
});

test('nothing in the newest origins or the skipped ones changes the choice', function () {
    $backtest = new Backtest;
    $before = $backtest->finalTest(finalTestCases(), ['a', 'b'], [], step: 4, horizon: 12);

    $changed = array_map(function (array $case): array {
        if ($case['origin'] <= 4) {
            $case['forecasts']['a'] = [510.0];
            $case['forecasts']['b'] = [10.0];
        }

        return $case;
    }, finalTestCases());

    $after = $backtest->finalTest($changed, ['a', 'b'], [], step: 4, horizon: 12);

    expect($after['chosen'])->toBe($before['chosen'])
        ->and($after['candidates'])->toBe($before['candidates'])
        ->and(array_keys($after['test']))->toBe(['a']);
});

test('on a tie the candidate listed first is chosen for the final test', function () {
    $cases = [];

    foreach (range(0, 9) as $origin) {
        foreach (range(1, 3) as $product) {
            $cases[] = twoMethodBacktestCase($origin, $product, 2.0, 2.0);
        }
    }

    $backtest = new Backtest;

    expect($backtest->finalTest($cases, ['b', 'a'], [], step: 4, horizon: 12)['chosen'])->toBe('b')
        ->and($backtest->finalTest($cases, ['a', 'b'], [], step: 4, horizon: 12)['chosen'])->toBe('a');
});

test('the final test needs origins to split, candidates to choose from, and lists each row once', function () {
    $backtest = new Backtest;
    $three = array_map(fn (int $origin): array => twoMethodBacktestCase($origin, 1, 1.0, 2.0), range(0, 2));

    expect($backtest->finalTest($three, ['a', 'b'], [], step: 4, horizon: 12))->toBeNull()
        ->and($backtest->finalTest([], ['a'], [], step: 4, horizon: 12))->toBeNull()
        ->and($backtest->finalTest(finalTestCases(), [], [], step: 4, horizon: 12))->toBeNull()
        ->and(array_keys($backtest->finalTest(finalTestCases(), ['a', 'b'], ['a', 'b'], step: 4, horizon: 12)['test']))->toBe(['a', 'b']);
});
