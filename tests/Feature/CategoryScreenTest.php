<?php

use App\Enums\Permission as PermissionEnum;
use App\Livewire\Categories\Form;
use App\Livewire\Categories\Index;
use App\Models\Category;
use App\Models\Organization;
use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Livewire\Livewire;
use Illuminate\Database\Eloquent\ModelNotFoundException;

beforeEach(function () {
    $this->seed(PermissionSeeder::class);

    $this->organization = Organization::factory()->create();
    $this->otherOrganization = Organization::factory()->create();

    $manager = Role::factory()->create(['organization_id' => $this->organization->id]);
    $manager->syncPermissions([PermissionEnum::CategoriesManage, PermissionEnum::ProductsView]);

    $viewer = Role::factory()->create(['organization_id' => $this->organization->id]);
    $viewer->syncPermissions([PermissionEnum::ProductsView]);

    $this->manager = User::factory()->create([
        'organization_id' => $this->organization->id,
        'role_id' => $manager->id,
    ]);

    $this->viewer = User::factory()->create([
        'organization_id' => $this->organization->id,
        'role_id' => $viewer->id,
    ]);
});

test('the list only shows categories from the user organization', function () {
    Category::factory()->count(3)->create(['organization_id' => $this->organization->id]);
    Category::factory()->count(5)->create(['organization_id' => $this->otherOrganization->id]);

    Livewire::actingAs($this->manager)
        ->test(Index::class)
        ->assertViewHas('categories', fn ($categories) => $categories->count() === 3);
});

test('a category from another organization cannot be opened for editing', function () {
    $foreign = Category::factory()->create([
        'organization_id' => $this->otherOrganization->id,
    ]);

    $this->actingAs($this->manager)
        ->get(route('categories.edit', $foreign))
        ->assertNotFound();
});

test('a created category is stamped with the user organization', function () {
    Livewire::actingAs($this->manager)
        ->test(Form::class)
        ->set('name', 'Raw Materials')
        ->call('save')
        ->assertHasNoErrors()
        ->assertRedirect(route('categories.index'));

    $category = Category::withoutGlobalScopes()->first();

    expect($category->organization_id)->toBe($this->organization->id)
        ->and($category->name)->toBe('Raw Materials')
        ->and($category->slug)->toBe('raw-materials');
});

test('the slug is derived from the name until edited by hand', function () {
    Livewire::actingAs($this->manager)
        ->test(Form::class)
        ->set('name', 'Finished Goods')
        ->assertSet('slug', 'finished-goods')
        ->set('slug', 'fg')
        ->set('name', 'Something Else')
        ->assertSet('slug', 'fg');
});

test('editing a category does not rewrite its slug', function () {
    $category = Category::factory()->create([
        'organization_id' => $this->organization->id,
        'name' => 'Packaging',
        'slug' => 'packaging',
    ]);

    Livewire::actingAs($this->manager)
        ->test(Form::class, ['category' => $category])
        ->set('name', 'Packaging Materials')
        ->call('save')
        ->assertHasNoErrors();

    expect($category->fresh()->slug)->toBe('packaging');
});

test('two organizations can use the same slug', function () {
    Category::factory()->create([
        'organization_id' => $this->otherOrganization->id,
        'slug' => 'raw-materials',
    ]);

    Livewire::actingAs($this->manager)
        ->test(Form::class)
        ->set('name', 'Raw Materials')
        ->call('save')
        ->assertHasNoErrors();
});

test('one organization cannot reuse a slug', function () {
    Category::factory()->create([
        'organization_id' => $this->organization->id,
        'slug' => 'raw-materials',
    ]);

    Livewire::actingAs($this->manager)
        ->test(Form::class)
        ->set('name', 'Raw Materials')
        ->call('save')
        ->assertHasErrors(['slug' => 'unique']);
});

test('different names producing the same slug are rejected', function () {
    Category::factory()->create([
        'organization_id' => $this->organization->id,
        'slug' => 'raw-materials',
    ]);

    Livewire::actingAs($this->manager)
        ->test(Form::class)
        ->set('name', 'Raw   Materials')
        ->call('save')
        ->assertHasErrors(['slug']);
});

test('an invalid slug is rejected', function () {
    Livewire::actingAs($this->manager)
        ->test(Form::class)
        ->set('name', 'Valid Name')
        ->set('slug', 'Not A Slug!')
        ->call('save')
        ->assertHasErrors(['slug' => 'regex']);
});

test('deleting a category keeps its products', function () {
    $category = Category::factory()->create([
        'organization_id' => $this->organization->id,
    ]);

    Product::factory()->count(3)->create([
        'organization_id' => $this->organization->id,
        'category_id' => $category->id,
    ]);

        Livewire::actingAs($this->manager)
        ->test(Index::class)
        ->call('delete', $category->id);

    expect(Category::withoutGlobalScopes()->count())->toBe(0)
        ->and(Product::withoutGlobalScopes()->count())->toBe(3)
        ->and(Product::withoutGlobalScopes()->whereNotNull('category_id')->count())->toBe(0);
});

test('a category from another organization cannot be deleted', function () {
    $foreign = Category::factory()->create([
        'organization_id' => $this->otherOrganization->id,
    ]);

    try {
        Livewire::actingAs($this->manager)
            ->test(Index::class)
            ->call('delete', $foreign->id);

        $this->fail('A category from another organization was deleted.');
    } catch (ModelNotFoundException) {
        // The global scope prevented the lookup, which is the point.
    }

    expect(Category::withoutGlobalScopes()->count())->toBe(1);
});

test('a user without the permission cannot reach either screen', function () {
    Livewire::actingAs($this->viewer)->test(Index::class)->assertForbidden();
    Livewire::actingAs($this->viewer)->test(Form::class)->assertForbidden();
});

test('the product count is shown per category', function () {
    $category = Category::factory()->create(['organization_id' => $this->organization->id]);

    Product::factory()->count(2)->create([
        'organization_id' => $this->organization->id,
        'category_id' => $category->id,
    ]);

    Livewire::actingAs($this->manager)
        ->test(Index::class)
        ->assertViewHas('categories', fn ($categories) => $categories->first()->products_count === 2);
});