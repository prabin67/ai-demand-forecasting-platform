<?php

use App\Enums\Permission as PermissionEnum;
use App\Models\Organization;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\Organizations\ProvisionsOrganization;
use Database\Seeders\PermissionSeeder;
use Illuminate\Database\QueryException;

beforeEach(function () {
    $this->seed(PermissionSeeder::class);
});

test('every enum permission is seeded', function () {
    expect(Permission::count())->toBe(count(PermissionEnum::cases()));
});

test('seeding twice does not duplicate permissions', function () {
    $this->seed(PermissionSeeder::class);

    expect(Permission::count())->toBe(count(PermissionEnum::cases()));
});

test('a role belongs to an organization', function () {
    $organization = Organization::factory()->create();

    $role = Role::factory()->create(['organization_id' => $organization->id]);

    expect($role->organization->id)->toBe($organization->id)
        ->and($organization->roles)->toHaveCount(1);
});

test('two organizations can use the same role slug', function () {
    $first = Organization::factory()->create();
    $second = Organization::factory()->create();

    Role::factory()->create(['organization_id' => $first->id, 'slug' => 'manager']);
    $other = Role::factory()->create(['organization_id' => $second->id, 'slug' => 'manager']);

    expect($other->slug)->toBe('manager');
});

test('one organization cannot reuse a role slug', function () {
    $organization = Organization::factory()->create();

    Role::factory()->count(2)->create([
        'organization_id' => $organization->id,
        'slug' => 'manager',
    ]);
})->throws(QueryException::class);

test('a role can be given permissions', function () {
    $role = Role::factory()->create();

    $role->syncPermissions([
        PermissionEnum::ProductsView,
        PermissionEnum::InventoryView,
    ]);

    expect($role->permissions)->toHaveCount(2)
        ->and($role->hasPermission(PermissionEnum::ProductsView))->toBeTrue()
        ->and($role->hasPermission(PermissionEnum::ProductsManage))->toBeFalse();
});

test('syncing permissions replaces rather than appends', function () {
    $role = Role::factory()->create();

    $role->syncPermissions([PermissionEnum::ProductsView, PermissionEnum::ProductsManage]);
    $role->syncPermissions([PermissionEnum::InventoryView]);

    expect($role->permissions)->toHaveCount(1)
        ->and($role->hasPermission(PermissionEnum::ProductsView))->toBeFalse()
        ->and($role->hasPermission(PermissionEnum::InventoryView))->toBeTrue();
});

test('a permission cannot be attached to a role twice', function () {
    $role = Role::factory()->create();
    $permission = Permission::first();

    $role->permissions()->attach($permission->id);
    $role->permissions()->attach($permission->id);
})->throws(QueryException::class);

test('a user inherits permissions from their role', function () {
    $organization = Organization::factory()->create();

    $role = Role::factory()->create(['organization_id' => $organization->id]);
    $role->syncPermissions([PermissionEnum::ForecastsRun]);

    $user = User::factory()->create([
        'organization_id' => $organization->id,
        'role_id' => $role->id,
    ]);

    expect($user->hasPermission(PermissionEnum::ForecastsRun))->toBeTrue()
        ->and($user->hasPermission(PermissionEnum::UsersManage))->toBeFalse();
});

test('a user without a role has no permissions', function () {
    $user = User::factory()->create(['role_id' => null]);

    expect($user->hasPermission(PermissionEnum::ProductsView))->toBeFalse()
        ->and($user->hasPermission(PermissionEnum::UsersManage))->toBeFalse();
});

test('provisioning creates the three default roles', function () {
    $organization = Organization::factory()->create();

    (new ProvisionsOrganization)->provision($organization);

    expect($organization->roles()->count())->toBe(3)
        ->and($organization->roles()->pluck('slug')->all())
        ->toEqualCanonicalizing(['owner', 'planner', 'viewer']);
});

test('the owner role holds every permission', function () {
    $organization = Organization::factory()->create();

    (new ProvisionsOrganization)->provision($organization);

    $owner = $organization->roles()->where('slug', 'owner')->first();

    expect($owner->permissions)->toHaveCount(count(PermissionEnum::cases()))
        ->and($owner->is_system)->toBeTrue();
});

test('a planner cannot approve reorders or manage users', function () {
    $organization = Organization::factory()->create();

    (new ProvisionsOrganization)->provision($organization);

    $planner = $organization->roles()->where('slug', 'planner')->first();

    expect($planner->hasPermission(PermissionEnum::ForecastsRun))->toBeTrue()
        ->and($planner->hasPermission(PermissionEnum::ReorderView))->toBeTrue()
        ->and($planner->hasPermission(PermissionEnum::ReorderApprove))->toBeFalse()
        ->and($planner->hasPermission(PermissionEnum::UsersManage))->toBeFalse();
});

test('a viewer holds only read permissions', function () {
    $organization = Organization::factory()->create();

    (new ProvisionsOrganization)->provision($organization);

    $viewer = $organization->roles()->where('slug', 'viewer')->first();

    expect($viewer->hasPermission(PermissionEnum::InventoryView))->toBeTrue()
        ->and($viewer->hasPermission(PermissionEnum::InventoryAdjust))->toBeFalse()
        ->and($viewer->hasPermission(PermissionEnum::DataImport))->toBeFalse()
        ->and($viewer->hasPermission(PermissionEnum::ForecastsRun))->toBeFalse();
});

test('a user only belongs to their own organization', function () {
    $organization = Organization::factory()->create();
    $other = Organization::factory()->create();

    $user = User::factory()->create(['organization_id' => $organization->id]);

    expect($user->belongsToOrganization($organization->id))->toBeTrue()
        ->and($user->belongsToOrganization($other->id))->toBeFalse()
        ->and($user->belongsToOrganization(null))->toBeFalse();
});

test('deleting an organization removes its roles but not the permissions', function () {
    $organization = Organization::factory()->create();

    (new ProvisionsOrganization)->provision($organization);

    $organization->delete();

    expect(Role::count())->toBe(0)
        ->and(Permission::count())->toBe(count(PermissionEnum::cases()));
});

test('deleting an organization keeps its users but detaches them from the organization and role', function () {
    $organization = Organization::factory()->create();

    (new ProvisionsOrganization)->provision($organization);

    $owner = $organization->roles()->where('slug', 'owner')->first();

    $user = User::factory()->create([
        'organization_id' => $organization->id,
        'role_id' => $owner->id,
    ]);

    $organization->delete();

    $user->refresh();

    expect(Role::count())->toBe(0)
        ->and($user->organization_id)->toBeNull()
        ->and($user->role_id)->toBeNull();
});

test('only the owner and the planner can generate explanations by default', function () {
    $roles = ProvisionsOrganization::defaultRoles();

    expect($roles['owner']['permissions'])->toContain(PermissionEnum::ReorderExplain)
        ->and($roles['planner']['permissions'])->toContain(PermissionEnum::ReorderExplain)
        ->and($roles['viewer']['permissions'])->not->toContain(PermissionEnum::ReorderExplain);
});
