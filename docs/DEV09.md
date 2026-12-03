# HH-DEV09 | Transactional Booking Engine v0.9.0

## Scope and prerequisites
DEV08 committed, Laravel working, PostgreSQL healthy, existing `haulhub_dev` and dedicated `haulhub_test` databases. Backend-only incremental update. No Composer or npm dependencies added. No data reset. Only synthetic local/testing awards are enabled until commercial pricing, VAT, terms and production controls are approved. Do not use real customer freight.

## Installation (Windows PowerShell)
Close previous testing terminal; stop the Laravel development server. From a new normal PowerShell terminal:

```powershell
cd "$env:USERPROFILE\Downloads\HaulHub_Engineering_Foundation_v1.0"
git status --short
docker compose up -d --wait postgres
$update = "$env:USERPROFILE\Downloads\HaulHub_DEV09_Booking_Update"
Test-Path "$update\Install-DEV09.ps1"
```

Use a clean Git working tree and proceed only if path is True. Review installer. Run:

```powershell
powershell.exe -NoProfile -ExecutionPolicy Bypass -File "$update\Install-DEV09.ps1" -ProjectRoot (Get-Location).Path
```

It preflights all files and refuses differing existing files. It does not edit the environment, register routes or run migrations. Add exactly once to the bottom of `backend/routes/api.php` (preserve other routes):

```php
require __DIR__.'/bookings.php';
```

From root:

```powershell
cd backend
php artisan config:clear
php artisan tinker --execute="dump(app()->environment(), config('database.default'), \Illuminate\Support\Facades\DB::selectOne('select current_database() as name')->name, filled(config('app.key')));"
```

Expect local, pgsql, haulhub_dev, true. Only then run `php artisan migrate`. Expected migration: `2026_12_03_000003_add_haulhub_booking_permissions`. Forward-only. No new tables or destructive DDL; existing award trigger strengthened; two permission grants. Do not run migrate:fresh, reset, or old DEV04 smoke suite.

## Isolated verification
Open a separate terminal, not the normal server terminal. Reuse dedicated `haulhub_test`:

```powershell
cd "$env:USERPROFILE\Downloads\HaulHub_Engineering_Foundation_v1.0\backend"
$env:APP_ENV = 'testing'
$env:DB_CONNECTION = 'pgsql'
$env:DB_DATABASE = 'haulhub_test'
$env:APP_KEY = (php -r "echo 'base64:'.base64_encode(random_bytes(32));")
php artisan config:clear
php artisan tinker --execute="dump(app()->environment(), config('database.default'), \Illuminate\Support\Facades\DB::selectOne('select current_database() as name')->name, filled(config('app.key')));"
```

Expect testing, pgsql, haulhub_test, true. Stop if any differ. Then:

```powershell
php artisan migrate --env=testing
php artisan test --filter='HaulHub(Booking|Quotation|Freight)Test'
```

9 new booking tests plus 16 relevant regression tests, target 25 passed. Regressions cover DEV07 availability/cancellation and DEV08 award trigger. The new test checks actual database name before fixture writes and uses an outer transaction with teardown rollback, including a synthetic shipment failure trigger. Run serially in a dedicated database. If tests fail stop and retain output. Close testing terminal after results; do not launch normal server from it. No unrelated suites need to be repeated.

## API contract
All paths below are relative to `/api/v1/organisations/{organisation}`. Use established DEV05 session and CSRF handling, JSON request/response. Responses use the established `data` and `meta.request_id` envelope.

| Method | Path | Permission | Result |
| --- | --- | --- | --- |
| POST | `/loads/{load}/quotations/{bid}/accept` | booking.manage (shipper) | 201 |
| GET | `/bookings` | booking.manage or booking.view | 200 |
| GET | `/bookings/{booking}` | same, participant only | 200 |
| POST | `/bookings/{booking}/cancel` | booking.manage (shipper) | 200 |

Accept requires UUID `Idempotency-Key` header and JSON `{"revision":1,"load_version":2}`; obtain actual current revision from quotation history and load version from own load details. Never send price, fee, tax, terms, user or organisation identity in the body. Retry with exactly the same key and revision/version for up to 24h; mismatched or expired reused key returns 409. Receipt is the original creation snapshot (even if cancelled later); GET returns current status. A different key cannot create another booking for the load. Key is scoped by actor, org and operation. On cancellation use `{"version":1,"reason":"Synthetic cancellation"}` with current *shipment* version. Cancellation is version-controlled, not a replayable receipt; GET after a lost cancellation response. List accepts `page` and `per_page` (max 50). No private load addresses, contacts or instructions are included. Carrier visibility requires active membership; verified eligibility is rechecked at award, not for historical reads. Suspended organisations cannot access these APIs. Administrators and brokers receive no implicit award access.

Receipt fields: booking_id (UUID immutable reference), load_id, shipper_org_id, carrier_org_id, bid_id, bid_version_id, freight_amount, platform_fee, tax_amount, total_amount (decimal strings), currency, terms_snapshot, rounding_policy (DEV08 pricing policy identifier), created_at, shipment_id, reference (unique shipment reference), status and version (current shipment lifecycle state on GET). 401 unauthenticated; 403 permission/eligibility; 404 missing or out-of-scope record; 409 stale/closed/invalid award or cancellation; 422 request validation; 503 award outside local/testing. Existing error sanitisation retained.

## Transaction integrity
1. Lock shipper and selected carrier organisations in ID order, then load, bid and revision; recheck authorisation and open freight under lock. Existing organisation review/revocation also locks org. Existing freight and quotation writers lock the load. Verify expected load version, current carrier proposal, expiry, pricing policy and eligibility. Same-key retries return original receipt before checking new load state.
2. Insert immutable booking with exact accepted revision amounts and terms; DB generates total. Existing unique load and version constraints and composite foreign keys remain. Existing trigger requires submitted carrier proposal, matching amounts/terms/currency; strengthened to check pricing policy, latest revision and expiry against actual wall clock.
3. Change winning revision to accepted, close other submitted revisions as rejected or expired. Preserve all historical revisions. Mark load booked, increment version; initialise shipment booked/version 1; record audit; store idempotency receipt. Single transaction, all rollback on failure. No initial fake tracking transition: audit records booking.created, shipment_events records subsequent transitions.
4. Cancellation is deliberately restricted to unassigned booked shipments, shipper only, expected shipment version, no active reservation. Append cancellation event and audit; set shipment and load cancelled, increment versions. Immutable award and accepted offer remain historical facts; load cannot be awarded again. New freight request required. Assigned cancellation/driver reservations require DEV10 coordination. No invoices, refunds, fees collected, or actual settlements.

## QA and known limitations
Five PHP files passed `php -l` in preparation; archive integrity and installer manifest verified. Laravel/PostgreSQL runtime not present here: local migration and 25 tests not yet run. Sequential repeat acceptance and database constraints are tested by the delivered suite; no simultaneous multi-connection load test performed. Concurrent stress tests, real web session/CORS integration, live React UI, approved commercial pricing/tax policy, legal terms, operational private stop access, dispatch, cancellation after assignment, finance, notifications and production hardening remain deferred. The database role used locally can bypass application workflows through direct SQL; production needs least-privilege controls. If you already have legacy bookings without shipments, repair/reconcile before using list endpoints; this release does not backfill orphan records.

## Commit after verification
From master project directory (normal terminal):

```powershell
git status --short
git add backend/app/Domain/Bookings/BookingService.php backend/app/Http/Controllers/Api/V1/BookingController.php backend/database/migrations/2026_12_03_000003_add_haulhub_booking_permissions.php backend/routes/api.php backend/routes/bookings.php backend/tests/Feature/HaulHubBookingTest.php docs/DEV09.md
git --no-pager diff --cached --name-only
git commit -m "feat(bookings): implement HaulHub transactional booking engine v0.9.0"
git push origin main
git --no-pager log -9 --oneline
```

Never commit credentials, encryption keys, logs or confidential test files. Next: DEV10 fleet and driver management with assignment reservation controls.
