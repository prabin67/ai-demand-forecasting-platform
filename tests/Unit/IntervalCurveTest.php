<?php

use App\Services\Forecasting\Backtest;
use App\Services\Forecasting\IntervalCurve;

test('without a calibration the interval is the flat 1.28 rule at every week', function () {
    $curve = IntervalCurve::flat();

    expect($curve->calibrated())->toBeFalse()
        ->and($curve->z(1))->toEqualWithDelta(1.2816, 1e-9)
        ->and($curve->z(40))->toEqualWithDelta(1.2816, 1e-9)
        ->and($curve->calibrationId)->toBeNull();
});

test('a week uses the nearest measured week before it, and never gets narrower past the last', function () {
    $curve = IntervalCurve::from(['1' => 1.2, '4' => 1.5, '8' => 2.0], 5);

    expect($curve->calibrated())->toBeTrue()
        ->and($curve->calibrationId)->toBe(5)
        ->and($curve->z(1))->toEqualWithDelta(1.2, 1e-9)
        ->and($curve->z(3))->toEqualWithDelta(1.2, 1e-9)
        ->and($curve->z(4))->toEqualWithDelta(1.5, 1e-9)
        ->and($curve->z(7))->toEqualWithDelta(1.5, 1e-9)
        ->and($curve->z(8))->toEqualWithDelta(2.0, 1e-9)
        ->and($curve->z(30))->toEqualWithDelta(2.0, 1e-9);
});

test('a stored curve with nothing usable in it is treated as no calibration', function () {
    $curve = IntervalCurve::from(['x' => 'a', '0' => 1.0, '2' => -1.0, '3' => NAN], 1);

    expect($curve->calibrated())->toBeFalse()
        ->and($curve->z(2))->toEqualWithDelta(1.2816, 1e-9);
});

/** Forecast of 10 at three weeks ahead with sigma 1, and demand that missed by the given amounts. */
function syntheticCurveCase(int $product, array $errors): array
{
    return [
        'product' => $product,
        'origin' => 0,
        'actual' => array_map(fn (float $error): float => 10.0 + $error, $errors),
        'scale' => null,
        'forecasts' => ['m' => [10.0, 10.0, 10.0]],
        'sigmas' => ['m' => 1.0],
        'choices' => [],
    ];
}

test('the learned curve is smoothed across weeks and never narrows with distance', function () {
    $cases = array_map(fn (int $product): array => syntheticCurveCase($product, [1.0, 3.0, 2.0]), range(1, 20));

    $curve = (new Backtest)->calibrate($cases, ['m'], 3)['m'];

    // Measured 1, 3, 2. Averaged with neighbours: 2, 2, 2.5. Held at the widest so far: 2, 2, 2.5.
    expect($curve[1])->toEqualWithDelta(2.0, 1e-9)
        ->and($curve[2])->toEqualWithDelta(2.0, 1e-9)
        ->and($curve[3])->toEqualWithDelta(2.5, 1e-9);
});

test('a curve that is already flat stays flat', function () {
    $cases = array_map(fn (int $product): array => syntheticCurveCase($product, [1.0, 1.0, 1.0]), range(1, 20));

    $curve = (new Backtest)->calibrate($cases, ['m'], 3)['m'];

    expect($curve[1])->toEqualWithDelta(1.0, 1e-9)
        ->and($curve[3])->toEqualWithDelta(1.0, 1e-9);
});
