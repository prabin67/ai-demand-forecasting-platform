<?php

use App\Enums\ForecastRunStatus;
use App\Enums\Permission as PermissionEnum;
use App\Enums\RecommendationStatus;
use App\Enums\StockRisk;
use App\Livewire\Recommendations\Index;
use App\Models\ForecastRun;
use App\Models\Organization;
use App\Models\Product;
use App\Models\ReorderRecommendation;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Livewire\Livewire;

function completedRun(Organization $org): ForecastRun
{
    $run = new ForecastRun([
        'status' => ForecastRunStatus::Completed,
        'granularity' => 'weekly',
        'horizon_periods' => 12,
        'holdout_periods' => 8,
        'metrics' => ['overall_wape' => 0.1],
        'completed_at' => now(),
    ]);
    $run->organization_id = $org->id;
    $run->save();

    return $run;
}

function recommendationFor(Organization $org, ForecastRun $run, array $overrides = []): ReorderRecommendation
{
    $product = Product::factory()->create(['organization_id' => $org->id]);

    return ReorderRecommendation::create(array_merge([
        'organization_id' => $org->id,
        'forecast_run_id' => $run->id,
        'product_id' => $product->id,
        'status' => RecommendationStatus::Pending,
        'risk_level' => StockRisk::Critical,
        'lead_time_assumed' => false,
        'on_hand' => 10,
        'reserved' => 0,
        'on_order' => 0,
        'inventory_position' => 10,
        'weekly_demand' => 10,
        'demand_std' => 2,
        'lead_time_days' => 14,
        'lead_time_std_days' => 2,
        'service_level' => 0.95,
        'lead_time_demand' => 20,
        'safety_stock' => 5,
        'reorder_point' => 25,
        'order_up_to_level' => 65,
        'stockout_risk' => 0.9,
        'days_of_cover' => 7,
        'recommended_quantity' => 55,
    ], $overrides));
}

function statusOf(ReorderRecommendation $rec): RecommendationStatus
{
    return ReorderRecommendation::withoutGlobalScopes()->find($rec->id)->status;
}

beforeEach(function () {
    $this->seed(PermissionSeeder::class);

    $this->org = Organization::factory()->create();
    $this->other = Organization::factory()->create();

    $approverRole = Role::factory()->create(['organization_id' => $this->org->id]);
    $approverRole->syncPermissions([PermissionEnum::ReorderView, PermissionEnum::ReorderApprove]);

    $plannerRole = Role::factory()->create(['organization_id' => $this->org->id]);
    $plannerRole->syncPermissions([PermissionEnum::ReorderView]);

    $this->approver = User::factory()->create([
        'organization_id' => $this->org->id,
        'role_id' => $approverRole->id,
    ]);

    $this->planner = User::factory()->create([
        'organization_id' => $this->org->id,
        'role_id' => $plannerRole->id,
    ]);

    $this->run = completedRun($this->org);
});

test('the list only shows recommendations from the user organization', function () {
    recommendationFor($this->org, $this->run);
    recommendationFor($this->org, $this->run);

    $otherRun = completedRun($this->other);
    recommendationFor($this->other, $otherRun);

    Livewire::actingAs($this->approver)
        ->test(Index::class)
        ->assertViewHas('recommendations', fn ($r) => $r->total() === 2);
});

test('the most urgent products come first', function () {
    $healthy = recommendationFor($this->org, $this->run, ['risk_level' => StockRisk::Healthy, 'stockout_risk' => 0.0]);
    $critical = recommendationFor($this->org, $this->run, ['risk_level' => StockRisk::Critical, 'stockout_risk' => 0.99]);
    $reorder = recommendationFor($this->org, $this->run, ['risk_level' => StockRisk::Reorder, 'stockout_risk' => 0.3]);

    Livewire::actingAs($this->approver)
        ->test(Index::class)
        ->assertViewHas('recommendations', fn ($r) => $r->pluck('id')->all() === [$critical->id, $reorder->id, $healthy->id]);
});

test('the risk filter narrows the list', function () {
    recommendationFor($this->org, $this->run, ['risk_level' => StockRisk::Critical]);
    recommendationFor($this->org, $this->run, ['risk_level' => StockRisk::Healthy]);
    recommendationFor($this->org, $this->run, ['risk_level' => StockRisk::Healthy]);

    Livewire::actingAs($this->approver)
        ->test(Index::class)
        ->call('setRisk', 'healthy')
        ->assertViewHas('recommendations', fn ($r) => $r->total() === 2)
        ->call('setRisk', 'healthy')
        ->assertViewHas('recommendations', fn ($r) => $r->total() === 3);
});

test('a user without reorder view is forbidden', function () {
    $stranger = User::factory()->create(['organization_id' => $this->org->id, 'role_id' => null]);

    Livewire::actingAs($stranger)->test(Index::class)->assertForbidden();
});

test('an approver can approve a pending recommendation', function () {
    $rec = recommendationFor($this->org, $this->run);

    Livewire::actingAs($this->approver)
        ->test(Index::class)
        ->call('approve', $rec->id);

    $fresh = ReorderRecommendation::withoutGlobalScopes()->find($rec->id);

    expect($fresh->status)->toBe(RecommendationStatus::Approved)
        ->and($fresh->decided_by)->toBe($this->approver->id)
        ->and($fresh->decided_at)->not->toBeNull();
});

test('an approver can reject a pending recommendation', function () {
    $rec = recommendationFor($this->org, $this->run);

    Livewire::actingAs($this->approver)
        ->test(Index::class)
        ->call('reject', $rec->id);

    expect(statusOf($rec))->toBe(RecommendationStatus::Rejected);
});

test('a planner without approval permission cannot decide', function () {
    $rec = recommendationFor($this->org, $this->run);

    try {
        Livewire::actingAs($this->planner)->test(Index::class)->call('approve', $rec->id);
    } catch (AuthorizationException) {
        // Expected. The outcome below is what matters.
    }

    expect(statusOf($rec))->toBe(RecommendationStatus::Pending);
});

test('another organizations recommendation cannot be decided', function () {
    $foreign = recommendationFor($this->other, completedRun($this->other));

    try {
        Livewire::actingAs($this->approver)->test(Index::class)->call('approve', $foreign->id);
    } catch (ModelNotFoundException) {
        // Expected: the tenant scope hides the row.
    }

    expect(statusOf($foreign))->toBe(RecommendationStatus::Pending);
});

test('a decision cannot be changed once made', function () {
    $rec = recommendationFor($this->org, $this->run);

    $component = Livewire::actingAs($this->approver)->test(Index::class);

    $component->call('approve', $rec->id);
    $component->call('reject', $rec->id);

    expect(statusOf($rec))->toBe(RecommendationStatus::Approved);
});

test('a recommendation that needs no order cannot be approved', function () {
    $rec = recommendationFor($this->org, $this->run, [
        'status' => RecommendationStatus::NotRequired,
        'risk_level' => StockRisk::Healthy,
        'recommended_quantity' => 0,
    ]);

    Livewire::actingAs($this->approver)->test(Index::class)->call('approve', $rec->id);

    expect(statusOf($rec))->toBe(RecommendationStatus::NotRequired);
});

test('the screen explains itself when no forecast exists', function () {
    $empty = Organization::factory()->create();
    $role = Role::factory()->create(['organization_id' => $empty->id]);
    $role->syncPermissions([PermissionEnum::ReorderView]);

    $user = User::factory()->create(['organization_id' => $empty->id, 'role_id' => $role->id]);

    Livewire::actingAs($user)
        ->test(Index::class)
        ->assertViewHas('run', null)
        ->assertSee('No forecast yet');
});
