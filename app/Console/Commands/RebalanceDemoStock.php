<?php

namespace App\Console\Commands;

use App\Enums\ForecastRunStatus;
use App\Enums\InventoryTransactionType;
use App\Models\ForecastRun;
use App\Models\InventoryBalance;
use App\Models\Organization;
use App\Models\Product;
use App\Models\ReorderRecommendation;
use App\Models\Warehouse;
use App\Services\Inventory\InventoryLedger;
use Illuminate\Console\Command;

class RebalanceDemoStock extends Command
{
    protected $signature = 'demo:rebalance {--organization=demo-org}';

    protected $description = 'Adjust demo stock so products spread across all risk levels';

    private const NOTE = 'Demo rebalance';

    public function handle(InventoryLedger $ledger): int
    {
        $organization = Organization::where('slug', $this->option('organization'))->first();

        if ($organization === null) {
            $this->error('Organization not found.');

            return self::FAILURE;
        }

        $run = ForecastRun::withoutGlobalScopes()
            ->where('organization_id', $organization->id)
            ->where('status', ForecastRunStatus::Completed->value)
            ->latest('id')
            ->first();

        if ($run === null) {
            $this->error('No completed forecast run. Run: php artisan forecast:run, then php artisan inventory:plan');

            return self::FAILURE;
        }

        $warehouse = Warehouse::withoutGlobalScopes()
            ->where('organization_id', $organization->id)
            ->orderByDesc('is_default')
            ->first();

        $recommendations = ReorderRecommendation::withoutGlobalScopes()
            ->where('forecast_run_id', $run->id)
            ->orderBy('product_id')
            ->get();

        if ($warehouse === null || $recommendations->isEmpty()) {
            $this->error('Need a warehouse and recommendations. Run: php artisan inventory:plan');

            return self::FAILURE;
        }

        $adjusted = 0;

        foreach ($recommendations->values() as $index => $rec) {
            $product = Product::withoutGlobalScopes()->find($rec->product_id);

            if ($product === null) {
                continue;
            }

            // Target position, relative to this product's own numbers.
            $target = match (true) {
                $index % 10 <= 1 => 0.5 * $rec->lead_time_demand,                      // critical
                $index % 10 <= 4 => $rec->lead_time_demand + 0.5 * $rec->safety_stock,  // reorder now
                $index % 10 <= 6 => 1.1 * $rec->reorder_point,                          // watch
                default => 2.0 * $rec->reorder_point,                                   // healthy
            };

            $targetOnHand = $target - $rec->on_order + $rec->reserved;

            $current = (float) InventoryBalance::where('product_id', $product->id)->sum('quantity_on_hand');

            $delta = round($targetOnHand - $current);

            if (abs($delta) < 1) {
                continue;
            }

            $ledger->record(
                $product,
                $warehouse,
                InventoryTransactionType::Adjustment,
                $delta,
                ['notes' => self::NOTE],
            );

            $adjusted++;
        }

        $this->info("Adjusted stock for {$adjusted} products. Now run: php artisan inventory:plan");

        return self::SUCCESS;
    }
}
