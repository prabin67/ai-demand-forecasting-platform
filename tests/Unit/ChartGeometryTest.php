<?php

use App\Services\Forecasting\ChartGeometry;

test('niceMax rounds up to a tidy axis maximum', function () {
    expect(ChartGeometry::niceMax(0))->toBe(1.0)
        ->and(ChartGeometry::niceMax(20))->toBe(20.0)
        ->and(ChartGeometry::niceMax(23))->toBe(25.0)
        ->and(ChartGeometry::niceMax(61))->toBe(100.0)
        ->and(ChartGeometry::niceMax(0.7))->toBe(1.0);
});

test('history and forecast are laid out left to right and joined at the last real week', function () {
    $chart = ChartGeometry::build([10, 20], [['forecast' => 15, 'lower' => 10, 'upper' => 20]]);

    expect($chart['history'])->toBe('48.0,132.0 418.0,12.0')
        ->and($chart['forecast'])->toBe('418.0,12.0 788.0,72.0')
        ->and($chart['split_x'])->toBe(418.0)
        ->and($chart['end_x'])->toBe(788.0)
        ->and(array_column($chart['ticks'], 'label'))->toBe(['0', '10', '20']);
});

test('the band runs along the upper bound and back along the lower bound', function () {
    $chart = ChartGeometry::build([10], [
        ['forecast' => 10, 'lower' => 5, 'upper' => 15],
        ['forecast' => 10, 'lower' => 5, 'upper' => 15],
    ]);

    // anchor, two upper points, two lower points
    expect(explode(' ', $chart['band']))->toHaveCount(5);
});

test('a chart with no forecast has no forecast line or band', function () {
    $chart = ChartGeometry::build([1, 2, 3], []);

    expect($chart['forecast'])->toBe('')
        ->and($chart['band'])->toBe('')
        ->and($chart['split_x'])->toBeNull();
});

test('an empty chart does not fail', function () {
    $chart = ChartGeometry::build([], []);

    expect($chart['history'])->toBe('')->and($chart['end_x'])->toBeNull();
});

test('every week gets a hover column inside the plot', function () {
    $chart = ChartGeometry::build([10, 20], [['forecast' => 15, 'lower' => 10, 'upper' => 20]]);

    expect($chart['columns'])->toHaveCount(3)
        ->and($chart['columns'][0])->toBe(['x' => 48.0, 'width' => 185.0])
        ->and($chart['columns'][1])->toBe(['x' => 233.0, 'width' => 370.0])
        ->and($chart['columns'][2])->toBe(['x' => 603.0, 'width' => 185.0]);
});
