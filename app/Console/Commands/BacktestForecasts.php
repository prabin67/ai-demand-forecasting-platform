<?php

namespace App\Console\Commands;

use App\Models\Organization;
use App\Services\Forecasting\Backtest;
use App\Services\Forecasting\DemandSeriesBuilder;
use App\Services\Forecasting\ForecastEngine;
use App\Services\Forecasting\Methods\ForecastMethod;
use Illuminate\Console\Command;

class BacktestForecasts extends Command
{
    protected $signature = 'forecast:backtest
        {--organization=demo-org : Organization slug}
        {--origins=8 : How many past points to forecast from}
        {--step=4 : Weeks between those points}
        {--horizon=12 : Weeks forecast from each point}
        {--output= : Also save the results as JSON, as a file name inside storage/app}';

    protected $description = 'Rolling-origin backtest: error and interval coverage of every method, over several past forecast origins';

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

        $methods = $engine->methods();
        $names = array_values(array_map(fn (ForecastMethod $method): string => $method->name(), $methods));
        $needs = [];

        foreach ($methods as $method) {
            $needs[$method->name()] = $method->minimumHistory();
        }

        $this->info("Forecasting from up to {$origins} origins, {$step} weeks apart, {$horizon} weeks ahead.");
        $this->line('Methods: '.implode(', ', $names));

        $cases = $backtest->cases($builder->build($organization->id), $methods, $origins, $step, $horizon);

        if ($cases === []) {
            $this->error('Not enough weekly history to test from that many origins. Try fewer origins or a shorter horizon.');

            return self::FAILURE;
        }

        $set = $backtest->comparable($cases, $names);
        $compared = $set['cases'];
        $products = count(array_unique(array_column($compared, 'product')));

        $this->newLine();
        $this->info('Compared on '.count($compared)." forecasts ({$products} products) where every method below could run.");

        foreach ($set['dropped'] as $dropped) {
            $this->warn("Left out: {$dropped}. Too little history for the same cases as the others (it needs {$needs[$dropped]} weeks of training).");
        }

        $summary = $backtest->summarise($compared, $set['methods']);
        $byHorizon = $backtest->byHorizon($compared, $set['methods'], $horizon);

        $this->newLine();
        $this->table(
            ['Method', 'WAPE (mean ± sd over origins)', 'MASE (mean ± sd)', '80% interval coverage'],
            array_map(fn (string $name): array => [
                $name,
                $this->spread($summary[$name]['wape'], true),
                $this->spread($summary[$name]['mase'], false),
                $this->percent($summary[$name]['coverage']),
            ], $set['methods']),
        );

        $shown = array_values(array_unique(array_filter([1, 4, 8, 12, $horizon], fn (int $h): bool => $h <= $horizon)));
        sort($shown);

        $this->line('Error by weeks ahead (WAPE):');
        $this->table(
            ['Method', ...array_map(fn (int $h): string => "h={$h}", $shown)],
            array_map(fn (string $name): array => [
                $name,
                ...array_map(fn (int $h): string => $this->percent($byHorizon[$name][$h]['wape'] ?? null), $shown),
            ], $set['methods']),
        );

        $this->line('Share of actual weeks inside the 80% interval, by weeks ahead (target 80%):');
        $this->table(
            ['Method', ...array_map(fn (int $h): string => "h={$h}", $shown)],
            array_map(fn (string $name): array => [
                $name,
                ...array_map(fn (int $h): string => $this->percent($byHorizon[$name][$h]['coverage'] ?? null), $shown),
            ], $set['methods']),
        );

        $this->line('The interval is the forecast plus or minus 1.28 x the RMSE of the 8 weeks before the origin, the same rule the forecast run uses.');

        $output = $this->option('output');

        if (is_string($output) && $output !== '') {
            $path = storage_path('app/'.$output);

            file_put_contents($path, json_encode([
                'organization' => $organization->slug,
                'origins' => $origins,
                'step_weeks' => $step,
                'horizon_weeks' => $horizon,
                'products' => $products,
                'forecasts_compared' => count($compared),
                'methods' => $set['methods'],
                'left_out' => $set['dropped'],
                'summary' => $summary,
                'by_horizon' => $byHorizon,
            ], JSON_PRETTY_PRINT));

            $this->info("Saved {$path}");
        }

        return self::SUCCESS;
    }

    private function percent(?float $value): string
    {
        return $value === null ? 'n/a' : sprintf('%.1f%%', $value * 100);
    }

    /** @param  array{mean: float|null, sd: float|null}  $spread */
    private function spread(array $spread, bool $asPercent): string
    {
        if ($spread['mean'] === null) {
            return 'n/a';
        }

        $scale = $asPercent ? 100 : 1;
        $unit = $asPercent ? '%' : '';
        $sd = $spread['sd'] === null ? 'n/a' : sprintf('%.'.($asPercent ? 1 : 2).'f', $spread['sd'] * $scale);

        return sprintf('%.'.($asPercent ? 1 : 2).'f%s ± %s', $spread['mean'] * $scale, $unit, $sd);
    }
}
