<?php

use App\Enums\Permission as PermissionEnum;
use App\Livewire\Warehouses\Form;
use App\Livewire\Warehouses\Index;
use App\Models\Organization;
use App\Models\Role;
use App\Models\User;
use App\Models\Warehouse;
use Database\Seeders\PermissionSeeder;
use Livewire\Livewire;

beforeEach(function () {
    $this->seed(PermissionSeeder::class);

    $this->org = Organization::factory()->create();
    $this->other = Organization::factory()->create();

    $role = Role::factory()->create(['organization_id' => $this->org->id]);
    $role->syncPermissions([PermissionEnum::WarehousesManage]);

    $this->user = User::factory()->create(['organization_id' => $this->org->id, 'role_id' => $role->id]);
});

test('the list only shows warehouses from the user organization', function () {
    Warehouse::factory()->count(2)->create(['organization_id' => $this->org->id]);
    Warehouse::factory()->count(3)->create(['organization_id' => $this->other->id]);

    Livewire::actingAs($this->user)
        ->test(Index::class)
        ->assertViewHas('warehouses', fn ($w) => $w->count() === 2);
});

test('the first warehouse becomes the default even if not ticked', function () {
    Livewire::actingAs($this->user)
        ->test(Form::class)
        ->set('code', 'WH-01')
        ->set('name', 'Main')
        ->set('is_default', false)
        ->call('save')
        ->assertHasNoErrors();

    $warehouse = Warehouse::withoutGlobalScopes()->first();

    expect($warehouse->is_default)->toBeTrue()
        ->and($warehouse->organization_id)->toBe($this->org->id);
});

test('making a warehouse the default replaces the previous default', function () {
    $old = Warehouse::factory()->default()->create(['organization_id' => $this->org->id]);

    Livewire::actingAs($this->user)
        ->test(Form::class)
        ->set('code', 'WH-02')
        ->set('name', 'Second')
        ->set('is_default', true)
        ->call('save')
        ->assertHasNoErrors();

    expect($old->fresh()->is_default)->toBeFalse()
        ->and(Warehouse::withoutGlobalScopes()->where('code', 'WH-02')->first()->is_default)->toBeTrue()
        ->and(Warehouse::withoutGlobalScopes()->where('is_default', true)->count())->toBe(1);
});

test('another organizations default is left alone', function () {
    $foreign = Warehouse::factory()->default()->create(['organization_id' => $this->other->id]);

    Livewire::actingAs($this->user)
        ->test(Form::class)
        ->set('code', 'WH-02')
        ->set('name', 'Mine')
        ->set('is_default', true)
        ->call('save');

    expect($foreign->fresh()->is_default)->toBeTrue();
});

test('the only default cannot be unticked', function () {
    $default = Warehouse::factory()->default()->create(['organization_id' => $this->org->id]);

    Livewire::actingAs($this->user)
        ->test(Form::class, ['warehouse' => $default])
        ->set('is_default', false)
        ->call('save')
        ->assertHasErrors(['is_default']);

    expect($default->fresh()->is_default)->toBeTrue();
});

test('the default warehouse cannot be deactivated', function () {
    $default = Warehouse::factory()->default()->create(['organization_id' => $this->org->id]);

    Livewire::actingAs($this->user)
        ->test(Form::class, ['warehouse' => $default])
        ->set('is_active', false)
        ->call('save')
        ->assertHasErrors(['is_active']);

    expect($default->fresh()->is_active)->toBeTrue();
});

test('a warehouse that is not the default can be deactivated', function () {
    Warehouse::factory()->default()->create(['organization_id' => $this->org->id]);
    $second = Warehouse::factory()->create(['organization_id' => $this->org->id]);

    Livewire::actingAs($this->user)
        ->test(Form::class, ['warehouse' => $second])
        ->set('is_active', false)
        ->call('save')
        ->assertHasNoErrors();

    expect($second->fresh()->is_active)->toBeFalse();
});

test('a duplicate code is rejected but another organization may reuse it', function () {
    Warehouse::factory()->create(['organization_id' => $this->org->id, 'code' => 'WH-01']);
    Warehouse::factory()->create(['organization_id' => $this->other->id, 'code' => 'WH-09']);

    Livewire::actingAs($this->user)
        ->test(Form::class)
        ->set('code', 'WH-01')
        ->set('name', 'Dup')
        ->call('save')
        ->assertHasErrors(['code' => 'unique']);

    Livewire::actingAs($this->user)
        ->test(Form::class)
        ->set('code', 'WH-09')
        ->set('name', 'Fine')
        ->call('save')
        ->assertHasNoErrors();
});

test('a warehouse from another organization cannot be opened for editing', function () {
    $foreign = Warehouse::factory()->create(['organization_id' => $this->other->id]);

    $this->actingAs($this->user)->get(route('warehouses.edit', $foreign->id))->assertNotFound();
});

test('a user without the permission is forbidden', function () {
    $stranger = User::factory()->create(['organization_id' => $this->org->id, 'role_id' => null]);

    Livewire::actingAs($stranger)->test(Index::class)->assertForbidden();
    Livewire::actingAs($stranger)->test(Form::class)->assertForbidden();
});
