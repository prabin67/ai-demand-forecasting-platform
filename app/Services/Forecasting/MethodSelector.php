<?php

namespace App\Services\Forecasting;

use App\Services\Forecasting\Methods\ForecastMethod;
use App\Services\Forecasting\Methods\MethodUnavailable;
use Closure;

/**
 * Chooses one forecasting method for one product by how well each did on weeks
 * it had not seen.
 *
 * A window is a stretch of weeks the method must forecast from the weeks
 * before it. The windows end just before the latest $holdout weeks, which stay
 * untouched so the caller can still measure the chosen method on them. With one
 * window as long as the holdout this is the rule the forecast run has always
 * used. With several windows a method must do well repeatedly, not once.
 *
 * A method is only considered when it can be scored on every window. Its score
 * is the mean absolute error over the windows, and on a tie the method listed
 * first wins, so list the simplest first.
 *
 * @phpstan-type Score array{mae: float, wape: float|null, bias: float}
 */
final class MethodSelector
{
    /** Training weeks the earliest window needs before it. */
    public const MIN_TRAIN = 12;

    /**
     * @param  int  $windows  how many windows to score on, at most
     * @param  int|null  $length  weeks per window; null means as long as the holdout
     * @param  int  $step  weeks between the ends of two windows
     */
    public function __construct(
        public readonly int $windows = 1,
        public readonly ?int $length = null,
        public readonly int $step = 4,
    ) {}

    /** A short name for a rule, such as "3x12": three windows of twelve weeks. */
    public function label(int $holdout): string
    {
        return $this->windows.'x'.($this->length ?? $holdout);
    }

    /**
     * A series too short for the wanted windows gets shorter or fewer ones, down
     * to a single window of $holdout weeks, so nothing is skipped that the single
     * window rule would have kept. Below that there is nothing to score on.
     *
     * @param  array<int, float>  $values  weekly demand, oldest first
     * @param  array<ForecastMethod>  $methods  simplest first
     * @param  (Closure(ForecastMethod, array<int, float>, int): (array<int, float>|null))|null  $forecast  null means call the method directly; a caller that asks the same question many times can answer from a cache
     * @return array{method: ForecastMethod, scores: array<string, Score>, windows: int, length: int}|null
     */
    public function choose(array $values, array $methods, int $holdout, ?Closure $forecast = null): ?array
    {
        $values = array_values($values);
        $count = count($values);

        $wanted = $this->length ?? $holdout;
        $length = min($wanted, $count - $holdout - self::MIN_TRAIN);

        // Never judge on less than the single window rule would. A series too short
        // for that is left to the caller to skip, as the forecast run always has.
        if ($length < min($wanted, $holdout)) {
            return null;
        }

        $step = max(1, $this->step);
        $windows = min(max(1, $this->windows), intdiv($count - $holdout - $length - self::MIN_TRAIN, $step) + 1);

        $slices = [];

        for ($i = 0; $i < $windows; $i++) {
            $end = $count - $holdout - $i * $step;
            $slices[] = [
                array_slice($values, 0, $end - $length),
                array_slice($values, $end - $length, $length),
            ];
        }

        $forecast ??= static function (ForecastMethod $method, array $train, int $weeks): ?array {
            try {
                return array_values($method->forecast($train, $weeks));
            } catch (MethodUnavailable) {
                return null;
            }
        };

        $winner = null;
        $winnerError = INF;
        $scores = [];

        foreach ($methods as $method) {
            $errors = [];
            $biases = [];
            $absolute = 0.0;
            $demand = 0.0;

            foreach ($slices as [$train, $actual]) {
                if (count($train) < $method->minimumHistory()) {
                    continue 2;
                }

                $predicted = $forecast($method, $train, $length);

                if ($predicted === null) {
                    continue 2;
                }

                $errors[] = ForecastAccuracy::mae($actual, $predicted);
                $biases[] = ForecastAccuracy::bias($actual, $predicted);
                $absolute += ForecastAccuracy::absoluteError($actual, $predicted);
                $demand += array_sum($actual);
            }

            $error = array_sum($errors) / count($errors);

            $scores[$method->name()] = [
                'mae' => round($error, 3),
                'wape' => $demand > 0 ? round($absolute / $demand, 4) : null,
                'bias' => round(array_sum($biases) / count($biases), 3),
            ];

            // Strictly lower, so on a tie the simpler method listed first keeps the win.
            if ($error < $winnerError) {
                $winner = $method;
                $winnerError = $error;
            }
        }

        if ($winner === null) {
            return null;
        }

        return [
            'method' => $winner,
            'scores' => $scores,
            'windows' => $windows,
            'length' => $length,
        ];
    }
}
