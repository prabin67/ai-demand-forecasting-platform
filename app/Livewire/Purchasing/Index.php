<?php

namespace App\Livewire\Purchasing;

use App\Models\PurchaseOrder;
use Illuminate\Contracts\View\View;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

#[Layout('layouts.app')]
class Index extends Component
{
    use AuthorizesRequests, WithPagination;

    #[Url(as: 'q', except: '')]
    public string $search = '';

    #[Url(except: 'all')]
    public string $status = 'all';

    public function mount(): void
    {
        $this->authorize('purchasing.view');
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedStatus(): void
    {
        $this->resetPage();
    }

    public function render(): View
    {
        $orders = PurchaseOrder::query()
            ->with(['supplier', 'items'])
            ->when($this->search !== '', function ($query) {
                $term = '%'.$this->search.'%';

                $query->where(function ($q) use ($term) {
                    $q->where('po_number', 'ilike', $term)
                        ->orWhereHas('supplier', fn ($s) => $s->withTrashed()->where('name', 'ilike', $term));
                });
            })
            ->when($this->status !== 'all', fn ($q) => $q->where('status', $this->status))
            ->latest('id')
            ->paginate(20);

        return view('livewire.purchasing.index', ['orders' => $orders]);
    }
}
