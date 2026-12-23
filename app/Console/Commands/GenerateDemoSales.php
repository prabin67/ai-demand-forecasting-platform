<?php

namespace App\Console\Commands;

use App\Models\Organization;
use App\Models\Product;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

class GenerateDemoSales extends Command
{
    protected $signature = 'demo:sales
        {--organization=demo-org : Organization slug}
        {--days=1095 : Days of history}
        {--end= : Last day of history, YYYY-MM-DD (default: yesterday)}
        {--output=demo-sales.csv : File name inside storage/app}';

    protected $description = 'Generate a realistic sales history CSV for demonstrations';

    public function handle(): int
    {
        $organization = Organization::where('slug', $this->option('organization'))->first();

        if ($organization === null) {
            $this->error('Organization not found. Run: php artisan db:seed --class=DemoSeeder');

            return self::FAILURE;
        }

        $products = Product::withoutGlobalScopes()
            ->where('organization_id', $organization->id)
            ->orderBy('id')
            ->get(['id', 'sku']);

        if ($products->isEmpty()) {
            $this->error('This organization has no products.');

            return self::FAILURE;
        }

        mt_srand(42); // reproducible: the same data every time

        $days = (int) $this->option('days');
        $endOption = $this->option('end');
        $end = is_string($endOption) && $endOption !== ''
            ? CarbonImmutable::parse($endOption)->startOfDay()
            : CarbonImmutable::yesterday();
        $start = $end->subDays($days - 1);

        // Sunday to Friday trading week, quiet Saturday.
        $weekdayFactor = [0 => 1.0, 1 => 1.1, 2 => 1.1, 3 => 1.0, 4 => 1.0, 5 => 0.9, 6 => 0.3];

        $profiles = $products->map(function ($product, $index) {
            $intermittent = $index % 5 === 4; // one product in five sells sporadically

            return [
                'sku' => $product->sku,
                'base' => $intermittent ? $this->between(0.3, 1.2) : $this->between(4, 40),
                'amplitude' => $this->between(0.1, 0.5),
                'phase' => $this->between(0, 2 * M_PI),
                'trend' => $this->between(-0.1, 0.4),
            ];
        });

        $path = storage_path('app/'.$this->option('output'));
        $handle = fopen($path, 'w');
        fputcsv($handle, ['sku', 'date', 'quantity', 'reference']);

        $invoice = 1;
        $rows = 0;

        for ($day = 0; $day < $days; $day++) {
            $date = $start->addDays($day);
            $seasonAngle = 2 * M_PI * $date->dayOfYear() / 365;

            foreach ($profiles as $p) {
                $lambda = $p['base']
                    * $weekdayFactor[$date->dayOfWeek]
                    * (1 + $p['amplitude'] * sin($seasonAngle + $p['phase']))
                    * (1 + $p['trend'] * $day / 365);

                $quantity = $this->poisson(max(0.0, $lambda));

                if ($quantity < 1) {
                    continue;
                }

                fputcsv($handle, [
                    $p['sku'],
                    $date->format('Y-m-d'),
                    $quantity,
                    sprintf('INV-%06d', $invoice++),
                ]);

                $rows++;
            }
        }

        fclose($handle);

        $this->info("Wrote {$rows} rows to {$path}");

        return self::SUCCESS;
    }

    private function between(float $min, float $max): float
    {
        return $min + ($max - $min) * (mt_rand() / mt_getrandmax());
    }

    private function poisson(float $lambda): int
    {
        if ($lambda <= 0) {
            return 0;
        }

        if ($lambda >= 30) {
            // Normal approximation, via Box-Muller.
            $u1 = max(1e-12, mt_rand() / mt_getrandmax());
            $u2 = mt_rand() / mt_getrandmax();
            $z = sqrt(-2 * log($u1)) * cos(2 * M_PI * $u2);

            return max(0, (int) round($lambda + sqrt($lambda) * $z));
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
