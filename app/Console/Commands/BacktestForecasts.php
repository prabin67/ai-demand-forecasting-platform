<?php

namespace App\Console\Commands;

use App\Models\Organization;
use App\Services\Forecasting\Backtest;
use App\Services\Forecasting\DemandSeriesBuilder;
use App\Services\Forecasting\ForecastEngine;
use App\Services\Forecasting\Methods\ForecastMethod;
use App\Services\Forecasting\MethodSelector;
use Illuminate\Console\Command;

class BacktestForecasts extends Command
{
    protected $signature = 'forecast:backtest
        {--organization=demo-org : Organization slug}
        {--origins=8 : How many past points to forecast from}
        {--step=4 : Weeks between those points}
        {--horizon=12 : Weeks forecast from each point}
        {--rules=3x8,3x12,6x12 : Other ways to choose a method, as windows x weeks (for example 3x12), compared with the current rule}
        {--rule-step=4 : Weeks between the windows of those rules}
        {--final-candidates=exponential_smoothing,1x8,3x12,6x12 : What the final test chooses between, best guess first: method names, or rules as windows x weeks. Empty skips the final test}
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
        $ruleStep = max(1, (int) $this->option('rule-step'));

        // The row named after the app uses the selector the app itself uses, so it is always the real rule.
        $selectors = [Backtest::APP_SELECTION => $engine->selector()];
        $rulesOption = $this->option('rules');
        $rules = is_string($rulesOption) && $rulesOption !== '' ? explode(',', $rulesOption) : [];

        foreach ($rules as $rule) {
            if (preg_match('/^(\d+)x(\d+)$/', trim($rule), $match) !== 1 || (int) $match[1] < 1 || (int) $match[2] < 1) {
                $this->error("Rule \"{$rule}\" is not in the form windows x weeks, such as 3x12.");

                return self::FAILURE;
            }

            $selectors["select_{$match[1]}x{$match[2]}"] = new MethodSelector((int) $match[1], (int) $match[2], $ruleStep);
        }

        $methods = $engine->methods();
        $names = array_values(array_map(fn (ForecastMethod $method): string => $method->name(), $methods));
        $needs = [];

        foreach ($methods as $method) {
            $needs[$method->name()] = $method->minimumHistory();
        }

        // What the final test may choose from. A rule gets its own row, like the ones above.
        $candidatesOption = $this->option('final-candidates');
        $candidates = [];

        $tokens = is_string($candidatesOption) && $candidatesOption !== '' ? explode(',', $candidatesOption) : [];

        foreach ($tokens as $token) {
            $token = trim($token);

            if (preg_match('/^(\d+)x(\d+)$/', $token, $match) === 1 && (int) $match[1] >= 1 && (int) $match[2] >= 1) {
                $row = "select_{$match[1]}x{$match[2]}";
                $selectors[$row] ??= new MethodSelector((int) $match[1], (int) $match[2], $ruleStep);
                $candidates[] = $row;
            } elseif (in_array($token, $names, true)) {
                $candidates[] = $token;
            } else {
                $this->error("Candidate \"{$token}\" is neither a method name nor a rule such as 3x12.");

                return self::FAILURE;
            }
        }

        $this->info("Forecasting from up to {$origins} origins, {$step} weeks apart, {$horizon} weeks ahead.");
        $this->line('Methods: '.implode(', ', $names));
        $this->line('app_selection is the rule the application uses: '.$this->appRule().'.');

        $cases = $backtest->cases($builder->build($organization->id), $methods, $origins, $step, $horizon, selectors: $selectors);

        if ($cases === []) {
            $this->error('Not enough weekly history to test from that many origins. Try fewer origins or a shorter horizon.');

            return self::FAILURE;
        }

        // Each way of choosing a method per product is scored as one more row, after the single methods.
        $set = $backtest->comparable($cases, [...$names, ...array_keys($selectors)]);
        $compared = $set['cases'];
        $products = count(array_unique(array_column($compared, 'product')));

        $this->newLine();
        $this->info('Compared on '.count($compared)." forecasts ({$products} products) where every method below could run.");

        foreach ($set['dropped'] as $dropped) {
            $need = isset($needs[$dropped]) ? " (it needs {$needs[$dropped]} weeks of training)" : '';
            $this->warn("Left out: {$dropped}. Too little history for the same cases as the others{$need}.");
        }

        $chosen = [];

        foreach (array_keys($selectors) as $row) {
            if (! in_array($row, $set['methods'], true)) {
                continue;
            }

            $picks = array_count_values(array_filter(array_column(array_column($compared, 'choices'), $row), 'is_string'));
            arsort($picks);
            $chosen[$row] = $picks;

            $this->line(sprintf('%s chose: %s.', $row, implode(', ', array_map(
                fn (string $name, int $count): string => sprintf('%s %.0f%%', $name, $count / count($compared) * 100),
                array_keys($picks),
                $picks,
            ))));
        }

        $this->line('select_KxL scores each method on K windows of L weeks, '.$ruleStep.' weeks apart, and takes the lowest mean error.');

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

        $calibration = $backtest->calibrationCheck($compared, $set['methods'], $step, $horizon);

        $this->newLine();

        if ($calibration === null) {
            $this->warn('Too few origins to calibrate the interval on older origins and test it on newer ones. Try --origins=10.');
        } else {
            $this->info(sprintf(
                'Interval calibration: learned from the %d older origins (%d forecasts), checked on the %d newest (%d forecasts). Origins in between are skipped so no calibration window overlaps the checked weeks.',
                $calibration['calibration_origins'],
                $calibration['calibration_cases'],
                $calibration['test_origins'],
                $calibration['test_cases'],
            ));

            $this->line('Width needed for 80% coverage, as a multiple of sigma (today\'s rule uses 1.28 at every horizon):');
            $this->table(
                ['Method', ...array_map(fn (int $h): string => "h={$h}", $shown)],
                array_map(fn (string $name): array => [
                    $name,
                    ...array_map(
                        fn (int $h): string => isset($calibration['methods'][$name]['multipliers'][$h])
                            ? sprintf('%.2f', $calibration['methods'][$name]['multipliers'][$h])
                            : 'n/a',
                        $shown,
                    ),
                ], $set['methods']),
            );

            $this->line('Coverage on the newest origins, flat 1.28 rule -> calibrated rule (target 80%):');
            $this->table(
                ['Method', 'All weeks', ...array_map(fn (int $h): string => "h={$h}", $shown)],
                array_map(fn (string $name): array => [
                    $name,
                    $this->change($calibration['methods'][$name]['flat'], $calibration['methods'][$name]['calibrated']),
                    ...array_map(
                        fn (int $h): string => $this->change(
                            $calibration['methods'][$name]['flat_by_horizon'][$h] ?? null,
                            $calibration['methods'][$name]['calibrated_by_horizon'][$h] ?? null,
                        ),
                        $shown,
                    ),
                ], $set['methods']),
            );
        }

        $final = null;

        if ($candidates !== []) {
            $available = array_values(array_filter(array_unique($candidates), fn (string $row): bool => in_array($row, $set['methods'], true)));

            foreach (array_diff($candidates, $available) as $gone) {
                $this->warn("Left out of the final test: {$gone}. It could not be scored on the same forecasts as the others.");
            }

            $references = array_values(array_filter(
                [Backtest::APP_SELECTION, ...$names],
                fn (string $row): bool => in_array($row, $set['methods'], true),
            ));

            $final = $available === [] ? null : $backtest->finalTest($compared, $available, $references, $step, $horizon);

            $this->newLine();

            if ($final === null) {
                $this->warn('Too few origins for a final test. It needs older origins to choose on and newer ones kept aside. Try --origins=10.');
            } else {
                $this->info(sprintf(
                    'Final untouched test: the choice is made on the %d older origins (%d forecasts) and only then scored on the %d newest (%d forecasts). The %d origins between them are skipped, so no week the newest origins forecast was seen when choosing.',
                    $final['choice_origins'],
                    $final['choice_cases'],
                    $final['test_origins'],
                    $final['test_cases'],
                    $final['skipped_origins'],
                ));

                $this->line('Choice, on the older origins only (lowest mean WAPE wins; a tie goes to the one listed first):');
                $this->table(
                    ['Candidate', 'WAPE (mean ± sd over origins)', 'MASE (mean ± sd)'],
                    array_map(fn (string $name): array => [
                        $name.($name === $final['chosen'] ? '  <- chosen' : ''),
                        $this->spread($final['candidates'][$name]['wape'], true),
                        $this->spread($final['candidates'][$name]['mase'], false),
                    ], array_keys($final['candidates'])),
                );

                $this->line("Chosen: {$final['chosen']}. Scored once on the newest origins, next to the single methods and the rule the application uses (these played no part in the choice):");
                $this->table(
                    ['Row', 'WAPE (mean ± sd over origins)', 'MASE (mean ± sd)', '80% interval coverage'],
                    array_map(fn (string $name): array => [
                        $name.($name === $final['chosen'] ? '  <- chosen' : ''),
                        $this->spread($final['test'][$name]['wape'], true),
                        $this->spread($final['test'][$name]['mase'], false),
                        $this->percent($final['test'][$name]['coverage']),
                    ], array_keys($final['test'])),
                );

                $this->line('The spread is over only '.$final['test_origins'].' origins whose forecast windows overlap, so read it as rough. This reports which rule would have been chosen; it does not change what the application does.');
            }
        }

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
                'chosen_by_rule' => $chosen,
                'calibration' => $calibration,
                'final_test' => $final,
            ], JSON_PRETTY_PRINT));

            $this->info("Saved {$path}");
        }

        return self::SUCCESS;
    }

    /** The selection rule from the same settings that ForecastEngine::selector() reads. */
    private function appRule(): string
    {
        $windows = (int) config('forecasting.selection.windows', 3);
        $length = (int) config('forecasting.selection.length', 12);
        $step = (int) config('forecasting.selection.step', 4);

        return sprintf(
            '%d %s of %d weeks, %d weeks apart, lowest mean error',
            $windows,
            $windows === 1 ? 'window' : 'windows',
            $length,
            $step,
        );
    }

    private function change(?float $before, ?float $after): string
    {
        return $this->percent($before).' -> '.$this->percent($after);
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
