import numpy as np
import pytest

from app.methods import METHODS, Unavailable, gradient_boosting


def seasonal_weeks(count, seed=11):
    """Demand with a trend, a yearly pattern and some noise."""
    rng = np.random.default_rng(seed)
    t = np.arange(count)
    base = (
        50 + 0.1 * t + 20 * np.sin(2 * np.pi * t / 52) + 8 * np.cos(4 * np.pi * t / 52)
    )

    return [float(v) for v in np.maximum(0, np.round(base + rng.normal(0, 6, count)))]


def test_it_is_one_of_the_methods_the_service_offers():
    assert METHODS["gradient_boosting"] is gradient_boosting


def test_it_gives_one_value_per_week_and_never_a_negative_one():
    forecast = gradient_boosting(seasonal_weeks(104), 12)

    assert len(forecast) == 12
    assert all(isinstance(v, float) and np.isfinite(v) and v >= 0 for v in forecast)


def test_the_same_history_always_gives_the_same_forecast():
    history = seasonal_weeks(104)

    assert gradient_boosting(history, 8) == gradient_boosting(history, 8)


def test_it_needs_a_year_of_history():
    with pytest.raises(Unavailable):
        gradient_boosting(seasonal_weeks(51), 4)

    assert len(gradient_boosting(seasonal_weeks(52), 4)) == 4


def test_a_constant_series_is_simply_repeated():
    assert gradient_boosting([5.0] * 60, 3) == [5.0, 5.0, 5.0]


def test_it_cannot_scale_a_series_whose_average_is_not_positive():
    with pytest.raises(Unavailable):
        gradient_boosting([-5.0] * 30 + [0.0] * 30, 3)


def test_it_follows_a_yearly_pattern():
    series = seasonal_weeks(104 + 8)
    train, actual = series[:104], np.array(series[104:])

    forecast = np.array(gradient_boosting(train, 8))
    wape = np.abs(forecast - actual).sum() / actual.sum()

    # The noise alone keeps a perfect model near 8%; repeating the last week gives about 11%.
    assert wape < 0.15


def test_the_size_of_the_numbers_does_not_change_the_forecast():
    small = seasonal_weeks(80)
    large = [v * 1000 for v in small]

    np.testing.assert_allclose(
        gradient_boosting(large, 4),
        np.array(gradient_boosting(small, 4)) * 1000,
        rtol=1e-6,
    )


def test_mostly_empty_weeks_do_not_collapse_to_a_forecast_of_zero():
    rng = np.random.default_rng(3)
    weeks = np.where(rng.random(104) < 0.65, 0, rng.integers(1, 9, 104)).astype(float)

    forecast = gradient_boosting([float(v) for v in weeks], 8)

    assert np.mean(forecast) > 0.5 * weeks.mean()


def test_one_spike_week_does_not_drag_the_forecast():
    rng = np.random.default_rng(5)
    weeks = [float(v) for v in np.round(30 + rng.normal(0, 3, 80))]
    weeks[40] = 600.0

    forecast = gradient_boosting(weeks, 8)

    assert max(forecast) < 60
