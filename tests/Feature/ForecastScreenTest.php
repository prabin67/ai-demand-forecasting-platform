<?php

use App\Enums\ForecastRunStatus;
use App\Enums\InventoryTransactionType as Type;
use App\Enums\Permission as PermissionEnum;
use App\Jobs\RunForecast;
use App\Livewire\Dashboard;
use App\Livewire\Forecasts\Index;
use App\Models\DemandForecast;
use App\Models\ForecastRun;
use App\Models\ForecastRunProduct;
use App\Models\InventoryTransaction;
use App\Models\Organization;
use App\Models\Product;
use App\Models\ReorderRecommendation;
use App\Models\Role;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Forecasting\ForecastEngine;
use App\Services\Inventory\ReorderPlanner;
use Carbon\CarbonInterface;
use Database\Seeders\PermissionSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

function forecastScreenRun(Organization $org, ForecastRunStatus $status, ?CarbonInterface $createdAt = null): ForecastRun
{
    $run = new ForecastRun([
        'status' => $status,
        'granularity' => 'weekly',
        'horizon_periods' => 12,
        'holdout_periods' => 8,
    ]);
    $run->organization_id = $org->id;

    if ($createdAt !== null) {
        $run->created_at = $createdAt;
    }

    $run->save();

    return $run;
}

beforeEach(function () {
    $this->seed(PermissionSeeder::class);

    $this->org = Organization::factory()->create();
    $this->other = Organization::factory()->create();

    $viewerRole = Role::factory()->create(['organization_id' => $this->org->id]);
    $viewerRole->syncPermissions([PermissionEnum::ForecastsView]);

    $runnerRole = Role::factory()->create(['organization_id' => $this->org->id]);
    $runnerRole->syncPermissions([PermissionEnum::ForecastsView, PermissionEnum::ForecastsRun]);

    $this->viewer = User::factory()->create(['organization_id' => $this->org->id, 'role_id' => $viewerRole->id]);
    $this->runner = User::factory()->create(['organization_id' => $this->org->id, 'role_id' => $runnerRole->id]);
});

test('a user with the run permission can start a forecast', function () {
    Queue::fake();

    Livewire::actingAs($this->runner)->test(Index::class)->call('runForecast');

    $run = ForecastRun::withoutGlobalScopes()->first();

    expect(ForecastRun::withoutGlobalScopes()->count())->toBe(1)
        ->and($run->status)->toBe(ForecastRunStatus::Pending)
        ->and($run->organization_id)->toBe($this->org->id)
        ->and($run->user_id)->toBe($this->runner->id);

    Queue::assertPushed(RunForecast::class, fn ($job) => $job->forecastRunId === $run->id);
});

test('a user who can only view cannot start a forecast', function () {
    Queue::fake();

    try {
        Livewire::actingAs($this->viewer)->test(Index::class)->call('runForecast');
    } catch (AuthorizationException) {
        // Expected. The outcome below is what matters.
    }

    expect(ForecastRun::withoutGlobalScopes()->count())->toBe(0);
    Queue::assertNothingPushed();
});

test('a second forecast cannot start while one is running', function () {
    Queue::fake();

    forecastScreenRun($this->org, ForecastRunStatus::Pending);

    Livewire::actingAs($this->runner)->test(Index::class)->call('runForecast');

    expect(ForecastRun::withoutGlobalScopes()->count())->toBe(1);
    Queue::assertNothingPushed();
});

test('a run stuck for over half an hour does not block a new one', function () {
    Queue::fake();

    forecastScreenRun($this->org, ForecastRunStatus::Pending, now()->subHours(2));

    Livewire::actingAs($this->runner)->test(Index::class)->call('runForecast');

    expect(ForecastRun::withoutGlobalScopes()->count())->toBe(2);
    Queue::assertPushed(RunForecast::class);
});

test('accuracy rows come only from the user organization', function () {
    $run = forecastScreenRun($this->org, ForecastRunStatus::Completed);
    $otherRun = forecastScreenRun($this->other, ForecastRunStatus::Completed);

    foreach ([[$this->org, $run], [$this->other, $otherRun]] as [$org, $r]) {
        $product = Product::factory()->create(['organization_id' => $org->id]);

        ForecastRunProduct::create([
            'organization_id' => $org->id,
            'forecast_run_id' => $r->id,
            'product_id' => $product->id,
            'selected_model' => 'naive',
            'history_periods' => 40,
            'demand_mean' => 10,
            'demand_std' => 2,
        ]);
    }

    Livewire::actingAs($this->viewer)
        ->test(Index::class)
        ->assertViewHas('items', fn ($items) => $items->total() === 1);
});

test('a product forecast from another organization returns 404', function () {
    $foreign = Product::factory()->create(['organization_id' => $this->other->id]);

    $this->actingAs($this->viewer)
        ->get(route('forecasts.product', $foreign))
        ->assertNotFound();
});

test('the product forecast page opens even before a forecast exists', function () {
    $product = Product::factory()->create(['organization_id' => $this->org->id]);

    $this->actingAs($this->viewer)
        ->get(route('forecasts.product', $product))
        ->assertOk()
        ->assertSee('No forecast for this product');
});

test('a user without forecast permission is forbidden', function () {
    $stranger = User::factory()->create(['organization_id' => $this->org->id, 'role_id' => null]);

    $this->actingAs($stranger)->get(route('forecasts.index'))->assertForbidden();
});

test('the dashboard never shows another organizations forecast', function () {
    forecastScreenRun($this->other, ForecastRunStatus::Completed);

    Livewire::actingAs($this->viewer)
        ->test(Dashboard::class)
        ->assertViewHas('run', null)
        ->assertSee('No forecast yet');
});

test('the run job forecasts and then plans inventory', function () {
    $warehouse = Warehouse::factory()->create(['organization_id' => $this->org->id]);
    $product = Product::factory()->create(['organization_id' => $this->org->id]);

    for ($i = 1; $i <= 40; $i++) {
        InventoryTransaction::factory()->create([
            'organization_id' => $this->org->id,
            'product_id' => $product->id,
            'warehouse_id' => $warehouse->id,
            'type' => Type::Sale,
            'quantity_change' => -10,
            'occurred_at' => now()->startOfWeek()->subWeeks($i)->addDays(2),
        ]);
    }

    $run = forecastScreenRun($this->org, ForecastRunStatus::Pending);

    (new RunForecast($run->id))->handle(app(ForecastEngine::class), app(ReorderPlanner::class));

    expect($run->fresh()->status)->toBe(ForecastRunStatus::Completed)
        ->and(DemandForecast::withoutGlobalScopes()->count())->toBe(12)
        ->and(ReorderRecommendation::withoutGlobalScopes()->count())->toBe(1);
});

test('starting a forecast takes a lock for the organization', function () {
    Queue::fake();

    $statements = [];
    DB::listen(function ($query) use (&$statements) {
        $statements[] = $query->sql;
    });

    Livewire::actingAs($this->runner)->test(Index::class)->call('runForecast');

    expect(collect($statements)->filter(fn ($sql) => str_contains($sql, 'pg_advisory_xact_lock')))->not->toBeEmpty();
});
