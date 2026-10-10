<?php

use App\Services\Forecasting\ForecastAccuracy;
use App\Services\Forecasting\Methods\ExponentialSmoothingMethod;
use App\Services\Forecasting\Methods\MovingAverageMethod;
use App\Services\Forecasting\Methods\NaiveMethod;
use App\Services\Forecasting\Methods\SeasonalNaiveMethod;

test('naive repeats the last observation', function () {
    expect((new NaiveMethod())->forecast([1, 2, 3], 3))->toBe([3.0, 3.0, 3.0]);
});

test('moving average uses only the most recent window', function () {
    expect((new MovingAverageMethod(4))->forecast([1, 2, 3, 4, 5, 6], 2))->toBe([4.5, 4.5]);
});

test('seasonal naive repeats the previous season', function () {
    $forecast = (new SeasonalNaiveMethod(4))->forecast([1, 2, 3, 4, 5, 6, 7, 8], 6);

    expect($forecast)->toBe([5.0, 6.0, 7.0, 8.0, 5.0, 6.0]);
});

test('seasonal naive refuses a history shorter than one season', function () {
    (new SeasonalNaiveMethod(52))->forecast(range(1, 10), 4);
})->throws(InvalidArgumentException::class);

test('exponential smoothing returns the level of a constant series', function () {
    $forecast = (new ExponentialSmoothingMethod())->forecast(array_fill(0, 20, 7.0), 3);

    expect($forecast[0])->toEqualWithDelta(7.0, 0.0001)
        ->and($forecast)->toHaveCount(3);
});

test('exponential smoothing follows a level shift', function () {
    $history = array_merge(array_fill(0, 20, 5.0), array_fill(0, 20, 10.0));

    expect((new ExponentialSmoothingMethod())->forecast($history, 1)[0])->toBeGreaterThan(9.0);
});

test('accuracy metrics are computed correctly', function () {
    expect(ForecastAccuracy::mae([10, 10], [8, 12]))->toBe(2.0)
        ->and(ForecastAccuracy::wape([10, 10], [8, 12]))->toBe(0.2)
        ->and(ForecastAccuracy::bias([10, 10], [8, 12]))->toBe(0.0)
        ->and(ForecastAccuracy::bias([10, 10], [12, 12]))->toBe(2.0)
        ->and(ForecastAccuracy::rmse([10, 10], [8, 12]))->toBe(2.0);
});

test('wape is undefined when there was no demand', function () {
    expect(ForecastAccuracy::wape([0, 0], [1, 1]))->toBeNull();
});