<?php

namespace App\Livewire\Imports;

use App\Models\ImportRun;
use Illuminate\Contracts\View\View;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Livewire\WithPagination;

#[Layout('layouts.app')]
class Index extends Component
{
    use AuthorizesRequests, WithPagination;

    public function mount(): void
    {
        $this->authorize('data.import');
    }

    public function render(): View
    {
        $runs = ImportRun::query()
            ->with('user')
            ->latest()
            ->paginate(20);

        $anyRunning = ImportRun::query()
            ->whereIn('status', ['pending', 'validating', 'processing'])
            ->exists();

        return view('livewire.imports.index', [
            'runs' => $runs,
            'anyRunning' => $anyRunning,
        ]);
    }
}
