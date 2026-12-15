<?php

use App\Enums\ForecastRunStatus;
use App\Enums\InventoryTransactionType;
use App\Enums\Permission as PermissionEnum;
use App\Enums\PurchaseOrderStatus;
use App\Enums\RecommendationStatus;
use App\Enums\StockRisk;
use App\Livewire\Purchasing\Index;
use App\Livewire\Purchasing\Show;
use App\Livewire\Recommendations\Index as RecommendationsIndex;
use App\Models\ForecastRun;
use App\Models\InventoryBalance;
use App\Models\InventoryTransaction;
use App\Models\Organization;
use App\Models\Permission;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\ReorderRecommendation;
use App\Models\Role;
use App\Models\Supplier;
use App\Models\SupplierProduct;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Inventory\InventoryLedger;
use App\Services\Organizations\ProvisionsOrganization;
use App\Services\Purchasing\PurchaseOrderException;
use App\Services\Purchasing\PurchaseOrderService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Livewire\Livewire;

/**
 * @return array{0: ReorderRecommendation, 1: Product, 2: ?Warehouse}
 */
function poFixture(Organization $org, bool $withWarehouse = true, bool $withSupplier = true): array
{
    $warehouse = $withWarehouse
        ? Warehouse::factory()->default()->create(['organization_id' => $org->id])
        : null;

    $product = Product::factory()->create(['organization_id' => $org->id, 'unit_cost' => 30]);

    $supplier = null;

    if ($withSupplier) {
        $supplier = Supplier::factory()->create(['organization_id' => $org->id]);

        SupplierProduct::factory()->create([
            'organization_id' => $org->id,
            'supplier_id' => $supplier->id,
            'product_id' => $product->id,
            'unit_cost' => 40,
            'lead_time_days' => 10,
        ]);
    }

    $run = new ForecastRun([
        'status' => ForecastRunStatus::Completed,
        'granularity' => 'weekly',
        'horizon_periods' => 12,
        'holdout_periods' => 8,
    ]);
    $run->organization_id = $org->id;
    $run->save();

    $rec = ReorderRecommendation::create([
        'organization_id' => $org->id,
        'forecast_run_id' => $run->id,
        'product_id' => $product->id,
        'supplier_id' => $supplier?->id,
        'status' => RecommendationStatus::Pending,
        'risk_level' => StockRisk::Critical,
        'lead_time_assumed' => false,
        'on_hand' => 10, 'reserved' => 0, 'on_order' => 0, 'inventory_position' => 10,
        'weekly_demand' => 10, 'demand_std' => 2,
        'lead_time_days' => 10, 'lead_time_std_days' => 2, 'service_level' => 0.95,
        'lead_time_demand' => 15, 'safety_stock' => 5, 'reorder_point' => 20, 'order_up_to_level' => 65,
        'stockout_risk' => 0.9, 'days_of_cover' => 7, 'recommended_quantity' => 55,
    ]);

    return [$rec, $product, $warehouse];
}

function poBalance(Product $product): ?InventoryBalance
{
    return InventoryBalance::where('product_id', $product->id)->first();
}

beforeEach(function () {
    config(['forecasting.python.enabled' => false]);

    $this->seed(PermissionSeeder::class);

    $this->org = Organization::factory()->create();
    $this->service = app(PurchaseOrderService::class);

    $manager = Role::factory()->create(['organization_id' => $this->org->id]);
    $manager->syncPermissions([
        PermissionEnum::ReorderView, PermissionEnum::ReorderApprove,
        PermissionEnum::PurchaseOrdersView, PermissionEnum::PurchaseOrdersManage,
    ]);

    $viewer = Role::factory()->create(['organization_id' => $this->org->id]);
    $viewer->syncPermissions([PermissionEnum::PurchaseOrdersView]);

    $this->manager = User::factory()->create(['organization_id' => $this->org->id, 'role_id' => $manager->id]);
    $this->viewer = User::factory()->create(['organization_id' => $this->org->id, 'role_id' => $viewer->id]);
});

test('approving a recommendation creates a draft purchase order', function () {
    [$rec, $product, $warehouse] = poFixture($this->org);

    Livewire::actingAs($this->manager)->test(RecommendationsIndex::class)->call('approve', $rec->id);

    $po = PurchaseOrder::withoutGlobalScopes()->first();

    expect($po->status)->toBe(PurchaseOrderStatus::Draft)
        ->and($po->po_number)->toBe(sprintf('PO-%06d', $po->id))
        ->and($po->reorder_recommendation_id)->toBe($rec->id)
        ->and($po->warehouse_id)->toBe($warehouse->id)
        ->and($po->lead_time_days)->toBe(10)
        ->and($po->expected_at->toDateString())->toBe(now()->addDays(10)->toDateString())
        ->and($po->items)->toHaveCount(1)
        ->and($po->items->first()->quantity)->toBe('55.000')
        ->and($po->items->first()->unit_cost)->toBe('40.00')
        ->and($po->total())->toBe('2200.00');
});

test('approving a product with no supplier is recorded but creates no order', function () {
    [$rec] = poFixture($this->org, true, false);

    Livewire::actingAs($this->manager)->test(RecommendationsIndex::class)->call('approve', $rec->id);

    expect($rec->fresh()->status)->toBe(RecommendationStatus::Approved)
        ->and(PurchaseOrder::withoutGlobalScopes()->count())->toBe(0);
});

test('rejecting creates no order', function () {
    [$rec] = poFixture($this->org);

    Livewire::actingAs($this->manager)->test(RecommendationsIndex::class)->call('reject', $rec->id);

    expect(PurchaseOrder::withoutGlobalScopes()->count())->toBe(0);
});

test('approving twice creates only one order', function () {
    [$rec] = poFixture($this->org);

    $component = Livewire::actingAs($this->manager)->test(RecommendationsIndex::class);
    $component->call('approve', $rec->id);
    $component->call('approve', $rec->id);

    expect(PurchaseOrder::withoutGlobalScopes()->count())->toBe(1);
});

test('a draft does not count as stock on order but a sent order does', function () {
    [$rec, $product] = poFixture($this->org);

    $po = $this->service->createFromRecommendation($rec);

    expect(poBalance($product))->toBeNull();

    $this->service->send($po);

    $balance = poBalance($product);

    expect($po->fresh()->status)->toBe(PurchaseOrderStatus::Sent)
        ->and($po->fresh()->sent_at)->not->toBeNull()
        ->and($balance->quantity_on_order)->toBe('55.000')
        ->and($balance->inventoryPosition())->toBe('55.000');
});

test('receiving adds stock, clears the on order quantity and writes a receipt', function () {
    [$rec, $product, $warehouse] = poFixture($this->org);

    $po = $this->service->createFromRecommendation($rec);
    $this->service->send($po);
    $this->service->receive($po, $this->manager->id);

    $balance = poBalance($product);
    $receipt = InventoryTransaction::where('reference_id', $po->id)->first();

    expect($po->fresh()->status)->toBe(PurchaseOrderStatus::Received)
        ->and($balance->quantity_on_hand)->toBe('55.000')
        ->and($balance->quantity_on_order)->toBe('0.000')
        ->and($receipt->type)->toBe(InventoryTransactionType::Receipt)
        ->and($receipt->quantity_change)->toBe('55.000')
        ->and($receipt->reference_type)->toBe('purchase_order')
        ->and($receipt->unit_cost)->toBe('40.00')
        ->and($receipt->warehouse_id)->toBe($warehouse->id)
        ->and($po->fresh()->actualLeadDays())->toBe(0);
});

test('cancelling a sent order stops it counting as on order', function () {
    [$rec, $product] = poFixture($this->org);

    $po = $this->service->createFromRecommendation($rec);
    $this->service->send($po);
    $this->service->cancel($po);

    expect($po->fresh()->status)->toBe(PurchaseOrderStatus::Cancelled)
        ->and(poBalance($product)->quantity_on_order)->toBe('0.000')
        ->and(InventoryTransaction::count())->toBe(0);
});

test('a draft can be cancelled', function () {
    [$rec] = poFixture($this->org);

    $po = $this->service->createFromRecommendation($rec);
    $this->service->cancel($po);

    expect($po->fresh()->status)->toBe(PurchaseOrderStatus::Cancelled);
});

test('orders cannot move through states out of turn', function () {
    [$rec] = poFixture($this->org);

    $po = $this->service->createFromRecommendation($rec);

    expect(fn () => $this->service->receive($po))->toThrow(PurchaseOrderException::class);

    $this->service->send($po);

    expect(fn () => $this->service->send($po))->toThrow(PurchaseOrderException::class);

    $this->service->receive($po);

    expect(fn () => $this->service->cancel($po))->toThrow(PurchaseOrderException::class)
        ->and(fn () => $this->service->receive($po))->toThrow(PurchaseOrderException::class);
});

test('an order cannot be sent when there is no warehouse to count it into', function () {
    [$rec] = poFixture($this->org, false);

    $po = $this->service->createFromRecommendation($rec);

    expect(fn () => $this->service->send($po))->toThrow(PurchaseOrderException::class);
    expect($po->fresh()->status)->toBe(PurchaseOrderStatus::Draft);
});

test('the on order quantity is rebuilt from open orders, like stock on hand', function () {
    [$rec, $product, $warehouse] = poFixture($this->org);

    $po = $this->service->createFromRecommendation($rec);
    $this->service->send($po);

    // Something wrote a wrong number directly.
    poBalance($product)->update(['quantity_on_order' => 999]);

    app(InventoryLedger::class)->recalculate($product->id, $warehouse->id, $this->org->id);

    expect(poBalance($product)->quantity_on_order)->toBe('55.000');
});

test('the order list only shows the user organization', function () {
    [$rec] = poFixture($this->org);
    $this->service->createFromRecommendation($rec);

    $other = Organization::factory()->create();
    [$otherRec] = poFixture($other);
    $this->service->createFromRecommendation($otherRec);

    $this->actingAs($this->viewer)->get(route('purchase-orders.index'))->assertOk();

    Livewire::actingAs($this->viewer)
        ->test(Index::class)
        ->assertViewHas('orders', fn ($orders) => $orders->total() === 1);
});

test('an order from another organization returns 404', function () {
    $other = Organization::factory()->create();
    [$otherRec] = poFixture($other);
    $foreign = $this->service->createFromRecommendation($otherRec);

    $this->actingAs($this->viewer)->get(route('purchase-orders.show', $foreign->id))->assertNotFound();
});

test('a user without purchasing permission is forbidden', function () {
    $stranger = User::factory()->create(['organization_id' => $this->org->id, 'role_id' => null]);

    $this->actingAs($stranger)->get(route('purchase-orders.index'))->assertForbidden();
});

test('a viewer can open an order but cannot send it', function () {
    [$rec] = poFixture($this->org);
    $po = $this->service->createFromRecommendation($rec);

    $this->actingAs($this->viewer)->get(route('purchase-orders.show', $po->id))->assertOk();

    try {
        Livewire::actingAs($this->viewer)->test(Show::class, ['purchaseOrder' => $po])->call('sendOrder');
    } catch (AuthorizationException) {
        // Expected. The outcome below is what matters.
    }

    expect($po->fresh()->status)->toBe(PurchaseOrderStatus::Draft);
});

test('a manager can send and receive from the screen', function () {
    [$rec, $product] = poFixture($this->org);
    $po = $this->service->createFromRecommendation($rec);

    $component = Livewire::actingAs($this->manager)->test(Show::class, ['purchaseOrder' => $po]);

    $component->call('sendOrder');
    expect($po->fresh()->status)->toBe(PurchaseOrderStatus::Sent);

    $component->call('receiveOrder');
    expect($po->fresh()->status)->toBe(PurchaseOrderStatus::Received)
        ->and(poBalance($product)->quantity_on_hand)->toBe('55.000');
});

test('a refused action shows its reason instead of failing', function () {
    [$rec] = poFixture($this->org);
    $po = $this->service->createFromRecommendation($rec);

    Livewire::actingAs($this->manager)
        ->test(Show::class, ['purchaseOrder' => $po])
        ->call('receiveOrder')
        ->assertSet('noticeIsError', true)
        ->assertSee('Only a sent purchase order can be received.');
});

test('roles:sync gives existing default roles a new permission', function () {
    $organization = Organization::factory()->create();
    (new ProvisionsOrganization)->provision($organization);

    $planner = $organization->roles()->where('slug', 'planner')->first();
    $planner->permissions()->detach(Permission::where('name', 'purchasing.view')->value('id'));

    expect($planner->fresh()->load('permissions')->hasPermission(PermissionEnum::PurchaseOrdersView))->toBeFalse();

    $this->artisan('roles:sync')->assertSuccessful();

    expect($planner->fresh()->load('permissions')->hasPermission(PermissionEnum::PurchaseOrdersView))->toBeTrue();
});

test('a product that already has an open order does not get a second one', function () {
    [$rec] = poFixture($this->org);
    $first = $this->service->createFromRecommendation($rec);

    $run = new ForecastRun([
        'status' => ForecastRunStatus::Completed,
        'granularity' => 'weekly',
        'horizon_periods' => 12,
        'holdout_periods' => 8,
    ]);
    $run->organization_id = $this->org->id;
    $run->save();

    $again = $rec->replicate();
    $again->forecast_run_id = $run->id;
    $again->save();

    $result = $this->service->createFromRecommendation($again);

    expect($result->id)->toBe($first->id)
        ->and(PurchaseOrder::withoutGlobalScopes()->count())->toBe(1);
});
