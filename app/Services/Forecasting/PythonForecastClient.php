<?php

namespace App\Services\Forecasting;

use App\Services\Forecasting\Methods\MethodUnavailable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class PythonForecastClient
{
    public function enabled(): bool
    {
        return (bool) config('forecasting.python.enabled');
    }

    /**
     * Method names the service offers, or null when it cannot be reached.
     *
     * @return array<string>|null
     */
    public function health(): ?array
    {
        try {
            $response = $this->request(3)->get($this->url('/health'));
        } catch (ConnectionException) {
            return null;
        }

        return $response->successful() ? (array) $response->json('methods', []) : null;
    }

    /**
     * @param  array<int, float>  $history
     * @return array<int, float>
     */
    public function forecast(string $method, array $history, int $horizon): array
    {
        $response = $this->request((int) config('forecasting.python.timeout', 30))
            ->post($this->url('/forecast'), [
                'method' => $method,
                'history' => array_map('floatval', array_values($history)),
                'horizon' => $horizon,
            ]);

        if ($response->status() === 422) {
            throw new MethodUnavailable((string) $response->json('detail', 'Method unavailable.'));
        }

        if (! $response->successful()) {
            throw new RuntimeException("Forecasting service error {$response->status()} for {$method}.");
        }

        $values = array_map('floatval', (array) $response->json('forecast', []));

        if (count($values) !== $horizon) {
            throw new RuntimeException('Forecasting service returned '.count($values)." periods, expected {$horizon}.");
        }

        return $values;
    }

    private function request(int $timeout): PendingRequest
    {
        $request = Http::timeout($timeout)->acceptJson();

        $token = config('forecasting.python.token');

        return $token ? $request->withHeaders(['X-Service-Token' => $token]) : $request;
    }

    private function url(string $path): string
    {
        return rtrim((string) config('forecasting.python.url'), '/').$path;
    }
}
