<?php

use App\Enums\ForecastRunStatus;
use App\Enums\InventoryTransactionType as Type;
use App\Enums\RecommendationStatus;
use App\Enums\StockRisk;
use App\Models\ForecastRun;
use App\Models\InventoryBalance;
use App\Models\InventoryTransaction;
use App\Models\Organization;
use App\Models\Product;
use App\Models\ReorderRecommendation;
use App\Models\ReorderRule;
use App\Models\Supplier;
use App\Models\SupplierProduct;
use App\Models\Warehouse;
use App\Services\Forecasting\ForecastEngine;
use App\Services\Inventory\ReorderPlanner;
use App\Services\Purchasing\PurchaseOrderService;

function planSales(Organization $org, Warehouse $warehouse, Product $product, callable $quantity, int $weeks = 40): void
{
    for ($i = 1; $i <= $weeks; $i++) {
        InventoryTransaction::factory()->create([
            'organization_id' => $org->id,
            'product_id' => $product->id,
            'warehouse_id' => $warehouse->id,
            'type' => Type::Sale,
            'quantity_change' => -$quantity($i),
            'occurred_at' => now()->startOfWeek()->subWeeks($i)->addDays(2),
        ]);
    }
}

function planStock(Organization $org, Warehouse $warehouse, Product $product, float $onHand, float $onOrder = 0): void
{
    InventoryBalance::factory()->create([
        'organization_id' => $org->id,
        'product_id' => $product->id,
        'warehouse_id' => $warehouse->id,
        'quantity_on_hand' => $onHand,
        'quantity_reserved' => 0,
        'quantity_on_order' => $onOrder,
    ]);
}

function planSource(Organization $org, Product $product, array $attributes = []): SupplierProduct
{
    $supplier = Supplier::factory()->create(['organization_id' => $org->id]);

    return SupplierProduct::factory()->create(array_merge([
        'organization_id' => $org->id,
        'supplier_id' => $supplier->id,
        'product_id' => $product->id,
        'lead_time_days' => 14,
        'lead_time_std_dev_days' => 0,
        'minimum_order_quantity' => 1,
        'order_multiple' => null,
        'is_preferred' => true,
        'is_active' => true,
    ], $attributes));
}

function planRun(Organization $org): ForecastRun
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

beforeEach(function () {
    $this->org = Organization::factory()->create();
    $this->warehouse = Warehouse::factory()->create(['organization_id' => $this->org->id]);
    $this->product = Product::factory()->create(['organization_id' => $this->org->id]);
    $this->planner = app(ReorderPlanner::class);

    // Steady 10 a week: forecast error is zero, so safety stock is zero
    // and the figures below can be checked by hand.
    planSales($this->org, $this->warehouse, $this->product, fn () => 10);
});

test('a low stock product is told to order up to its target level', function () {
    planStock($this->org, $this->warehouse, $this->product, 10);
    planSource($this->org, $this->product);

    $this->planner->generate(planRun($this->org));

    $rec = ReorderRecommendation::first();

    expect($rec->lead_time_demand)->toEqualWithDelta(20.0, 0.01)
        ->and($rec->safety_stock)->toEqualWithDelta(0.0, 0.01)
        ->and($rec->reorder_point)->toEqualWithDelta(20.0, 0.01)
        ->and($rec->order_up_to_level)->toEqualWithDelta(60.0, 0.01)
        ->and($rec->recommended_quantity)->toEqualWithDelta(50.0, 0.01)
        ->and($rec->risk_level)->toBe(StockRisk::Critical)
        ->and($rec->status)->toBe(RecommendationStatus::Pending);
});

test('a well stocked product needs no order', function () {
    planStock($this->org, $this->warehouse, $this->product, 100);
    planSource($this->org, $this->product);

    $this->planner->generate(planRun($this->org));

    $rec = ReorderRecommendation::first();

    expect($rec->recommended_quantity)->toEqualWithDelta(0.0, 0.01)
        ->and($rec->risk_level)->toBe(StockRisk::Healthy)
        ->and($rec->status)->toBe(RecommendationStatus::NotRequired);
});

test('a position just above the reorder point is on watch', function () {
    planStock($this->org, $this->warehouse, $this->product, 22);
    planSource($this->org, $this->product);

    $this->planner->generate(planRun($this->org));

    expect(ReorderRecommendation::first()->risk_level)->toBe(StockRisk::Watch);
});

test('stock already on order counts towards the position', function () {
    planStock($this->org, $this->warehouse, $this->product, 10, 50);
    planSource($this->org, $this->product);

    $this->planner->generate(planRun($this->org));

    $rec = ReorderRecommendation::first();

    expect($rec->inventory_position)->toEqualWithDelta(60.0, 0.01)
        ->and($rec->recommended_quantity)->toEqualWithDelta(0.0, 0.01);
});

test('stock in every warehouse is added together', function () {
    $second = Warehouse::factory()->create(['organization_id' => $this->org->id]);

    planStock($this->org, $this->warehouse, $this->product, 10);
    planStock($this->org, $second, $this->product, 15);
    planSource($this->org, $this->product);

    $this->planner->generate(planRun($this->org));

    expect(ReorderRecommendation::first()->inventory_position)->toEqualWithDelta(25.0, 0.01);
});

test('the supplier minimum and order multiple are applied', function () {
    planStock($this->org, $this->warehouse, $this->product, 10);
    planSource($this->org, $this->product, [
        'minimum_order_quantity' => 100,
        'order_multiple' => 25,
    ]);

    $this->planner->generate(planRun($this->org));

    expect(ReorderRecommendation::first()->recommended_quantity)->toEqualWithDelta(100.0, 0.01);
});

test('a product without a supplier uses an assumed lead time and says so', function () {
    planStock($this->org, $this->warehouse, $this->product, 10);

    $this->planner->generate(planRun($this->org));

    $rec = ReorderRecommendation::first();

    expect($rec->lead_time_assumed)->toBeTrue()
        ->and($rec->lead_time_days)->toEqualWithDelta(14.0, 0.01)
        ->and($rec->supplier_id)->toBeNull();
});

test('the preferred supplier is used even when another is faster', function () {
    planStock($this->org, $this->warehouse, $this->product, 10);

    planSource($this->org, $this->product, ['lead_time_days' => 3, 'is_preferred' => false]);
    $preferred = planSource($this->org, $this->product, ['lead_time_days' => 21, 'is_preferred' => true]);

    $this->planner->generate(planRun($this->org));

    $rec = ReorderRecommendation::first();

    expect($rec->lead_time_days)->toEqualWithDelta(21.0, 0.01)
        ->and($rec->supplier_id)->toBe($preferred->supplier_id)
        ->and($rec->lead_time_assumed)->toBeFalse();
});

test('a higher service level raises safety stock', function () {
    // Noisy demand, so forecast error is not zero.
    $noisy = Product::factory()->create(['organization_id' => $this->org->id]);
    planSales($this->org, $this->warehouse, $noisy, fn (int $i) => $i % 2 === 0 ? 2 : 20);
    planStock($this->org, $this->warehouse, $noisy, 10);
    planSource($this->org, $noisy);

    $run = planRun($this->org);

    $this->planner->generate($run);
    $before = ReorderRecommendation::where('product_id', $noisy->id)->first()->safety_stock;

    $rule = new ReorderRule(['service_level' => 0.99]);
    $rule->organization_id = $this->org->id;
    $rule->product_id = $noisy->id;
    $rule->save();

    $this->planner->generate($run);
    $after = ReorderRecommendation::where('product_id', $noisy->id)->first()->safety_stock;

    expect($before)->toBeGreaterThan(0.0)
        ->and($after)->toBeGreaterThan($before);
});

test('regenerating keeps decisions a person has already made', function () {
    planStock($this->org, $this->warehouse, $this->product, 10);
    planSource($this->org, $this->product);

    $run = planRun($this->org);

    $this->planner->generate($run);
    ReorderRecommendation::first()->update(['status' => RecommendationStatus::Approved]);

    $this->planner->generate($run);

    expect(ReorderRecommendation::count())->toBe(1)
        ->and(ReorderRecommendation::first()->status)->toBe(RecommendationStatus::Approved);
});

test('an unfinished forecast run is refused', function () {
    $run = new ForecastRun([
        'status' => ForecastRunStatus::Pending,
        'granularity' => 'weekly',
        'horizon_periods' => 12,
        'holdout_periods' => 8,
    ]);
    $run->organization_id = $this->org->id;
    $run->save();

    $this->planner->generate($run);
})->throws(InvalidArgumentException::class);

test('an approved draft order counts as stock on its way', function () {
    planStock($this->org, $this->warehouse, $this->product, 10);
    planSource($this->org, $this->product);

    $first = planRun($this->org);
    $this->planner->generate($first);

    $rec = ReorderRecommendation::where('forecast_run_id', $first->id)->first();
    expect($rec->recommended_quantity)->toBeGreaterThan(0.0);

    app(PurchaseOrderService::class)->createFromRecommendation($rec);

    $second = planRun($this->org);
    $this->planner->generate($second);

    $again = ReorderRecommendation::where('forecast_run_id', $second->id)->first();

    expect($again->on_order)->toEqualWithDelta(50.0, 0.01)
        ->and($again->recommended_quantity)->toEqualWithDelta(0.0, 0.01);
});
