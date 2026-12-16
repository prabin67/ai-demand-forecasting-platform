<?php

namespace App\Livewire\Recommendations;

use App\Enums\ForecastRunStatus;
use App\Enums\RecommendationStatus;
use App\Enums\StockRisk;
use App\Models\ForecastRun;
use App\Models\ReorderRecommendation;
use App\Services\Audit\AuditLogger;
use App\Services\Explanations\ExplanationService;
use App\Services\Purchasing\PurchaseOrderService;
use Illuminate\Contracts\View\View;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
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

    #[Url(except: '')]
    public string $risk = '';

    #[Url(except: 'all')]
    public string $status = 'all';

    public ?string $notice = null;

    public function mount(): void
    {
        $this->authorize('reorder.view');
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedStatus(): void
    {
        $this->resetPage();
    }

    /**
     * Clicking the active summary card again clears the filter.
     */
    public function setRisk(string $risk): void
    {
        $this->risk = ($this->risk === $risk || StockRisk::tryFrom($risk) === null) ? '' : $risk;
        $this->resetPage();
    }

    public function clearFilters(): void
    {
        $this->reset(['search', 'risk', 'status']);
        $this->resetPage();
    }

    public function approve(int $id): void
    {
        $this->decide($id, RecommendationStatus::Approved);
    }

    public function reject(int $id): void
    {
        $this->decide($id, RecommendationStatus::Rejected);
    }

    public function explain(int $id, ExplanationService $explanations): void
    {
        $this->authorize('reorder.explain');

        $this->notice = null;

        // Each call may reach an external service, so it is rate limited.
        $limit = 'explain:'.auth()->id();

        if (RateLimiter::tooManyAttempts($limit, 10)) {
            $this->notice = 'Too many explanation requests. Try again in a minute.';

            return;
        }

        RateLimiter::hit($limit, 60);

        // Scoped lookup: another organization's id throws and returns 404.
        $explanations->explain(ReorderRecommendation::findOrFail($id));

        $this->notice = 'Explanation ready. Open "Show working" to read it.';
    }

    private function decide(int $id, RecommendationStatus $decision): void
    {
        $this->authorize('reorder.approve');

        $this->notice = null;

        // Scoped lookup: another organization's id throws and returns 404.
        $recommendation = ReorderRecommendation::findOrFail($id);

        $order = null;

        $changed = DB::transaction(function () use ($recommendation, $decision, &$order) {
            // Only a pending row can be decided, checked atomically in the UPDATE.
            $changed = ReorderRecommendation::query()
                ->whereKey($recommendation->id)
                ->where('status', RecommendationStatus::Pending->value)
                ->update([
                    'status' => $decision->value,
                    'decided_by' => auth()->id(),
                    'decided_at' => now(),
                ]);

            if ($changed === 1) {
                AuditLogger::record(
                    'recommendation.'.$decision->value,
                    ucfirst($decision->value).' a reorder of '.number_format($recommendation->recommended_quantity, 0)
                        .' units of '.($recommendation->product?->sku ?? 'a product'),
                    $recommendation,
                    [
                        'product_id' => $recommendation->product_id,
                        'recommended_quantity' => $recommendation->recommended_quantity,
                        'risk_level' => $recommendation->risk_level->value,
                    ],
                );
            }

            if ($changed === 1 && $decision === RecommendationStatus::Approved) {
                $order = app(PurchaseOrderService::class)->createFromRecommendation($recommendation, auth()->id());
            }

            return $changed;
        });

        if ($changed !== 1) {
            $this->notice = 'That recommendation has already been decided or needs no order.';

            return;
        }

        $this->notice = match (true) {
            $decision === RecommendationStatus::Rejected => 'Recommendation rejected.',
            $order !== null && $order->reorder_recommendation_id !== $recommendation->id => "Approved. {$order->po_number} already covers this product, so no new order was created.",
            $order !== null => "Approved. Draft purchase order {$order->po_number} created.",
            default => 'Approved. No purchase order was created because no supplier is linked to this product.',
        };
    }

    public function render(): View
    {
        $run = ForecastRun::query()
            ->where('status', ForecastRunStatus::Completed->value)
            ->latest('id')
            ->first();

        if ($run === null) {
            return view('livewire.recommendations.index', [
                'run' => null,
                'recommendations' => null,
                'counts' => [],
            ]);
        }

        $base = ReorderRecommendation::query()->where('forecast_run_id', $run->id);

        $counts = (clone $base)
            ->selectRaw('risk_level, count(*) as n')
            ->groupBy('risk_level')
            ->pluck('n', 'risk_level')
            ->all();

        $recommendations = $base
            ->with(['product', 'supplier', 'purchaseOrder'])
            ->when($this->search !== '', function ($query) {
                $term = '%'.$this->search.'%';

                $query->whereHas('product', function ($product) use ($term) {
                    $product->where(function ($w) use ($term) {
                        $w->where('name', 'ilike', $term)->orWhere('sku', 'ilike', $term);
                    });
                });
            })
            ->when($this->risk !== '', fn ($q) => $q->where('risk_level', $this->risk))
            ->when($this->status !== 'all', fn ($q) => $q->where('status', $this->status))
            ->orderByRaw("case risk_level when 'critical' then 1 when 'reorder' then 2 when 'watch' then 3 else 4 end")
            ->orderByDesc('stockout_risk')
            ->orderBy('days_of_cover')
            ->paginate(20);

        return view('livewire.recommendations.index', [
            'run' => $run,
            'recommendations' => $recommendations,
            'counts' => $counts,
        ]);
    }
}
