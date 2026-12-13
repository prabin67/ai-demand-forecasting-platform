<?php

use App\Enums\ForecastRunStatus;
use App\Enums\Permission as PermissionEnum;
use App\Enums\RecommendationStatus;
use App\Enums\StockRisk;
use App\Livewire\Audit\Index as AuditIndex;
use App\Livewire\Forecasts\Index as ForecastsIndex;
use App\Livewire\Recommendations\Index as RecommendationsIndex;
use App\Livewire\Suppliers\Products;
use App\Models\AuditLog;
use App\Models\ForecastRun;
use App\Models\Organization;
use App\Models\Product;
use App\Models\ReorderRecommendation;
use App\Models\Role;
use App\Models\Supplier;
use App\Models\SupplierProduct;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Audit\AuditLogger;
use App\Services\Purchasing\PurchaseOrderException;
use App\Services\Purchasing\PurchaseOrderService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

function auditRecommendation(Organization $org): ReorderRecommendation
{
    Warehouse::factory()->default()->create(['organization_id' => $org->id]);

    $product = Product::factory()->create(['organization_id' => $org->id, 'sku' => 'SKU-AUDIT']);
    $supplier = Supplier::factory()->create(['organization_id' => $org->id]);

    SupplierProduct::factory()->create([
        'organization_id' => $org->id, 'supplier_id' => $supplier->id,
        'product_id' => $product->id, 'lead_time_days' => 10,
    ]);

    $run = new ForecastRun([
        'status' => ForecastRunStatus::Completed, 'granularity' => 'weekly',
        'horizon_periods' => 12, 'holdout_periods' => 8,
    ]);
    $run->organization_id = $org->id;
    $run->save();

    return ReorderRecommendation::create([
        'organization_id' => $org->id, 'forecast_run_id' => $run->id, 'product_id' => $product->id,
        'supplier_id' => $supplier->id, 'status' => RecommendationStatus::Pending,
        'risk_level' => StockRisk::Critical, 'lead_time_assumed' => false,
        'on_hand' => 10, 'reserved' => 0, 'on_order' => 0, 'inventory_position' => 10,
        'weekly_demand' => 10, 'demand_std' => 2, 'lead_time_days' => 10, 'lead_time_std_days' => 2,
        'service_level' => 0.95, 'lead_time_demand' => 15, 'safety_stock' => 5, 'reorder_point' => 20,
        'order_up_to_level' => 65, 'stockout_risk' => 0.9, 'days_of_cover' => 7, 'recommended_quantity' => 55,
    ]);
}

beforeEach(function () {
    config(['forecasting.python.enabled' => false]);

    $this->seed(PermissionSeeder::class);

    $this->org = Organization::factory()->create();
    $this->other = Organization::factory()->create();

    $auditor = Role::factory()->create(['organization_id' => $this->org->id]);
    $auditor->syncPermissions([PermissionEnum::AuditView]);

    $manager = Role::factory()->create(['organization_id' => $this->org->id]);
    $manager->syncPermissions([
        PermissionEnum::ReorderView, PermissionEnum::ReorderApprove,
        PermissionEnum::SuppliersView, PermissionEnum::SuppliersManage,
        PermissionEnum::ForecastsView, PermissionEnum::ForecastsRun,
    ]);

    $this->auditor = User::factory()->create(['organization_id' => $this->org->id, 'role_id' => $auditor->id]);
    $this->manager = User::factory()->create(['organization_id' => $this->org->id, 'role_id' => $manager->id]);
});

test('an entry records the organization, the user and the subject', function () {
    $this->actingAs($this->manager);

    $log = AuditLogger::record('forecast.requested', 'Test entry', $this->manager, ['k' => 'v']);

    expect($log->organization_id)->toBe($this->org->id)
        ->and($log->user_id)->toBe($this->manager->id)
        ->and($log->auditable_type)->toBe(User::class)
        ->and($log->properties)->toBe(['k' => 'v']);
});

test('an entry without any organization is refused', function () {
    AuditLogger::record('forecast.requested', 'Nobody is logged in');
})->throws(InvalidArgumentException::class);

test('entries cannot be changed or deleted', function () {
    $this->actingAs($this->manager);

    $log = AuditLogger::record('forecast.requested', 'Original', $this->manager);

    expect(fn () => $log->update(['description' => 'Edited']))->toThrow(LogicException::class)
        ->and(fn () => $log->delete())->toThrow(LogicException::class)
        ->and(AuditLog::withoutGlobalScopes()->find($log->id)->description)->toBe('Original');
});

test('deleting an organization removes its entries', function () {
    $this->actingAs($this->manager);
    AuditLogger::record('forecast.requested', 'Entry', $this->manager);

    $this->org->delete();

    expect(AuditLog::withoutGlobalScopes()->count())->toBe(0);
});

test('approving a recommendation is recorded together with the order it creates', function () {
    $rec = auditRecommendation($this->org);

    Livewire::actingAs($this->manager)->test(RecommendationsIndex::class)->call('approve', $rec->id);

    $approved = AuditLog::withoutGlobalScopes()->where('event', 'recommendation.approved')->first();

    expect($approved->user_id)->toBe($this->manager->id)
        ->and($approved->organization_id)->toBe($this->org->id)
        ->and($approved->description)->toContain('SKU-AUDIT')
        ->and($approved->auditable_id)->toBe($rec->id)
        ->and(AuditLog::withoutGlobalScopes()->where('event', 'purchase_order.created')->count())->toBe(1);
});

test('rejecting is recorded and a repeated decision is not', function () {
    $rec = auditRecommendation($this->org);

    $component = Livewire::actingAs($this->manager)->test(RecommendationsIndex::class);
    $component->call('reject', $rec->id);
    $component->call('reject', $rec->id);

    expect(AuditLog::withoutGlobalScopes()->where('event', 'recommendation.rejected')->count())->toBe(1);
});

test('every purchase order step is recorded', function () {
    $rec = auditRecommendation($this->org);
    $service = app(PurchaseOrderService::class);

    $this->actingAs($this->manager);

    $po = $service->createFromRecommendation($rec);
    $service->send($po);
    $service->receive($po);

    expect(AuditLog::withoutGlobalScopes()->orderBy('id')->pluck('event')->all())
        ->toBe(['purchase_order.created', 'purchase_order.sent', 'purchase_order.received']);
});

test('a refused purchase order step leaves no entry', function () {
    $rec = auditRecommendation($this->org);
    $service = app(PurchaseOrderService::class);

    $this->actingAs($this->manager);

    $po = $service->createFromRecommendation($rec);

    expect(fn () => $service->receive($po))->toThrow(PurchaseOrderException::class)
        ->and(AuditLog::withoutGlobalScopes()->where('event', 'purchase_order.received')->count())->toBe(0);
});

test('changing a lead time records the old and the new value', function () {
    $supplier = Supplier::factory()->create(['organization_id' => $this->org->id]);
    $product = Product::factory()->create(['organization_id' => $this->org->id]);

    $link = SupplierProduct::factory()->create([
        'organization_id' => $this->org->id, 'supplier_id' => $supplier->id,
        'product_id' => $product->id, 'lead_time_days' => 7,
    ]);

    Livewire::actingAs($this->manager)
        ->test(Products::class, ['supplier' => $supplier])
        ->call('startEdit', $link->id)
        ->set('leadTimeDays', '21')
        ->call('saveLink')
        ->assertHasNoErrors();

    $log = AuditLog::withoutGlobalScopes()->where('event', 'supplier_product.saved')->first();

    expect($log->properties['changes']['lead_time_days'])->toEqual([7, 21])
        ->and($log->user_id)->toBe($this->manager->id);
});

test('saving a link without changing anything records nothing', function () {
    $supplier = Supplier::factory()->create(['organization_id' => $this->org->id]);
    $product = Product::factory()->create(['organization_id' => $this->org->id]);

    $link = SupplierProduct::factory()->create([
        'organization_id' => $this->org->id, 'supplier_id' => $supplier->id, 'product_id' => $product->id,
    ]);

    Livewire::actingAs($this->manager)
        ->test(Products::class, ['supplier' => $supplier])
        ->call('startEdit', $link->id)
        ->call('saveLink')
        ->assertHasNoErrors();

    expect(AuditLog::withoutGlobalScopes()->count())->toBe(0);
});

test('removing a link is recorded', function () {
    $supplier = Supplier::factory()->create(['organization_id' => $this->org->id]);
    $product = Product::factory()->create(['organization_id' => $this->org->id]);

    $link = SupplierProduct::factory()->create([
        'organization_id' => $this->org->id, 'supplier_id' => $supplier->id, 'product_id' => $product->id,
    ]);

    Livewire::actingAs($this->manager)
        ->test(Products::class, ['supplier' => $supplier])
        ->call('removeLink', $link->id);

    expect(AuditLog::withoutGlobalScopes()->where('event', 'supplier_product.removed')->count())->toBe(1);
});

test('starting a forecast is recorded', function () {
    Queue::fake();

    Livewire::actingAs($this->manager)->test(ForecastsIndex::class)->call('runForecast');

    expect(AuditLog::withoutGlobalScopes()->where('event', 'forecast.requested')->count())->toBe(1);
});

test('the screen only shows entries from the user organization', function () {
    $this->actingAs($this->manager);
    AuditLogger::record('forecast.requested', 'Mine', $this->manager);

    AuditLogger::record('forecast.requested', 'Theirs', null, [], $this->other->id);

    Livewire::actingAs($this->auditor)
        ->test(AuditIndex::class)
        ->assertViewHas('logs', fn ($logs) => $logs->total() === 1)
        ->assertSee('Mine')
        ->assertDontSee('Theirs');
});

test('the area filter and the search narrow the list', function () {
    $this->actingAs($this->manager);
    AuditLogger::record('forecast.requested', 'Started forecast run #1', $this->manager);
    AuditLogger::record('import.started', 'Started import of sales.csv', $this->manager);

    Livewire::actingAs($this->auditor)
        ->test(AuditIndex::class)
        ->set('area', 'import')
        ->assertViewHas('logs', fn ($l) => $l->total() === 1)
        ->set('area', '')
        ->set('search', 'forecast')
        ->assertViewHas('logs', fn ($l) => $l->total() === 1)
        ->set('search', '')
        ->set('area', '%')
        ->assertViewHas('logs', fn ($l) => $l->total() === 2);
});

test('only users with audit view can open the screen', function () {
    $this->actingAs($this->manager)->get(route('audit.index'))->assertForbidden();
    $this->actingAs($this->auditor)->get(route('audit.index'))->assertOk();
});
