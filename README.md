# AI-Powered Demand Forecasting, Inventory Optimization & Supply Chain Decision Support Platform

## Overview

This project is an MCA application for demand forecasting, inventory optimization, and supply chain decision support.

The platform will provide a full-fledged application where forecasting and optimization models operate internally as part of the overall system.

## Planned Architecture

- Laravel / PHP backend
- PostgreSQL database
- Python forecasting and analytics service
- Redis for caching and background processing
- Web-based dashboards
- Forecasting and inventory optimization workflows

## Development Status

Project initialization and development environment setup.

## Technology Stack

| Layer | Technology |
|---|---|
| Backend | Laravel / PHP |
| Database | PostgreSQL |
| Forecasting & Analytics | Python |
| Cache / Queue | Redis |
| Frontend | Laravel-based web application |
| Version Control | Git / GitHub |

# Setup

## Requirements
PHP 8.3 (with pdo_pgsql, pgsql, bcmath), Composer 2, Node 22, PostgreSQL 14,
Python 3.13 (only for the forecasting service).

## First run
1. `composer install` and `npm install`
2. `copy .env.example .env`, then `php artisan key:generate`
3. Create two PostgreSQL databases: `ai_demand_forecasting` and `ai_demand_forecasting_test`.
   Set `DB_*` in `.env`. The test database is configured in `phpunit.xml`.
4. `php artisan demo:reset` builds the schema and a complete demo, and prints a login.

## Running
Three terminals:
- `php artisan serve`
- `php artisan queue:work`  (imports and forecasts run here)
- `uvicorn app.main:app --host 127.0.0.1 --port 8001`, from `forecasting-service`
  with its venv active. Optional. Set `FORECAST_PYTHON_ENABLED=true` to use it.

## Tests
- `php artisan test`
- `pytest`, from `forecasting-service`

## Production checklist
- `APP_ENV=production`, `APP_DEBUG=false`, a new `APP_KEY`, HTTPS, `SESSION_SECURE_COOKIE=true`
- The application's database user must not have UPDATE or DELETE on `audit_logs`:
  `REVOKE UPDATE, DELETE ON audit_logs FROM <app_user>;`
- Run the queue worker under a process supervisor.
- Forecasting service, from `forecasting-service` with its venv active. It refuses to start without a token:
  ```
  $env:FORECAST_SERVICE_TOKEN = "<secret>"
  uvicorn app.main:app --host 127.0.0.1 --port 8001
  ```
  Put the same secret in Laravel's `.env` as `FORECAST_PYTHON_TOKEN`, and set `FORECAST_PYTHON_ENABLED=true`.
  For local development only, `FORECAST_SERVICE_ALLOW_NO_TOKEN=true` allows it to start unprotected.
- Never put `ANTHROPIC_API_KEY` anywhere except `.env`.
- Back up PostgreSQL, including `storage/app/private` (uploaded files).
- `php artisan demo:reset` refuses to run when `APP_ENV=production`.