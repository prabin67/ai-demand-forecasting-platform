<?php

use App\Models\Organization;
use App\Models\User;

test('an organization can have many users', function () {
    $organization = Organization::factory()->create();

    $users = User::factory()
        ->count(2)
        ->create([
            'organization_id' => $organization->id,
        ]);

    expect($organization->users)
        ->toHaveCount(2)
        ->each->toBeInstanceOf(User::class);
});
test('a user belongs to an organization', function () {
    $organization = Organization::factory()->create();

    $user = User::factory()->create([
        'organization_id' => $organization->id,
    ]);

    expect($user->organization)
        ->toBeInstanceOf(Organization::class)
        ->and($user->organization->id)->toBe($organization->id);
});

test('a user can exist without an organization', function () {
    $user = User::factory()->create([
        'organization_id' => null,
    ]);

    expect($user->organization)->toBeNull();
});
