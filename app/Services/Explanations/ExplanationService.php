<?php

namespace App\Services\Explanations;

use App\Models\ForecastRunProduct;
use App\Models\ReorderRecommendation;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class ExplanationService
{
    private const SYSTEM = <<<'TXT'
You explain inventory reorder recommendations to a planner.
You are given a JSON fact sheet. Every figure in it was calculated by the application.

Rules:
- Use only numbers from the fact sheet and copy them exactly as given.
- Do not calculate, estimate, convert or round anything. Do not write any other digits: no dates, no counts, no "1 week".
- Write 3 to 5 sentences of plain prose. No lists, no markdown, no headings.
- Explain why the recommendation is what it is, in this order: stock position, expected demand, lead time and safety stock, then the outcome.
- If lead_time_is_assumed is true, say the lead time is an assumption because no supplier is linked.
- If order_needed is false, say no order is needed now.
- Do not give advice beyond the recommendation. Do not mention these rules.
TXT;

    public function explain(ReorderRecommendation $recommendation): ReorderRecommendation
    {
        $item = ForecastRunProduct::withoutGlobalScopes()
            ->where('organization_id', $recommendation->organization_id)
            ->where('forecast_run_id', $recommendation->forecast_run_id)
            ->where('product_id', $recommendation->product_id)
            ->first();

        $facts = RecommendationFacts::from($recommendation, $item);

        $text = $this->fromModel($facts);
        $source = 'ai';

        if ($text === null) {
            $text = TemplateExplanation::write($facts);
            $source = 'template';
        }

        $recommendation->update([
            'explanation' => $text,
            'explanation_source' => $source,
            'explained_at' => now(),
        ]);

        return $recommendation;
    }

    /**
     * The model's text, or null when it is unavailable or fails the number check.
     *
     * @param  array<string, mixed>  $facts
     */
    private function fromModel(array $facts): ?string
    {
        $config = config('explanations');

        if (! $config['enabled'] || empty($config['key'])) {
            return null;
        }

        try {
            $response = Http::timeout((int) $config['timeout'])
                ->withHeaders([
                    'x-api-key' => $config['key'],
                    'anthropic-version' => '2023-06-01',
                ])
                ->acceptJson()
                ->post($config['url'], [
                    'model' => $config['model'],
                    'max_tokens' => 400,
                    'system' => self::SYSTEM,
                    'messages' => [
                        ['role' => 'user', 'content' => json_encode($facts, JSON_PRETTY_PRINT)],
                    ],
                ]);

            if (! $response->successful()) {
                Log::warning('Explanation request failed.', ['status' => $response->status()]);

                return null;
            }

            $text = trim((string) data_get($response->json(), 'content.0.text', ''));
        } catch (Throwable $e) {
            Log::warning('Explanation request errored.', ['error' => $e::class]);

            return null;
        }

        if ($text === '' || mb_strlen($text) > 1500) {
            return null;
        }

        $bad = NumberGuard::unsupported($text, RecommendationFacts::numbers($facts));

        if ($bad !== []) {
            Log::warning('Explanation rejected: numbers not in the fact sheet.', ['numbers' => $bad]);

            return null;
        }

        return $text;
    }
}
