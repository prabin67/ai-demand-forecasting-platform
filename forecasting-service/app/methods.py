import functools
import warnings

import numpy as np
from sklearn.ensemble import GradientBoostingRegressor
from statsmodels.tsa.holtwinters import ExponentialSmoothing
from statsmodels.tsa.statespace.sarimax import SARIMAX

SEASON = 52
FOURIER_TERMS = 3

# Gradient boosting: which past weeks the model sees when it predicts the next one.
BOOST_LAGS = (1, 2, 3, 4, 8)
BOOST_SPAN = 13


class Unavailable(Exception):
    """The method cannot produce a forecast for this series."""


def _guard(function):
    @functools.wraps(function)
    def wrapper(history, horizon):
        try:
            with warnings.catch_warnings():
                warnings.simplefilter("ignore")
                return function(history, horizon)
        except Unavailable:
            raise
        except Exception as error:
            raise Unavailable(
                f"{function.__name__} could not be fitted: {error}"
            ) from error

    return wrapper


def _finish(values, horizon):
    out = np.asarray(values, dtype=float)

    if out.shape != (horizon,) or not np.all(np.isfinite(out)):
        raise Unavailable("The model produced no usable forecast.")

    # Demand cannot be negative.
    return [float(max(0.0, v)) for v in out]


def _flat(y, horizon):
    """A constant series has nothing to model; repeat it."""
    return [float(y[-1])] * horizon


@_guard
def holt_damped(history, horizon):
    if len(history) < 12:
        raise Unavailable("Needs at least 12 weeks of history.")

    y = np.asarray(history, dtype=float)

    if np.ptp(y) == 0:
        return _flat(y, horizon)

    fit = ExponentialSmoothing(
        y, trend="add", damped_trend=True, initialization_method="estimated"
    ).fit()

    return _finish(fit.forecast(horizon), horizon)


@_guard
def holt_winters(history, horizon):
    if len(history) < 2 * SEASON:
        raise Unavailable(
            f"Needs at least {2 * SEASON} weeks (two full years) of history."
        )

    y = np.asarray(history, dtype=float)

    if np.ptp(y) == 0:
        return _flat(y, horizon)

    fit = ExponentialSmoothing(
        y,
        trend="add",
        damped_trend=True,
        seasonal="add",
        seasonal_periods=SEASON,
        initialization_method="heuristic",
    ).fit()

    return _finish(fit.forecast(horizon), horizon)


def _fourier(t, terms=FOURIER_TERMS):
    columns = []

    for j in range(1, terms + 1):
        columns.append(np.sin(2 * np.pi * j * t / SEASON))
        columns.append(np.cos(2 * np.pi * j * t / SEASON))

    return np.column_stack(columns)


@_guard
def arima_fourier(history, horizon):
    if len(history) < SEASON:
        raise Unavailable(f"Needs at least {SEASON} weeks of history.")

    y = np.asarray(history, dtype=float)

    if np.ptp(y) == 0:
        return _flat(y, horizon)

    n = len(y)

    model = SARIMAX(y, exog=_fourier(np.arange(n)), order=(1, 0, 1), trend="c")
    fit = model.fit(disp=False, maxiter=200)

    forecast = fit.forecast(steps=horizon, exog=_fourier(np.arange(n, n + horizon)))

    return _finish(forecast, horizon)


def _boost_features(values, t):
    """What the model sees about week `t`, using only weeks before it."""
    row = [values[t - lag] for lag in BOOST_LAGS]

    row.append(float(np.mean(values[t - 4 : t])))
    row.append(float(np.mean(values[t - BOOST_SPAN : t])))

    # Where in the year the week falls, so it can learn a yearly pattern.
    for k in (1, 2):
        row.append(float(np.sin(2 * np.pi * k * t / SEASON)))
        row.append(float(np.cos(2 * np.pi * k * t / SEASON)))

    return row


@_guard
def gradient_boosting(history, horizon):
    """
    Machine learning: a gradient-boosted tree model learns, from this product's own
    history, how next week's demand follows from the last few weeks and the time of
    year. It forecasts one week, then feeds that forecast back in for the next.

    Demand is divided by its average first, so the same settings suit a product that
    sells 3 a week and one that sells 3,000. The model is fitted the same way every
    time (no random choices), so the same history always gives the same forecast.
    """
    if len(history) < SEASON:
        raise Unavailable(f"Needs at least {SEASON} weeks of history.")

    y = np.asarray(history, dtype=float)

    if np.ptp(y) == 0:
        return _flat(y, horizon)

    scale = float(np.mean(y))

    if scale <= 0:
        raise Unavailable("Average demand is not positive.")

    z = y / scale
    start = BOOST_SPAN

    rows = np.array([_boost_features(z, t) for t in range(start, len(z))])

    # A spike week should not drag the forecast, so the model usually ignores extreme
    # misses (huber). When most weeks sell nothing, that would learn "always zero",
    # so it aims at the average instead.
    mostly_zero = float(np.mean(y == 0)) >= 0.5

    model = GradientBoostingRegressor(
        loss="squared_error" if mostly_zero else "huber",
        n_estimators=150,
        learning_rate=0.05,
        max_depth=3,
        min_samples_leaf=4,
        subsample=1.0,
        random_state=0,
    )
    model.fit(rows, z[start:])

    known = list(z)
    out = []

    for _ in range(horizon):
        features = np.array([_boost_features(known, len(known))])
        step = max(0.0, float(model.predict(features)[0]))
        known.append(step)
        out.append(step * scale)

    return _finish(out, horizon)


METHODS = {
    "holt_damped": holt_damped,
    "holt_winters": holt_winters,
    "arima_fourier": arima_fourier,
    "gradient_boosting": gradient_boosting,
}
