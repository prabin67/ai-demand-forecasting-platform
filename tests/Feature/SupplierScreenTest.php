<?php

use App\Enums\Permission as PermissionEnum;
use App\Livewire\Suppliers\Form;
use App\Livewire\Suppliers\Index;
use App\Models\Organization;
use App\Models\Role;
use App\Models\Supplier;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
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
});

test('the list only shows suppliers from the user organization', function () {
    Supplier::factory()->count(2)->create(['organization_id' => $this->org->id]);
    Supplier::factory()->count(4)->create(['organization_id' => $this->other->id]);

    Livewire::actingAs($this->viewer)
        ->test(Index::class)
        ->assertViewHas('suppliers', fn ($s) => $s->total() === 2);
});

test('the status filter separates active and inactive suppliers', function () {
    Supplier::factory()->create(['organization_id' => $this->org->id, 'is_active' => true]);
    Supplier::factory()->create(['organization_id' => $this->org->id, 'is_active' => false]);

    Livewire::actingAs($this->viewer)
        ->test(Index::class)
        ->set('status', 'inactive')
        ->assertViewHas('suppliers', fn ($s) => $s->total() === 1);
});

test('a created supplier is stamped with the user organization', function () {
    Livewire::actingAs($this->manager)
        ->test(Form::class)
        ->set('code', 'SUP-100')
        ->set('name', 'Himal Traders')
        ->call('save')
        ->assertHasNoErrors()
        ->assertRedirect(route('suppliers.index'));

    $supplier = Supplier::withoutGlobalScopes()->first();

    expect($supplier->organization_id)->toBe($this->org->id)
        ->and($supplier->code)->toBe('SUP-100');
});

test('a duplicate code within the organization is rejected', function () {
    Supplier::factory()->create(['organization_id' => $this->org->id, 'code' => 'SUP-100']);

    Livewire::actingAs($this->manager)
        ->test(Form::class)
        ->set('code', 'SUP-100')
        ->set('name', 'Another')
        ->call('save')
        ->assertHasErrors(['code' => 'unique']);
});

test('the same code is allowed when another organization owns it', function () {
    Supplier::factory()->create(['organization_id' => $this->other->id, 'code' => 'SUP-100']);

    Livewire::actingAs($this->manager)
        ->test(Form::class)
        ->set('code', 'SUP-100')
        ->set('name', 'Mine')
        ->call('save')
        ->assertHasNoErrors();
});

test('saving a supplier without changing its code is allowed', function () {
    $supplier = Supplier::factory()->create(['organization_id' => $this->org->id, 'code' => 'SUP-100']);

    Livewire::actingAs($this->manager)
        ->test(Form::class, ['supplier' => $supplier])
        ->set('name', 'Renamed')
        ->call('save')
        ->assertHasNoErrors();

    expect($supplier->fresh()->name)->toBe('Renamed');
});

test('an invalid email is rejected', function () {
    Livewire::actingAs($this->manager)
        ->test(Form::class)
        ->set('code', 'SUP-1')
        ->set('name', 'X')
        ->set('email', 'not-an-email')
        ->call('save')
        ->assertHasErrors(['email']);
});

test('a supplier from another organization cannot be opened for editing', function () {
    $foreign = Supplier::factory()->create(['organization_id' => $this->other->id]);

    $this->actingAs($this->manager)->get(route('suppliers.edit', $foreign->id))->assertNotFound();
});

test('a viewer can see suppliers but not edit them', function () {
    $supplier = Supplier::factory()->create(['organization_id' => $this->org->id]);

    $this->actingAs($this->viewer)->get(route('suppliers.index'))->assertOk();

    Livewire::actingAs($this->viewer)->test(Form::class)->assertForbidden();
    Livewire::actingAs($this->viewer)->test(Form::class, ['supplier' => $supplier])->assertForbidden();
});

test('a user without supplier permission is forbidden', function () {
    $stranger = User::factory()->create(['organization_id' => $this->org->id, 'role_id' => null]);

    $this->actingAs($stranger)->get(route('suppliers.index'))->assertForbidden();
});
