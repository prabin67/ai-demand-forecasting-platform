<?php

namespace App\Console\Commands;

use App\Enums\InventoryTransactionType;
use App\Models\InventoryTransaction;
use App\Models\Organization;
use App\Models\Product;
use App\Models\Warehouse;
use App\Services\Inventory\InventoryLedger;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

class GenerateDemoStock extends Command
{
    protected $signature = 'demo:stock {--organization=demo-org}';

    protected $description = 'Add opening receipts so imported demo sales leave realistic stock levels';

    private const NOTE = 'Demo opening stock';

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

        if ($warehouse === null) {
            $this->error('No warehouse found.');

            return self::FAILURE;
        }

        mt_srand(7);

        $created = 0;

        $products = Product::withoutGlobalScopes()
            ->where('organization_id', $organization->id)
            ->get();

        foreach ($products as $product) {
            $alreadyStocked = InventoryTransaction::query()
                ->where('product_id', $product->id)
                ->where('notes', self::NOTE)
                ->exists();

            if ($alreadyStocked) {
                continue;
            }

            $stats = InventoryTransaction::query()
                ->where('product_id', $product->id)
                ->where('warehouse_id', $warehouse->id)
                ->where('type', InventoryTransactionType::Sale->value)
                ->selectRaw('-SUM(quantity_change) as sold, MIN(occurred_at) as first_sale, MAX(occurred_at) as last_sale')
                ->first();

            if ($stats === null || $stats->sold === null) {
                continue;
            }

            $firstSale = CarbonImmutable::parse($stats->first_sale);
            $lastSale = CarbonImmutable::parse($stats->getAttribute('last_sale'));
            $weeks = max(1, $firstSale->diffInWeeks($lastSale));
            $weeklyDemand = (float) $stats->sold / $weeks;

            // Leave between 0.2 and 4 weeks of cover, so some products
            // look healthy and some are close to running out.
            $cover = mt_rand(2, 40) / 10;
            $target = (int) round($weeklyDemand * $cover);

            $ledger->record(
                $product,
                $warehouse,
                InventoryTransactionType::Receipt,
                (int) ceil((float) $stats->sold) + $target,
                [
                    'occurred_at' => $firstSale->subDay(),
                    'notes' => self::NOTE,
                ],
            );

            $created++;
        }

        $this->info("Added opening stock for {$created} products.");

        return self::SUCCESS;
    }
}
