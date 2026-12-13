<?php

use App\Enums\InventoryTransactionType as Type;
use App\Enums\Permission as PermissionEnum;
use App\Livewire\Stock\Index;
use App\Models\AuditLog;
use App\Models\InventoryBalance;
use App\Models\InventoryTransaction;
use App\Models\Organization;
use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Inventory\InventoryLedger;
use Database\Seeders\PermissionSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Livewire\Livewire;

function stockUp(Product $product, Warehouse $warehouse, float $quantity): void
{
    app(InventoryLedger::class)->record($product, $warehouse, Type::Receipt, $quantity);
}

beforeEach(function () {
    $this->seed(PermissionSeeder::class);

    $this->org = Organization::factory()->create();
    $this->other = Organization::factory()->create();

    $viewer = Role::factory()->create(['organization_id' => $this->org->id]);
    $viewer->syncPermissions([PermissionEnum::InventoryView]);

    $planner = Role::factory()->create(['organization_id' => $this->org->id]);
    $planner->syncPermissions([PermissionEnum::InventoryView, PermissionEnum::InventoryAdjust]);

    $this->viewer = User::factory()->create(['organization_id' => $this->org->id, 'role_id' => $viewer->id]);
    $this->planner = User::factory()->create(['organization_id' => $this->org->id, 'role_id' => $planner->id]);

    $this->warehouse = Warehouse::factory()->default()->create(['organization_id' => $this->org->id]);
    $this->second = Warehouse::factory()->create(['organization_id' => $this->org->id]);
    $this->product = Product::factory()->create(['organization_id' => $this->org->id]);
});

test('the list only shows products from the user organization', function () {
    Product::factory()->create(['organization_id' => $this->org->id]);
    Product::factory()->count(3)->create(['organization_id' => $this->other->id]);

    Livewire::actingAs($this->viewer)
        ->test(Index::class)
        ->assertViewHas('products', fn ($products) => $products->total() === 2);
});

test('stock is summed across warehouses and can be filtered to one', function () {
    stockUp($this->product, $this->warehouse, 100);
    stockUp($this->product, $this->second, 40);

    Livewire::actingAs($this->viewer)
        ->test(Index::class)
        ->assertViewHas('products', fn ($p) => (float) $p->first()->on_hand === 140.0)
        ->set('warehouse', (string) $this->second->id)
        ->assertViewHas('products', fn ($p) => (float) $p->first()->on_hand === 40.0);
});

test('the negative stock filter finds products whose sales exceed their stock', function () {
    $short = Product::factory()->create(['organization_id' => $this->org->id]);

    app(InventoryLedger::class)->record($short, $this->warehouse, Type::Sale, -5);
    stockUp($this->product, $this->warehouse, 10);

    Livewire::actingAs($this->viewer)
        ->test(Index::class)
        ->set('show', 'negative')
        ->assertViewHas('products', fn ($p) => $p->total() === 1 && $p->first()->id === $short->id);
});

test('movements are listed for a product', function () {
    stockUp($this->product, $this->warehouse, 100);
    app(InventoryLedger::class)->record($this->product, $this->warehouse, Type::Sale, -30);

    Livewire::actingAs($this->viewer)
        ->test(Index::class)
        ->call('toggleMovements', $this->product->id)
        ->assertViewHas('movements', fn ($m) => $m->count() === 2);
});

test('movements of another organizations product cannot be opened', function () {
    $foreign = Product::factory()->create(['organization_id' => $this->other->id]);

    expect(fn () => Livewire::actingAs($this->viewer)->test(Index::class)->call('toggleMovements', $foreign->id))
        ->toThrow(ModelNotFoundException::class);
});

test('a stock count records the difference and keeps the history', function () {
    stockUp($this->product, $this->warehouse, 100);

    Livewire::actingAs($this->planner)
        ->test(Index::class)
        ->call('startAdjust', $this->product->id)
        ->set('adjustWarehouseId', (string) $this->warehouse->id)
        ->set('counted', '85.5')
        ->set('reason', 'Monthly count')
        ->call('saveAdjust')
        ->assertHasNoErrors()
        ->assertSet('adjusting', false);

    $adjustment = InventoryTransaction::where('type', Type::Adjustment->value)->first();
    $log = AuditLog::withoutGlobalScopes()->where('event', 'stock.adjusted')->first();

    expect(InventoryBalance::first()->quantity_on_hand)->toBe('85.500')
        ->and(InventoryTransaction::count())->toBe(2)
        ->and($adjustment->quantity_change)->toBe('-14.500')
        ->and($adjustment->notes)->toBe('Monthly count')
        ->and($adjustment->created_by)->toBe($this->planner->id)
        ->and($log->user_id)->toBe($this->planner->id)
        ->and($log->properties['change'])->toBe('-14.500');
});

test('a count equal to the recorded stock is refused', function () {
    stockUp($this->product, $this->warehouse, 100);

    Livewire::actingAs($this->planner)
        ->test(Index::class)
        ->call('startAdjust', $this->product->id)
        ->set('adjustWarehouseId', (string) $this->warehouse->id)
        ->set('counted', '100')
        ->set('reason', 'Check')
        ->call('saveAdjust')
        ->assertHasErrors(['counted']);

    expect(InventoryTransaction::count())->toBe(1);
});

test('a count needs a reason and a sensible number', function () {
    stockUp($this->product, $this->warehouse, 100);

    foreach (['abc', '-5', '1e3', '1.2345', ''] as $bad) {
        Livewire::actingAs($this->planner)
            ->test(Index::class)
            ->call('startAdjust', $this->product->id)
            ->set('adjustWarehouseId', (string) $this->warehouse->id)
            ->set('counted', $bad)
            ->set('reason', 'Check')
            ->call('saveAdjust')
            ->assertHasErrors(['counted']);
    }

    Livewire::actingAs($this->planner)
        ->test(Index::class)
        ->call('startAdjust', $this->product->id)
        ->set('adjustWarehouseId', (string) $this->warehouse->id)
        ->set('counted', '50')
        ->set('reason', '')
        ->call('saveAdjust')
        ->assertHasErrors(['reason']);

    expect(InventoryTransaction::count())->toBe(1);
});

test('a warehouse from another organization is refused', function () {
    $foreign = Warehouse::factory()->create(['organization_id' => $this->other->id]);

    Livewire::actingAs($this->planner)
        ->test(Index::class)
        ->call('startAdjust', $this->product->id)
        ->set('adjustWarehouseId', (string) $foreign->id)
        ->set('counted', '5')
        ->set('reason', 'Trying')
        ->call('saveAdjust')
        ->assertHasErrors(['adjustWarehouseId' => 'exists']);

    expect(InventoryTransaction::count())->toBe(0);
});

test('a product from another organization is refused', function () {
    $foreign = Product::factory()->create(['organization_id' => $this->other->id]);

    Livewire::actingAs($this->planner)
        ->test(Index::class)
        ->call('startAdjust', $this->product->id)
        ->set('adjustProductId', (string) $foreign->id)
        ->set('adjustWarehouseId', (string) $this->warehouse->id)
        ->set('counted', '5')
        ->set('reason', 'Trying')
        ->call('saveAdjust')
        ->assertHasErrors(['adjustProductId' => 'exists']);

    expect(InventoryTransaction::count())->toBe(0);
});

test('a viewer can read stock but cannot record a count', function () {
    stockUp($this->product, $this->warehouse, 100);

    $this->actingAs($this->viewer)->get(route('stock.index'))->assertOk();

    $component = Livewire::actingAs($this->viewer)
        ->test(Index::class)
        ->set('adjustProductId', (string) $this->product->id)
        ->set('adjustWarehouseId', (string) $this->warehouse->id)
        ->set('counted', '1')
        ->set('reason', 'Trying');

    try {
        $component->call('saveAdjust');
    } catch (AuthorizationException) {
        // Expected. The outcome below is what matters.
    }

    expect(InventoryTransaction::count())->toBe(1);
});

test('a user without inventory view is forbidden', function () {
    $stranger = User::factory()->create(['organization_id' => $this->org->id, 'role_id' => null]);

    Livewire::actingAs($stranger)->test(Index::class)->assertForbidden();
});
