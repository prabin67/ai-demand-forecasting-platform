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

function seedWeeklySales(Organization $org, Warehouse $warehouse, Product $product, int $weeks, float $perWeek): void
{
    for ($i = 1; $i <= $weeks; $i++) {
        InventoryTransaction::factory()->create([
            'organization_id' => $org->id,
            'product_id' => $product->id,
            'warehouse_id' => $warehouse->id,
            'type' => Type::Sale,
            'quantity_change' => -$perWeek,
            'occurred_at' => now()->startOfWeek()->subWeeks($i)->addDays(2),
        ]);
    }
}

function newForecastRun(Organization $org): ForecastRun
{
    $run = new ForecastRun([
        'status' => ForecastRunStatus::Pending,
        'granularity' => 'weekly',
        'horizon_periods' => 12,
        'holdout_periods' => 8,
    ]);
    $run->organization_id = $org->id;
    $run->save();

    return $run;
}

beforeEach(function () {
    $this->org = Organization::factory()->create();
    $this->warehouse = Warehouse::factory()->create(['organization_id' => $this->org->id]);
    $this->engine = app(ForecastEngine::class);
});

test('a steady product is forecast at its steady rate', function () {
    $product = Product::factory()->create(['organization_id' => $this->org->id]);
    seedWeeklySales($this->org, $this->warehouse, $product, 40, 10);

    $run = newForecastRun($this->org);
    $this->engine->run($run);

    $run->refresh();

    expect($run->status)->toBe(ForecastRunStatus::Completed)
        ->and($run->products_forecasted)->toBe(1)
        ->and(DemandForecast::count())->toBe(12);

    $first = DemandForecast::orderBy('period_start')->first();

    expect((float) $first->forecast_quantity)->toBe(10.0)
        ->and($first->period_start->toDateString())->toBe(now()->startOfWeek()->toDateString());
});

test('the simplest method wins a tie', function () {
    $product = Product::factory()->create(['organization_id' => $this->org->id]);
    seedWeeklySales($this->org, $this->warehouse, $product, 40, 10);

    $this->engine->run(newForecastRun($this->org));

    expect(ForecastRunProduct::first()->selected_model)->toBe('naive');
});

test('a product with too little history is skipped', function () {
    $enough = Product::factory()->create(['organization_id' => $this->org->id]);
    $tooShort = Product::factory()->create(['organization_id' => $this->org->id]);

    seedWeeklySales($this->org, $this->warehouse, $enough, 40, 10);
    seedWeeklySales($this->org, $this->warehouse, $tooShort, 10, 10);

    $run = newForecastRun($this->org);
    $this->engine->run($run);

    $run->refresh();

    expect($run->products_forecasted)->toBe(1)
        ->and($run->products_skipped)->toBe(1);
});

test('forecast bounds bracket the forecast and never go negative', function () {
    $product = Product::factory()->create(['organization_id' => $this->org->id]);

    for ($i = 1; $i <= 40; $i++) {
        InventoryTransaction::factory()->create([
            'organization_id' => $this->org->id,
            'product_id' => $product->id,
            'warehouse_id' => $this->warehouse->id,
            'type' => Type::Sale,
            'quantity_change' => -($i % 2 === 0 ? 2 : 20),
            'occurred_at' => now()->startOfWeek()->subWeeks($i)->addDays(2),
        ]);
    }

    $this->engine->run(newForecastRun($this->org));

    DemandForecast::all()->each(function ($f) {
        expect((float) $f->lower_bound)->toBeGreaterThanOrEqual(0.0)
            ->and((float) $f->lower_bound)->toBeLessThanOrEqual((float) $f->forecast_quantity)
            ->and((float) $f->upper_bound)->toBeGreaterThanOrEqual((float) $f->forecast_quantity);
    });
});

test('another organizations sales are never forecast', function () {
    $other = Organization::factory()->create();
    $otherWarehouse = Warehouse::factory()->create(['organization_id' => $other->id]);
    $otherProduct = Product::factory()->create(['organization_id' => $other->id]);

    seedWeeklySales($other, $otherWarehouse, $otherProduct, 40, 10);

    $run = newForecastRun($this->org);
    $this->engine->run($run);

    expect($run->fresh()->products_forecasted)->toBe(0)
        ->and(DemandForecast::count())->toBe(0);
});

test('the run records accuracy and which methods were chosen', function () {
    $product = Product::factory()->create(['organization_id' => $this->org->id]);
    seedWeeklySales($this->org, $this->warehouse, $product, 40, 10);

    $run = newForecastRun($this->org);
    $this->engine->run($run);

    $metrics = $run->fresh()->metrics;

        expect($metrics['overall_wape'])->toEqual(0)
        ->and($metrics['model_wins'])->toHaveKey('naive');
});

test('accuracy is measured on weeks that were not used to choose the method', function () {
    $product = Product::factory()->create(['organization_id' => $this->org->id]);

    // 32 steady weeks, then a jump in the latest 8 that no method could have seen coming.
    for ($i = 1; $i <= 40; $i++) {
        InventoryTransaction::factory()->create([
            'organization_id' => $this->org->id,
            'product_id' => $product->id,
            'warehouse_id' => $this->warehouse->id,
            'type' => Type::Sale,
            'quantity_change' => $i <= 8 ? -50 : -10,
            'occurred_at' => now()->startOfWeek()->subWeeks($i)->addDays(2),
        ]);
    }

    $run = newForecastRun($this->org);
    $this->engine->run($run);

    $item = ForecastRunProduct::first();

    // Trained before the jump, every method predicts about 10 against an actual 50.
    expect((float) $item->wape)->toEqualWithDelta(0.8, 0.01)
        ->and($run->fresh()->metrics['overall_wape'])->toEqualWithDelta(0.8, 0.01);

    // The future forecast is refitted on the full history, so it has caught up.
    expect((float) DemandForecast::orderBy('period_start')->first()->forecast_quantity)->toBe(50.0);
});

test('a product needs enough history for training, selection and testing', function () {
    $short = Product::factory()->create(['organization_id' => $this->org->id]);
    $enough = Product::factory()->create(['organization_id' => $this->org->id]);

    seedWeeklySales($this->org, $this->warehouse, $short, 27, 10);
    seedWeeklySales($this->org, $this->warehouse, $enough, 28, 10);

    $run = newForecastRun($this->org);
    $this->engine->run($run);

    $run->refresh();

    expect($run->products_forecasted)->toBe(1)
        ->and($run->products_skipped)->toBe(1)
        ->and(ForecastRunProduct::first()->product_id)->toBe($enough->id);
});