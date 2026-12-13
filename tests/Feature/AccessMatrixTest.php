<?php

use App\Enums\ForecastRunStatus;
use App\Enums\ImportStatus;
use App\Enums\ImportType;
use App\Enums\Permission as P;
use App\Enums\PurchaseOrderStatus;
use App\Enums\RecommendationStatus;
use App\Enums\StockRisk;
use App\Models\Category;
use App\Models\ForecastRun;
use App\Models\ImportRun;
use App\Models\Organization;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\ReorderRecommendation;
use App\Models\Role;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use Database\Seeders\PermissionSeeder;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

/**
 * Route name => the one permission that opens it.
 * The dashboard and the starter kit's settings pages only need a login.
 */
function accessMatrix(): array
{
    return [
        'products.index' => P::ProductsView,
        'products.create' => P::ProductsManage,
        'products.edit' => P::ProductsManage,
        'categories.index' => P::CategoriesManage,
        'categories.create' => P::CategoriesManage,
        'categories.edit' => P::CategoriesManage,
        'imports.index' => P::DataImport,
        'imports.create' => P::DataImport,
        'imports.show' => P::DataImport,
        'forecasts.index' => P::ForecastsView,
        'forecasts.product' => P::ForecastsView,
        'recommendations.index' => P::ReorderView,
        'recommendations.what-if' => P::ReorderView,
        'purchase-orders.index' => P::PurchaseOrdersView,
        'purchase-orders.show' => P::PurchaseOrdersView,
        'suppliers.index' => P::SuppliersView,
        'suppliers.create' => P::SuppliersManage,
        'suppliers.edit' => P::SuppliersManage,
        'suppliers.products' => P::SuppliersView,
        'warehouses.index' => P::WarehousesManage,
        'warehouses.create' => P::WarehousesManage,
        'warehouses.edit' => P::WarehousesManage,
        'audit.index' => P::AuditView,
        'stock.index' => P::InventoryView,
        'users.index' => P::UsersManage,
        'roles.index' => P::RolesManage,
    ];
}

/** One of every record a URL can point at, all in the given organization. */
function accessFixtures(Organization $org): array
{
    $warehouse = Warehouse::factory()->default()->create(['organization_id' => $org->id]);
    $product = Product::factory()->create(['organization_id' => $org->id]);
    $category = Category::factory()->create(['organization_id' => $org->id]);
    $supplier = Supplier::factory()->create(['organization_id' => $org->id]);

    $import = new ImportRun([
        'type' => ImportType::SalesHistory,
        'status' => ImportStatus::Completed,
        'original_filename' => 'sales.csv',
        'stored_path' => 'imports/x.csv',
        'file_size' => 100,
        'batch_reference' => (string) Str::uuid(),
    ]);
    $import->organization_id = $org->id;
    $import->save();

    $forecastRun = new ForecastRun([
        'status' => ForecastRunStatus::Completed,
        'granularity' => 'weekly',
        'horizon_periods' => 12,
        'holdout_periods' => 8,
        'metrics' => ['overall_wape' => 0.1],
        'completed_at' => now(),
    ]);
    $forecastRun->organization_id = $org->id;
    $forecastRun->save();

    $recommendation = ReorderRecommendation::create([
        'organization_id' => $org->id, 'forecast_run_id' => $forecastRun->id, 'product_id' => $product->id,
        'status' => RecommendationStatus::Pending, 'risk_level' => StockRisk::Critical, 'lead_time_assumed' => false,
        'on_hand' => 10, 'reserved' => 0, 'on_order' => 0, 'inventory_position' => 10,
        'weekly_demand' => 10, 'demand_std' => 2, 'lead_time_days' => 14, 'lead_time_std_days' => 2,
        'service_level' => 0.95, 'lead_time_demand' => 20, 'safety_stock' => 5, 'reorder_point' => 25,
        'order_up_to_level' => 65, 'stockout_risk' => 0.9, 'days_of_cover' => 7, 'recommended_quantity' => 55,
    ]);

    $order = PurchaseOrder::create([
        'organization_id' => $org->id, 'supplier_id' => $supplier->id, 'status' => PurchaseOrderStatus::Draft,
        'lead_time_days' => 10, 'po_number' => 'PO-000001',
    ]);

    return [
        'product' => $product->id, 'category' => $category->id, 'supplier' => $supplier->id,
        'warehouse' => $warehouse->id, 'importRun' => $import->id,
        'recommendation' => $recommendation->id, 'purchaseOrder' => $order->id,
    ];
}

function accessUrl(string $name, array $ids): string
{
    $params = [];

    foreach (Route::getRoutes()->getByName($name)->parameterNames() as $parameter) {
        $params[$parameter] = $ids[$parameter];
    }

    return route($name, $params);
}

function accessUser(Organization $org, array $permissions): User
{
    $role = Role::factory()->create(['organization_id' => $org->id]);
    $role->syncPermissions($permissions);

    return User::factory()->create(['organization_id' => $org->id, 'role_id' => $role->id]);
}

beforeEach(function () {
    config(['forecasting.python.enabled' => false]);

    $this->seed(PermissionSeeder::class);

    $this->org = Organization::factory()->create();
    $this->ids = accessFixtures($this->org);
});

test('every page is guarded by its own permission', function (string $name) {
    $required = accessMatrix()[$name];
    $url = accessUrl($name, $this->ids);

    $this->get($url)->assertRedirect(route('login'));

    $noRole = User::factory()->create(['organization_id' => $this->org->id, 'role_id' => null]);
    $this->actingAs($noRole)->get($url)->assertForbidden();

    $everythingElse = array_values(array_filter(P::cases(), fn (P $p) => $p !== $required));
    $this->actingAs(accessUser($this->org, $everythingElse))->get($url)->assertForbidden();

    $this->actingAs(accessUser($this->org, [$required]))->get($url)->assertOk();
})->with(array_keys(accessMatrix()));

test('no page opens another organizations records', function (string $name) {
    $url = accessUrl($name, $this->ids);
    $hasId = Route::getRoutes()->getByName($name)->parameterNames() !== [];

    $intruder = accessUser(Organization::factory()->create(), [accessMatrix()[$name]]);

    $response = $this->actingAs($intruder)->get($url);

    $hasId ? $response->assertNotFound() : $response->assertOk();
})->with(array_keys(accessMatrix()));

test('every livewire page is listed in the matrix and requires a login', function () {
    $pages = collect(Route::getRoutes()->getRoutes())
        ->filter(fn ($route) => str_starts_with($route->getActionName(), 'App\\Livewire\\'))
        ->reject(fn ($route) => str_starts_with($route->getActionName(), 'App\\Livewire\\Dashboard'));

    // If this fails, the route action names are not what this test assumes.
    expect($pages->count())->toBeGreaterThan(15);

    $names = $pages->map(fn ($route) => $route->getName());

    expect($names->filter(fn ($n) => $n === null || ! array_key_exists($n, accessMatrix()))->all())->toBe([])
        ->and(array_diff(array_keys(accessMatrix()), $names->all()))->toBeEmpty();

    $unprotected = $pages
        ->reject(fn ($route) => in_array('auth', $route->gatherMiddleware(), true))
        ->map(fn ($route) => $route->getName())
        ->all();

    expect($unprotected)->toBe([]);
});
