<?php

use App\Enums\Permission as PermissionEnum;
use App\Livewire\Suppliers\Products;
use App\Models\Organization;
use App\Models\Product;
use App\Models\Role;
use App\Models\Supplier;
use App\Models\SupplierProduct;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Livewire\Livewire;

beforeEach(function () {
    $this->seed(PermissionSeeder::class);

    $this->org = Organization::factory()->create();
    $this->other = Organization::factory()->create();

    $manager = Role::factory()->create(['organization_id' => $this->org->id]);
    $manager->syncPermissions([PermissionEnum::SuppliersView, PermissionEnum::SuppliersManage]);

    $viewer = Role::factory()->create(['organization_id' => $this->org->id]);
    $viewer->syncPermissions([PermissionEnum::SuppliersView]);

    $this->manager = User::factory()->create(['organization_id' => $this->org->id, 'role_id' => $manager->id]);
    $this->viewer = User::factory()->create(['organization_id' => $this->org->id, 'role_id' => $viewer->id]);

    $this->supplier = Supplier::factory()->create(['organization_id' => $this->org->id]);
    $this->product = Product::factory()->create(['organization_id' => $this->org->id]);
});

function fillLink($component, Product $product, array $overrides = [])
{
    $values = array_merge([
        'productId' => (string) $product->id,
        'leadTimeDays' => '14',
        'leadTimeStdDevDays' => '3',
        'minimumOrderQuantity' => '50',
        'orderMultiple' => '25',
        'unitCost' => '120.50',
    ], $overrides);

    foreach ($values as $key => $value) {
        $component->set($key, $value);
    }

    return $component;
}

test('a product can be linked with its lead time and order rules', function () {
    $component = Livewire::actingAs($this->manager)
        ->test(Products::class, ['supplier' => $this->supplier])
        ->call('startAdd');

    fillLink($component, $this->product)->call('saveLink')->assertHasNoErrors();

    $link = SupplierProduct::first();

    expect($link->organization_id)->toBe($this->org->id)
        ->and($link->supplier_id)->toBe($this->supplier->id)
        ->and($link->lead_time_days)->toBe(14)
        ->and($link->lead_time_std_dev_days)->toBe(3)
        ->and($link->minimum_order_quantity)->toBe(50)
        ->and($link->order_multiple)->toBe(25)
        ->and($link->unit_cost)->toBe('120.50');
});

test('blank optional fields are stored as null', function () {
    $component = Livewire::actingAs($this->manager)
        ->test(Products::class, ['supplier' => $this->supplier])
        ->call('startAdd');

    fillLink($component, $this->product, ['leadTimeStdDevDays' => '', 'orderMultiple' => '', 'unitCost' => ''])
        ->call('saveLink')
        ->assertHasNoErrors();

    $link = SupplierProduct::first();

    expect($link->lead_time_std_dev_days)->toBeNull()
        ->and($link->order_multiple)->toBeNull()
        ->and($link->unit_cost)->toBeNull();
});

test('a product from another organization cannot be linked', function () {
    $foreign = Product::factory()->create(['organization_id' => $this->other->id]);

    $component = Livewire::actingAs($this->manager)
        ->test(Products::class, ['supplier' => $this->supplier])
        ->call('startAdd');

    fillLink($component, $foreign)->call('saveLink')->assertHasErrors(['productId' => 'exists']);

    expect(SupplierProduct::count())->toBe(0);
});

test('the same product cannot be linked twice', function () {
    SupplierProduct::factory()->create([
        'organization_id' => $this->org->id,
        'supplier_id' => $this->supplier->id,
        'product_id' => $this->product->id,
    ]);

    $component = Livewire::actingAs($this->manager)
        ->test(Products::class, ['supplier' => $this->supplier])
        ->call('startAdd');

    fillLink($component, $this->product)->call('saveLink')->assertHasErrors(['productId' => 'unique']);
});

test('lead time must be a sensible whole number of days', function () {
    foreach (['0', 'abc', '400', '1.5', ''] as $bad) {
        $component = Livewire::actingAs($this->manager)
            ->test(Products::class, ['supplier' => $this->supplier])
            ->call('startAdd');

        fillLink($component, $this->product, ['leadTimeDays' => $bad])->call('saveLink')->assertHasErrors(['leadTimeDays']);
    }

    expect(SupplierProduct::count())->toBe(0);
});

test('editing a link changes its lead time', function () {
    $link = SupplierProduct::factory()->create([
        'organization_id' => $this->org->id,
        'supplier_id' => $this->supplier->id,
        'product_id' => $this->product->id,
        'lead_time_days' => 7,
    ]);

    Livewire::actingAs($this->manager)
        ->test(Products::class, ['supplier' => $this->supplier])
        ->call('startEdit', $link->id)
        ->assertSet('leadTimeDays', '7')
        ->set('leadTimeDays', '21')
        ->call('saveLink')
        ->assertHasNoErrors();

    expect($link->fresh()->lead_time_days)->toBe(21);
});

test('the product of an existing link cannot be swapped', function () {
    $link = SupplierProduct::factory()->create([
        'organization_id' => $this->org->id,
        'supplier_id' => $this->supplier->id,
        'product_id' => $this->product->id,
    ]);

    $swap = Product::factory()->create(['organization_id' => $this->org->id]);

    Livewire::actingAs($this->manager)
        ->test(Products::class, ['supplier' => $this->supplier])
        ->call('startEdit', $link->id)
        ->set('productId', (string) $swap->id)
        ->call('saveLink');

    expect($link->fresh()->product_id)->toBe($this->product->id);
});

test('marking a link preferred clears the flag on the products other suppliers', function () {
    $second = Supplier::factory()->create(['organization_id' => $this->org->id]);

    $existing = SupplierProduct::factory()->create([
        'organization_id' => $this->org->id,
        'supplier_id' => $second->id,
        'product_id' => $this->product->id,
        'is_preferred' => true,
    ]);

    $component = Livewire::actingAs($this->manager)
        ->test(Products::class, ['supplier' => $this->supplier])
        ->call('startAdd');

    fillLink($component, $this->product)->set('isPreferred', true)->call('saveLink')->assertHasNoErrors();

    expect($existing->fresh()->is_preferred)->toBeFalse()
        ->and(SupplierProduct::where('supplier_id', $this->supplier->id)->first()->is_preferred)->toBeTrue();
});

test('a link belonging to another supplier cannot be removed from this screen', function () {
    $second = Supplier::factory()->create(['organization_id' => $this->org->id]);

    $link = SupplierProduct::factory()->create([
        'organization_id' => $this->org->id,
        'supplier_id' => $second->id,
        'product_id' => $this->product->id,
    ]);

    try {
        Livewire::actingAs($this->manager)
            ->test(Products::class, ['supplier' => $this->supplier])
            ->call('removeLink', $link->id);
    } catch (ModelNotFoundException) {
        // Expected: the link is not found through this supplier.
    }

    expect(SupplierProduct::count())->toBe(1);
});

test('a link can be removed', function () {
    $link = SupplierProduct::factory()->create([
        'organization_id' => $this->org->id,
        'supplier_id' => $this->supplier->id,
        'product_id' => $this->product->id,
    ]);

    Livewire::actingAs($this->manager)
        ->test(Products::class, ['supplier' => $this->supplier])
        ->call('removeLink', $link->id);

    expect(SupplierProduct::count())->toBe(0);
});

test('a viewer can read the page but cannot save', function () {
    $component = Livewire::actingAs($this->viewer)
        ->test(Products::class, ['supplier' => $this->supplier]);

    fillLink($component, $this->product);

    try {
        $component->call('saveLink');
    } catch (AuthorizationException) {
        // Expected. The outcome below is what matters.
    }

    expect(SupplierProduct::count())->toBe(0);
});

test('a supplier from another organization returns 404', function () {
    $foreign = Supplier::factory()->create(['organization_id' => $this->other->id]);

    $this->actingAs($this->manager)->get(route('suppliers.products', $foreign->id))->assertNotFound();
});
