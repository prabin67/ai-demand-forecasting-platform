<?php

namespace App\Livewire\Warehouses;

use App\Models\Warehouse;
use Illuminate\Contracts\View\View;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Livewire\Attributes\Layout;
use Livewire\Component;

#[Layout('layouts.app')]
class Index extends Component
{
    use AuthorizesRequests;

    public function mount(): void
    {
        $this->authorize('warehouses.manage');
    }

    public function render(): View
    {
        return view('livewire.warehouses.index', [
            'warehouses' => Warehouse::query()
                ->withCount('inventoryBalances')
                ->orderByDesc('is_default')
                ->orderBy('name')
                ->get(),
        ]);
    }
}
