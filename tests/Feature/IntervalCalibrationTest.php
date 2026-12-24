<?php

use App\Enums\ForecastRunStatus;
use App\Enums\InventoryTransactionType as Type;
use App\Models\DemandForecast;
use App\Models\ForecastRun;
use App\Models\ForecastRunProduct;
use App\Models\InventoryTransaction;
use App\Models\Organization;
use App\Models\Product;
use App\Models\Warehouse;
use App\Services\Forecasting\ForecastEngine;
use Illuminate\Support\Facades\DB;

/** One product whose weekly sales alternate between 2 and 20, so its forecast has a real error to widen. */
function seedAlternatingSales(Organization $org): void
{
    $warehouse = Warehouse::factory()->create(['organization_id' => $org->id]);
    $product = Product::factory()->create(['organization_id' => $org->id]);

    for ($i = 1; $i <= 40; $i++) {
        InventoryTransaction::factory()->create([
            'organization_id' => $org->id,
            'product_id' => $product->id,
            'warehouse_id' => $warehouse->id,
            'type' => Type::Sale,
            'quantity_change' => -($i % 2 === 0 ? 2 : 20),
            'occurred_at' => now()->startOfWeek()->subWeeks($i)->addDays(2),
        ]);
    }
}

function runCalibrationForecast(Organization $org): ForecastRun
{
    $run = new ForecastRun([
        'status' => ForecastRunStatus::Pending,
        'granularity' => 'weekly',
        'horizon_periods' => 12,
        'holdout_periods' => 8,
    ]);
    $run->organization_id = $org->id;
    $run->save();

    app(ForecastEngine::class)->run($run);

    return $run->fresh();
}

/** @param array<int, float> $multipliers */
function storeCalibration(int $organizationId, array $multipliers, int $holdout = 8): int
{
    return DB::table('interval_calibrations')->insertGetId([
        'organization_id' => $organizationId,
        'multipliers' => json_encode($multipliers),
        'level' => 0.8,
        'holdout_periods' => $holdout,
        'horizon_periods' => 12,
        'origins' => 10,
        'step_weeks' => 4,
        'forecasts_used' => 100,
        'rule' => 'test',
        'methods' => json_encode([]),
        'python_status' => 'disabled',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

/**
 * How many sigma the upper bound lies above the forecast, week by week.
 *
 * @return list<float>
 */
function intervalWidths(ForecastRun $run): array
{
    $sigma = (float) ForecastRunProduct::where('forecast_run_id', $run->id)->firstOrFail()->demand_std;

    return DemandForecast::where('forecast_run_id', $run->id)
        ->orderBy('period_start')
        ->get()
        ->map(fn (DemandForecast $row): float => ((float) $row->upper_bound - (float) $row->forecast_quantity) / $sigma)
        ->all();
}

beforeEach(function () {
    $this->org = Organization::factory()->create();
    seedAlternatingSales($this->org);
});

test('without a calibration the interval is the flat 1.28 sigma at every week', function () {
    $run = runCalibrationForecast($this->org);
    $widths = intervalWidths($run);

    expect($widths)->toHaveCount(12)
        ->and($run->parameters['interval_calibration_id'])->toBeNull();

    foreach ($widths as $width) {
        expect($width)->toEqualWithDelta(1.2816, 0.02);
    }
});

test('a calibrated curve sets the width week by week and is recorded on the run', function () {
    // Two sigma for weeks 1 to 4, three sigma from week 5 on.
    $id = storeCalibration($this->org->id, [1 => 2.0, 5 => 3.0]);

    $run = runCalibrationForecast($this->org);
    $widths = intervalWidths($run);

    foreach (range(0, 3) as $week) {
        expect($widths[$week])->toEqualWithDelta(2.0, 0.02);
    }

    foreach (range(4, 11) as $week) {
        expect($widths[$week])->toEqualWithDelta(3.0, 0.02);
    }

    expect($run->parameters['interval_calibration_id'])->toBe($id);
});

test('the newest calibration is the one used', function () {
    storeCalibration($this->org->id, [1 => 2.0]);
    $newest = storeCalibration($this->org->id, [1 => 2.5]);

    $run = runCalibrationForecast($this->org);

    foreach (intervalWidths($run) as $width) {
        expect($width)->toEqualWithDelta(2.5, 0.02);
    }

    expect($run->parameters['interval_calibration_id'])->toBe($newest);
});

test('a curve is never used for another organization or another holdout', function () {
    $other = Organization::factory()->create();

    storeCalibration($other->id, [1 => 9.0]);
    storeCalibration($this->org->id, [1 => 9.0], holdout: 6);

    $run = runCalibrationForecast($this->org);

    foreach (intervalWidths($run) as $width) {
        expect($width)->toEqualWithDelta(1.2816, 0.02);
    }

    expect($run->parameters['interval_calibration_id'])->toBeNull();
});

test('a stored curve that cannot be read falls back to the flat interval', function () {
    DB::table('interval_calibrations')->insert([
        'organization_id' => $this->org->id,
        'multipliers' => json_encode(['x' => 'a', '0' => 1.0]),
        'holdout_periods' => 8,
        'horizon_periods' => 12,
        'origins' => 10,
        'step_weeks' => 4,
        'forecasts_used' => 0,
        'rule' => 'test',
        'methods' => json_encode([]),
        'python_status' => 'disabled',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $run = runCalibrationForecast($this->org);

    foreach (intervalWidths($run) as $width) {
        expect($width)->toEqualWithDelta(1.2816, 0.02);
    }
});
