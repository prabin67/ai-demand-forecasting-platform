<?php

use App\Services\Forecasting\ForecastAccuracy;
use App\Services\Forecasting\Methods\MethodUnavailable;
use App\Services\Forecasting\Methods\MovingAverageMethod;
use App\Services\Forecasting\Methods\NaiveMethod;
use App\Services\Forecasting\Methods\SeasonalNaiveMethod;
use App\Services\Forecasting\MethodSelector;

/**
 * The rule the forecast run has used so far, written out the long way, so the
 * selector can be shown to choose exactly what it chose.
 */
function engineRule(array $values, array $methods, int $holdout): ?array
{
    $testTrain = array_slice($values, 0, count($values) - $holdout);
    $selectActual = array_slice($testTrain, -$holdout);
    $selectTrain = array_slice($testTrain, 0, count($testTrain) - $holdout);

    $winner = null;
    $winnerMae = INF;
    $scores = [];

    foreach ($methods as $method) {
        if (count($selectTrain) < $method->minimumHistory()) {
            continue;
        }

        try {
            $predicted = $method->forecast($selectTrain, $holdout);
        } catch (MethodUnavailable) {
            continue;
        }

        $mae = ForecastAccuracy::mae($selectActual, $predicted);
        $scores[$method->name()] = [
            'mae' => round($mae, 3),
            'wape' => ($wape = ForecastAccuracy::wape($selectActual, $predicted)) === null ? null : round($wape, 4),
            'bias' => round(ForecastAccuracy::bias($selectActual, $predicted), 3),
        ];

        if ($mae < $winnerMae) {
            $winner = $method;
            $winnerMae = $mae;
        }
    }

    return $winner === null ? null : ['method' => $winner->name(), 'scores' => $scores];
}

test('one window as long as the holdout chooses exactly what the forecast run chooses today', function () {
    mt_srand(11);
    $methods = [new NaiveMethod, new MovingAverageMethod(4), new SeasonalNaiveMethod(4), new SeasonalNaiveMethod(20)];

    foreach (range(1, 100) as $unused) {
        $values = [];

        foreach (range(0, mt_rand(28, 90) - 1) as $i) {
            $values[] = (float) (mt_rand(0, 3) === 0 ? 0 : max(0, round(30 + 15 * sin($i / 2) + mt_rand(-10, 10))));
        }

        $expected = engineRule($values, $methods, 8);
        $chosen = (new MethodSelector)->choose($values, $methods, 8);

        expect($chosen['method']->name())->toBe($expected['method'])
            ->and($chosen['scores'])->toBe($expected['scores']);
    }
});

test('several windows pick the method that is good repeatedly, not the one lucky on the latest weeks', function () {
    // Repeating four-week pattern, then the last twelve weeks sit at 5 apart from a short run-in.
    $values = array_map(fn (int $i): float => [10.0, 20.0, 30.0, 40.0][$i % 4], range(0, 39));
    $values = array_merge($values, [10.0, 20.0, 30.0, 5.0], array_fill(0, 16, 5.0));
    $methods = [new NaiveMethod, new SeasonalNaiveMethod(4)];

    $single = (new MethodSelector)->choose($values, $methods, 8);
    $several = (new MethodSelector(3, 8, 4))->choose($values, $methods, 8);

    // Latest window: naive is exact (error 0), seasonal naive is off by 11.25 on average.
    expect($single['method']->name())->toBe('naive')
        // Three windows: seasonal naive averages (11.25 + 14.375 + 4.375) / 3 = 10, naive (0 + 29.375 + 19.375) / 3 = 16.25.
        ->and($several['method']->name())->toBe('seasonal_naive')
        ->and($several['scores']['seasonal_naive']['mae'])->toEqualWithDelta(10.0, 1e-9)
        ->and($several['scores']['naive']['mae'])->toEqualWithDelta(16.25, 1e-9)
        ->and($several['windows'])->toBe(3);
});

test('on a tie the method listed first wins', function () {
    $chosen = (new MethodSelector(3, 8, 4))->choose(array_fill(0, 60, 7.0), [new NaiveMethod, new SeasonalNaiveMethod(4)], 8);

    expect($chosen['method']->name())->toBe('naive');
});

test('a short series gets fewer and shorter windows, and one too short for the holdout is left alone', function () {
    $thirty = array_map(fn (int $i): float => (float) (20 + $i % 5), range(0, 29));
    $chosen = (new MethodSelector(3, 12, 4))->choose($thirty, [new NaiveMethod], 8);

    expect($chosen['windows'])->toBe(1)
        ->and($chosen['length'])->toBe(10)
        ->and((new MethodSelector)->choose(array_fill(0, 27, 5.0), [new NaiveMethod], 8))->toBeNull();
});

test('a method that cannot be scored on every window is not considered', function () {
    // Windows end at weeks 52, 48 and 44, so the earliest trains on 36 weeks: a 40-week season cannot be scored there.
    $chosen = (new MethodSelector(3, 8, 4))->choose(array_fill(0, 60, 7.0), [new NaiveMethod, new SeasonalNaiveMethod(40)], 8);

    expect(array_keys($chosen['scores']))->toBe(['naive']);
});

test('the selector can answer from a cache instead of calling the methods', function () {
    $calls = 0;
    $cached = function ($method, array $train, int $weeks) use (&$calls): ?array {
        $calls++;

        return array_values($method->forecast($train, $weeks));
    };

    $values = array_map(fn (int $i): float => (float) (10 + $i % 7), range(0, 59));
    $direct = (new MethodSelector(3, 8, 4))->choose($values, [new NaiveMethod], 8);
    $through = (new MethodSelector(3, 8, 4))->choose($values, [new NaiveMethod], 8, $cached);

    expect($calls)->toBe(3)
        ->and($through['scores'])->toBe($direct['scores']);
});
