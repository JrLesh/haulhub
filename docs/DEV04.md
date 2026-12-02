# HH-DEV04 — PostgreSQL Database & Laravel Migrations v0.4.0

Source: HH-DB-001 Database Engineering Pack v1.0, `01_schema.sql` and `05_smoke_tests.sql` (already under `docs/database/` in the master project). The original 37 business tables, 319 columns, 82 foreign keys, PostgreSQL constraints, indexes, four functions, ten triggers and finance view are retained. Only the outer BEGIN/COMMIT and extension placement are adapted for Laravel. No new Composer dependency, frontend change, .env file or seed account is included.

## Design decision: schema boundaries

Keep the existing `public` Laravel tables and default search path. The `haulhub` namespace contains all business tables including UUID `haulhub.users` (the intended sole business identity store). `public.users` is an unused framework scaffold in DEV04, not another supported identity store. Do not register or authenticate users against it. No existing rows are migrated, modified or deleted. DEV05 must bind the auth provider/model explicitly to `haulhub.users`, map `password_hash` and `full_name`, configure UUID keys and timestamps, and reconcile Laravel's bigint `public.sessions.user_id` before using database-backed authenticated sessions. Password resets, role seeds, and any necessary treatment of the unused scaffold are also DEV05 decisions. Use schema-qualified application table names (e.g. `haulhub.loads`), not a global `haulhub,public` search path. This differs from the suggested global search path in HH-DB-001 to avoid resolving the wrong users or framework tables. Namespace separation is not tenant isolation.

## Install from Windows PowerShell

Commit DEV03 first. Stop the Laravel server. Start Docker Desktop and ensure PostgreSQL is healthy (`docker compose up -d --wait postgres` from project root). The frontend may remain running. Extract the ZIP to `Downloads/HaulHub_DEV04_Database_Update` (flat archive). From the master root:

```powershell
$update = "$env:USERPROFILE\Downloads\HaulHub_DEV04_Database_Update"
Test-Path "$update\Install-DEV04.ps1"
powershell.exe -NoProfile -ExecutionPolicy Bypass -File "$update\Install-DEV04.ps1" -ProjectRoot (Get-Location).Path
```

Read the provided script before executing; execution policy applies only to that new PowerShell process. It performs a two-pass file-by-file merge and refuses differing existing files. It never runs SQL. If it reports a conflict, stop. Keep .env files private. From `backend`:

```powershell
php artisan config:clear
php artisan env
php artisan migrate
php artisan migrate:status
```

Confirm local environment, PostgreSQL 16+, and expected `haulhub_dev` connection before migration; do not use --force. The timestamped migration wraps the original DDL in Laravel's PostgreSQL transaction; requires `public` as current schema and refuses a pre-existing `haulhub` namespace. `btree_gist` must be available in `public` and installable by the local migration account. No global search-path changes. Migration is intentionally forward-only: `down()` refuses to drop the business schema. Do not run `migrate:fresh`, `db:wipe`, `migrate:reset`, manual schema import, or Docker volume removal. If migration fails, inspect the first error; the transaction should roll back DDL. If schema exists without a recorded migration, investigate; do not drop it.

## Necessary verification (only empty local business database)

From root, run:

```powershell
Get-Content -Raw .\docs\dev04\verify-and-smoke.sql | docker compose exec -T postgres psql -X -U haulhub_dev -d haulhub_dev -v ON_ERROR_STOP=1
if ($LASTEXITCODE -ne 0) { throw 'DEV04 database verification failed' }
```

The script checks exact business table names, column/FK/trigger/function counts, finance view, extension and public framework table existence, refuses populated business tables, then executes the original synthetic smoke suite in a transaction that rolls back. Do not run on production or populated data. Use a disposable DB for subsequent tests. It verifies database constraints, not application authorisation or parallel booking concurrency. Expected PASS notices and ROLLBACK. No permanent accounts or loads are inserted. Restart Laravel using `php artisan serve --host=127.0.0.1 --port=8000` from backend. DEV03 readiness still checks connection only. No API changes.

## Commit

From root review `git status --short`, stage only `backend/database/migrations/2026_11_30_000001_create_haulhub_business_schema.php`, `backend/database/migrations/sql/haulhub_v1.sql`, `docs/DEV04.md`, `docs/dev04/verify-and-smoke.sql`. Review `git --no-pager diff --cached --name-only`, then commit and push existing main branch. Do not stage environment credentials. The SQL file in the migration directory is the immutable executable baseline; `docs/database/01_schema.sql` remains historical design reference, not a second installation step. Subsequent changes use new migrations.

## QA and limitations

PHP lint, source-to-migration SQL comparison, static object count checks and ZIP integrity are performed in preparation. No PostgreSQL server, Composer or Laravel vendor tree is available in the preparation environment; live DDL and the smoke suite must be verified locally. No RLS, runtime DB role separation, authorisation policies, live payments, concurrency tests, or production readiness certification. Business records remain disconnected from the React demonstration state until integration milestones. Scope and commercial decisions remain as specified in the original engineering pack.
