<?php

use App\Models\Category;
use App\Models\Organization;
use App\Models\Product;
use Illuminate\Database\QueryException;

test('a product belongs to an organization', function () {
    $organization = Organization::factory()->create();

    $product = Product::factory()->create([
        'organization_id' => $organization->id,
    ]);

    expect($product->organization->id)->toBe($organization->id)
        ->and($organization->products)->toHaveCount(1);
});

test('a product can belong to a category within the same organization', function () {
    $organization = Organization::factory()->create();

    $category = Category::factory()->create([
        'organization_id' => $organization->id,
    ]);

    $product = Product::factory()->create([
        'organization_id' => $organization->id,
        'category_id' => $category->id,
    ]);

    expect($product->category->id)->toBe($category->id)
        ->and($category->products)->toHaveCount(1);
});

test('a product survives the deletion of its category', function () {
    $organization = Organization::factory()->create();

    $category = Category::factory()->create([
        'organization_id' => $organization->id,
    ]);

    $product = Product::factory()->create([
        'organization_id' => $organization->id,
        'category_id' => $category->id,
    ]);

    $category->delete();

    expect($product->fresh()->category_id)->toBeNull()
        ->and(Product::count())->toBe(1);
});

test('two organizations can use the same sku', function () {
    $first = Organization::factory()->create();
    $second = Organization::factory()->create();

    Product::factory()->create([
        'organization_id' => $first->id,
        'sku' => 'SKU-0001',
    ]);

    $other = Product::factory()->create([
        'organization_id' => $second->id,
        'sku' => 'SKU-0001',
    ]);

    expect($other->sku)->toBe('SKU-0001');
});

test('one organization cannot reuse a sku', function () {
    $organization = Organization::factory()->create();

    Product::factory()->count(2)->create([
        'organization_id' => $organization->id,
        'sku' => 'SKU-0001',
    ]);
})->throws(QueryException::class);

test('a soft deleted product is hidden but retained', function () {
    $product = Product::factory()->create();

    $product->delete();

    expect(Product::count())->toBe(0)
        ->and(Product::withTrashed()->count())->toBe(1);
});

test('unit cost keeps two decimal places exactly', function () {
    $product = Product::factory()->create([
        'unit_cost' => 1234.56,
    ]);

    expect($product->fresh()->unit_cost)->toBe('1234.56');
});

test('deleting an organization deletes its products', function () {
    $organization = Organization::factory()->create();

    Product::factory()->count(3)->create([
        'organization_id' => $organization->id,
    ]);

    $organization->delete();

    expect(Product::withTrashed()->count())->toBe(0);
});
