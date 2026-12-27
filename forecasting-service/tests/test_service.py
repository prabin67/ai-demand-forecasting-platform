import numpy as np
import pytest
from fastapi.testclient import TestClient

from app import main
from app.main import app
from app.methods import Unavailable, arima_fourier, holt_damped, holt_winters

client = TestClient(app)


def test_holt_damped_repeats_a_constant_series():
    assert holt_damped([7.0] * 20, 3) == [7.0, 7.0, 7.0]


def test_holt_damped_continues_an_upward_trend():
    history = [5.0 + 2.0 * i for i in range(30)]

    assert holt_damped(history, 4)[0] > history[-1]


def test_forecasts_are_never_negative():
    history = list(np.linspace(30, 0, 30))

    assert min(holt_damped(history, 12)) >= 0.0


def test_arima_fourier_follows_a_yearly_cycle():
    rng = np.random.default_rng(0)
    t = np.arange(125)
    y = 20 + 10 * np.sin(2 * np.pi * t / 52) + rng.normal(0, 0.5, size=125)

    forecast = arima_fourier(list(y[:112]), 13)

    assert np.mean(np.abs(np.array(forecast) - y[112:])) < 3.0


def test_short_history_is_unavailable():
    with pytest.raises(Unavailable):
        arima_fourier([1.0] * 10, 4)

    with pytest.raises(Unavailable):
        holt_winters([1.0] * 80, 4)


def test_health_lists_methods():
    response = client.get("/health")

    assert response.status_code == 200
    assert "arima_fourier" in response.json()["methods"]


def test_short_history_returns_422_not_a_server_error():
    response = client.post(
        "/forecast",
        json={"method": "arima_fourier", "history": [1.0] * 10, "horizon": 4},
    )

    assert response.status_code == 422


def test_unknown_method_returns_404():
    response = client.post(
        "/forecast", json={"method": "magic", "history": [1.0] * 20, "horizon": 4}
    )

    assert response.status_code == 404


def test_forecast_returns_one_value_per_period():
    response = client.post(
        "/forecast",
        json={
            "method": "holt_damped",
            "history": [float(i % 7) for i in range(30)],
            "horizon": 6,
        },
    )

    assert response.status_code == 200
    assert len(response.json()["forecast"]) == 6


def test_token_is_enforced_when_configured(monkeypatch):
    monkeypatch.setenv("FORECAST_SERVICE_TOKEN", "secret")

    assert client.get("/health").status_code == 401
    assert (
        client.get("/health", headers={"X-Service-Token": "secret"}).status_code == 200
    )


def test_service_refuses_to_start_without_a_token(monkeypatch):
    monkeypatch.delenv("FORECAST_SERVICE_TOKEN", raising=False)
    monkeypatch.delenv("FORECAST_SERVICE_ALLOW_NO_TOKEN", raising=False)

    with pytest.raises(RuntimeError):
        main._require_configuration()


def test_a_wrong_token_is_rejected_and_the_right_one_accepted(monkeypatch):
    monkeypatch.setenv("FORECAST_SERVICE_TOKEN", "secret")

    assert (
        client.get("/health", headers={"X-Service-Token": "wrong"}).status_code == 401
    )
    assert (
        client.get("/health", headers={"X-Service-Token": "secret"}).status_code == 200
    )
