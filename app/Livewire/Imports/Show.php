<?php

namespace App\Livewire\Imports;

use App\Models\ImportRun;
use Illuminate\Contracts\View\View;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Livewire\WithPagination;

#[Layout('layouts.app')]
class Show extends Component
{
    use AuthorizesRequests, WithPagination;

    public ImportRun $importRun;

    public function mount(ImportRun $importRun): void
    {
        $this->authorize('data.import');

        $this->importRun = $importRun;
    }

    public function render(): View
    {
        $this->importRun->refresh();

        return view('livewire.imports.show', [
            'run' => $this->importRun,
            'errors' => $this->importRun->errors()
                ->orderBy('row_number')
                ->paginate(50),
        ]);
    }
}
