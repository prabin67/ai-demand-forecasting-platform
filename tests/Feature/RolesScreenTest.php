<?php

use App\Enums\Permission as P;
use App\Livewire\Roles\Index;
use App\Models\AuditLog;
use App\Models\Organization;
use App\Models\Role;
use App\Models\User;
use App\Services\Organizations\ProvisionsOrganization;
use Database\Seeders\PermissionSeeder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Livewire\Livewire;

function rolesCustom(Organization $org, array $permissions, string $name = 'Custom'): Role
{
    $role = new Role(['name' => $name, 'slug' => str($name)->slug()->toString()]);
    $role->organization_id = $org->id;
    $role->save();
    $role->syncPermissions($permissions);

    return $role;
}

beforeEach(function () {
    $this->seed(PermissionSeeder::class);

    $this->org = Organization::factory()->create();
    $this->other = Organization::factory()->create();

    (new ProvisionsOrganization)->provision($this->org);

    $this->ownerRole = $this->org->roles()->where('slug', 'owner')->first();
    $this->planner = $this->org->roles()->where('slug', 'planner')->first();

    $this->owner = User::factory()->create(['organization_id' => $this->org->id, 'role_id' => $this->ownerRole->id]);

    $limited = rolesCustom($this->org, [P::RolesManage, P::ProductsView], 'Limited admin');
    $this->limited = User::factory()->create(['organization_id' => $this->org->id, 'role_id' => $limited->id]);
});

test('the list only shows roles from the user organization', function () {
    rolesCustom($this->other, [P::ProductsView], 'Foreign');

    Livewire::actingAs($this->owner)
        ->test(Index::class)
        ->assertViewHas('roles', fn ($roles) => $roles->count() === 4);
});

test('a custom role can be created with permissions', function () {
    Livewire::actingAs($this->owner)
        ->test(Index::class)
        ->call('startAdd')
        ->set('name', 'Warehouse Clerk')
        ->set('selected', ['inventory.view', 'inventory.adjust'])
        ->call('save')
        ->assertHasNoErrors();

    $role = Role::withoutGlobalScopes()->where('slug', 'warehouse-clerk')->first();

    expect($role->organization_id)->toBe($this->org->id)
        ->and($role->is_system)->toBeFalse()
        ->and($role->permissions->pluck('name')->sort()->values()->all())->toBe(['inventory.adjust', 'inventory.view'])
        ->and(AuditLog::withoutGlobalScopes()->where('event', 'access.role_created')->count())->toBe(1);
});

test('a role name that is already taken is refused', function () {
    Livewire::actingAs($this->owner)
        ->test(Index::class)
        ->call('startAdd')
        ->set('name', 'Planner')
        ->call('save')
        ->assertHasErrors(['name']);
});

test('the owner role cannot be changed', function () {
    Livewire::actingAs($this->owner)
        ->test(Index::class)
        ->call('startEdit', $this->ownerRole->id)
        ->set('selected', [])
        ->call('save');

    expect($this->ownerRole->fresh()->permissions()->count())->toBe(count(P::cases()));
});

test('a default role can be edited', function () {
    Livewire::actingAs($this->owner)
        ->test(Index::class)
        ->call('startEdit', $this->planner->id)
        ->set('selected', array_values(array_diff($this->planner->permissions->pluck('name')->all(), ['forecasts.run'])))
        ->call('save')
        ->assertHasNoErrors();

    expect($this->planner->fresh()->load('permissions')->hasPermission(P::ForecastsRun))->toBeFalse()
        ->and($this->planner->fresh()->load('permissions')->hasPermission(P::ForecastsView))->toBeTrue();
});

test('permissions the user does not hold cannot be granted', function () {
    Livewire::actingAs($this->limited)
        ->test(Index::class)
        ->call('startAdd')
        ->set('name', 'Sneaky')
        ->set('selected', ['products.view', 'audit.view', 'reorder.approve'])
        ->call('save')
        ->assertHasNoErrors();

    $role = Role::withoutGlobalScopes()->where('slug', 'sneaky')->first();

    expect($role->permissions->pluck('name')->all())->toBe(['products.view']);
});

test('editing keeps permissions the editor could not have granted', function () {
    $target = rolesCustom($this->org, [P::ProductsView, P::AuditView], 'Auditor');

    Livewire::actingAs($this->limited)
        ->test(Index::class)
        ->call('startEdit', $target->id)
        ->set('selected', [])
        ->call('save')
        ->assertHasNoErrors();

    expect($target->fresh()->permissions->pluck('name')->all())->toBe(['audit.view']);
});

test('a permission name that does not exist is rejected', function () {
    Livewire::actingAs($this->owner)
        ->test(Index::class)
        ->call('startAdd')
        ->set('name', 'Odd')
        ->set('selected', ['not.real'])
        ->call('save')
        ->assertHasErrors(['selected.0']);
});

test('an unused custom role can be deleted', function () {
    $role = rolesCustom($this->org, [P::ProductsView], 'Temporary');

    Livewire::actingAs($this->owner)->test(Index::class)->call('delete', $role->id);

    expect(Role::withoutGlobalScopes()->find($role->id))->toBeNull()
        ->and(AuditLog::withoutGlobalScopes()->where('event', 'access.role_deleted')->count())->toBe(1);
});

test('a role that users still hold cannot be deleted', function () {
    $role = rolesCustom($this->org, [P::ProductsView], 'In use');
    User::factory()->create(['organization_id' => $this->org->id, 'role_id' => $role->id]);

    Livewire::actingAs($this->owner)->test(Index::class)->call('delete', $role->id);

    expect(Role::withoutGlobalScopes()->find($role->id))->not->toBeNull();
});

test('default roles cannot be deleted', function () {
    Livewire::actingAs($this->owner)->test(Index::class)->call('delete', $this->planner->id);

    expect(Role::withoutGlobalScopes()->find($this->planner->id))->not->toBeNull();
});

test('a role from another organization cannot be opened or deleted', function () {
    $foreign = rolesCustom($this->other, [P::ProductsView], 'Foreign');

    expect(fn () => Livewire::actingAs($this->owner)->test(Index::class)->call('startEdit', $foreign->id))
        ->toThrow(ModelNotFoundException::class);

    expect(fn () => Livewire::actingAs($this->owner)->test(Index::class)->call('delete', $foreign->id))
        ->toThrow(ModelNotFoundException::class);

    expect(Role::withoutGlobalScopes()->find($foreign->id))->not->toBeNull();
});

test('a user without the permission is forbidden', function () {
    $viewer = User::factory()->create([
        'organization_id' => $this->org->id,
        'role_id' => $this->org->roles()->where('slug', 'viewer')->value('id'),
    ]);

    Livewire::actingAs($viewer)->test(Index::class)->assertForbidden();
});
