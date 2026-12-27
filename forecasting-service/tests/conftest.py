import os

# Tests run without a token unless a test sets one itself.
os.environ.setdefault("FORECAST_SERVICE_ALLOW_NO_TOKEN", "true")
