<?php

use App\Services\Forecasting\ForecastEngine;
use App\Services\Forecasting\Methods\ForecastMethod;
use App\Services\Forecasting\Methods\RemoteMethod;
use Illuminate\Support\Facades\Http;

/**
 * @return array<int, string>
 */
function offeredMethodNames(): array
{
    return array_map(
        fn (ForecastMethod $method): string => $method->name(),
        app(ForecastEngine::class)->methods(),
    );
}

beforeEach(function () {
    config([
        'forecasting.python.enabled' => true,
        'forecasting.python.url' => 'http://forecast.test',
    ]);
});

it('lists gradient boosting with the fewest weeks it needs', function () {
    expect(RemoteMethod::catalogue())->toHaveKey('gradient_boosting', 52);
});

it('offers gradient boosting when the service says it has it', function () {
    Http::fake(['forecast.test/health' => Http::response([
        'status' => 'ok',
        'methods' => ['holt_damped', 'gradient_boosting'],
    ])]);

    expect(offeredMethodNames())->toContain('gradient_boosting');
});

it('does not offer gradient boosting when the service does not have it', function () {
    Http::fake(['forecast.test/health' => Http::response([
        'status' => 'ok',
        'methods' => ['holt_damped', 'arima_fourier'],
    ])]);

    expect(offeredMethodNames())->not->toContain('gradient_boosting');
});
