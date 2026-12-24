<?php

namespace App\Console\Commands;

use App\Enums\ImportStatus;
use App\Enums\ImportType;
use App\Models\ImportRun;
use App\Models\Organization;
use App\Models\User;
use App\Services\Import\SalesHistoryImporter;
use Database\Seeders\DemoSeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class DemoReset extends Command
{
    protected $signature = 'demo:reset
        {--force : Skip the confirmation}
        {--email=demo@example.test : Login email for the demo owner}
        {--end= : Last day of the demo sales history, YYYY-MM-DD (default: yesterday)}';

    protected $description = 'Drop every table and rebuild a complete demo: data, forecasts and recommendations';

    public function handle(): int
    {
        if (app()->isProduction()) {
            $this->error('Refusing to run in production.');

            return self::FAILURE;
        }

        $database = DB::connection()->getDatabaseName();

        if (! $this->option('force') && ! $this->confirm("This DROPS every table in \"{$database}\" and rebuilds it. Continue?")) {
            return self::FAILURE;
        }

        $password = Str::password(16);

        $this->step('Rebuilding the schema', fn () => $this->call('migrate:fresh', ['--force' => true]));
        $this->step('Seeding permissions', fn () => $this->call('db:seed', ['--class' => PermissionSeeder::class, '--force' => true]));

        $user = new User;
        $user->forceFill([
            'name' => 'Demo Owner',
            'email' => $this->option('email'),
            'password' => Hash::make($password),
            'email_verified_at' => now(),
        ])->save();

        $this->step('Creating the demo organization', fn () => $this->call('db:seed', ['--class' => DemoSeeder::class, '--force' => true]));
        $endOption = $this->option('end');
        $salesOptions = is_string($endOption) && $endOption !== '' ? ['--end' => $endOption] : [];

        $this->step('Generating three years of sales', fn () => $this->call('demo:sales', $salesOptions));

        $this->step('Importing the sales file', fn () => $this->importSales($user));

        foreach (['demo:stock', 'demo:suppliers', 'forecast:calibrate', 'forecast:run', 'inventory:plan', 'demo:rebalance', 'inventory:plan'] as $command) {
            $this->step("Running {$command}", fn () => $this->call($command));
        }

        $this->newLine();
        $this->info('Demo ready.');
        $this->line("  Email:    {$this->option('email')}");
        $this->line("  Password: {$password}");
        $this->warn('The password is shown once. Do not reuse it anywhere else.');

        return self::SUCCESS;
    }

    private function step(string $label, callable $action): void
    {
        $this->newLine();
        $this->info("== {$label}");

        $result = $action();

        if ($result !== null && $result !== self::SUCCESS) {
            $this->error("Stopped: {$label} failed.");

            exit(self::FAILURE);
        }
    }

    private function importSales(User $user): int
    {
        $source = storage_path('app/demo-sales.csv');

        $path = 'imports/demo/demo-sales.csv';
        Storage::disk('local')->put($path, file_get_contents($source));

        $organization = Organization::where('slug', 'demo-org')->firstOrFail();

        $run = new ImportRun([
            'type' => ImportType::SalesHistory,
            'status' => ImportStatus::Pending,
            'original_filename' => 'demo-sales.csv',
            'stored_path' => $path,
            'file_size' => filesize($source),
            'batch_reference' => (string) Str::uuid(),
        ]);
        $run->organization_id = $organization->id;
        $run->user_id = $user->id;
        $run->save();

        app(SalesHistoryImporter::class)->import($run);

        $run->refresh();

        $this->line("Imported {$run->imported_rows} rows, {$run->failed_rows} failed.");

        return $run->failed_rows > 0 ? self::FAILURE : self::SUCCESS;
    }
}
