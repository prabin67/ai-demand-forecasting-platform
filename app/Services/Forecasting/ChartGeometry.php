<?php

namespace App\Services\Forecasting;

/**
 * Turns a demand history and a forecast into SVG coordinates.
 */
class ChartGeometry
{
    public const WIDTH = 800;

    public const HEIGHT = 280;

    private const LEFT = 48;

    private const RIGHT = 12;

    private const TOP = 12;

    private const BOTTOM = 28;

    /**
     * @param  array<int, float>  $history
     * @param  array<int, array{forecast: float, lower: float, upper: float}>  $forecast
     * @return array<string, mixed>
     */
    public static function build(array $history, array $forecast): array
    {
        $history = array_values($history);
        $forecast = array_values($forecast);

        $historyCount = count($history);
        $forecastCount = count($forecast);
        $total = $historyCount + $forecastCount;

        $top = self::niceMax(max([1.0, ...$history, ...array_column($forecast, 'upper')]));

        $plotWidth = self::WIDTH - self::LEFT - self::RIGHT;
        $plotHeight = self::HEIGHT - self::TOP - self::BOTTOM;

        $x = fn (int $i): float => self::LEFT + ($total > 1 ? $i / ($total - 1) : 0.5) * $plotWidth;
        $y = fn (float $v): float => self::TOP + $plotHeight * (1 - min($v, $top) / $top);
        $point = fn (float $px, float $py): string => number_format($px, 1, '.', '').','.number_format($py, 1, '.', '');

        $historyPoints = [];

        foreach ($history as $i => $value) {
            $historyPoints[] = $point($x($i), $y($value));
        }

        // Joined to the last real week so the lines look continuous.
        $anchor = $historyCount > 0 ? end($historyPoints) : null;

        $linePoints = $anchor !== null ? [$anchor] : [];
        $upperPoints = $anchor !== null ? [$anchor] : [];
        $lowerPoints = [];

        foreach ($forecast as $j => $row) {
            $px = $x($historyCount + $j);

            $linePoints[] = $point($px, $y($row['forecast']));
            $upperPoints[] = $point($px, $y($row['upper']));
            $lowerPoints[] = $point($px, $y($row['lower']));
        }

        $ticks = [];

        foreach ([0.0, 0.5, 1.0] as $share) {
            $value = $top * $share;

            $ticks[] = [
                'y' => round($y($value), 1),
                'label' => number_format($value, $top >= 10 ? 0 : 1),
            ];
        }

        // One hover column per week, clipped to the plot area.
        $step = $total > 1 ? $plotWidth / ($total - 1) : $plotWidth;
        $columns = [];

        for ($i = 0; $i < $total; $i++) {
            $centre = $x($i);
            $start = max(self::LEFT, $centre - $step / 2);
            $end = min(self::WIDTH - self::RIGHT, $centre + $step / 2);

            $columns[] = ['x' => round($start, 1), 'width' => round($end - $start, 1)];
        }

        return [
            'width' => self::WIDTH,
            'height' => self::HEIGHT,
            'left' => self::LEFT,
            'right' => self::WIDTH - self::RIGHT,
            'label_y' => self::HEIGHT - 8,
            'history' => implode(' ', $historyPoints),
            'forecast' => $forecastCount > 0 ? implode(' ', $linePoints) : '',
            'band' => $forecastCount > 0
                ? implode(' ', array_merge($upperPoints, array_reverse($lowerPoints)))
                : '',
            'ticks' => $ticks,
            'columns' => $columns,
            'split_x' => $historyCount > 0 && $forecastCount > 0 ? round($x($historyCount - 1), 1) : null,
            'end_x' => $total > 0 ? round($x($total - 1), 1) : null,
        ];
    }

    /**
     * Round an axis maximum up to a tidy number (1, 2, 2.5, 5 or 10 times a power of ten).
     */
    public static function niceMax(float $max): float
    {
        if ($max <= 0) {
            return 1.0;
        }

        $magnitude = 10 ** floor(log10($max));
        $normalised = $max / $magnitude;

        foreach ([1, 2, 2.5, 5, 10] as $step) {
            if ($normalised <= $step + 1e-9) {
                return $step * $magnitude;
            }
        }

        return 10 * $magnitude;
    }
}
