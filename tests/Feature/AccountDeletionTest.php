<?php

use App\Exceptions\LastOwnerException;
use App\Models\AuditLog;
use App\Models\Organization;
use App\Models\User;
use App\Services\Organizations\ProvisionsOrganization;
use Database\Seeders\PermissionSeeder;
use Livewire\Livewire;

beforeEach(function () {
    $this->seed(PermissionSeeder::class);

    $this->org = Organization::factory()->create();
    (new ProvisionsOrganization)->provision($this->org);

    $this->ownerRole = $this->org->roles()->where('slug', 'owner')->first();
    $this->plannerRole = $this->org->roles()->where('slug', 'planner')->first();

    $this->owner = User::factory()->create([
        'organization_id' => $this->org->id,
        'role_id' => $this->ownerRole->id,
    ]);
});

test('the only owner cannot delete their own account', function () {
    $this->actingAs($this->owner);

    expect(fn () => $this->owner->delete())->toThrow(LastOwnerException::class);

    expect(User::find($this->owner->id))->not->toBeNull()
        ->and(AuditLog::withoutGlobalScopes()->count())->toBe(0);
});

test('an owner can delete their account when another owner exists, and it is recorded', function () {
    User::factory()->create([
        'organization_id' => $this->org->id,
        'role_id' => $this->ownerRole->id,
    ]);

    $this->actingAs($this->owner);
    $this->owner->delete();

    $log = AuditLog::withoutGlobalScopes()->where('event', 'access.account_deleted')->first();

    expect(User::find($this->owner->id))->toBeNull()
        ->and($log->organization_id)->toBe($this->org->id)
        ->and($log->description)->toContain($this->owner->email);
});

test('another organizations owner does not count as a second owner', function () {
    $other = Organization::factory()->create();
    (new ProvisionsOrganization)->provision($other);

    User::factory()->create([
        'organization_id' => $other->id,
        'role_id' => $other->roles()->where('slug', 'owner')->first()->id,
    ]);

    $this->actingAs($this->owner);

    expect(fn () => $this->owner->delete())->toThrow(LastOwnerException::class);
});

test('a member who is not an owner can delete their account, and it is recorded', function () {
    $planner = User::factory()->create([
        'organization_id' => $this->org->id,
        'role_id' => $this->plannerRole->id,
    ]);

    $this->actingAs($planner);
    $planner->delete();

    expect(User::find($planner->id))->toBeNull()
        ->and(AuditLog::withoutGlobalScopes()->where('event', 'access.account_deleted')->count())->toBe(1);
});

test('the last owner is protected even when someone else deletes them', function () {

    $admin = User::factory()->create([
        'organization_id' => $this->org->id,
        'role_id' => $this->plannerRole->id,
    ]);

    $this->actingAs($admin);

    expect(fn () => $this->owner->delete())->toThrow(LastOwnerException::class);
});

test('a user with no organization can delete their account and nothing is recorded', function () {
    $loner = User::factory()->create(['organization_id' => null, 'role_id' => null]);

    $loner->delete();

    expect(User::find($loner->id))->toBeNull()
        ->and(AuditLog::withoutGlobalScopes()->count())->toBe(0);
});
test('the only owner sees why their account cannot be deleted and stays signed in', function () {
    $this->actingAs($this->owner);

    Livewire::test('pages::settings.delete-user-modal')
        ->set('password', 'password')
        ->call('deleteUser')
        ->assertHasErrors(['password'])
        ->assertSee('only Owner');

    expect(User::find($this->owner->id))->not->toBeNull();

    $this->assertAuthenticatedAs($this->owner);
});

test('an owner with a second owner can delete their account from settings, and who did it is recorded', function () {
    User::factory()->create([
        'organization_id' => $this->org->id,
        'role_id' => $this->ownerRole->id,
    ]);

    $this->actingAs($this->owner);

    Livewire::test('pages::settings.delete-user-modal')
        ->set('password', 'password')
        ->call('deleteUser')
        ->assertHasNoErrors()
        ->assertRedirect('/');

    expect(User::find($this->owner->id))->toBeNull()
        ->and(AuditLog::withoutGlobalScopes()->where('event', 'access.account_deleted')->count())->toBe(1);

    $this->assertGuest();
});
