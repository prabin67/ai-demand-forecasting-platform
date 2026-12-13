<?php

use App\Enums\Permission as PermissionEnum;
use App\Livewire\Products\Form;
use App\Livewire\Products\Index;
use App\Models\Category;
use App\Models\Organization;
use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Livewire\Livewire;

beforeEach(function () {
    $this->seed(PermissionSeeder::class);

    $this->organization = Organization::factory()->create();
    $this->otherOrganization = Organization::factory()->create();

    $manager = Role::factory()->create(['organization_id' => $this->organization->id]);
    $manager->syncPermissions([PermissionEnum::ProductsView, PermissionEnum::ProductsManage]);

    $readOnly = Role::factory()->create(['organization_id' => $this->organization->id]);
    $readOnly->syncPermissions([PermissionEnum::ProductsView]);

    $this->manager = User::factory()->create([
        'organization_id' => $this->organization->id,
        'role_id' => $manager->id,
    ]);

    $this->viewer = User::factory()->create([
        'organization_id' => $this->organization->id,
        'role_id' => $readOnly->id,
    ]);
});

test('the list only shows products from the user organization', function () {
    Product::factory()->count(3)->create(['organization_id' => $this->organization->id]);
    Product::factory()->count(5)->create(['organization_id' => $this->otherOrganization->id]);

    Livewire::actingAs($this->manager)
        ->test(Index::class)
        ->assertViewHas('products', fn ($products) => $products->total() === 3);
});

test('a product from another organization cannot be opened for editing', function () {
    $foreign = Product::factory()->create([
        'organization_id' => $this->otherOrganization->id,
    ]);

    $this->actingAs($this->manager)
        ->get(route('products.edit', $foreign))
        ->assertNotFound();
});

test('a product cannot be assigned a category from another organization', function () {
    $foreignCategory = Category::factory()->create([
        'organization_id' => $this->otherOrganization->id,
    ]);

    Livewire::actingAs($this->manager)
        ->test(Form::class)
        ->set('sku', 'SKU-0001')
        ->set('name', 'Test product')
        ->set('category_id', (string) $foreignCategory->id)
        ->call('save')
        ->assertHasErrors(['category_id' => 'exists']);

    expect(Product::withoutGlobalScopes()->count())->toBe(0);
});

test('a created product is stamped with the user organization', function () {
    Livewire::actingAs($this->manager)
        ->test(Form::class)
        ->set('sku', 'SKU-0001')
        ->set('name', 'Steel Rod 12mm')
        ->set('unit_of_measure', 'kg')
        ->set('unit_cost', '450.50')
        ->call('save')
        ->assertHasNoErrors()
        ->assertRedirect(route('products.index'));

    $product = Product::withoutGlobalScopes()->first();

    expect($product->organization_id)->toBe($this->organization->id)
        ->and($product->sku)->toBe('SKU-0001')
        ->and($product->unit_cost)->toBe('450.50');
});

test('a viewer cannot reach the product form', function () {
    Livewire::actingAs($this->viewer)
        ->test(Form::class)
        ->assertForbidden();
});

test('a user with no role cannot view products', function () {
    $stranger = User::factory()->create([
        'organization_id' => $this->organization->id,
        'role_id' => null,
    ]);

    Livewire::actingAs($stranger)
        ->test(Index::class)
        ->assertForbidden();
});

test('a duplicate sku within the organization is rejected', function () {
    Product::factory()->create([
        'organization_id' => $this->organization->id,
        'sku' => 'SKU-0001',
    ]);

    Livewire::actingAs($this->manager)
        ->test(Form::class)
        ->set('sku', 'SKU-0001')
        ->set('name', 'Duplicate')
        ->call('save')
        ->assertHasErrors(['sku' => 'unique']);
});

test('the same sku is allowed when another organization owns it', function () {
    Product::factory()->create([
        'organization_id' => $this->otherOrganization->id,
        'sku' => 'SKU-0001',
    ]);

    Livewire::actingAs($this->manager)
        ->test(Form::class)
        ->set('sku', 'SKU-0001')
        ->set('name', 'Mine')
        ->call('save')
        ->assertHasNoErrors();
});

test('saving a product without changing its sku is allowed', function () {
    $product = Product::factory()->create([
        'organization_id' => $this->organization->id,
        'sku' => 'SKU-0001',
    ]);

    Livewire::actingAs($this->manager)
        ->test(Form::class, ['product' => $product])
        ->set('name', 'Renamed')
        ->call('save')
        ->assertHasNoErrors();

    expect($product->fresh()->name)->toBe('Renamed');
});

test('a soft deleted sku still blocks reuse', function () {
    $product = Product::factory()->create([
        'organization_id' => $this->organization->id,
        'sku' => 'SKU-0001',
    ]);

    $product->delete();

    Livewire::actingAs($this->manager)
        ->test(Form::class)
        ->set('sku', 'SKU-0001')
        ->set('name', 'Reused')
        ->call('save')
        ->assertHasErrors(['sku']);
});

test('search matches name and sku', function () {
    Product::factory()->create([
        'organization_id' => $this->organization->id,
        'sku' => 'SKU-AAAA',
        'name' => 'Copper Wire',
    ]);

    Product::factory()->create([
        'organization_id' => $this->organization->id,
        'sku' => 'SKU-BBBB',
        'name' => 'Steel Rod',
    ]);

    Livewire::actingAs($this->manager)
        ->test(Index::class)
        ->set('search', 'copper')
        ->assertViewHas('products', fn ($p) => $p->total() === 1)
        ->set('search', 'BBBB')
        ->assertViewHas('products', fn ($p) => $p->total() === 1);
});

test('the status filter separates active and inactive products', function () {
    Product::factory()->count(2)->create([
        'organization_id' => $this->organization->id,
        'is_active' => true,
    ]);

    Product::factory()->create([
        'organization_id' => $this->organization->id,
        'is_active' => false,
    ]);

    Livewire::actingAs($this->manager)
        ->test(Index::class)
        ->set('status', 'active')
        ->assertViewHas('products', fn ($p) => $p->total() === 2)
        ->set('status', 'inactive')
        ->assertViewHas('products', fn ($p) => $p->total() === 1);
});

test('the category dropdown excludes other organizations categories', function () {
    Category::factory()->count(2)->create(['organization_id' => $this->organization->id]);
    Category::factory()->count(4)->create(['organization_id' => $this->otherOrganization->id]);

    Livewire::actingAs($this->manager)
        ->test(Form::class)
        ->assertViewHas('categories', fn ($categories) => $categories->count() === 2);
});
