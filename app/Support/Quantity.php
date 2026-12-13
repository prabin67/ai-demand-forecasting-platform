<?php

namespace App\Support;

class Quantity
{
    /**
     * A quantity with thousands separators and no trailing zeros: 1,234.5 or 12.
     */
    public static function format(float|int|string|null $value): string
    {
        if ($value === null) {
            return '—';
        }

        return rtrim(rtrim(number_format((float) $value, 3, '.', ','), '0'), '.');
    }
}
