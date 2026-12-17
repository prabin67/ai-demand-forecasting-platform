<?php

namespace App\Enums;

enum ImportDateFormat: string
{
    case Iso = 'iso';
    case DayFirst = 'dmy';
    case MonthFirst = 'mdy';

    public function label(): string
    {
        return match ($this) {
            self::Iso => 'Year first: 2026-01-31',
            self::DayFirst => 'Day first: 31/01/2026',
            self::MonthFirst => 'Month first: 01/31/2026',
        };
    }

    public function example(): string
    {
        return match ($this) {
            self::Iso => '2026-01-31',
            self::DayFirst => '31/01/2026',
            self::MonthFirst => '01/31/2026',
        };
    }

    /**
     * Pattern with named groups y, m and d. A time after an ISO date is allowed and ignored.
     */
    public function pattern(): string
    {
        return match ($this) {
            self::Iso => '/^(?<y>\d{4})-(?<m>\d{1,2})-(?<d>\d{1,2})(?:[ T]\d{2}:\d{2}(?::\d{2})?)?$/',
            self::DayFirst => '/^(?<d>\d{1,2})[\/-](?<m>\d{1,2})[\/-](?<y>\d{4})$/',
            self::MonthFirst => '/^(?<m>\d{1,2})[\/-](?<d>\d{1,2})[\/-](?<y>\d{4})$/',
        };
    }
}
