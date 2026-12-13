<?php

namespace App\Console\Commands;

use App\Enums\ForecastRunStatus;
use App\Enums\StockRisk;
use App\Models\ForecastRun;
use App\Models\Organization;
use App\Models\ReorderRecommendation;
use App\Services\Inventory\ReorderPlanner;
use Illuminate\Console\Command;

class PlanInventoryCommand extends Command
{
    protected $signature = 'inventory:plan
        {--organization=demo-org : Organization slug}
        {--run= : Forecast run id (default: latest completed)}';

    protected $description = 'Generate reorder recommendations from a forecast run';

    public function handle(ReorderPlanner $planner): int
    {
        $organization = Organization::where('slug', $this->option('organization'))->first();

        if ($organization === null) {
            $this->error('Organization not found.');

            return self::FAILURE;
        }

        $query = ForecastRun::withoutGlobalScopes()
            ->where('organization_id', $organization->id)
            ->where('status', ForecastRunStatus::Completed->value);

        $run = $this->option('run')
            ? $query->find($this->option('run'))
            : $query->latest('id')->first();

        if ($run === null) {
            $this->error('No completed forecast run found. Run: php artisan forecast:run');

            return self::FAILURE;
        }

        $counts = $planner->generate($run);

        $this->info("Forecast run #{$run->id}");

        $this->table(
            ['Risk level', 'Products'],
            collect(StockRisk::cases())->map(fn (StockRisk $r) => [$r->label(), $counts[$r->value]])->all(),
        );

        $top = ReorderRecommendation::withoutGlobalScopes()
            ->with('product')
            ->where('forecast_run_id', $run->id)
            ->orderByDesc('stockout_risk')
            ->orderBy('days_of_cover')
            ->limit(10)
            ->get();

        $this->line('Most urgent:');

        $this->table(
            ['SKU', 'Position', 'Reorder pt', 'Risk', 'Cover (days)', 'Order qty', 'Lead time'],
            $top->map(fn ($r) => [
                $r->product->sku,
                number_format($r->inventory_position, 0),
                number_format($r->reorder_point, 0),
                round($r->stockout_risk * 100).'%',
                $r->days_of_cover === null ? '-' : number_format($r->days_of_cover, 0),
                number_format($r->recommended_quantity, 0),
                $r->lead_time_days.($r->lead_time_assumed ? ' (assumed)' : ''),
            ])->all(),
        );

        return self::SUCCESS;
    }
}
