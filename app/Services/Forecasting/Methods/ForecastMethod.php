<?php

namespace App\Services\Forecasting\Methods;

interface ForecastMethod
{
    public function name(): string;

    /**
     * Fewest history periods this method can work with.
     */
    public function minimumHistory(): int;

    /**
     * @param  array<int, float>  $history  oldest first
     * @return array<int, float> one value per future period
     */
    public function forecast(array $history, int $horizon): array;
}
