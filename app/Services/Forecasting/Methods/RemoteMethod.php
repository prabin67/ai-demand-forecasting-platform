<?php

namespace App\Services\Forecasting\Methods;

use App\Services\Forecasting\PythonForecastClient;

/**
 * A method that runs in the Python service. To the engine it looks like any other.
 */
class RemoteMethod implements ForecastMethod
{
    /**
     * Methods the service can offer, with the fewest weeks each needs.
     *
     * @return array<string, int>
     */
    public static function catalogue(): array
    {
        return [
            'holt_damped' => 12,
            'holt_winters' => 104,
            'arima_fourier' => 52,
            'gradient_boosting' => 52,
        ];
    }

    public function __construct(
        private readonly string $name,
        private readonly int $minimum,
        private readonly PythonForecastClient $client,
    ) {}

    public function name(): string
    {
        return $this->name;
    }

    public function minimumHistory(): int
    {
        return $this->minimum;
    }

    public function forecast(array $history, int $horizon): array
    {
        return $this->client->forecast($this->name, $history, $horizon);
    }
}
