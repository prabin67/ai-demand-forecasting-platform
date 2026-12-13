<?php

use App\Services\Inventory\InventoryMath;
use App\Services\Inventory\Normal;

test('the normal quantile matches known z-scores', function () {
    expect(Normal::quantile(0.5))->toEqualWithDelta(0.0, 0.00001)
        ->and(Normal::quantile(0.95))->toEqualWithDelta(1.6449, 0.001)
        ->and(Normal::quantile(0.975))->toEqualWithDelta(1.96, 0.001)
        ->and(Normal::quantile(0.99))->toEqualWithDelta(2.3263, 0.001)
        ->and(Normal::quantile(0.1))->toEqualWithDelta(-Normal::quantile(0.9), 0.00001);
});

test('the normal cdf matches known values', function () {
    expect(Normal::cdf(0))->toEqualWithDelta(0.5, 0.00001)
        ->and(Normal::cdf(1.96))->toEqualWithDelta(0.975, 0.0005);
});

test('the quantile rejects probabilities of zero and one', function () {
    Normal::quantile(1.0);
})->throws(InvalidArgumentException::class);

test('demand over whole weeks sums the forecast', function () {
    expect(InventoryMath::demandOver([10, 20, 30], 2))->toBe(30.0);
});

test('demand over part of a week is pro-rated', function () {
    expect(InventoryMath::demandOver([10, 20, 30], 1.5))->toBe(20.0);
});

test('demand beyond the horizon uses the forecast mean', function () {
    expect(InventoryMath::demandOver([10, 20], 3))->toBe(45.0);
});

test('lead time deviation combines forecast error and lead time variability', function () {
    expect(InventoryMath::leadTimeStd(4, 0, 100, 10))->toEqualWithDelta(20.0, 0.0001)
        ->and(InventoryMath::leadTimeStd(4, 1, 100, 10))->toEqualWithDelta(sqrt(10400), 0.0001);
});

test('stockout risk is one half when position equals lead time demand', function () {
    expect(InventoryMath::stockoutRisk(100, 100, 20))->toEqualWithDelta(0.5, 0.00001)
        ->and(InventoryMath::stockoutRisk(200, 100, 20))->toBeLessThan(0.001)
        ->and(InventoryMath::stockoutRisk(50, 100, 0))->toBe(1.0)
        ->and(InventoryMath::stockoutRisk(150, 100, 0))->toBe(0.0);
});

test('order quantities respect the minimum and the multiple', function () {
    expect(InventoryMath::orderQuantity(0, 10, null))->toBe(0)
        ->and(InventoryMath::orderQuantity(30, 50, null))->toBe(50)
        ->and(InventoryMath::orderQuantity(30, 1, 25))->toBe(50)
        ->and(InventoryMath::orderQuantity(101, 100, 25))->toBe(125)
        ->and(InventoryMath::orderQuantity(10.2, 1, null))->toBe(11);
});
