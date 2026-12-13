<?php

use App\Enums\StockRisk;
use App\Services\Inventory\ReorderCalculator;

function calcFor(array $overrides = []): array
{
    return ReorderCalculator::calculate(...array_merge([
        'weekly' => array_fill(0, 12, 10.0),
        'weeklyStd' => 0.0,
        'position' => 10.0,
        'leadDays' => 14.0,
        'leadStdDays' => 0.0,
        'serviceLevel' => 0.95,
        'coverWeeks' => 4,
    ], $overrides));
}

test('a steady product with no forecast error needs no safety stock', function () {
    $r = calcFor();

    expect($r['lead_time_demand'])->toEqualWithDelta(20.0, 0.001)
        ->and($r['safety_stock'])->toEqualWithDelta(0.0, 0.001)
        ->and($r['reorder_point'])->toEqualWithDelta(20.0, 0.001)
        ->and($r['order_up_to_level'])->toEqualWithDelta(60.0, 0.001)
        ->and($r['recommended_quantity'])->toBe(50)
        ->and($r['risk_level'])->toBe(StockRisk::Critical);
});

test('forecast error sets the safety stock', function () {
    // Four weeks of lead time, weekly error 10: sigma = sqrt(4 * 100) = 20, z(95%) = 1.645.
    $r = calcFor(['weeklyStd' => 10.0, 'leadDays' => 28.0, 'position' => 100.0]);

    expect($r['safety_stock'])->toEqualWithDelta(32.9, 0.05)
        ->and($r['reorder_point'])->toEqualWithDelta(72.9, 0.05);
});

test('lead time variation adds to the safety stock', function () {
    // One week of lead time variation: sigma = sqrt(4 * 100 + 10^2) = sqrt(500).
    $r = calcFor(['weeklyStd' => 10.0, 'leadDays' => 28.0, 'leadStdDays' => 7.0, 'position' => 100.0]);

    expect($r['safety_stock'])->toEqualWithDelta(1.6449 * sqrt(500), 0.1);
});

test('a position above the reorder point needs no order', function () {
    $r = calcFor(['position' => 100.0]);

    expect($r['recommended_quantity'])->toBe(0)
        ->and($r['risk_level'])->toBe(StockRisk::Healthy);
});

test('a service level of 100 percent is clamped instead of failing', function () {
    $r = calcFor(['serviceLevel' => 1.0, 'weeklyStd' => 5.0]);

    expect($r['service_level'])->toBe(0.999)
        ->and(is_finite($r['safety_stock']))->toBeTrue();
});

test('the supplier minimum and order multiple are applied', function () {
    expect(calcFor(['minimum' => 100, 'multiple' => 25])['recommended_quantity'])->toBe(100)
        ->and(calcFor(['multiple' => 25])['recommended_quantity'])->toBe(50);
});

test('an empty forecast is refused', function () {
    calcFor(['weekly' => []]);
})->throws(InvalidArgumentException::class);
