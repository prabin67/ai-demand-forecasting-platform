<?php

use App\Models\Organization;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\SupplierProduct;
use Illuminate\Database\QueryException;

/**
 * Builds a supplier and product owned by the same organization.
 */
function pairing(Organization $organization, array $attributes = []): SupplierProduct
{
    $supplier = Supplier::factory()->create([
        'organization_id' => $organization->id,
    ]);

    $product = Product::factory()->create([
        'organization_id' => $organization->id,
    ]);

    return SupplierProduct::factory()->create(array_merge([
        'organization_id' => $organization->id,
        'supplier_id' => $supplier->id,
        'product_id' => $product->id,
    ], $attributes));
}

test('a supplier belongs to an organization', function () {
    $organization = Organization::factory()->create();

    $supplier = Supplier::factory()->create([
        'organization_id' => $organization->id,
    ]);

    expect($supplier->organization->id)->toBe($organization->id)
        ->and($organization->suppliers)->toHaveCount(1);
});

test('a supplier product links a supplier and a product', function () {
    $organization = Organization::factory()->create();

    $pairing = pairing($organization);

    expect($pairing->supplier)->toBeInstanceOf(Supplier::class)
        ->and($pairing->product)->toBeInstanceOf(Product::class)
        ->and($pairing->organization->id)->toBe($organization->id);
});

test('a product can be sourced from several suppliers', function () {
    $organization = Organization::factory()->create();

    $product = Product::factory()->create([
        'organization_id' => $organization->id,
    ]);

    Supplier::factory()->count(3)->create([
        'organization_id' => $organization->id,
    ])->each(function (Supplier $supplier) use ($organization, $product) {
        SupplierProduct::factory()->create([
            'organization_id' => $organization->id,
            'supplier_id' => $supplier->id,
            'product_id' => $product->id,
        ]);
    });

    expect($product->suppliers)->toHaveCount(3)
        ->and($product->supplierProducts)->toHaveCount(3);
});

test('the same supplier cannot be linked to the same product twice', function () {
    $organization = Organization::factory()->create();

    $supplier = Supplier::factory()->create(['organization_id' => $organization->id]);
    $product = Product::factory()->create(['organization_id' => $organization->id]);

    SupplierProduct::factory()->count(2)->create([
        'organization_id' => $organization->id,
        'supplier_id' => $supplier->id,
        'product_id' => $product->id,
    ]);
})->throws(QueryException::class);

test('lead time and order rules are readable from the pivot', function () {
    $organization = Organization::factory()->create();

    $pairing = pairing($organization, [
        'lead_time_days' => 14,
        'lead_time_std_dev_days' => 3,
        'minimum_order_quantity' => 100,
        'order_multiple' => 25,
    ]);

    $viaPivot = $pairing->product->suppliers->first()->pivot;

    expect($viaPivot->lead_time_days)->toBe(14)
        ->and($viaPivot->minimum_order_quantity)->toBe(100)
        ->and($viaPivot->order_multiple)->toBe(25)
        ->and($viaPivot)->toBeInstanceOf(SupplierProduct::class);
});

test('deleting a supplier removes its product links', function () {
    $organization = Organization::factory()->create();

    $pairing = pairing($organization);

    $pairing->supplier->forceDelete();

    expect(SupplierProduct::count())->toBe(0);
});

test('soft deleting a supplier keeps its product links', function () {
    $organization = Organization::factory()->create();

    $pairing = pairing($organization);

    $pairing->supplier->delete();

    expect(Supplier::count())->toBe(0)
        ->and(Supplier::withTrashed()->count())->toBe(1)
        ->and(SupplierProduct::count())->toBe(1);
});
