<?php

namespace App\Enums;

enum StockRisk: string
{
    case Critical = 'critical';
    case Reorder = 'reorder';
    case Watch = 'watch';
    case Healthy = 'healthy';

    public function label(): string
    {
        return match ($this) {
            self::Critical => 'Critical',
            self::Reorder => 'Reorder now',
            self::Watch => 'Watch',
            self::Healthy => 'Healthy',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Critical => 'red',
            self::Reorder => 'amber',
            self::Watch => 'yellow',
            self::Healthy => 'lime',
        };
    }
}
