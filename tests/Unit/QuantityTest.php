<?php

use App\Support\Quantity;

test('quantities drop trailing zeros', function () {
    expect(Quantity::format('1234.500'))->toBe('1,234.5')
        ->and(Quantity::format(12))->toBe('12')
        ->and(Quantity::format('0.000'))->toBe('0')
        ->and(Quantity::format(-15.25))->toBe('-15.25')
        ->and(Quantity::format(null))->toBe('—');
});
