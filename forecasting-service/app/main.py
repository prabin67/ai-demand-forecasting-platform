import hmac
import os

from fastapi import Depends, FastAPI, Header, HTTPException
from pydantic import BaseModel, Field

from app.methods import METHODS, Unavailable


def _require_configuration() -> None:
    """Refuse to start without a token, unless explicitly running unprotected for local development."""
    if os.environ.get("FORECAST_SERVICE_TOKEN"):
        return

    if os.environ.get("FORECAST_SERVICE_ALLOW_NO_TOKEN") == "true":
        return

    raise RuntimeError(
        "FORECAST_SERVICE_TOKEN is not set. Set it, or set "
        "FORECAST_SERVICE_ALLOW_NO_TOKEN=true for local development only."
    )


_require_configuration()

app = FastAPI(title="ForeSight forecasting service")


def check_token(x_service_token: str | None = Header(default=None)) -> None:
    """Every request must carry the token when one is configured."""
    expected = os.environ.get("FORECAST_SERVICE_TOKEN")

    if expected and not hmac.compare_digest(x_service_token or "", expected):
        raise HTTPException(status_code=401, detail="Invalid service token.")


class ForecastRequest(BaseModel):
    method: str
    history: list[float] = Field(min_length=1, max_length=2000)
    horizon: int = Field(ge=1, le=104)


@app.get("/health", dependencies=[Depends(check_token)])
def health():
    return {"status": "ok", "methods": sorted(METHODS)}


@app.post("/forecast", dependencies=[Depends(check_token)])
def forecast(request: ForecastRequest):
    function = METHODS.get(request.method)

    if function is None:
        raise HTTPException(status_code=404, detail=f"Unknown method: {request.method}")

    try:
        values = function(request.history, request.horizon)
    except Unavailable as error:
        raise HTTPException(status_code=422, detail=str(error)) from error

    return {"method": request.method, "forecast": values}
