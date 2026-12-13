<?php

use App\Models\InventoryBalance;
use App\Models\Organization;
use App\Models\Product;
use App\Models\Warehouse;
use Illuminate\Database\QueryException;

function balanceFor(Organization $organization, array $attributes = []): InventoryBalance
{
    $product = Product::factory()->create(['organization_id' => $organization->id]);
    $warehouse = Warehouse::factory()->create(['organization_id' => $organization->id]);

    return InventoryBalance::factory()->create(array_merge([
        'organization_id' => $organization->id,
        'product_id' => $product->id,
        'warehouse_id' => $warehouse->id,
    ], $attributes));
}

test('a warehouse belongs to an organization', function () {
    $organization = Organization::factory()->create();

    $warehouse = Warehouse::factory()->create([
        'organization_id' => $organization->id,
    ]);

    expect($warehouse->organization->id)->toBe($organization->id)
        ->and($organization->warehouses)->toHaveCount(1);
});

test('two organizations can use the same warehouse code', function () {
    $first = Organization::factory()->create();
    $second = Organization::factory()->create();

    Warehouse::factory()->create([
        'organization_id' => $first->id,
        'code' => 'WH-01',
    ]);

    $other = Warehouse::factory()->create([
        'organization_id' => $second->id,
        'code' => 'WH-01',
    ]);

    expect($other->code)->toBe('WH-01');
});

test('a balance links a product to a warehouse', function () {
    $organization = Organization::factory()->create();

    $balance = balanceFor($organization);

    expect($balance->product)->toBeInstanceOf(Product::class)
        ->and($balance->warehouse)->toBeInstanceOf(Warehouse::class);
});

test('a product can only have one balance per warehouse', function () {
    $organization = Organization::factory()->create();

    $product = Product::factory()->create(['organization_id' => $organization->id]);
    $warehouse = Warehouse::factory()->create(['organization_id' => $organization->id]);

    InventoryBalance::factory()->count(2)->create([
        'organization_id' => $organization->id,
        'product_id' => $product->id,
        'warehouse_id' => $warehouse->id,
    ]);
})->throws(QueryException::class);

test('a product can hold stock in several warehouses', function () {
    $organization = Organization::factory()->create();

    $product = Product::factory()->create(['organization_id' => $organization->id]);

    Warehouse::factory()->count(3)->create([
        'organization_id' => $organization->id,
    ])->each(function (Warehouse $warehouse) use ($organization, $product) {
        InventoryBalance::factory()->create([
            'organization_id' => $organization->id,
            'product_id' => $product->id,
            'warehouse_id' => $warehouse->id,
        ]);
    });

    expect($product->inventoryBalances)->toHaveCount(3);
});

test('available quantity subtracts reserved stock', function () {
    $organization = Organization::factory()->create();

    $balance = balanceFor($organization, [
        'quantity_on_hand' => 100,
        'quantity_reserved' => 30,
        'quantity_on_order' => 0,
    ]);

    expect($balance->availableQuantity())->toBe('70.000');
});

test('inventory position includes stock on order', function () {
    $organization = Organization::factory()->create();

    $balance = balanceFor($organization, [
        'quantity_on_hand' => 100,
        'quantity_reserved' => 30,
        'quantity_on_order' => 50,
    ]);

    expect($balance->inventoryPosition())->toBe('120.000');
});

test('fractional quantities are stored exactly', function () {
    $organization = Organization::factory()->create();

    $balance = balanceFor($organization, [
        'quantity_on_hand' => 12.345,
    ]);

    expect($balance->fresh()->quantity_on_hand)->toBe('12.345');
});

test('deleting a warehouse removes its balances', function () {
    $organization = Organization::factory()->create();

    $balance = balanceFor($organization);

    $balance->warehouse->forceDelete();

    expect(InventoryBalance::count())->toBe(0);
});
