import functools
import warnings

import numpy as np
from statsmodels.tsa.holtwinters import ExponentialSmoothing
from statsmodels.tsa.statespace.sarimax import SARIMAX

SEASON = 52
FOURIER_TERMS = 3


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
            raise Unavailable(f"{function.__name__} could not be fitted: {error}") from error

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
        raise Unavailable(f"Needs at least {2 * SEASON} weeks (two full years) of history.")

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


METHODS = {
    "holt_damped": holt_damped,
    "holt_winters": holt_winters,
    "arima_fourier": arima_fourier,
}