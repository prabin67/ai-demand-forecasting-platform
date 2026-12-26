<?php

use App\Models\Organization;

test('the final test refuses a candidate that is neither a method nor a rule', function () {
    $org = Organization::factory()->create(['slug' => 'final-test-org']);

    $this->artisan('forecast:backtest', ['--organization' => $org->slug, '--final-candidates' => 'exponential_smoothing,magic'])
        ->expectsOutputToContain('Candidate "magic" is neither a method name nor a rule such as 3x12.')
        ->assertExitCode(1);
});

test('a rule written the wrong way round is refused as a candidate', function () {
    $org = Organization::factory()->create(['slug' => 'final-test-org-2']);

    $this->artisan('forecast:backtest', ['--organization' => $org->slug, '--final-candidates' => '12x'])
        ->expectsOutputToContain('Candidate "12x" is neither a method name nor a rule such as 3x12.')
        ->assertExitCode(1);
});

test('known methods and rules are accepted and the run goes on to look for history', function () {
    $org = Organization::factory()->create(['slug' => 'final-test-org-3']);

    $this->artisan('forecast:backtest', ['--organization' => $org->slug, '--final-candidates' => 'exponential_smoothing, 1x8,3x12,6x12'])
        ->expectsOutputToContain('Not enough weekly history')
        ->assertExitCode(1);
});
