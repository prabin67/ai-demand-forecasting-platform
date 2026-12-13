<?php

use App\Models\Category;
use App\Models\Organization;
use Illuminate\Database\QueryException;

test('a category belongs to an organization', function () {
    $organization = Organization::factory()->create();

    $category = Category::factory()->create([
        'organization_id' => $organization->id,
    ]);

    expect($category->organization)
        ->toBeInstanceOf(Organization::class)
        ->and($category->organization->id)->toBe($organization->id);

    expect($organization->categories)->toHaveCount(1);
});

test('two organizations can use the same category slug', function () {
    $first = Organization::factory()->create();
    $second = Organization::factory()->create();

    Category::factory()->create([
        'organization_id' => $first->id,
        'slug' => 'raw-materials',
    ]);

    $other = Category::factory()->create([
        'organization_id' => $second->id,
        'slug' => 'raw-materials',
    ]);

    expect($other->slug)->toBe('raw-materials');
});

test('one organization cannot reuse a category slug', function () {
    $organization = Organization::factory()->create();

    Category::factory()->create([
        'organization_id' => $organization->id,
        'slug' => 'raw-materials',
    ]);

    Category::factory()->create([
        'organization_id' => $organization->id,
        'slug' => 'raw-materials',
    ]);
})->throws(QueryException::class);

test('deleting an organization deletes its categories', function () {
    $organization = Organization::factory()->create();

    Category::factory()->count(3)->create([
        'organization_id' => $organization->id,
    ]);

    $organization->delete();

    expect(Category::count())->toBe(0);
});
