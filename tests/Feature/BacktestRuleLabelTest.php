<?php

use App\Models\Organization;

test('the backtest names the rule the application really uses', function () {
    $org = Organization::factory()->create(['slug' => 'label-org']);

    // No history, so the command stops early. The rule is printed before it does.
    $this->artisan('forecast:backtest', ['--organization' => $org->slug])
        ->expectsOutputToContain('app_selection is the rule the application uses: 3 windows of 12 weeks, 4 weeks apart')
        ->assertExitCode(1);
});

test('the label follows the selection settings', function () {
    config([
        'forecasting.selection.windows' => 1,
        'forecasting.selection.length' => 8,
        'forecasting.selection.step' => 2,
    ]);

    $org = Organization::factory()->create(['slug' => 'label-org-two']);

    $this->artisan('forecast:backtest', ['--organization' => $org->slug])
        ->expectsOutputToContain('1 window of 8 weeks, 2 weeks apart')
        ->assertExitCode(1);
});
