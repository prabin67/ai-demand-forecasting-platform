<?php

use App\Enums\ImportStatus;
use App\Enums\ImportType;
use App\Enums\Permission as PermissionEnum;
use App\Jobs\ProcessImportRun;
use App\Livewire\Imports\Create;
use App\Models\ImportError;
use App\Models\ImportRun;
use App\Models\Organization;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;

function importRunFor(Organization $organization): ImportRun
{
    $run = new ImportRun([
        'type' => ImportType::SalesHistory,
        'status' => ImportStatus::CompletedWithErrors,
        'original_filename' => 'sales.csv',
        'stored_path' => 'imports/x.csv',
        'file_size' => 100,
        'batch_reference' => (string) Str::uuid(),
        'total_rows' => 3,
        'imported_rows' => 2,
        'failed_rows' => 1,
    ]);

    $run->organization_id = $organization->id;
    $run->save();

    return $run;
}

beforeEach(function () {
    $this->seed(PermissionSeeder::class);

    $this->organization = Organization::factory()->create();

    $role = Role::factory()->create(['organization_id' => $this->organization->id]);
    $role->syncPermissions([PermissionEnum::DataImport]);

    $this->user = User::factory()->create([
        'organization_id' => $this->organization->id,
        'role_id' => $role->id,
    ]);
});

test('the detail page shows row errors', function () {
    $run = importRunFor($this->organization);

    $error = new ImportError([
        'row_number' => 3,
        'column' => 'sku',
        'message' => 'No product found with SKU "SKU-9999".',
        'row_data' => ['sku' => 'SKU-9999'],
    ]);
    $error->import_run_id = $run->id;
    $error->save();

    $this->actingAs($this->user)
        ->get(route('imports.show', $run))
        ->assertOk()
        ->assertSee('SKU-9999');
});

test('an import from another organization returns 404', function () {
    $foreign = importRunFor(Organization::factory()->create());

    $this->actingAs($this->user)
        ->get(route('imports.show', $foreign))
        ->assertNotFound();
});

test('a user without the import permission is forbidden', function () {
    $run = importRunFor($this->organization);

    $stranger = User::factory()->create([
        'organization_id' => $this->organization->id,
        'role_id' => null,
    ]);

    $this->actingAs($stranger)
        ->get(route('imports.show', $run))
        ->assertForbidden();
});
function importerUser(): User
{
    test()->seed(PermissionSeeder::class);

    $org = Organization::factory()->create();
    $role = Role::factory()->create(['organization_id' => $org->id]);
    $role->syncPermissions([PermissionEnum::DataImport]);

    return User::factory()->create(['organization_id' => $org->id, 'role_id' => $role->id]);
}

function salesFile(): UploadedFile
{
    return UploadedFile::fake()->createWithContent('sales.csv', "sku,date,quantity\nSKU-1,15/01/2026,1\n");
}

test('a tampered import type is refused', function () {
    Livewire::actingAs(importerUser())
        ->test(Create::class)
        ->set('file', salesFile())
        ->set('type', 'something_else')
        ->call('save')
        ->assertHasErrors(['type']);

    expect(ImportRun::withoutGlobalScopes()->count())->toBe(0);
});

test('a valid upload is queued with the chosen date format', function () {
    Queue::fake();
    Storage::fake('local');

    Livewire::actingAs(importerUser())
        ->test(Create::class)
        ->set('file', salesFile())
        ->set('dateFormat', 'dmy')
        ->call('save')
        ->assertHasNoErrors()
        ->assertRedirect(route('imports.index'));

    expect(ImportRun::withoutGlobalScopes()->first()->date_format)->toBe('dmy');

    Queue::assertPushed(ProcessImportRun::class);
});

test('an unknown date format is refused', function () {
    Queue::fake();

    Livewire::actingAs(importerUser())
        ->test(Create::class)
        ->set('file', salesFile())
        ->set('dateFormat', 'guess')
        ->call('save')
        ->assertHasErrors(['dateFormat']);

    Queue::assertNothingPushed();
});
