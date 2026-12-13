<?php

use App\Enums\Permission as P;
use App\Livewire\Users\Index;
use App\Models\AuditLog;
use App\Models\Organization;
use App\Models\Role;
use App\Models\User;
use App\Services\Organizations\ProvisionsOrganization;
use Database\Seeders\PermissionSeeder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;

function usersRole(Organization $org, string $slug): Role
{
    return $org->roles()->where('slug', $slug)->firstOrFail();
}

function usersMember(Organization $org, ?Role $role): User
{
    return User::factory()->create(['organization_id' => $org->id, 'role_id' => $role?->id]);
}

beforeEach(function () {
    $this->seed(PermissionSeeder::class);

    $this->org = Organization::factory()->create();
    $this->other = Organization::factory()->create();

    (new ProvisionsOrganization)->provision($this->org);

    $this->ownerRole = usersRole($this->org, 'owner');
    $this->planner = usersRole($this->org, 'planner');
    $this->viewerRole = usersRole($this->org, 'viewer');

    $this->owner = usersMember($this->org, $this->ownerRole);

    $managerRole = Role::factory()->create(['organization_id' => $this->org->id]);
    $managerRole->syncPermissions([P::UsersManage, P::ProductsView]);
    $this->manager = usersMember($this->org, $managerRole);
});

test('the list only shows users from the user organization', function () {
    usersMember($this->org, $this->planner);
    usersMember($this->org, $this->viewerRole);
    User::factory()->count(3)->create(['organization_id' => $this->other->id]);

    Livewire::actingAs($this->owner)
        ->test(Index::class)
        ->assertViewHas('users', fn ($users) => $users->total() === 4);
});

test('an owner can add a user, who gets the organization, the role and a one time password', function () {
    $component = Livewire::actingAs($this->owner)
        ->test(Index::class)
        ->call('startAdd')
        ->set('name', 'Sita Rai')
        ->set('email', 'Sita@Example.test')
        ->set('roleId', (string) $this->planner->id)
        ->call('save')
        ->assertHasNoErrors();

    $new = User::where('email', 'sita@example.test')->first();

    expect($new->organization_id)->toBe($this->org->id)
        ->and($new->role_id)->toBe($this->planner->id)
        ->and($new->email_verified_at)->not->toBeNull();

    $component->assertSet('issuedPassword', fn ($p) => is_string($p) && strlen($p) === 16 && Hash::check($p, $new->password));

    $log = AuditLog::withoutGlobalScopes()->where('event', 'access.user_created')->first();

    expect($log->user_id)->toBe($this->owner->id)
        ->and(json_encode($log->properties))->not->toContain('password');
});

test('the password disappears once dismissed', function () {
    Livewire::actingAs($this->owner)
        ->test(Index::class)
        ->call('startAdd')
        ->set('name', 'Sita Rai')
        ->set('email', 'sita@example.test')
        ->set('roleId', (string) $this->planner->id)
        ->call('save')
        ->call('dismissPassword')
        ->assertSet('issuedPassword', null);
});

test('an email that is already in use is refused', function () {
    User::factory()->create(['email' => 'taken@example.test', 'organization_id' => $this->other->id]);

    Livewire::actingAs($this->owner)
        ->test(Index::class)
        ->call('startAdd')
        ->set('name', 'Someone')
        ->set('email', 'taken@example.test')
        ->set('roleId', (string) $this->planner->id)
        ->call('save')
        ->assertHasErrors(['email' => 'unique']);
});

test('a role from another organization cannot be assigned', function () {
    $foreign = Role::factory()->create(['organization_id' => $this->other->id]);

    Livewire::actingAs($this->owner)
        ->test(Index::class)
        ->call('startAdd')
        ->set('name', 'Someone')
        ->set('email', 'someone@example.test')
        ->set('roleId', (string) $foreign->id)
        ->call('save')
        ->assertHasErrors(['roleId' => 'exists']);

    expect(User::where('email', 'someone@example.test')->exists())->toBeFalse();
});

test('a user cannot assign a role holding permissions they lack', function () {
    Livewire::actingAs($this->manager)
        ->test(Index::class)
        ->call('startAdd')
        ->set('name', 'Someone')
        ->set('email', 'someone@example.test')
        ->set('roleId', (string) $this->ownerRole->id)
        ->call('save')
        ->assertHasErrors(['roleId']);

    expect(User::where('email', 'someone@example.test')->exists())->toBeFalse();
});

test('a role within the assigners own permissions can be assigned', function () {
    $catalogue = Role::factory()->create(['organization_id' => $this->org->id]);
    $catalogue->syncPermissions([P::ProductsView]);

    Livewire::actingAs($this->manager)
        ->test(Index::class)
        ->call('startAdd')
        ->set('name', 'Someone')
        ->set('email', 'someone@example.test')
        ->set('roleId', (string) $catalogue->id)
        ->call('save')
        ->assertHasNoErrors();

    expect(User::where('email', 'someone@example.test')->value('role_id'))->toBe($catalogue->id);
});

test('changing a role is recorded', function () {
    $member = usersMember($this->org, $this->planner);

    Livewire::actingAs($this->owner)
        ->test(Index::class)
        ->call('startEdit', $member->id)
        ->set('roleId', (string) $this->viewerRole->id)
        ->call('save')
        ->assertHasNoErrors();

    expect($member->fresh()->role_id)->toBe($this->viewerRole->id)
        ->and(AuditLog::withoutGlobalScopes()->where('event', 'access.role_changed')->count())->toBe(1);
});

test('a user cannot change their own role', function () {
    Livewire::actingAs($this->owner)
        ->test(Index::class)
        ->call('startEdit', $this->owner->id)
        ->set('roleId', (string) $this->planner->id)
        ->call('save')
        ->assertHasErrors(['roleId']);

    expect($this->owner->fresh()->role_id)->toBe($this->ownerRole->id);
});

test('the last owner cannot be demoted', function () {
    $everything = Role::factory()->create(['organization_id' => $this->org->id]);
    $everything->syncPermissions(P::cases());
    $admin = usersMember($this->org, $everything);

    Livewire::actingAs($admin)
        ->test(Index::class)
        ->call('startEdit', $this->owner->id)
        ->set('roleId', (string) $this->planner->id)
        ->call('save')
        ->assertHasErrors(['roleId']);

    expect($this->owner->fresh()->role_id)->toBe($this->ownerRole->id);
});

test('one of two owners can be demoted', function () {
    $second = usersMember($this->org, $this->ownerRole);

    Livewire::actingAs($this->owner)
        ->test(Index::class)
        ->call('startEdit', $second->id)
        ->set('roleId', (string) $this->planner->id)
        ->call('save')
        ->assertHasNoErrors();

    expect($second->fresh()->role_id)->toBe($this->planner->id);
});

test('removing access detaches a user from the organization and role', function () {
    $member = usersMember($this->org, $this->planner);

    Livewire::actingAs($this->owner)->test(Index::class)->call('removeAccess', $member->id);

    $member->refresh();

    expect($member->organization_id)->toBeNull()
        ->and($member->role_id)->toBeNull()
        ->and(AuditLog::withoutGlobalScopes()->where('event', 'access.user_removed')->count())->toBe(1);
});

test('a user cannot remove their own access', function () {
    Livewire::actingAs($this->owner)->test(Index::class)->call('removeAccess', $this->owner->id);

    expect($this->owner->fresh()->organization_id)->toBe($this->org->id);
});

test('the last owner cannot have access removed', function () {
    $everything = Role::factory()->create(['organization_id' => $this->org->id]);
    $everything->syncPermissions(P::cases());
    $admin = usersMember($this->org, $everything);

    Livewire::actingAs($admin)->test(Index::class)->call('removeAccess', $this->owner->id);

    expect($this->owner->fresh()->organization_id)->toBe($this->org->id);
});

test('a user cannot manage someone with more access than they have', function () {
    Livewire::actingAs($this->manager)
        ->test(Index::class)
        ->call('startEdit', $this->owner->id)
        ->assertSet('showForm', false)
        ->call('removeAccess', $this->owner->id);

    expect($this->owner->fresh()->organization_id)->toBe($this->org->id);
});

test('a user from another organization cannot be edited or removed', function () {
    $foreign = User::factory()->create(['organization_id' => $this->other->id]);

    expect(fn () => Livewire::actingAs($this->owner)->test(Index::class)->call('startEdit', $foreign->id))
        ->toThrow(ModelNotFoundException::class);

    expect(fn () => Livewire::actingAs($this->owner)->test(Index::class)->call('removeAccess', $foreign->id))
        ->toThrow(ModelNotFoundException::class);

    expect($foreign->fresh()->organization_id)->toBe($this->other->id);
});

test('a user without the permission is forbidden', function () {
    $stranger = usersMember($this->org, $this->viewerRole);

    Livewire::actingAs($stranger)->test(Index::class)->assertForbidden();
});
