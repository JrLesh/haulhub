# HH-DEV03 — Laravel Backend Foundation v0.3.0

Backend-only overlay for HaulHub Engineering Foundation v1.0 with DEV02 installed. PHP 8.5 / Laravel 13 target. No Composer packages, migrations, database changes, frontend changes or environment files are included. Existing `/up`, web routes, Git history and Laravel app key must be retained.

## Install (Windows PowerShell)

1. Commit any outstanding DEV02 changes separately after reviewing them. Stop the Laravel server with Ctrl+C; leave Docker running. Start PostgreSQL from the master repository if needed (`docker compose up -d --wait postgres`).
2. Extract the ZIP into `Downloads/HaulHub_DEV03_Backend_Update`. Archive contents are flat at the root (`backend/`, `docs/`). From your master repository:

```powershell
$update = "$env:USERPROFILE\Downloads\HaulHub_DEV03_Backend_Update"
if (!(Test-Path "$update\backend\routes\api.php")) { throw "Check extracted update path" }
if (!(Test-Path .\backend\artisan)) { throw "Run from the HaulHub master repository" }
```

3. Preflight existing files; this release should add new files only. If any conflicts appear, stop and review instead of overwriting.

```powershell
$files = Get-ChildItem "$update\backend","$update\docs" -File -Recurse
$conflicts = @($files | Where-Object { Test-Path (Join-Path (Get-Location).Path $_.FullName.Substring($update.Length + 1)) })
if ($conflicts.Count -gt 0) { $conflicts | Select-Object FullName; throw "Existing files need review" }
Copy-Item "$update\backend\*" -Destination .\backend -Recurse
Copy-Item "$update\docs\*" -Destination .\docs -Recurse
```

4. Open `backend/bootstrap/app.php`. Add the following named argument inside the existing `->withRouting(...)` call (only if the `api:` argument is not already present):

```php
api: __DIR__.'/../routes/api.php',
```

Inside the existing `->withExceptions(function (Exceptions $exceptions): void { ... })` callback, add the following line **at the end**, or replace the stock `shouldRenderJsonWhen` callback with it. Preserve unrelated customisation. Do not add another `withExceptions` callback. If custom `respond()` logic already exists, merge it deliberately instead of overwriting it.

```php
\App\Support\Http\ApiExceptions::configure($exceptions);
```

Do not replace `bootstrap/app.php` wholesale. Default routing will prefix `routes/api.php` with `/api`; the included route file adds `/v1`. No `install:api` needed yet; Sanctum and authentication belong to DEV05.

5. From `backend/` run `php artisan config:clear`, `php artisan env`. Confirm local, not production. If necessary set `APP_ENV=local`, `APP_DEBUG=true` in `backend/.env`, clear config again. Never disclose `.env` or change `APP_KEY`. If the shell overrides APP_ENV, resolve that override before continuing.
6. Run `php artisan test --filter=HaulHubFoundationTest`. The six tests use mocked database readiness and do not run migrations. No `RefreshDatabase` trait is used. Run `php artisan serve --host=127.0.0.1 --port=8000` after tests pass.
7. From another PowerShell terminal execute `Invoke-RestMethod http://127.0.0.1:8000/api/v1/ready | ConvertTo-Json -Depth 5`. Expect `data.status=ready`, `data.checks.database=ok` and a request ID. If 503, check Docker and Laravel's existing database settings; do not reset the database. If 404, check the route registration in bootstrap/app.php. `php artisan route:list --path=api/v1` is useful only if debugging routing.
8. Commit reviewed backend files plus `docs/DEV03.md` and `docs/haulhub-api-v1.json` and `docs/DEV03-QA.md`. Inspect staged names, ensure no `.env`, vendor or unrelated changes, then push to existing main branch.

## API contracts

| Method/path | Success | Failure |
|---|---|---|
| GET /up | Laravel framework boot check (existing) | Framework default |
| GET /api/v1/health | 200, service/status/api_version | Standard API error |
| GET /api/v1/ready | 200, status ready, checks.database ok | 503 DATABASE_UNAVAILABLE for a DB connection/query failure |

API successes: `{ "data": {...}, "meta": {"request_id": "UUID"} }`. API errors: `{ "error": {"code": "NOT_FOUND", "message": "API resource not found."}, "meta": {"request_id": "UUID"} }`. Validation exceptions may include `error.details` keyed by field. The response header `X-Request-ID` matches the body. No exception stack or database credentials are returned in versioned API errors. Protocol headers Allow, Retry-After and WWW-Authenticate are preserved when present. No-store prevents caching of these responses.

`DatabaseHealth` runs a read-only `SELECT 1` against Laravel's configured default database. It does not verify migrations, schema readiness, queue processing or external systems. DB exceptions of PDOException type (including Laravel QueryException) yield 503; unrelated unexpected errors yield sanitised 500. Logs record a generic probe failure and exception class, not the SQL/error message. Request IDs are generated server-side, not accepted from clients.

## Architecture

- `app/Domain/System/DatabaseHealth.php`: infrastructure readiness service.
- `app/Http/Controllers/Api/V1/HealthController.php`: HTTP boundary.
- `app/Http/Middleware/AssignRequestId.php`: correlation and no-store.
- `app/Support/Http/ApiResponse.php`: response envelope.
- `app/Support/Http/ApiExceptions.php`: error normalisation through Laravel's exception responder.
- `routes/api.php`: versioned public read-only endpoints.
- `config/cors.php`: local origins only, GET/HEAD/OPTIONS, no cookies, no wildcard origin. Production origins intentionally empty. CORS is not authorisation.
- `tests/Feature/HaulHubFoundationTest.php`: mocked feature coverage.

Future domains Identity, Organisations, Marketplace, Quotations, Bookings, Fleet, Shipments, Brokerage, Administration will be added with their actual functionality; no empty placeholder controllers or publicly exposed business endpoints. DEV04 reconciles the schema with existing Laravel migrations. DEV05 introduces authenticated access, CSRF/session rules and rate limits. Production readiness probes must be protected at the infrastructure layer and rate-limited appropriately; do not expose this local server publicly.

Existing React DEV02 uses Vite's `/up` proxy and is unchanged. New endpoints can be consumed directly from allowed local Vite origins, but no React readiness UI has been wired up. Business records remain simulated.

## References
- https://laravel.com/docs/13.x/routing
- https://laravel.com/docs/13.x/errors
- https://laravel.com/docs/13.x/http-tests
