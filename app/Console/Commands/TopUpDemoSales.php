<?php

namespace App\Console\Commands;

use App\Models\InventoryTransaction;
use App\Models\Organization;
use App\Models\Warehouse;
use App\Services\Inventory\InventoryLedger;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class TopUpDemoSales extends Command
{
    protected $signature = 'demo:topup {--organization=demo-org}';

    protected $description = 'Add demo sales from the day after the last sale up to yesterday';

    public function handle(InventoryLedger $ledger): int
    {
        $organization = Organization::where('slug', $this->option('organization'))->first();

        if ($organization === null) {
            $this->error('Organization not found.');

            return self::FAILURE;
        }

        $warehouse = Warehouse::withoutGlobalScopes()
            ->where('organization_id', $organization->id)
            ->orderByDesc('is_default')
            ->first();

        $last = InventoryTransaction::withoutGlobalScopes()
            ->where('organization_id', $organization->id)
            ->where('type', 'sale')
            ->max('occurred_at');

        if ($warehouse === null || $last === null) {
            $this->error('Need a warehouse and existing sales.');

            return self::FAILURE;
        }

        $last = CarbonImmutable::parse($last)->startOfDay();
        $from = $last->addDay();
        $to = CarbonImmutable::yesterday();

        if ($from->gt($to)) {
            $this->info('Sales are already up to date.');

            return self::SUCCESS;
        }

        // Each product's average daily sales over the last 8 weeks of data.
        $sold = InventoryTransaction::withoutGlobalScopes()
            ->where('organization_id', $organization->id)
            ->where('type', 'sale')
            ->where('occurred_at', '>=', $last->subDays(55))
            ->selectRaw('product_id, -SUM(quantity_change) as sold')
            ->groupBy('product_id')
            ->pluck('sold', 'product_id');

        // Same weekday pattern as demo:sales (Sunday is 0). Its mean is 6.4 / 7.
        $factor = [0 => 1.0, 1 => 1.1, 2 => 1.1, 3 => 1.0, 4 => 1.0, 5 => 0.9, 6 => 0.3];

        mt_srand(99);

        $now = now();
        $rows = [];

        for ($day = $from; $day->lte($to); $day = $day->addDay()) {
            foreach ($sold as $productId => $total) {
                $lambda = ((float) $total / 56) / (6.4 / 7) * $factor[$day->dayOfWeek];
                $quantity = $this->poisson($lambda);

                if ($quantity < 1) {
                    continue;
                }

                $rows[] = [
                    'organization_id' => $organization->id,
                    'product_id' => $productId,
                    'warehouse_id' => $warehouse->id,
                    'type' => 'sale',
                    'quantity_change' => -$quantity,
                    'occurred_at' => $day->toDateTimeString(),
                    'batch_reference' => 'demo-topup',
                    'notes' => sprintf('TOP-%s-%04d', $day->format('Ymd'), count($rows)),
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
        }

        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('inventory_transactions')->insert($chunk);
        }

        foreach ($sold->keys() as $productId) {
            $ledger->recalculate((int) $productId, $warehouse->id, $organization->id);
        }

        $this->info('Added '.count($rows).' sales from '.$from->toDateString().' to '.$to->toDateString().'.');

        return self::SUCCESS;
    }

    private function poisson(float $lambda): int
    {
        if ($lambda <= 0) {
            return 0;
        }

        if ($lambda >= 30) {
            $u1 = max(1e-12, mt_rand() / mt_getrandmax());
            $u2 = mt_rand() / mt_getrandmax();

            return max(0, (int) round($lambda + sqrt($lambda) * sqrt(-2 * log($u1)) * cos(2 * M_PI * $u2)));
        }

        $limit = exp(-$lambda);
        $k = 0;
        $p = 1.0;

        do {
            $k++;
            $p *= mt_rand() / mt_getrandmax();
        } while ($p > $limit);

        return $k - 1;
    }
}
