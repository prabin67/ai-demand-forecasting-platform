<?php

use App\Models\User;

test('guests see the landing page with a login link', function () {
    $this->get('/')
        ->assertOk()
        ->assertSee(config('app.name'))
        ->assertSee('Log in')
        ->assertDontSee('Laravel has an incredibly rich ecosystem');
});

test('a signed in user is offered the dashboard', function () {
    $this->actingAs(User::factory()->create())
        ->get('/')
        ->assertOk()
        ->assertSee('Open dashboard');
});
