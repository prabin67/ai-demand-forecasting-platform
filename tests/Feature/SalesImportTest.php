<?php

use App\Enums\ImportStatus;
use App\Enums\ImportType;
use App\Enums\InventoryTransactionType;
use App\Models\ImportRun;
use App\Models\InventoryBalance;
use App\Models\InventoryTransaction;
use App\Models\Organization;
use App\Models\Product;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Import\SalesHistoryImporter;
use App\Services\Inventory\InventoryLedger;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

afterEach(function () {
    Storage::disk('local')->deleteDirectory('imports/test');
});

function makeCsv(string $contents): string
{
    $path = 'imports/test/'.Str::uuid().'.csv';

    Storage::disk('local')->put($path, $contents);

    return $path;
}

function makeRun(Organization $organization, User $user, string $path, string $dateFormat = 'iso'): ImportRun
{
    $run = new ImportRun([
        'type' => ImportType::SalesHistory,
        'status' => ImportStatus::Pending,
        'original_filename' => 'sales.csv',
        'stored_path' => $path,
        'file_size' => 100,
        'batch_reference' => (string) Str::uuid(),
    ]);

    $run->date_format = $dateFormat;
    $run->organization_id = $organization->id;
    $run->user_id = $user->id;
    $run->save();

    return $run;
}

beforeEach(function () {
    $this->organization = Organization::factory()->create();

    $this->user = User::factory()->create([
        'organization_id' => $this->organization->id,
    ]);

    $this->warehouse = Warehouse::factory()->default()->create([
        'organization_id' => $this->organization->id,
        'code' => 'WH-01',
    ]);

    $this->product = Product::factory()->create([
        'organization_id' => $this->organization->id,
        'sku' => 'SKU-0001',
    ]);

    $this->importer = new SalesHistoryImporter(new InventoryLedger);
});

test('a clean file imports every row', function () {
    $path = makeCsv(<<<'CSV'
    sku,date,quantity
    SKU-0001,2026-01-15,10
    SKU-0001,2026-01-16,5
    SKU-0001,2026-01-17,8
    CSV);

    $run = makeRun($this->organization, $this->user, $path);

    $this->importer->import($run);

    expect($run->fresh()->status)->toBe(ImportStatus::Completed)
        ->and($run->fresh()->imported_rows)->toBe(3)
        ->and($run->fresh()->failed_rows)->toBe(0)
        ->and(InventoryTransaction::count())->toBe(3);
});

test('sales are recorded as negative movements', function () {
    $path = makeCsv(<<<'CSV'
    sku,date,quantity
    SKU-0001,2026-01-15,10
    CSV);

    $this->importer->import(makeRun($this->organization, $this->user, $path));

    $transaction = InventoryTransaction::first();

    expect($transaction->quantity_change)->toBe('-10.000')
        ->and($transaction->type)->toBe(InventoryTransactionType::Sale);
});

test('balances are rebuilt after import', function () {
    $path = makeCsv(<<<'CSV'
    sku,date,quantity
    SKU-0001,2026-01-15,10
    SKU-0001,2026-01-16,15
    CSV);

    $this->importer->import(makeRun($this->organization, $this->user, $path));

    expect(InventoryBalance::first()->quantity_on_hand)->toBe('-25.000');
});

test('an unknown sku fails its row without stopping the import', function () {
    $path = makeCsv(<<<'CSV'
    sku,date,quantity
    SKU-0001,2026-01-15,10
    SKU-9999,2026-01-15,5
    SKU-0001,2026-01-16,8
    CSV);

    $run = makeRun($this->organization, $this->user, $path);

    $this->importer->import($run);

    $run->refresh();

    expect($run->status)->toBe(ImportStatus::CompletedWithErrors)
        ->and($run->imported_rows)->toBe(2)
        ->and($run->failed_rows)->toBe(1)
        ->and($run->errors)->toHaveCount(1)
        ->and($run->errors->first()->column)->toBe('sku')
        ->and($run->errors->first()->row_number)->toBe(3);
});

test('an unparseable date is reported', function () {
    $path = makeCsv(<<<'CSV'
    sku,date,quantity
    SKU-0001,not-a-date,10
    CSV);

    $run = makeRun($this->organization, $this->user, $path);

    $this->importer->import($run);

    expect($run->fresh()->failed_rows)->toBe(1)
        ->and($run->fresh()->errors->first()->column)->toBe('date');
});

test('a future date is rejected', function () {
    $future = now()->addYear()->format('Y-m-d');

    $path = makeCsv(<<<CSV
    sku,date,quantity
    SKU-0001,{$future},10
    CSV);

    $run = makeRun($this->organization, $this->user, $path);

    $this->importer->import($run);

    expect($run->fresh()->failed_rows)->toBe(1);
});

test('a non-numeric quantity is rejected', function () {
    $path = makeCsv(<<<'CSV'
    sku,date,quantity
    SKU-0001,2026-01-15,many
    CSV);

    $run = makeRun($this->organization, $this->user, $path);

    $this->importer->import($run);

    expect($run->fresh()->failed_rows)->toBe(1)
        ->and($run->fresh()->errors->first()->column)->toBe('quantity');
});

test('re-uploading the same file skips the duplicate rows', function () {
    $csv = <<<'CSV'
    sku,date,quantity,reference
    SKU-0001,2026-01-15,10,INV-001
    SKU-0001,2026-01-16,5,INV-002
    CSV;

    $this->importer->import(makeRun($this->organization, $this->user, makeCsv($csv)));

    $second = makeRun($this->organization, $this->user, makeCsv($csv));
    $this->importer->import($second);

    expect($second->fresh()->imported_rows)->toBe(0)
        ->and($second->fresh()->skipped_rows)->toBe(2)
        ->and(InventoryTransaction::count())->toBe(2);
});

test('headers are matched case-insensitively', function () {
    $path = makeCsv(<<<'CSV'
    SKU,Date,Quantity
    SKU-0001,2026-01-15,10
    CSV);

    $run = makeRun($this->organization, $this->user, $path);

    $this->importer->import($run);

    expect($run->fresh()->imported_rows)->toBe(1);
});

test('a warehouse code routes rows to that warehouse', function () {
    $second = Warehouse::factory()->create([
        'organization_id' => $this->organization->id,
        'code' => 'WH-02',
    ]);

    $path = makeCsv(<<<'CSV'
    sku,date,quantity,warehouse_code
    SKU-0001,2026-01-15,10,WH-02
    SKU-0001,2026-01-16,5,WH-01
    CSV);

    $this->importer->import(makeRun($this->organization, $this->user, $path));

    expect(InventoryTransaction::where('warehouse_id', $second->id)->count())->toBe(1)
        ->and(InventoryTransaction::where('warehouse_id', $this->warehouse->id)->count())->toBe(1);
});

test('rows fall back to the default warehouse', function () {
    $path = makeCsv(<<<'CSV'
    sku,date,quantity
    SKU-0001,2026-01-15,10
    CSV);

    $this->importer->import(makeRun($this->organization, $this->user, $path));

    expect(InventoryTransaction::first()->warehouse_id)->toBe($this->warehouse->id);
});

test('an import cannot reach another organization products', function () {
    $foreign = Organization::factory()->create();

    Product::factory()->create([
        'organization_id' => $foreign->id,
        'sku' => 'SKU-FOREIGN',
    ]);

    $path = makeCsv(<<<'CSV'
    sku,date,quantity
    SKU-FOREIGN,2026-01-15,10
    CSV);

    $run = makeRun($this->organization, $this->user, $path);

    $this->importer->import($run);

    expect($run->fresh()->failed_rows)->toBe(1)
        ->and(InventoryTransaction::count())->toBe(0);
});

test('every imported row carries the batch reference', function () {
    $path = makeCsv(<<<'CSV'
    sku,date,quantity
    SKU-0001,2026-01-15,10
    SKU-0001,2026-01-16,5
    CSV);

    $run = makeRun($this->organization, $this->user, $path);

    $this->importer->import($run);

    expect(InventoryTransaction::where('batch_reference', $run->batch_reference)->count())->toBe(2);
});

test('a negative quantity is a customer return, not a second sale', function () {
    $path = makeCsv(<<<'CSV'
    sku,date,quantity
    SKU-0001,2026-01-15,10
    SKU-0001,2026-01-16,-3
    CSV);

    $run = makeRun($this->organization, $this->user, $path);

    $this->importer->import($run);

    $return = InventoryTransaction::where('type', InventoryTransactionType::Return->value)->first();

    expect($run->fresh()->imported_rows)->toBe(2)
        ->and($return->quantity_change)->toBe('3.000')
        ->and(InventoryTransaction::where('type', InventoryTransactionType::Sale->value)->count())->toBe(1)
        ->and(InventoryBalance::first()->quantity_on_hand)->toBe('-7.000');
});

test('a returned row is recognised as a duplicate when the file is uploaded again', function () {
    $csv = <<<'CSV'
    sku,date,quantity,reference
    SKU-0001,2026-01-15,-3,RET-001
    CSV;

    $this->importer->import(makeRun($this->organization, $this->user, makeCsv($csv)));

    $second = makeRun($this->organization, $this->user, makeCsv($csv));
    $this->importer->import($second);

    expect($second->fresh()->skipped_rows)->toBe(1)
        ->and(InventoryTransaction::count())->toBe(1);
});
test('the chosen format decides which day 03/04/2026 is', function () {
    $csv = <<<'CSV'
    sku,date,quantity
    SKU-0001,03/04/2026,5
    CSV;

    $this->importer->import(makeRun($this->organization, $this->user, makeCsv($csv), 'dmy'));
    $this->importer->import(makeRun($this->organization, $this->user, makeCsv($csv), 'mdy'));

    $days = InventoryTransaction::orderBy('occurred_at')
        ->pluck('occurred_at')
        ->map(fn ($date) => $date->format('Y-m-d'))
        ->all();

    expect($days)->toBe(['2026-03-04', '2026-04-03']);
});

test('a date that does not match the chosen format is reported, not guessed', function () {
    $path = makeCsv(<<<'CSV'
    sku,date,quantity
    SKU-0001,31/01/2026,5
    CSV);

    $run = makeRun($this->organization, $this->user, $path, 'mdy');

    $this->importer->import($run);

    expect($run->fresh()->failed_rows)->toBe(1)
        ->and($run->fresh()->errors->first()->column)->toBe('date')
        ->and(InventoryTransaction::count())->toBe(0);
});

test('a date that does not exist is reported', function () {
    $path = makeCsv(<<<'CSV'
    sku,date,quantity
    SKU-0001,2026-02-30,5
    CSV);

    $run = makeRun($this->organization, $this->user, $path);

    $this->importer->import($run);

    expect($run->fresh()->failed_rows)->toBe(1)
        ->and($run->fresh()->errors->first()->message)->toContain('not a real date');
});

test('dates without leading zeros are accepted', function () {
    $path = makeCsv(<<<'CSV'
    sku,date,quantity
    SKU-0001,5/1/2026,5
    CSV);

    $run = makeRun($this->organization, $this->user, $path, 'dmy');

    $this->importer->import($run);

    expect($run->fresh()->imported_rows)->toBe(1)
        ->and(InventoryTransaction::first()->occurred_at->format('Y-m-d'))->toBe('2026-01-05');
});

test('the same reference twice in one file is imported once', function () {
    $path = makeCsv(<<<'CSV'
    sku,date,quantity,reference
    SKU-0001,2026-01-15,10,INV-001
    SKU-0001,2026-01-15,10,INV-001
    CSV);

    $run = makeRun($this->organization, $this->user, $path);

    $this->importer->import($run);

    expect($run->fresh()->imported_rows)->toBe(1)
        ->and($run->fresh()->skipped_rows)->toBe(1)
        ->and(InventoryTransaction::count())->toBe(1);
});

test('the same reference on another day or for another product is not a duplicate', function () {
    Product::factory()->create(['organization_id' => $this->organization->id, 'sku' => 'SKU-0002']);

    $path = makeCsv(<<<'CSV'
    sku,date,quantity,reference
    SKU-0001,2026-01-15,10,INV-001
    SKU-0001,2026-01-16,10,INV-001
    SKU-0002,2026-01-15,10,INV-001
    CSV);

    $run = makeRun($this->organization, $this->user, $path);

    $this->importer->import($run);

    expect($run->fresh()->imported_rows)->toBe(3)
        ->and($run->fresh()->skipped_rows)->toBe(0);
});

test('identical rows without a reference are both real sales within one file', function () {
    $path = makeCsv(<<<'CSV'
    sku,date,quantity
    SKU-0001,2026-01-15,5
    SKU-0001,2026-01-15,5
    CSV);

    $run = makeRun($this->organization, $this->user, $path);

    $this->importer->import($run);

    expect($run->fresh()->imported_rows)->toBe(2)
        ->and(InventoryTransaction::count())->toBe(2);
});
