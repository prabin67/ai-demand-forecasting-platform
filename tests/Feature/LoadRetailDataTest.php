<?php

use App\Models\InventoryTransaction;
use App\Models\Organization;
use App\Models\Product;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    $this->seed(PermissionSeeder::class);
    Storage::fake('local');

    $this->dir = sys_get_temp_dir().'/retail-load-'.uniqid();
    mkdir($this->dir);

    $this->products = "{$this->dir}/products.csv";
    $this->sales = "{$this->dir}/sales.csv";

    file_put_contents($this->products, "sku,name,unit_cost\n85123A,Heart Holder,2.95\n22423,Cake Stand,12.75\n");
    file_put_contents($this->sales, "sku,date,quantity,reference\n85123A,2024-01-08,10,OR-20240108-85123A\n22423,2024-01-08,4,OR-20240108-22423\n85123A,2024-01-09,-2,OR-20240109-85123A\n");
});

afterEach(function () {
    array_map('unlink', glob("{$this->dir}/*") ?: []);
    rmdir($this->dir);
});

function retailOrganization(): Organization
{
    return Organization::where('slug', 'uci-retail')->firstOrFail();
}

test('real sales history is loaded into an organization of its own, with its own owner', function () {
    $this->artisan('retail:load', ['products' => $this->products, 'sales' => $this->sales])->assertSuccessful();

    $organization = retailOrganization();
    $holder = Product::withoutGlobalScopes()->where('organization_id', $organization->id)->where('sku', '85123A')->firstOrFail();
    $moved = InventoryTransaction::withoutGlobalScopes()->where('organization_id', $organization->id);

    expect(Product::withoutGlobalScopes()->where('organization_id', $organization->id)->count())->toBe(2)
        ->and((clone $moved)->count())->toBe(3)
        // A sale of 10 takes stock out; a quantity of -2 is a customer return and brings 2 back.
        ->and((float) (clone $moved)->where('product_id', $holder->id)->sum('quantity_change'))->toBe(-8.0)
        ->and(User::where('email', 'retail@example.test')->firstOrFail()->organization_id)->toBe($organization->id);
});

test('loading the same files again adds nothing', function () {
    $this->artisan('retail:load', ['products' => $this->products, 'sales' => $this->sales])->assertSuccessful();
    $this->artisan('retail:load', ['products' => $this->products, 'sales' => $this->sales])->assertSuccessful();

    $organization = retailOrganization();

    expect(Product::withoutGlobalScopes()->where('organization_id', $organization->id)->count())->toBe(2)
        ->and(InventoryTransaction::withoutGlobalScopes()->where('organization_id', $organization->id)->count())->toBe(3)
        ->and(User::where('email', 'retail@example.test')->count())->toBe(1);
});

test('another organization is left alone', function () {
    $other = Organization::factory()->create();
    Product::factory()->create(['organization_id' => $other->id]);

    $this->artisan('retail:load', ['products' => $this->products, 'sales' => $this->sales])->assertSuccessful();

    expect(Product::withoutGlobalScopes()->where('organization_id', $other->id)->count())->toBe(1)
        ->and(InventoryTransaction::withoutGlobalScopes()->where('organization_id', $other->id)->count())->toBe(0);
});

test('a products file without the needed columns is refused before anything is created', function () {
    file_put_contents($this->products, "sku,name\n85123A,Heart Holder\n");

    $this->artisan('retail:load', ['products' => $this->products, 'sales' => $this->sales])->assertFailed();

    expect(Organization::where('slug', 'uci-retail')->exists())->toBeFalse();
});

test('a missing file is refused', function () {
    $this->artisan('retail:load', ['products' => "{$this->dir}/nope.csv", 'sales' => $this->sales])->assertFailed();

    expect(Organization::where('slug', 'uci-retail')->exists())->toBeFalse();
});
