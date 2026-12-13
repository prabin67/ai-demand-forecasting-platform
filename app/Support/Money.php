<?php

namespace App\Support;

class Money
{
    public static function format(float|int|string|null $value, int $decimals = 0): string
    {
        if ($value === null) {
            return '—';
        }

        return config('foresight.currency').' '.number_format((float) $value, $decimals);
    }
}
