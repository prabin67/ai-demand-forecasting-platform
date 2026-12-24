<?php

use App\Services\Inventory\OrderCost;

test('the economic order quantity balances ordering against holding', function () {
    // 520 units a year, 100 per order, holding 10 per unit per year: sqrt(2 * 520 * 100 / 10).
    expect(OrderCost::eoq(520, 100, 10))->toEqualWithDelta(101.98, 0.01);
});

test('it grows with demand and order cost and shrinks with holding cost', function () {
    $base = OrderCost::eoq(500, 100, 10);

    expect(OrderCost::eoq(2000, 100, 10))->toEqualWithDelta($base * 2, 0.001)
        ->and(OrderCost::eoq(500, 400, 10))->toEqualWithDelta($base * 2, 0.001)
        ->and(OrderCost::eoq(500, 100, 40))->toEqualWithDelta($base / 2, 0.001);
});

test('there is no economic order quantity without demand or costs', function () {
    expect(OrderCost::eoq(0, 100, 10))->toBeNull()
        ->and(OrderCost::eoq(500, 0, 10))->toBeNull()
        ->and(OrderCost::eoq(500, 100, 0))->toBeNull()
        ->and(OrderCost::eoq(-5, 100, 10))->toBeNull();
});

test('at the economic order quantity ordering and holding cost the same', function () {
    $eoq = OrderCost::eoq(520, 100, 10);
    $costs = OrderCost::annualCosts(520, $eoq, 100, 10);

    expect($costs['ordering'])->toEqualWithDelta($costs['holding'], 0.001)
        ->and($costs['total'])->toEqualWithDelta($costs['ordering'] + $costs['holding'], 0.001);
});

test('any other order size costs more than the economic order quantity', function () {
    $eoq = OrderCost::eoq(520, 100, 10);
    $best = OrderCost::annualCosts(520, $eoq, 100, 10)['total'];

    expect(OrderCost::annualCosts(520, $eoq / 2, 100, 10)['total'])->toBeGreaterThan($best)
        ->and(OrderCost::annualCosts(520, $eoq * 2, 100, 10)['total'])->toBeGreaterThan($best);
});

test('safety stock is held all year', function () {
    $without = OrderCost::annualCosts(520, 100, 100, 10, 0);
    $with = OrderCost::annualCosts(520, 100, 100, 10, 30);

    expect($with['holding'] - $without['holding'])->toEqualWithDelta(300.0, 0.001)
        ->and($with['ordering'])->toEqualWithDelta($without['ordering'], 0.001);
});

test('a higher service level needs more safety stock and costs more to hold', function () {
    $rows = OrderCost::serviceTable(sigma: 20, annualDemand: 520, lot: 100, orderCost: 100, holdingPerUnit: 10);

    expect($rows)->toHaveCount(3)
        ->and($rows[0]['service_level'])->toBe(0.90)
        ->and($rows[1]['safety_stock'])->toBeGreaterThan($rows[0]['safety_stock'])
        ->and($rows[2]['safety_stock'])->toBeGreaterThan($rows[1]['safety_stock'])
        ->and($rows[2]['total'])->toBeGreaterThan($rows[1]['total'])
        // 95% needs z = 1.645, so 1.645 * 20 = 32.9 units of safety stock.
        ->and($rows[1]['safety_stock'])->toEqualWithDelta(32.9, 0.1)
        // The ordering cost does not depend on the service level.
        ->and($rows[0]['ordering'])->toEqualWithDelta($rows[2]['ordering'], 0.001);
});

test('a service level of 100 percent is clamped', function () {
    $rows = OrderCost::serviceTable(20, 520, 100, 100, 10, [1.0]);

    expect($rows[0]['service_level'])->toBe(0.999)
        ->and(is_finite($rows[0]['safety_stock']))->toBeTrue();
});
