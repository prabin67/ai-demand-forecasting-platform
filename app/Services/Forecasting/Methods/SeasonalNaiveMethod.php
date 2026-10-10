<?php

namespace App\Services\Forecasting\Methods;

use InvalidArgumentException;

/**
 * Each future period repeats the same period one season ago.
 * With weekly data and a season of 52, "this week next year = this week last year".
 */
class SeasonalNaiveMethod implements ForecastMethod
{
    public function __construct(private readonly int $season = 52)
    {
    }

    public function name(): string
    {
        return 'seasonal_naive';
    }

    public function minimumHistory(): int
    {
        return $this->season;
    }

    public function forecast(array $history, int $horizon): array
    {
        $n = count($history);

        if ($n < $this->season) {
            throw new InvalidArgumentException("Seasonal naive needs at least {$this->season} periods.");
        }

        $forecast = [];

        for ($h = 0; $h < $horizon; $h++) {
            $forecast[] = (float) $history[$n - $this->season + ($h % $this->season)];
        }

        return $forecast;
    }
}