<?php

namespace App\Services\Forecasting\Methods;

class MovingAverageMethod implements ForecastMethod
{
    public function __construct(private readonly int $window = 4)
    {
    }

    public function name(): string
    {
        return 'moving_average';
    }

    public function minimumHistory(): int
    {
        return $this->window;
    }

    public function forecast(array $history, int $horizon): array
    {
        $recent = array_slice($history, -$this->window);

        return array_fill(0, $horizon, array_sum($recent) / count($recent));
    }
}