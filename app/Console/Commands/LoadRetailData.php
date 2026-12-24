<?php

namespace App\Console\Commands;

use App\Enums\ImportStatus;
use App\Enums\ImportType;
use App\Models\Category;
use App\Models\ImportRun;
use App\Models\Organization;
use App\Models\Product;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Import\SalesHistoryImporter;
use App\Services\Organizations\ProvisionsOrganization;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class LoadRetailData extends Command
{
    protected $signature = 'retail:load
        {products : CSV with the columns sku, name and unit_cost}
        {sales : CSV with the columns sku, date, quantity and reference}
        {--organization=uci-retail : Slug of the organization to create or fill}
        {--name= : Name of that organization}
        {--email=retail@example.test : Login email of its owner}';

    protected $description = 'Load prepared real sales history (UCI Online Retail II) into an organization of its own, apart from the demo';

    public function handle(): int
    {
        if (app()->isProduction()) {
            $this->error('Refusing to run in production.');

            return self::FAILURE;
        }

        $productsPath = $this->argument('products');
        $salesPath = $this->argument('sales');

        if (! is_file($productsPath) || ! is_file($salesPath)) {
            $this->error('Both files must exist. Give the full path of each.');

            return self::FAILURE;
        }

        $products = $this->readCsv($productsPath, ['sku', 'name', 'unit_cost']);

        if ($products === null || $products === []) {
            $this->error('The products file needs the columns sku, name and unit_cost, and at least one row.');

            return self::FAILURE;
        }

        $slug = $this->text('organization', 'uci-retail');
        $email = $this->text('email', 'retail@example.test');

        $organization = Organization::where('slug', $slug)->first();

        if ($organization === null) {
            // slug is not mass-assignable on purpose, so it is set directly.
            $organization = new Organization;
            $organization->forceFill([
                'slug' => $slug,
                'name' => $this->text('name', 'Online Retail II (UCI)'),
            ])->save();
        }

        if ($organization->roles()->count() === 0) {
            (new ProvisionsOrganization)->provision($organization);
        }

        $password = $this->owner($organization, $email);

        // organization_id is not mass-assignable, so it is always set directly.
        $warehouse = Warehouse::withoutGlobalScopes()
            ->where('organization_id', $organization->id)
            ->where('code', 'WH-01')
            ->first();

        if ($warehouse === null) {
            $warehouse = new Warehouse;
            $warehouse->forceFill([
                'organization_id' => $organization->id,
                'code' => 'WH-01',
                'name' => 'Main Warehouse',
                'city' => 'Online',
                'is_default' => true,
            ])->save();
        }

        $category = Category::withoutGlobalScopes()
            ->where('organization_id', $organization->id)
            ->where('slug', 'gift-ware')
            ->first();

        if ($category === null) {
            $category = new Category;
            $category->forceFill([
                'organization_id' => $organization->id,
                'slug' => 'gift-ware',
                'name' => 'Gift-ware',
            ])->save();
        }

        $created = 0;

        foreach ($products as $row) {
            $exists = Product::withoutGlobalScopes()
                ->where('organization_id', $organization->id)
                ->where('sku', $row['sku'])
                ->exists();

            if ($exists) {
                continue;
            }

            $product = new Product;
            $product->forceFill([
                'organization_id' => $organization->id,
                'category_id' => $category->id,
                'sku' => $row['sku'],
                'name' => $row['name'],
                'unit_of_measure' => 'unit',
                'unit_cost' => is_numeric($row['unit_cost']) ? (float) $row['unit_cost'] : 0,
                'is_active' => true,
            ])->save();
            $created++;
        }

        $this->info("Products: {$created} created, ".(count($products) - $created).' already there.');

        $user = User::where('email', $email)->firstOrFail();
        $failed = $this->importSales($organization, $user, $salesPath);

        $this->newLine();
        $this->info("Organization \"{$organization->slug}\" is ready.");
        $this->line("  Email:    {$email}");

        if ($password !== null) {
            $this->line("  Password: {$password}");
            $this->warn('The password is shown once. Do not reuse it anywhere else.');
        } else {
            $this->line('  The user already existed, so its password was not changed.');
        }

        $this->newLine();
        $this->line('Next:');
        $this->line("  php artisan forecast:backtest --organization={$organization->slug}");
        $this->line("  php artisan forecast:calibrate --organization={$organization->slug}");

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    /** The owner of the organization. Returns the one-time password, or null if the user already existed. */
    private function owner(Organization $organization, string $email): ?string
    {
        $role = $organization->roles()->where('slug', 'owner')->firstOrFail();
        $user = User::where('email', $email)->first();
        $password = null;

        if ($user === null) {
            $password = Str::password(16);
            $user = new User;
            $user->forceFill([
                'name' => 'Retail Owner',
                'email' => $email,
                'password' => Hash::make($password),
                'email_verified_at' => now(),
            ]);
        }

        $user->forceFill(['organization_id' => $organization->id, 'role_id' => $role->getKey()])->save();

        return $password;
    }

    private function importSales(Organization $organization, User $user, string $source): int
    {
        $path = "imports/{$organization->slug}/retail-sales.csv";
        Storage::disk('local')->put($path, (string) file_get_contents($source));

        $run = new ImportRun;
        $run->forceFill([
            'organization_id' => $organization->id,
            'user_id' => $user->id,
            'type' => ImportType::SalesHistory,
            'status' => ImportStatus::Pending,
            'original_filename' => 'retail-sales.csv',
            'stored_path' => $path,
            'file_size' => filesize($source),
            'batch_reference' => (string) Str::uuid(),
        ])->save();

        app(SalesHistoryImporter::class)->import($run);

        $run->refresh();

        $this->info("Sales: {$run->imported_rows} rows imported, {$run->failed_rows} failed.");

        if ($run->failed_rows > 0) {
            $this->warn("Look at the import in the app for the rows that failed (organization {$organization->slug}).");
        }

        return (int) $run->failed_rows;
    }

    /**
     * @param  list<string>  $required
     * @return list<array<string, string>>|null null when a required column is missing
     */
    private function readCsv(string $path, array $required): ?array
    {
        $handle = fopen($path, 'r');

        if ($handle === false) {
            return null;
        }

        $header = fgetcsv($handle, null, ',', '"', '');

        if ($header === false || $header === [null]) {
            fclose($handle);

            return null;
        }

        $columns = array_map(fn ($name): string => strtolower(trim(ltrim((string) $name, "\xEF\xBB\xBF"))), $header);

        if (array_diff($required, $columns) !== []) {
            fclose($handle);

            return null;
        }

        $rows = [];

        while (($values = fgetcsv($handle, null, ',', '"', '')) !== false) {
            if ($values === [null]) {
                continue;
            }

            $row = [];

            foreach ($columns as $i => $column) {
                $row[$column] = trim((string) ($values[$i] ?? ''));
            }

            if ($row['sku'] !== '') {
                $rows[] = $row;
            }
        }

        fclose($handle);

        return $rows;
    }

    private function text(string $option, string $default): string
    {
        $value = $this->option($option);

        return is_string($value) && $value !== '' ? $value : $default;
    }
}
