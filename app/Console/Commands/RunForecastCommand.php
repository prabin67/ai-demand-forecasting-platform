<?php

namespace App\Console\Commands;

use App\Enums\ForecastRunStatus;
use App\Models\ForecastRun;
use App\Models\Organization;
use App\Services\Forecasting\ForecastEngine;
use Illuminate\Console\Command;

class RunForecastCommand extends Command
{
    protected $signature = 'forecast:run
        {--organization=demo-org : Organization slug}
        {--horizon=12 : Weeks to forecast}
        {--holdout=8 : Weeks held back for backtesting}';

    protected $description = 'Run a demand forecast for an organization';

    public function handle(ForecastEngine $engine): int
    {
        $organization = Organization::where('slug', $this->option('organization'))->first();

        if ($organization === null) {
            $this->error('Organization not found.');

            return self::FAILURE;
        }

        $run = new ForecastRun([
            'status' => ForecastRunStatus::Pending,
            'granularity' => 'weekly',
            'horizon_periods' => (int) $this->option('horizon'),
            'holdout_periods' => (int) $this->option('holdout'),
        ]);
        $run->organization_id = $organization->id;
        $run->save();

        $this->info('Running forecast...');

        $engine->run($run);
        $run->refresh();

        if ($run->products_forecasted === 0) {
            $this->warn('No products could be forecasted. Import sales history first (php artisan demo:sales, then upload it).');

            return self::FAILURE;
        }

        $this->table(
            ['Forecasted', 'Skipped', 'History', 'Overall WAPE'],
            [[
                $run->products_forecasted,
                $run->products_skipped,
                $run->history_start->toDateString().' to '.$run->history_end->toDateString(),
                $run->metrics['overall_wape'] === null ? 'n/a' : round($run->metrics['overall_wape'] * 100, 1).'%',
            ]],
        );
        $this->line('Python service: '.($run->parameters['python_service'] ?? 'disabled'));
        $this->line('Methods chosen:');

        foreach ($run->metrics['model_wins'] as $model => $count) {
            $this->line("  {$model}: {$count}");
        }

        return self::SUCCESS;
    }
}
