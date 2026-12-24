<?php

use App\Enums\ForecastRunStatus;
use App\Enums\InventoryTransactionType as Type;
use App\Enums\Permission as PermissionEnum;
use App\Livewire\Products\Form as ProductForm;
use App\Livewire\Recommendations\WhatIf;
use App\Livewire\Suppliers\Products as SupplierProducts;
use App\Models\ForecastRun;
use App\Models\InventoryBalance;
use App\Models\InventoryTransaction;
use App\Models\Organization;
use App\Models\Product;
use App\Models\ReorderRecommendation;
use App\Models\ReorderRule;
use App\Models\Role;
use App\Models\Supplier;
use App\Models\SupplierProduct;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Forecasting\ForecastEngine;
use App\Services\Inventory\ReorderPlanner;
use Database\Seeders\PermissionSeeder;
use Livewire\Livewire;

/** A planned product with noisy demand, a supplier and a recommendation (same set-up as the what-if tests). */
function costScreenRecommendation(Organization $org): ReorderRecommendation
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
    config([
        'forecasting.python.enabled' => false,
        'inventory.default_order_cost' => null,
        'inventory.default_holding_rate' => 0.2,
    ]);

    $this->seed(PermissionSeeder::class);

    $this->org = Organization::factory()->create();

    $role = Role::factory()->create(['organization_id' => $this->org->id]);
    $role->syncPermissions(PermissionEnum::cases());

    $this->user = User::factory()->create(['organization_id' => $this->org->id, 'role_id' => $role->id]);
});

// --- product form: holding cost

test('a holding cost override is stored as a fraction of unit cost', function () {
    $product = Product::factory()->create(['organization_id' => $this->org->id]);

    Livewire::actingAs($this->user)
        ->test(ProductForm::class, ['product' => $product])
        ->set('holding_rate', '25')
        ->call('save')
        ->assertHasNoErrors();

    $rule = ReorderRule::withoutGlobalScopes()->where('product_id', $product->id)->firstOrFail();

    expect($rule->holding_cost_rate)->toBe(0.25)
        ->and($rule->organization_id)->toBe($this->org->id)
        ->and($rule->service_level)->toBeNull();
});

test('an existing holding cost is shown as a percentage', function () {
    $product = Product::factory()->create(['organization_id' => $this->org->id]);

    $rule = new ReorderRule;
    $rule->organization_id = $this->org->id;
    $rule->product_id = $product->id;
    $rule->fill(['holding_cost_rate' => 0.185])->save();

    Livewire::actingAs($this->user)
        ->test(ProductForm::class, ['product' => $product])
        ->assertSet('holding_rate', '18.5');
});

test('clearing the holding cost removes the override when nothing else is set', function () {
    $product = Product::factory()->create(['organization_id' => $this->org->id]);

    Livewire::actingAs($this->user)
        ->test(ProductForm::class, ['product' => $product])
        ->set('holding_rate', '25')
        ->call('save');

    expect(ReorderRule::withoutGlobalScopes()->where('product_id', $product->id)->exists())->toBeTrue();

    Livewire::actingAs($this->user)
        ->test(ProductForm::class, ['product' => $product->fresh()])
        ->set('holding_rate', '')
        ->call('save')
        ->assertHasNoErrors();

    expect(ReorderRule::withoutGlobalScopes()->where('product_id', $product->id)->exists())->toBeFalse();
});

test('clearing the holding cost keeps a service level that is still set', function () {
    $product = Product::factory()->create(['organization_id' => $this->org->id]);

    Livewire::actingAs($this->user)
        ->test(ProductForm::class, ['product' => $product])
        ->set('service_level', '97')
        ->set('holding_rate', '25')
        ->call('save');

    Livewire::actingAs($this->user)
        ->test(ProductForm::class, ['product' => $product->fresh()])
        ->set('holding_rate', '')
        ->call('save');

    $rule = ReorderRule::withoutGlobalScopes()->where('product_id', $product->id)->firstOrFail();

    expect($rule->holding_cost_rate)->toBeNull()
        ->and($rule->service_level)->toBe(0.97);
});

test('a holding cost outside the allowed range is rejected', function () {
    $product = Product::factory()->create(['organization_id' => $this->org->id]);

    foreach (['0', '150', 'abc'] as $bad) {
        Livewire::actingAs($this->user)
            ->test(ProductForm::class, ['product' => $product])
            ->set('holding_rate', $bad)
            ->call('save')
            ->assertHasErrors('holding_rate');
    }
});

// --- supplier link: cost per order

test('a cost per order is saved on the supplier link', function () {
    $supplier = Supplier::factory()->create(['organization_id' => $this->org->id]);
    $product = Product::factory()->create(['organization_id' => $this->org->id]);

    Livewire::actingAs($this->user)
        ->test(SupplierProducts::class, ['supplier' => $supplier])
        ->call('startAdd')
        ->set('productId', (string) $product->id)
        ->set('orderCost', '75.5')
        ->call('saveLink')
        ->assertHasNoErrors();

    $link = SupplierProduct::where('supplier_id', $supplier->id)->where('product_id', $product->id)->firstOrFail();

    expect((float) $link->order_cost)->toBe(75.5);
});

test('a blank cost per order is stored as nothing, and a negative one is refused', function () {
    $supplier = Supplier::factory()->create(['organization_id' => $this->org->id]);
    $product = Product::factory()->create(['organization_id' => $this->org->id]);

    Livewire::actingAs($this->user)
        ->test(SupplierProducts::class, ['supplier' => $supplier])
        ->call('startAdd')
        ->set('productId', (string) $product->id)
        ->set('orderCost', '-5')
        ->call('saveLink')
        ->assertHasErrors('orderCost');

    Livewire::actingAs($this->user)
        ->test(SupplierProducts::class, ['supplier' => $supplier])
        ->call('startAdd')
        ->set('productId', (string) $product->id)
        ->set('orderCost', '')
        ->call('saveLink')
        ->assertHasNoErrors();

    $link = SupplierProduct::where('supplier_id', $supplier->id)->where('product_id', $product->id)->firstOrFail();

    expect($link->order_cost)->toBeNull();
});

test('editing a link shows and changes its cost per order', function () {
    $supplier = Supplier::factory()->create(['organization_id' => $this->org->id]);
    $product = Product::factory()->create(['organization_id' => $this->org->id]);

    $link = SupplierProduct::factory()->create([
        'organization_id' => $this->org->id,
        'supplier_id' => $supplier->id,
        'product_id' => $product->id,
        'order_cost' => 40,
    ]);

    Livewire::actingAs($this->user)
        ->test(SupplierProducts::class, ['supplier' => $supplier])
        ->call('startEdit', $link->id)
        ->assertSet('orderCost', '40.00')
        ->set('orderCost', '60')
        ->call('saveLink')
        ->assertHasNoErrors();

    expect((float) $link->fresh()->order_cost)->toBe(60.0);
});

// --- what-if screen

test('without an order cost the screen sizes orders by weeks of cover and offers to size them by cost', function () {
    $rec = costScreenRecommendation($this->org);

    expect($rec->economic_order_quantity)->toBeNull();

    Livewire::actingAs($this->user)
        ->test(WhatIf::class, ['recommendation' => $rec])
        ->assertSet('orderCost', '')
        ->assertViewHas('scenario', fn ($s) => $s['economic_order_quantity'] === null
            && $s['recommended_quantity'] == $rec->recommended_quantity)
        ->set('orderCost', 100)
        ->assertViewHas('scenario', fn ($s) => $s['economic_order_quantity'] !== null && $s['economic_order_quantity'] > 0)
        ->assertViewHas('tradeoff', fn ($rows) => $rows[0]['yearly_cost'] !== '—');
});

test('a plan sized by cost is reproduced by the screen with no changes', function () {
    config(['inventory.default_order_cost' => 100]);

    $rec = costScreenRecommendation($this->org);

    expect($rec->economic_order_quantity)->not->toBeNull()
        ->and($rec->annual_ordering_cost)->toBeGreaterThan(0.0);

    Livewire::actingAs($this->user)
        ->test(WhatIf::class, ['recommendation' => $rec])
        ->assertSet('orderCost', fn ($value) => (float) $value === 100.0)
        ->assertSet('holdingRate', fn ($value) => (float) $value === 20.0)
        ->assertViewHas('scenario', fn ($s) => abs($s['economic_order_quantity'] - $rec->economic_order_quantity) < 0.01
            && $s['recommended_quantity'] == $rec->recommended_quantity
            && abs($s['annual_ordering_cost'] - $rec->annual_ordering_cost) < 0.01
            && abs($s['annual_holding_cost'] - $rec->annual_holding_cost) < 0.01);
});

test('a dearer order means a larger economic order size', function () {
    $rec = costScreenRecommendation($this->org);

    $cheap = Livewire::actingAs($this->user)
        ->test(WhatIf::class, ['recommendation' => $rec])
        ->set('orderCost', 50)
        ->viewData('scenario');

    $dear = Livewire::actingAs($this->user)
        ->test(WhatIf::class, ['recommendation' => $rec])
        ->set('orderCost', 800)
        ->viewData('scenario');

    expect($dear['economic_order_quantity'])->toBeGreaterThan($cheap['economic_order_quantity']);
});

test('a higher service level costs more to hold per year', function () {
    $rec = costScreenRecommendation($this->org);

    $rows = Livewire::actingAs($this->user)
        ->test(WhatIf::class, ['recommendation' => $rec])
        ->set('orderCost', 100)
        ->viewData('tradeoff');

    $cost = fn (array $row) => (float) str_replace(',', '', $row['yearly_cost']);

    expect($cost($rows[count($rows) - 1]))->toBeGreaterThan($cost($rows[0]));
});

test('blank or silly cost input falls back instead of failing', function () {
    $rec = costScreenRecommendation($this->org);

    Livewire::actingAs($this->user)
        ->test(WhatIf::class, ['recommendation' => $rec])
        ->set('orderCost', 'abc')
        ->assertHasNoErrors()
        ->assertViewHas('scenario', fn ($s) => $s['economic_order_quantity'] === null)
        ->set('orderCost', 100)
        ->set('holdingRate', 5000)
        ->assertHasNoErrors()
        ->assertViewHas('scenario', fn ($s) => is_finite($s['annual_holding_cost']))
        ->set('holdingRate', '')
        ->assertHasNoErrors()
        ->assertViewHas('scenario', fn ($s) => is_finite($s['reorder_point']));
});

test('resetting the screen returns the cost inputs to the current plan', function () {
    config(['inventory.default_order_cost' => 100]);

    $rec = costScreenRecommendation($this->org);

    Livewire::actingAs($this->user)
        ->test(WhatIf::class, ['recommendation' => $rec])
        ->set('orderCost', 900)
        ->set('holdingRate', 40)
        ->call('resetScenario')
        ->assertSet('orderCost', fn ($value) => (float) $value === 100.0)
        ->assertSet('holdingRate', fn ($value) => (float) $value === 20.0);
});
