<?php

use App\Support\Money;

test('money is formatted with the configured currency', function () {
    config(['foresight.currency' => 'NPR']);

    expect(Money::format(299529.1, 2))->toBe('NPR 299,529.10')
        ->and(Money::format('18054079'))->toBe('NPR 18,054,079')
        ->and(Money::format(null))->toBe('—');
});
