<?php

namespace App\Console\Commands;

use App\Models\Organization;
use App\Models\Product;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class GenerateDemoSuppliers extends Command
{
    protected $signature = 'demo:suppliers {--organization=demo-org}';

    protected $description = 'Create demo suppliers and link every product to one or two of them';

    public function handle(): int
    {
        $organization = Organization::where('slug', $this->option('organization'))->first();

        if ($organization === null) {
            $this->error('Organization not found.');

            return self::FAILURE;
        }

        // Made-up names and numbers, for demonstration only.
        $definitions = [
            ['code' => 'SUP-LOCAL', 'name' => 'Koshi Local Traders', 'lead' => [3, 7], 'std' => 1, 'contact' => 'Ramesh Karki', 'phone' => '9800000001'],
            ['code' => 'SUP-BORDER', 'name' => 'Border Wholesale Supply', 'lead' => [10, 18], 'std' => 3, 'contact' => 'Binod Rai', 'phone' => '9800000002'],
            ['code' => 'SUP-IMPORT', 'name' => 'Overseas Import Company', 'lead' => [28, 42], 'std' => 6, 'contact' => 'Ganesh Sharma', 'phone' => '9800000003'],
        ];

        $now = now();
        $suppliers = [];

        foreach ($definitions as $definition) {
            // Supplier fields go here, on the suppliers table.
            DB::table('suppliers')->updateOrInsert(
                ['organization_id' => $organization->id, 'code' => $definition['code']],
                [
                    'name' => $definition['name'],
                    'contact_name' => $definition['contact'],
                    'phone' => $definition['phone'],
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
            );

            $suppliers[] = $definition + [
                'id' => DB::table('suppliers')
                    ->where('organization_id', $organization->id)
                    ->where('code', $definition['code'])
                    ->value('id'),
            ];
        }

        $products = Product::withoutGlobalScopes()
            ->where('organization_id', $organization->id)
            ->orderBy('id')
            ->get(['id', 'unit_cost'])
            ->values();

        mt_srand(11);
        $links = 0;

        foreach ($products as $index => $product) {
            $productId = $product->id;

            $assignments = [[$suppliers[$index % 3], true]];

            // Every third product also has a backup supplier.
            if ($index % 3 === 0) {
                $assignments[] = [$suppliers[($index + 1) % 3], false];
            }

            foreach ($assignments as [$supplier, $preferred]) {
                // Link fields go here, on the supplier_products table.
                DB::table('supplier_products')->updateOrInsert(
                    ['supplier_id' => $supplier['id'], 'product_id' => $productId],
                    [
                        'organization_id' => $organization->id,
                        'supplier_sku' => 'V-'.$productId,
                        // 70% to 92% of the product's own cost.
                        'unit_cost' => round((float) $product->unit_cost * mt_rand(70, 92) / 100, 2),
                        'lead_time_days' => mt_rand($supplier['lead'][0], $supplier['lead'][1]),
                        'lead_time_std_dev_days' => $supplier['std'],
                        'minimum_order_quantity' => [1, 10, 25, 50][mt_rand(0, 3)],
                        'order_multiple' => [null, 5, 10][mt_rand(0, 2)],
                        'is_preferred' => $preferred,
                        'is_active' => true,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ],
                );

                $links++;
            }
        }

        $this->info('Suppliers: '.count($suppliers).", product links: {$links}");

        return self::SUCCESS;
    }
}
