<?php

namespace App\Console\Commands;

use App\Models\Organization;
use App\Services\Forecasting\Backtest;
use App\Services\Forecasting\DemandSeriesBuilder;
use App\Services\Forecasting\ForecastEngine;
use App\Services\Forecasting\Methods\ForecastMethod;
use App\Services\Forecasting\Methods\RemoteMethod;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class CalibrateIntervals extends Command
{
    protected $signature = 'forecast:calibrate
        {--organization=demo-org : Organization slug}
        {--origins=10 : How many past points to learn from}
        {--step=4 : Weeks between those points}
        {--horizon=12 : Weeks ahead to learn the interval for}
        {--holdout=8 : Weeks the forecast run measures its error on; must match the runs}';

    protected $description = 'Learn how wide the 80% forecast interval must be at each week ahead, from how wrong past forecasts were';

    public function handle(ForecastEngine $engine, DemandSeriesBuilder $builder, Backtest $backtest): int
    {
        $organization = Organization::where('slug', $this->option('organization'))->first();

        if ($organization === null) {
            $this->error('Organization not found.');

            return self::FAILURE;
        }

        $origins = max(1, (int) $this->option('origins'));
        $step = max(1, (int) $this->option('step'));
        $horizon = max(1, (int) $this->option('horizon'));
        $holdout = max(1, (int) $this->option('holdout'));

        $methods = $engine->methods();
        $remote = count(array_filter($methods, fn (ForecastMethod $method): bool => $method instanceof RemoteMethod));
        $pythonStatus = ! config('forecasting.python.enabled') ? 'disabled' : ($remote > 0 ? 'available' : 'unreachable');

        if ($pythonStatus === 'unreachable') {
            $this->warn('The Python service is enabled but did not answer. The curve would be learned from the PHP methods only and would not suit runs that use Python. Start the service and try again.');

            return self::FAILURE;
        }

        // The same rule the forecast run uses to choose a method, so the curve fits what the app delivers.
        $selector = $engine->selector();
        $row = 'chosen';

        $this->info('Learning the interval from up to '.$origins." past forecasts per product, {$step} weeks apart, {$horizon} weeks ahead.");

        $cases = $backtest->cases($builder->build($organization->id), $methods, $origins, $step, $horizon, $holdout, [$row => $selector]);
        $cases = array_values(array_filter($cases, fn (array $case): bool => isset($case['forecasts'][$row])));

        $curve = $backtest->calibrate($cases, [$row], $horizon)[$row] ?? [];

        if ($curve === []) {
            $this->error('Not enough history to learn from: it takes at least 20 forecasts for each week ahead. Nothing was saved and forecasts keep the flat interval.');

            return self::FAILURE;
        }

        $check = $backtest->calibrationCheck($cases, [$row], $step, $horizon);
        $held = $check['methods'][$row] ?? null;
        $rule = $selector->windows.' windows of '.($selector->length ?? $holdout).' weeks, '.$selector->step.' weeks apart';

        DB::table('interval_calibrations')->insert([
            'organization_id' => $organization->id,
            'multipliers' => json_encode(array_map(fn (float $z): float => round($z, 4), $curve)),
            'level' => 0.8,
            'holdout_periods' => $holdout,
            'horizon_periods' => $horizon,
            'origins' => $origins,
            'step_weeks' => $step,
            'forecasts_used' => count($cases),
            'rule' => $rule,
            'methods' => json_encode(array_map(fn (ForecastMethod $method): string => $method->name(), $methods)),
            'python_status' => $pythonStatus,
            'coverage_flat' => $held['flat'] ?? null,
            'coverage_calibrated' => $held['calibrated'] ?? null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->newLine();
        $this->line('Width of the interval as a multiple of sigma, by weeks ahead (the old rule used 1.28 everywhere):');
        $this->table(
            ['Week ahead', 'Multiple of sigma'],
            array_map(fn (int $week, float $z): array => [$week, sprintf('%.2f', $z)], array_keys($curve), $curve),
        );

        if ($check !== null && $held !== null) {
            $this->line(sprintf(
                'Held-out check: learned from the %d older origins, tested on the %d newest (%d forecasts). Share of actual weeks inside the interval: %s with the old rule, %s with this one (target 80%%).',
                $check['calibration_origins'],
                $check['test_origins'],
                $check['test_cases'],
                $this->percent($held['flat']),
                $this->percent($held['calibrated']),
            ));
        } else {
            $this->warn('Too few origins to test the curve on newer weeks than it learned from. Use --origins=10 or more.');
        }

        $this->info("Saved for {$organization->slug}. The next forecast run uses it.");

        return self::SUCCESS;
    }

    private function percent(?float $value): string
    {
        return $value === null ? 'n/a' : sprintf('%.1f%%', $value * 100);
    }
}
