<?php

use App\Enums\ForecastRunStatus;
use App\Enums\InventoryTransactionType as Type;
use App\Models\ForecastRun;
use App\Models\ForecastRunProduct;
use App\Models\InventoryTransaction;
use App\Models\Organization;
use App\Models\Product;
use App\Models\Warehouse;
use App\Services\Forecasting\ForecastEngine;
use App\Services\Forecasting\Methods\MethodUnavailable;
use App\Services\Forecasting\PythonForecastClient;
use Illuminate\Support\Facades\Http;

function offeredMethods(): array
{
    return array_map(fn ($m) => $m->name(), app(ForecastEngine::class)->methods());
}

beforeEach(function () {
    config([
        'forecasting.python.enabled' => true,
        'forecasting.python.url' => 'http://forecast.test',
        'forecasting.python.token' => null,
    ]);
});

test('the client returns the forecast the service sends', function () {
    Http::fake(['forecast.test/forecast' => Http::response(['forecast' => [1, 2, 3]])]);

    expect(app(PythonForecastClient::class)->forecast('holt_damped', [1.0, 2.0], 3))->toBe([1.0, 2.0, 3.0]);
});

test('a 422 from the service means the method is unavailable', function () {
    Http::fake(['forecast.test/forecast' => Http::response(['detail' => 'Needs more history.'], 422)]);

    app(PythonForecastClient::class)->forecast('arima_fourier', [1.0], 3);
})->throws(MethodUnavailable::class, 'Needs more history.');

test('a wrong number of periods is treated as a service error', function () {
    Http::fake(['forecast.test/forecast' => Http::response(['forecast' => [1, 2]])]);

    app(PythonForecastClient::class)->forecast('holt_damped', [1.0, 2.0], 3);
})->throws(RuntimeException::class);

test('the token is sent when configured', function () {
    config(['forecasting.python.token' => 'secret']);

    Http::fake(['forecast.test/health' => Http::response(['status' => 'ok', 'methods' => []])]);

    app(PythonForecastClient::class)->health();

    Http::assertSent(fn ($request) => $request->hasHeader('X-Service-Token', 'secret'));
});

test('only the python methods the service offers are used', function () {
    Http::fake(['forecast.test/health' => Http::response(['status' => 'ok', 'methods' => ['holt_damped', 'arima_fourier']])]);

    expect(offeredMethods())->toContain('holt_damped', 'arima_fourier')
        ->not->toContain('holt_winters');
});

test('an unreachable service falls back to the php methods', function () {
    Http::fake(['forecast.test/health' => Http::response('down', 500)]);

    expect(offeredMethods())->toBe(['naive', 'moving_average', 'exponential_smoothing', 'seasonal_naive']);
});

test('nothing is sent when the service is disabled', function () {
    config(['forecasting.python.enabled' => false]);

    Http::fake();

    expect(offeredMethods())->toHaveCount(4);

    Http::assertNothingSent();
});

test('a run completes when the service cannot fit a series', function () {
    Http::fake([
        'forecast.test/health' => Http::response(['status' => 'ok', 'methods' => ['holt_damped', 'holt_winters', 'arima_fourier']]),
        'forecast.test/forecast' => Http::response(['detail' => 'Could not be fitted.'], 422),
    ]);

    $org = Organization::factory()->create();
    $warehouse = Warehouse::factory()->create(['organization_id' => $org->id]);
    $product = Product::factory()->create(['organization_id' => $org->id]);

    for ($i = 1; $i <= 40; $i++) {
        InventoryTransaction::factory()->create([
            'organization_id' => $org->id,
            'product_id' => $product->id,
            'warehouse_id' => $warehouse->id,
            'type' => Type::Sale,
            'quantity_change' => -10,
            'occurred_at' => now()->startOfWeek()->subWeeks($i)->addDays(2),
        ]);
    }

    $run = new ForecastRun([
        'status' => ForecastRunStatus::Pending,
        'granularity' => 'weekly',
        'horizon_periods' => 12,
        'holdout_periods' => 8,
    ]);
    $run->organization_id = $org->id;
    $run->save();

    app(ForecastEngine::class)->run($run);

    $run->refresh();

    expect($run->status)->toBe(ForecastRunStatus::Completed)
        ->and($run->parameters['python_service'])->toBe('available')
        ->and(ForecastRunProduct::first()->selected_model)->toBe('naive');
});
