<?php

use App\Services\Forecasting\Backtest;
use App\Services\Forecasting\ForecastAccuracy;
use App\Services\Forecasting\Methods\NaiveMethod;
use App\Services\Forecasting\Methods\SeasonalNaiveMethod;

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
