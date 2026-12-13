<?php

namespace App\Services\Forecasting\Methods;

class NaiveMethod implements ForecastMethod
{
    public function name(): string
    {
        return 'naive';
    }

    public function minimumHistory(): int
    {
        return 1;
    }

    public function forecast(array $history, int $horizon): array
    {
        return array_fill(0, $horizon, (float) end($history));
    }
}
