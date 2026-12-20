<?php

namespace App\Livewire\Forecasts;

use App\Enums\ForecastRunStatus;
use App\Jobs\RunForecast;
use App\Models\ForecastRun;
use App\Models\ForecastRunProduct;
use App\Services\Audit\AuditLogger;
use Illuminate\Contracts\View\View;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Support\Facades\DB;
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

    public ?string $notice = null;

    public function mount(): void
    {
        $this->authorize('forecasts.view');
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function runForecast(): void
    {
        $this->authorize('forecasts.run');

        $run = DB::transaction(function () {
            // One forecast start at a time per organization. Released when the transaction ends.
            DB::select('select pg_advisory_xact_lock(hashtext(?), ?::int)', ['forecast-run', auth()->user()->organization_id]);

            if ($this->isBusy()) {
                return null;
            }

            $run = new ForecastRun([
                'status' => ForecastRunStatus::Pending,
                'granularity' => 'weekly',
                'horizon_periods' => 12,
                'holdout_periods' => 8,
            ]);
            $run->user_id = auth()->id();
            $run->save();

            AuditLogger::record('forecast.requested', "Started forecast run #{$run->id}", $run);

            return $run;
        });

        if ($run === null) {
            $this->notice = 'A forecast is already running. Wait for it to finish.';

            return;
        }

        RunForecast::dispatch($run->id);

        $this->notice = 'Forecast started. This page updates as it runs.';
    }

    /**
     * A run counts as active only if it was created recently,
     * so a dead queue worker cannot block the button forever.
     */
    private function isBusy(): bool
    {
        return ForecastRun::query()
            ->whereIn('status', [ForecastRunStatus::Pending->value, ForecastRunStatus::Processing->value])
            ->where('created_at', '>', now()->subMinutes(30))
            ->exists();
    }

    public function render(): View
    {
        $runs = ForecastRun::query()->with('user')->latest('id')->limit(8)->get();

        $latest = ForecastRun::query()
            ->where('status', ForecastRunStatus::Completed->value)
            ->latest('id')
            ->first();

        $items = $latest === null
            ? null
            : ForecastRunProduct::query()
                ->with('product')
                ->where('forecast_run_id', $latest->id)
                ->when($this->search !== '', function ($query) {
                    $term = '%'.$this->search.'%';

                    $query->whereHas('product', function ($product) use ($term) {
                        $product->where(function ($w) use ($term) {
                            $w->where('name', 'ilike', $term)->orWhere('sku', 'ilike', $term);
                        });
                    });
                })
                ->orderByRaw('wape desc nulls last')
                ->paginate(15);

        $busy = $this->isBusy();

        if (! $busy && $this->notice === 'Forecast started. This page updates as it runs.') {
            $this->notice = null;
        }

        return view('livewire.forecasts.index', [
            'runs' => $runs,
            'latest' => $latest,
            'items' => $items,
            'busy' => $busy,
        ]);
    }
}
