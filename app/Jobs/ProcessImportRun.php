<?php

namespace App\Jobs;

use App\Enums\ImportStatus;
use App\Enums\ImportType;
use App\Models\ImportRun;
use App\Services\Import\SalesHistoryImporter;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class ProcessImportRun implements ShouldQueue
{
    use Queueable;

    public int $timeout = 1800;

    public int $tries = 1;

    public function __construct(public readonly int $importRunId)
    {
    }

    public function handle(SalesHistoryImporter $salesImporter): void
    {
        $run = ImportRun::withoutGlobalScopes()->findOrFail($this->importRunId);

        match ($run->type) {
            ImportType::SalesHistory => $salesImporter->import($run),
            default => throw new \RuntimeException("No importer for type {$run->type->value}."),
        };
    }

    public function failed(Throwable $e): void
    {
        ImportRun::withoutGlobalScopes()
            ->where('id', $this->importRunId)
            ->update([
                'status' => ImportStatus::Failed->value,
                'error_message' => $e->getMessage(),
                'completed_at' => now(),
            ]);
    }
}