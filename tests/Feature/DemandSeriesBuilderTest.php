<?php

use App\Enums\InventoryTransactionType as Type;
use App\Models\InventoryTransaction;
use App\Models\Organization;
use App\Models\Product;
use App\Models\Warehouse;
use App\Services\Forecasting\DemandSeriesBuilder;
use Carbon\CarbonImmutable;

function demandTxn(Organization $org, Product $product, Warehouse $warehouse, Type $type, float $qty, string $date): void
{
    InventoryTransaction::factory()->create([
        'organization_id' => $org->id,
        'product_id' => $product->id,
        'warehouse_id' => $warehouse->id,
        'type' => $type,
        'quantity_change' => $qty,
        'occurred_at' => $date,
    ]);
}

beforeEach(function () {
    $this->org = Organization::factory()->create();
    $this->warehouse = Warehouse::factory()->create(['organization_id' => $this->org->id]);
    $this->product = Product::factory()->create(['organization_id' => $this->org->id]);

    // A Wednesday. The week starting Monday 2026-09-21 is incomplete.
    $this->asOf = CarbonImmutable::parse('2026-09-23');
    $this->builder = new DemandSeriesBuilder();
});

test('sales are summed by week, returns are netted and gaps are zero-filled', function () {
    demandTxn($this->org, $this->product, $this->warehouse, Type::Sale, -10, '2026-09-01');
    demandTxn($this->org, $this->product, $this->warehouse, Type::Sale, -5, '2026-09-02');
    demandTxn($this->org, $this->product, $this->warehouse, Type::Return, 2, '2026-09-03');
    demandTxn($this->org, $this->product, $this->warehouse, Type::Sale, -20, '2026-09-15');

    $series = $this->builder->build($this->org->id, $this->asOf);

    expect($series[$this->product->id])->toEqual([
        '2026-08-31' => 13.0,
        '2026-09-07' => 0.0,
        '2026-09-14' => 20.0,
    ]);
});

test('receipts, transfers and adjustments are not demand', function () {
    demandTxn($this->org, $this->product, $this->warehouse, Type::Sale, -10, '2026-09-01');
    demandTxn($this->org, $this->product, $this->warehouse, Type::Receipt, 500, '2026-09-01');
    demandTxn($this->org, $this->product, $this->warehouse, Type::TransferOut, -100, '2026-09-02');
    demandTxn($this->org, $this->product, $this->warehouse, Type::Adjustment, -7, '2026-09-03');

    $series = $this->builder->build($this->org->id, $this->asOf);

    expect($series[$this->product->id]['2026-08-31'])->toBe(10.0);
});

test('the current incomplete week is excluded', function () {
    demandTxn($this->org, $this->product, $this->warehouse, Type::Sale, -20, '2026-09-15');
    demandTxn($this->org, $this->product, $this->warehouse, Type::Sale, -50, '2026-09-22');

    $series = $this->builder->build($this->org->id, $this->asOf);

    expect(array_keys($series[$this->product->id]))->toBe(['2026-09-14']);
});

test('another organizations demand never appears', function () {
    $other = Organization::factory()->create();
    $otherWarehouse = Warehouse::factory()->create(['organization_id' => $other->id]);
    $otherProduct = Product::factory()->create(['organization_id' => $other->id]);

    demandTxn($this->org, $this->product, $this->warehouse, Type::Sale, -10, '2026-09-01');
    demandTxn($other, $otherProduct, $otherWarehouse, Type::Sale, -99, '2026-09-01');

    $series = $this->builder->build($this->org->id, $this->asOf);

    expect(array_keys($series))->toBe([$this->product->id]);
});

test('a product with no demand has no series', function () {
    expect($this->builder->build($this->org->id, $this->asOf))->toBe([]);
});

test('a series stops where the data stops instead of being padded with zeros to today', function () {
    demandTxn($this->org, $this->product, $this->warehouse, Type::Sale, -10, '2026-09-01');
    demandTxn($this->org, $this->product, $this->warehouse, Type::Sale, -20, '2026-09-15');

    $series = $this->builder->build($this->org->id, CarbonImmutable::parse('2026-12-01'));

    expect(array_key_last($series[$this->product->id]))->toBe('2026-09-14');
});