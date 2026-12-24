<?php

use App\Services\Inventory\ReorderCalculator;

/** Steady demand of 10 a week, two weeks of lead time, no forecast error, position far below the reorder point. */
function costCalc(array $overrides = []): array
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

test('without costs the order is sized by cover weeks and no cost figures are given', function () {
    $r = costCalc();

    expect($r['order_up_to_level'])->toEqualWithDelta(60.0, 0.001)
        ->and($r['recommended_quantity'])->toBe(50)
        ->and($r['economic_order_quantity'])->toBeNull()
        ->and($r['order_cycle_weeks'])->toBeNull()
        ->and($r['annual_ordering_cost'])->toBeNull()
        ->and($r['annual_holding_cost'])->toBeNull();
});

test('costs that are not positive leave the order sized by cover weeks', function () {
    expect(costCalc(['orderCost' => 0.0, 'holdingPerUnit' => 10.0])['economic_order_quantity'])->toBeNull()
        ->and(costCalc(['orderCost' => 100.0, 'holdingPerUnit' => 0.0])['economic_order_quantity'])->toBeNull()
        ->and(costCalc(['orderCost' => 100.0])['economic_order_quantity'])->toBeNull()
        ->and(costCalc(['holdingPerUnit' => 10.0])['recommended_quantity'])->toBe(50);
});

test('with costs the order covers one economic order cycle instead of the cover weeks', function () {
    // 520 units a year, 100 per order, 10 per unit per year: the economic order quantity is about 102.
    $r = costCalc(['orderCost' => 100.0, 'holdingPerUnit' => 10.0]);

    expect($r['economic_order_quantity'])->toEqualWithDelta(101.98, 0.01)
        ->and($r['order_cycle_weeks'])->toEqualWithDelta(10.2, 0.05)
        // Reorder point 20 + 10.2 weeks of demand; the position is 10, so about 112 are ordered.
        ->and($r['order_up_to_level'])->toEqualWithDelta(122.0, 0.5)
        ->and($r['recommended_quantity'])->toBeGreaterThan(105)
        ->and($r['recommended_quantity'])->toBeLessThan(115)
        // Ordering and holding cost about the same at the economic order quantity (no safety stock here).
        ->and($r['annual_ordering_cost'])->toEqualWithDelta($r['annual_holding_cost'], 5.0);
});

test('a cheaper order means smaller and more frequent orders', function () {
    $cheap = costCalc(['orderCost' => 10.0, 'holdingPerUnit' => 10.0]);
    $dear = costCalc(['orderCost' => 1000.0, 'holdingPerUnit' => 10.0]);

    expect($cheap['order_cycle_weeks'])->toBeLessThan($dear['order_cycle_weeks'])
        ->and($cheap['recommended_quantity'])->toBeLessThan($dear['recommended_quantity']);
});

test('the supplier minimum lengthens the cycle and the cost shows it', function () {
    $free = costCalc(['orderCost' => 100.0, 'holdingPerUnit' => 10.0]);
    $bound = costCalc(['orderCost' => 100.0, 'holdingPerUnit' => 10.0, 'minimum' => 200]);

    expect($bound['order_cycle_weeks'])->toEqualWithDelta(20.0, 0.01)
        ->and($bound['annual_holding_cost'])->toBeGreaterThan($free['annual_holding_cost']);
});

test('the supplier order multiple is respected when sizing the cycle', function () {
    $r = costCalc(['orderCost' => 100.0, 'holdingPerUnit' => 10.0, 'multiple' => 25]);

    // 101.98 rounds up to 125 units, which is 12.5 weeks of demand.
    expect($r['order_cycle_weeks'])->toEqualWithDelta(12.5, 0.01)
        ->and($r['recommended_quantity'] % 25)->toBe(0);
});

test('the cycle is kept between the configured limits', function () {
    config(['inventory.min_cycle_weeks' => 1, 'inventory.max_cycle_weeks' => 26]);

    $long = costCalc(['orderCost' => 1_000_000.0, 'holdingPerUnit' => 10.0]);
    $short = costCalc(['orderCost' => 0.001, 'holdingPerUnit' => 10.0]);

    expect($long['order_cycle_weeks'])->toEqualWithDelta(26.0, 0.001)
        ->and($short['order_cycle_weeks'])->toEqualWithDelta(1.0, 0.001);
});

test('safety stock adds to the yearly holding cost', function () {
    $steady = costCalc(['orderCost' => 100.0, 'holdingPerUnit' => 10.0]);
    $noisy = costCalc(['orderCost' => 100.0, 'holdingPerUnit' => 10.0, 'weeklyStd' => 10.0, 'leadDays' => 28.0]);

    expect($noisy['safety_stock'])->toBeGreaterThan(0.0)
        ->and($noisy['annual_holding_cost'])->toBeGreaterThan($steady['annual_holding_cost']);
});

test('no demand means no economic order quantity', function () {
    $r = costCalc(['weekly' => array_fill(0, 12, 0.0), 'orderCost' => 100.0, 'holdingPerUnit' => 10.0]);

    expect($r['economic_order_quantity'])->toBeNull();
});
