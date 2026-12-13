<?php

use App\Enums\ForecastRunStatus;
use App\Enums\InventoryTransactionType as Type;
use App\Enums\Permission as PermissionEnum;
use App\Livewire\Recommendations\WhatIf;
use App\Models\ForecastRun;
use App\Models\InventoryBalance;
use App\Models\InventoryTransaction;
use App\Models\Organization;
use App\Models\Product;
use App\Models\ReorderRecommendation;
use App\Models\Role;
use App\Models\Supplier;
use App\Models\SupplierProduct;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Forecasting\ForecastEngine;
use App\Services\Inventory\ReorderPlanner;
use Database\Seeders\PermissionSeeder;
use Livewire\Livewire;

/**
 * A planned product with noisy demand, so forecast error and safety stock are not zero.
 */
function whatIfRecommendation(Organization $org): ReorderRecommendation
{
    $warehouse = Warehouse::factory()->create(['organization_id' => $org->id]);
    $product = Product::factory()->create(['organization_id' => $org->id, 'unit_cost' => 100]);

    for ($i = 1; $i <= 40; $i++) {
        InventoryTransaction::factory()->create([
            'organization_id' => $org->id,
            'product_id' => $product->id,
            'warehouse_id' => $warehouse->id,
            'type' => Type::Sale,
            'quantity_change' => -($i % 2 === 0 ? 2 : 20),
            'occurred_at' => now()->startOfWeek()->subWeeks($i)->addDays(2),
        ]);
    }

    InventoryBalance::factory()->create([
        'organization_id' => $org->id,
        'product_id' => $product->id,
        'warehouse_id' => $warehouse->id,
        'quantity_on_hand' => 30,
        'quantity_reserved' => 0,
        'quantity_on_order' => 0,
    ]);

    $supplier = Supplier::factory()->create(['organization_id' => $org->id]);

    SupplierProduct::factory()->create([
        'organization_id' => $org->id,
        'supplier_id' => $supplier->id,
        'product_id' => $product->id,
        'lead_time_days' => 21,
        'lead_time_std_dev_days' => 3,
        'minimum_order_quantity' => 10,
        'order_multiple' => 5,
        'is_preferred' => true,
        'is_active' => true,
    ]);

    $run = new ForecastRun([
        'status' => ForecastRunStatus::Pending,
        'granularity' => 'weekly',
        'horizon_periods' => 12,
        'holdout_periods' => 8,
    ]);
    $run->organization_id = $org->id;
    $run->save();

    app(ForecastEngine::class)->run($run);
    app(ReorderPlanner::class)->generate($run->fresh());

    return ReorderRecommendation::withoutGlobalScopes()->where('forecast_run_id', $run->id)->firstOrFail();
}

beforeEach(function () {
    config(['forecasting.python.enabled' => false]);

    $this->seed(PermissionSeeder::class);

    $this->org = Organization::factory()->create();

    $role = Role::factory()->create(['organization_id' => $this->org->id]);
    $role->syncPermissions([PermissionEnum::ReorderView]);

    $this->user = User::factory()->create(['organization_id' => $this->org->id, 'role_id' => $role->id]);
    $this->rec = whatIfRecommendation($this->org);
});

test('with no changes the scenario reproduces the stored recommendation', function () {
    $rec = $this->rec;

    Livewire::actingAs($this->user)
        ->test(WhatIf::class, ['recommendation' => $rec])
        ->assertViewHas('scenario', fn ($s) => abs($s['reorder_point'] - $rec->reorder_point) < 0.05
            && abs($s['safety_stock'] - $rec->safety_stock) < 0.05
            && abs($s['stockout_risk'] - $rec->stockout_risk) < 0.001
            && $s['recommended_quantity'] == $rec->recommended_quantity);
});

test('a higher service level raises the safety stock', function () {
    expect($this->rec->safety_stock)->toBeGreaterThan(0.0);

    Livewire::actingAs($this->user)
        ->test(WhatIf::class, ['recommendation' => $this->rec])
        ->set('serviceLevel', 99)
        ->assertViewHas('scenario', fn ($s) => $s['safety_stock'] > $this->rec->safety_stock);
});

test('a longer lead time raises the reorder point', function () {
    Livewire::actingAs($this->user)
        ->test(WhatIf::class, ['recommendation' => $this->rec])
        ->set('leadDays', 42)
        ->assertViewHas('scenario', fn ($s) => $s['reorder_point'] > $this->rec->reorder_point);
});

test('demand growth scales the demand over the lead time', function () {
    Livewire::actingAs($this->user)
        ->test(WhatIf::class, ['recommendation' => $this->rec])
        ->set('demandChange', 50)
        ->assertViewHas('scenario', fn ($s) => abs($s['lead_time_demand'] - 1.5 * $this->rec->lead_time_demand) < 0.1);
});

test('blank or extreme input falls back instead of failing', function () {
    Livewire::actingAs($this->user)
        ->test(WhatIf::class, ['recommendation' => $this->rec])
        ->set('serviceLevel', '')
        ->set('leadDays', 'abc')
        ->set('demandChange', 100000)
        ->assertHasNoErrors()
        ->assertViewHas('scenario', fn ($s) => is_finite($s['safety_stock']) && is_finite($s['reorder_point']));

    Livewire::actingAs($this->user)
        ->test(WhatIf::class, ['recommendation' => $this->rec])
        ->set('serviceLevel', 150)
        ->assertViewHas('scenario', fn ($s) => $s['service_level'] <= 0.999);
});

test('resetting returns to the current plan', function () {
    Livewire::actingAs($this->user)
        ->test(WhatIf::class, ['recommendation' => $this->rec])
        ->set('serviceLevel', 99)
        ->call('resetScenario')
        ->assertSet('serviceLevel', fn ($value) => (float) $value === 95.0);
});

test('exploring a scenario saves nothing', function () {
    $before = $this->rec->only(['reorder_point', 'safety_stock', 'recommended_quantity', 'status']);

    Livewire::actingAs($this->user)
        ->test(WhatIf::class, ['recommendation' => $this->rec])
        ->set('serviceLevel', 99)
        ->set('leadDays', 60);

    expect(ReorderRecommendation::withoutGlobalScopes()->find($this->rec->id)->only(array_keys($before)))
        ->toEqual($before);
});

test('another organizations recommendation returns 404', function () {
    $other = Organization::factory()->create();
    $foreign = whatIfRecommendation($other);

    $this->actingAs($this->user)
        ->get(route('recommendations.what-if', $foreign->id))
        ->assertNotFound();
});

test('a user without reorder view is forbidden', function () {
    $stranger = User::factory()->create(['organization_id' => $this->org->id, 'role_id' => null]);

    $this->actingAs($stranger)
        ->get(route('recommendations.what-if', $this->rec->id))
        ->assertForbidden();
});
