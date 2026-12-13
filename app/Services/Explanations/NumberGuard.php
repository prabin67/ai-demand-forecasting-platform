<?php

namespace App\Services\Explanations;

/**
 * Finds numbers in a text that are not in the allowed set.
 */
class NumberGuard
{
    /**
     * @param  array<int, float>  $allowed
     * @return array<int, string> the numbers that are not allowed
     */
    public static function unsupported(string $text, array $allowed): array
    {
        preg_match_all('/\d+(?:,\d{3})*(?:\.\d+)?/', $text, $matches);

        $bad = [];

        foreach ($matches[0] as $raw) {
            $number = (float) str_replace(',', '', $raw);

            $found = false;

            foreach ($allowed as $value) {
                // Compared without sign, so "-3" written as "3 below zero" is not penalised.
                if (abs(abs($value) - $number) < 0.0001) {
                    $found = true;

                    break;
                }
            }

            if (! $found) {
                $bad[] = $raw;
            }
        }

        return $bad;
    }
}
