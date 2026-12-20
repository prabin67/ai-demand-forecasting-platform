<?php

namespace App\Livewire\Imports;

use App\Enums\ImportDateFormat;
use App\Enums\ImportStatus;
use App\Enums\ImportType;
use App\Jobs\ProcessImportRun;
use App\Models\ImportRun;
use App\Models\Product;
use App\Models\Warehouse;
use App\Services\Audit\AuditLogger;
use App\Services\Import\CsvReader;
use Illuminate\Contracts\View\View;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Livewire\WithFileUploads;

#[Layout('layouts.app')]
class Create extends Component
{
    use AuthorizesRequests, WithFileUploads;

    public $file;

    public string $type = ImportType::SalesHistory->value;

    public string $dateFormat = ImportDateFormat::Iso->value;

    /** @var array<string>|null */
    public ?array $detectedHeaders = null;

    /** @var array<string> */
    public array $missingColumns = [];

    public function mount(): void
    {
        $this->authorize('data.import');
    }

    public function updatedFile(): void
    {
        $this->reset(['detectedHeaders', 'missingColumns']);

        $this->validate([
            'file' => ['required', 'file', 'mimes:csv,txt', 'max:51200'],
        ]);

        try {
            $reader = new CsvReader($this->file->getRealPath());
            $this->detectedHeaders = $reader->headers();
        } catch (\Throwable) {
            $this->addError('file', 'That file could not be read as CSV.');

            return;
        }

        $this->missingColumns = array_values(array_diff(
            (ImportType::tryFrom($this->type) ?? ImportType::SalesHistory)->requiredColumns(),
            $this->detectedHeaders,
        ));
    }

    public function save(): void
    {
        $this->authorize('data.import');

        $this->validate([
            'file' => ['required', 'file', 'mimes:csv,txt', 'max:51200'],
            'type' => ['required', Rule::enum(ImportType::class)->only([ImportType::SalesHistory])],
            'dateFormat' => ['required', Rule::enum(ImportDateFormat::class)],
        ]);

        if ($this->detectedHeaders === null || $this->missingColumns !== []) {
            $this->addError('file', 'The file is missing required columns.');

            return;
        }

        $path = $this->file->store('imports/'.auth()->user()->organization_id, 'local');

        $run = new ImportRun([
            'type' => $this->type,
            'status' => ImportStatus::Pending,
            'original_filename' => $this->file->getClientOriginalName(),
            'stored_path' => $path,
            'file_size' => $this->file->getSize(),
            'batch_reference' => (string) Str::uuid(),
        ]);
        $run->date_format = $this->dateFormat;
        $run->user_id = auth()->id();
        $run->save();
        AuditLogger::record(
            'import.started',
            "Started import of {$run->original_filename}",
            $run,
            ['type' => $this->type, 'date_format' => $this->dateFormat, 'file_size' => $run->file_size],
        );

        ProcessImportRun::dispatch($run->id);

        session()->flash('status', 'Import started. This page will update as it progresses.');

        $this->redirectRoute('imports.index', navigate: true);
    }

    public function render(): View
    {
        return view('livewire.imports.create', [
            'productCount' => Product::count(),
            'warehouseCount' => Warehouse::count(),
            'dateFormats' => ImportDateFormat::cases(),
            'importType' => ImportType::tryFrom($this->type) ?? ImportType::SalesHistory,
            'typeOptions' => collect(ImportType::cases())
                ->filter(fn (ImportType $type) => $type === ImportType::SalesHistory)
                ->map(fn (ImportType $type) => [
                    'value' => $type->value,
                    'label' => $type->label(),
                ])
                ->values()
                ->all(),
        ]);
    }
}
