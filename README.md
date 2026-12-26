# ForeSight

**AI-Powered Demand Forecasting, Inventory Optimization & Supply Chain Decision Support Platform**

ForeSight is a multi-tenant web application that helps a business decide *what to reorder, how much, and when*. A user imports sales history, the application forecasts demand, recommends reorders, explains each recommendation in plain language, turns approved recommendations into purchase orders, and keeps an audit trail of every important action.

The forecasting models are an implementation detail. The product is the application around them: the stock ledger, the workflow, the permissions and the audit trail.

MCA final-year project by Prabin Rajbanshi.

## What it does

1. **Catalogue and suppliers**: products, categories, suppliers (with lead times, minimum order quantities and order multiples per product) and warehouses.
2. **Stock ledger**: every stock change is an append-only movement. Balances are derived from it, and stock can also be adjusted manually.
3. **Data import**: sales history is imported from CSV with column mapping. Bad rows are skipped and reported, not silently dropped.
4. **Forecasting**: weekly demand forecasts per product, run in the background.
5. **Reorder recommendations**: for each product, a reorder point, an order quantity and a stock-risk classification, with a what-if screen for service level, lead time and demand changes.
6. **AI explanations (optional)**: a plain-language explanation of why a recommendation was made.
7. **Purchase orders**: approved recommendations become purchase orders that can be sent, received (which updates stock) or cancelled.
8. **Administration**: users, roles and permissions per organization, and an audit log.

## How it works

From sales history to purchase order:

```mermaid
flowchart LR
    A["Sales history CSV"] --> B["Import<br/>validated row by row"]
    B --> C[("Stock ledger<br/>append-only movements")]
    C --> D["Weekly demand series"]
    D --> E["Forecast engine<br/>several methods compete"]
    E --> F["Reorder planner<br/>reorder point and order quantity"]
    F --> G["Recommendations<br/>explained, with what-if"]
    G -->|approve| H["Purchase order"]
    H -->|receive| C
```

System components:

```mermaid
flowchart LR
    U["Browser"] --> L["Laravel app<br/>Livewire and Flux UI<br/>queue worker"]
    L --> P[("PostgreSQL")]
    L -.->|"optional, token protected"| S["Python forecasting service<br/>FastAPI and statsmodels"]
    L -.->|"optional"| X["Anthropic API<br/>explanations"]
```

### Forecasting

- Built-in PHP methods: naive, seasonal naive, moving average and exponential smoothing.
- An optional Python service adds damped Holt, Holt-Winters, ARIMA with Fourier terms (statsmodels) and a gradient-boosted tree model (scikit-learn). If it is switched off or unavailable, the PHP methods are used.
- Each method is scored on 3 windows of 12 weeks, 4 weeks apart, all before the latest 8 weeks. The method with the lowest mean absolute error is kept for that product. The accuracy shown on screen is measured on the latest 8 weeks, which play no part in that choice.

### Inventory logic

- Reorder point and order quantity come from forecast demand, a target service level, lead time and lead-time variability, and the supplier's minimum order quantity and order multiple.
- Quantity on order includes purchase orders that are still drafts, so the same need is not ordered twice.
- Stock movements take a PostgreSQL advisory lock per product and warehouse, so concurrent changes cannot make a balance drift. Starting a forecast takes a lock per organization, so two runs cannot start at once.

### AI explanations

When enabled, the Anthropic API writes a short explanation of a recommendation from facts the application has already calculated. A guard checks the numbers in the generated text against those facts. Without an API key, or when the feature is off, a template writer produces the explanation instead. The feature is off by default.

### Access control and security

- Every organization's data is isolated. Records of another organization cannot be opened, edited or deleted.
- Roles are defined per organization from 19 permissions in 8 groups (catalogue, supply, inventory, data, forecasting, replenishment, purchasing and administration). The Owner role is locked, and a user cannot manage someone with more access than they have.
- Two-factor authentication is available in the user's security settings.
- Uploaded import files are validated before they are processed.
- The audit log is append-only. See the production checklist for the database permission that enforces it.
- The Python service refuses to start without a shared token.

## Technology

| Layer | Technology |
|---|---|
| Backend | Laravel 13, PHP 8.3 |
| Interface | Livewire 4, Flux UI, Tailwind CSS |
| Database | PostgreSQL 14 or newer |
| Background jobs | Laravel queue, database driver |
| Forecasting service | Python 3.13, FastAPI, statsmodels |
| AI explanations | Anthropic API (optional) |
| Tests | Pest (PHP), pytest (Python) |
| CI | GitHub Actions |

## Setup

### Requirements

PHP 8.3 (with `pdo_pgsql`, `pgsql`, `bcmath`, `mbstring`, `intl`), Composer 2, Node 22, PostgreSQL 14, and Python 3.13 (only for the forecasting service).

### First run

1. `composer install`, then `npm install` and `npm run build`
2. `copy .env.example .env` (Windows) or `cp .env.example .env`, then `php artisan key:generate`
3. Create two PostgreSQL databases: `ai_demand_forecasting` and `ai_demand_forecasting_test`.
   In `.env`, set `DB_CONNECTION=pgsql` and the `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME` and `DB_PASSWORD` values. The test database is configured in `phpunit.xml`.
4. `php artisan demo:reset` builds the schema and a complete demo, and prints a login. It wipes the database, and it refuses to run when `APP_ENV=production`. To get exactly the same data every time, give it an end date, for example `php artisan demo:reset --end=2026-12-20`. Use a Sunday, so the last week of history is complete.

### Optional: the Python forecasting service

```
cd forecasting-service
python -m venv .venv
.\.venv\Scripts\Activate.ps1        # Linux/macOS: source .venv/bin/activate
pip install -r requirements.txt
```

### Running

Three terminals:

- `php artisan serve`
- `php artisan queue:work` (imports and forecasts run here)
- `uvicorn app.main:app --host 127.0.0.1 --port 8001`, from `forecasting-service` with its venv active. Optional. Set `FORECAST_PYTHON_ENABLED=true` to use it.

## Tests and checks

| Check | Command |
|---|---|
| PHP tests | `php artisan test` |
| Python tests | `pytest`, from `forecasting-service` |
| Code style (PHP) | `composer lint:check` (fix with `composer lint`) |
| Static analysis (PHP) | `vendor/bin/phpstan analyse --memory-limit=1G` |
| Lint (Python) | `ruff check app tests`, from `forecasting-service` |
| Dependency audit | `composer audit --locked`, `npm audit --omit=dev`, `pip-audit -r forecasting-service/requirements.txt` |

GitHub Actions runs all of these on every push. The audits run as their own job, so a newly published advisory shows up separately from test results.

PHPStan runs at level 7 against a baseline (`phpstan-baseline.neon`) that records the findings that existed when it was introduced. New findings fail the build. Most baseline entries are missing generic annotations on model relationships.

## Production checklist

- `APP_ENV=production`, `APP_DEBUG=false`, a new `APP_KEY`, HTTPS, `SESSION_SECURE_COOKIE=true`
- The application's database user must not have UPDATE or DELETE on `audit_logs`:
  `REVOKE UPDATE, DELETE ON audit_logs FROM <app_user>;`
- Run the queue worker under a process supervisor.
- Forecasting service, from `forecasting-service` with its venv active. It refuses to start without a token:
  ```
  $env:FORECAST_SERVICE_TOKEN = "<secret>"       # Linux/macOS: export FORECAST_SERVICE_TOKEN="<secret>"
  uvicorn app.main:app --host 127.0.0.1 --port 8001
  ```
  Put the same secret in Laravel's `.env` as `FORECAST_PYTHON_TOKEN`, and set `FORECAST_PYTHON_ENABLED=true`.
  For local development only, `FORECAST_SERVICE_ALLOW_NO_TOKEN=true` allows it to start unprotected.
- Never put `ANTHROPIC_API_KEY` anywhere except `.env`.
- Back up PostgreSQL, including `storage/app/private` (uploaded files).

## Known limitations

- The bulk sales importer inserts ledger rows without taking the stock lock. A stock count made while an import is running can be a few rows behind until the import finishes.
- Seven npm advisories remain in the `vite-plus` build toolchain, which is a development tool and is not shipped. They are excluded from the production audit and deferred, because the only fix is a breaking major upgrade.
- The PHPStan baseline hides existing findings. Some are false positives where PHPStan does not apply model casts, but the baseline could also hide a real problem of the same kind.

## Use of AI assistance

This project was built with substantial help from an AI assistant, Claude (Anthropic). I used it throughout development to discuss design choices, to draft and revise code and tests, to review my work and to help write documentation. Because of this, some commits are large.

I directed the work, ran and tested the changes on my own machine, and I am responsible for the project. Feedback from my mentor's review was addressed one item at a time, each in its own commit, with the tests and the checks above passing.

Separately, the application itself can call the Claude API to explain reorder recommendations. That is a product feature, off by default, and not part of how the software was built.

## Evaluation on real data

The platform was also tested on real transactions: the UCI "Online Retail II" dataset
(a UK online gift-ware wholesaler, Dec 2009 to Dec 2011). Cancellations were netted
against sales, non-product codes and zero-price rows removed, and the 100 products with
sales in at least 70% of 104 whole weeks were kept (`tools/prepare_online_retail.py`,
`php artisan retail:load`).

Rolling-origin backtest, 10 origins, 12 weeks ahead, 1,000 forecasts:

| Method | WAPE | MASE |
|---|---|---|
| exponential smoothing (best single) | 57.0% | 0.74 |
| moving average | 58.6% | 0.76 |
| app selection, 3 windows x 12 weeks | 61.6% | 0.79 |
| gradient boosting (machine learning) | 64.9% | 0.82 |
| arima_fourier | 69.7% | 0.90 |
| seasonal naive | 83.1% | 1.06 |

Real weekly demand per product is lumpy, so errors are far larger than on the synthetic
demo data. Seasonal methods do not help with only two years of history, and Holt-Winters
needs more than 104 weeks. The 80% interval covers about 78% of actual weeks.
Gradient boosting, the machine-learning method, beats naive, seasonal naive and ARIMA here but not
the simple smoothing methods, and the selection rule picks it for only 4% of products. It is tested
the same way as every other method and is used only where it wins.

Data: Chen, D. (2012). Online Retail II [Dataset]. UCI Machine Learning Repository.
Licence: CC BY 4.0.

See [docs/limitations.md](docs/limitations.md) for what the results do and do not show.