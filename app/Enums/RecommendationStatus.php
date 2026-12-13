<?php

namespace App\Enums;

enum RecommendationStatus: string
{
    case Pending = 'pending';
    case Approved = 'approved';
    case Rejected = 'rejected';
    case NotRequired = 'not_required';

    public function label(): string
    {
        return match ($this) {
            self::NotRequired => 'No order needed',
            default => ucfirst($this->value),
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Approved => 'lime',
            self::Rejected => 'red',
            self::Pending => 'amber',
            self::NotRequired => 'zinc',
        };
    }
}
