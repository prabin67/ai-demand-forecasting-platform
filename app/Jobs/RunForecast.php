<?php

namespace App\Jobs;

use App\Enums\ForecastRunStatus;
use App\Models\ForecastRun;
use App\Services\Forecasting\ForecastEngine;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use App\Services\Inventory\ReorderPlanner;
use Throwable;

class RunForecast implements ShouldQueue
{
    use Queueable;

    public int $timeout = 1800;

    public int $tries = 1;

    public function __construct(public readonly int $forecastRunId)
    {
    }

     public function handle(ForecastEngine $engine, ReorderPlanner $planner): void
    {
        $run = ForecastRun::withoutGlobalScopes()->findOrFail($this->forecastRunId);

        $engine->run($run);

        // The engine leaves the run Completed. Recommendations follow from it.
        $planner->generate($run);
    }

    public function failed(Throwable $e): void
    {
        ForecastRun::withoutGlobalScopes()
            ->where('id', $this->forecastRunId)
            ->update([
                'status' => ForecastRunStatus::Failed->value,
                'error_message' => $e->getMessage(),
                'completed_at' => now(),
            ]);
    }
}