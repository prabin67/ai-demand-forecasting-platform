
<?php

use App\Enums\InventoryTransactionType;
use App\Models\InventoryBalance;
use App\Models\InventoryTransaction;
use App\Models\Organization;
use App\Models\Product;
use App\Models\Warehouse;
use App\Services\Inventory\InventoryLedger;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->organization = Organization::factory()->create();

    $this->product = Product::factory()->create([
        'organization_id' => $this->organization->id,
    ]);

    $this->warehouse = Warehouse::factory()->create([
        'organization_id' => $this->organization->id,
    ]);

    $this->ledger = new InventoryLedger;
});

test('recording a receipt creates a balance', function () {
    $this->ledger->record(
        $this->product,
        $this->warehouse,
        InventoryTransactionType::Receipt,
        100,
    );

    $balance = InventoryBalance::first();

    expect($balance->quantity_on_hand)->toBe('100.000')
        ->and($balance->product_id)->toBe($this->product->id)
        ->and($balance->recalculated_at)->not->toBeNull();
});

test('movements accumulate into the balance', function () {
    $this->ledger->record($this->product, $this->warehouse, InventoryTransactionType::Receipt, 100);
    $this->ledger->record($this->product, $this->warehouse, InventoryTransactionType::Sale, -40);
    $this->ledger->record($this->product, $this->warehouse, InventoryTransactionType::Receipt, 25);

    expect(InventoryBalance::first()->quantity_on_hand)->toBe('85.000')
        ->and(InventoryTransaction::count())->toBe(3);
});

test('fractional movements are exact', function () {
    $this->ledger->record($this->product, $this->warehouse, InventoryTransactionType::Receipt, 10.125);
    $this->ledger->record($this->product, $this->warehouse, InventoryTransactionType::Sale, -0.025);

    expect(InventoryBalance::first()->quantity_on_hand)->toBe('10.100');
});

test('stock can go negative so the data stays honest', function () {
    $this->ledger->record($this->product, $this->warehouse, InventoryTransactionType::Sale, -15);

    expect(InventoryBalance::first()->quantity_on_hand)->toBe('-15.000');
});

test('a corrupted cache is repaired by replaying the ledger', function () {
    $this->ledger->record($this->product, $this->warehouse, InventoryTransactionType::Receipt, 100);
    $this->ledger->record($this->product, $this->warehouse, InventoryTransactionType::Sale, -30);

    // Simulate drift: something wrote a wrong number directly.
    InventoryBalance::first()->update(['quantity_on_hand' => 999]);

    $this->ledger->recalculate(
        $this->product->id,
        $this->warehouse->id,
        $this->organization->id,
    );

    expect(InventoryBalance::first()->quantity_on_hand)->toBe('70.000');
});

test('the cache always agrees with the ledger', function () {
    $this->ledger->record($this->product, $this->warehouse, InventoryTransactionType::Receipt, 250);
    $this->ledger->record($this->product, $this->warehouse, InventoryTransactionType::Sale, -17.5);
    $this->ledger->record($this->product, $this->warehouse, InventoryTransactionType::Damage, -2.5);

    $cached = InventoryBalance::first()->quantity_on_hand;
    $fromLedger = $this->ledger->quantityFromLedger($this->product->id, $this->warehouse->id);

    expect($cached)->toBe($fromLedger);
});

test('warehouses hold separate balances', function () {
    $second = Warehouse::factory()->create([
        'organization_id' => $this->organization->id,
    ]);

    $this->ledger->record($this->product, $this->warehouse, InventoryTransactionType::Receipt, 100);
    $this->ledger->record($this->product, $second, InventoryTransactionType::Receipt, 40);

    expect(InventoryBalance::count())->toBe(2)
        ->and($this->product->inventoryBalances()->sum('quantity_on_hand'))->toEqual(140);
});

test('a movement cannot cross organizations', function () {
    $foreign = Warehouse::factory()->create([
        'organization_id' => Organization::factory()->create()->id,
    ]);

    $this->ledger->record($this->product, $foreign, InventoryTransactionType::Receipt, 10);
})->throws(InvalidArgumentException::class);

test('only sales and returns count as demand', function () {
    $types = [
        InventoryTransactionType::Sale,
        InventoryTransactionType::Return,
        InventoryTransactionType::Receipt,
        InventoryTransactionType::TransferIn,
        InventoryTransactionType::Adjustment,
    ];

    foreach ($types as $type) {
        $this->ledger->record($this->product, $this->warehouse, $type, 5);
    }

    expect(InventoryTransaction::demandOnly()->count())->toBe(2)
        ->and(InventoryTransactionType::Sale->isDemand())->toBeTrue()
        ->and(InventoryTransactionType::TransferIn->isDemand())->toBeFalse();
});

test('a failed movement leaves nothing behind', function () {
    $foreign = Warehouse::factory()->create([
        'organization_id' => Organization::factory()->create()->id,
    ]);

    try {
        $this->ledger->record($this->product, $foreign, InventoryTransactionType::Receipt, 10);
    } catch (InvalidArgumentException) {
        // expected
    }

    expect(InventoryTransaction::count())->toBe(0)
        ->and(InventoryBalance::count())->toBe(0);
});
test('every movement takes a lock on its product and warehouse', function () {
    $organization = Organization::factory()->create();
    $product = Product::factory()->create(['organization_id' => $organization->id]);
    $warehouse = Warehouse::factory()->default()->create(['organization_id' => $organization->id]);

    $statements = [];
    DB::listen(function ($query) use (&$statements) {
        $statements[] = $query->sql;
    });

    (new InventoryLedger)->record($product, $warehouse, InventoryTransactionType::Receipt, 5);

    expect(collect($statements)->filter(fn ($sql) => str_contains($sql, 'pg_advisory_xact_lock')))->not->toBeEmpty();
});
