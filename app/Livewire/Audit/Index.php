<?php

namespace App\Livewire\Audit;

use App\Models\AuditLog;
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

    public const AREAS = [
        'recommendation' => 'Recommendations',
        'purchase_order' => 'Purchase orders',
        'supplier_product' => 'Supplier terms',
        'forecast' => 'Forecasts',
        'import' => 'Imports',
        'stock' => 'Stock counts',
        'access' => 'Users and roles',
        'product' => 'Product settings',
    ];

    #[Url(as: 'q', except: '')]
    public string $search = '';

    #[Url(except: '')]
    public string $area = '';

    public function mount(): void
    {
        $this->authorize('audit.view');
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedArea(): void
    {
        $this->resetPage();
    }

    public function render(): View
    {
        $logs = AuditLog::query()
            ->with('user')
            ->when($this->search !== '', fn ($q) => $q->where('description', 'ilike', '%'.$this->search.'%'))
            // Only known areas are accepted, so the filter cannot be used to inject a pattern.
            ->when(isset(self::AREAS[$this->area]), fn ($q) => $q->where('event', 'like', $this->area.'.%'))
            ->orderByDesc('id')
            ->paginate(25);

        return view('livewire.audit.index', ['logs' => $logs, 'areas' => self::AREAS]);
    }
}
