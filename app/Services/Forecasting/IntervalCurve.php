<?php

namespace App\Services\Forecasting;

/**
 * How wide the forecast interval is at each week ahead, as a multiple of sigma
 * (the error the chosen method made on the latest weeks).
 *
 * Without a calibration the width is the same flat 1.28 sigma at every week, which
 * is what an 80% interval would be if forecast errors were normal and did not
 * grow with distance. A calibrated curve is learned from how wrong past forecasts
 * actually were, so it can widen where the errors do.
 */
final class IntervalCurve
{
    /** z-score of an 80% interval for normal errors: the width when nothing was learned. */
    public const Z_80 = 1.2816;

    /** @param array<int, float> $multipliers week ahead (from 1) => multiple of sigma, in week order */
    private function __construct(
        private readonly array $multipliers,
        public readonly ?int $calibrationId,
    ) {}

    public static function flat(): self
    {
        return new self([], null);
    }

    /**
     * Anything stored that is not a usable number is dropped; if nothing usable
     * is left the curve is flat rather than wrong.
     *
     * @param  array<int|string, mixed>  $stored  week ahead => multiple of sigma
     */
    public static function from(array $stored, int $calibrationId): self
    {
        $multipliers = [];

        foreach ($stored as $week => $value) {
            if ((int) $week >= 1 && is_numeric($value) && is_finite((float) $value) && (float) $value > 0) {
                $multipliers[(int) $week] = (float) $value;
            }
        }

        ksort($multipliers);

        return $multipliers === [] ? self::flat() : new self($multipliers, $calibrationId);
    }

    public function calibrated(): bool
    {
        return $this->multipliers !== [];
    }

    /**
     * The multiple of sigma for a week ahead (from 1). A week the calibration did
     * not measure uses the nearest measured week before it, and weeks beyond the
     * last one measured keep the width of the last, never a narrower one.
     */
    public function z(int $week): float
    {
        if ($this->multipliers === []) {
            return self::Z_80;
        }

        $z = array_values($this->multipliers)[0];

        foreach ($this->multipliers as $measured => $value) {
            if ($measured > $week) {
                break;
            }

            $z = $value;
        }

        return $z;
    }

    /** @return array<int, float> */
    public function multipliers(): array
    {
        return $this->multipliers;
    }
}
