<?php

namespace App\Services\Forecasting\Methods;

/**
 * Simple exponential smoothing. The smoothing constant is chosen
 * per series by minimising one-step-ahead squared error.
 */
class ExponentialSmoothingMethod implements ForecastMethod
{
    public function name(): string
    {
        return 'exponential_smoothing';
    }

    public function minimumHistory(): int
    {
        return 4;
    }

    public function forecast(array $history, int $horizon): array
    {
        $bestLevel = (float) $history[0];
        $bestSse = INF;

        for ($alpha = 0.05; $alpha < 0.96; $alpha += 0.05) {
            $level = (float) $history[0];
            $sse = 0.0;

            for ($t = 1, $n = count($history); $t < $n; $t++) {
                $sse += ($history[$t] - $level) ** 2;
                $level = $alpha * $history[$t] + (1 - $alpha) * $level;
            }

            if ($sse < $bestSse) {
                $bestSse = $sse;
                $bestLevel = $level;
            }
        }

        return array_fill(0, $horizon, $bestLevel);
    }
}
