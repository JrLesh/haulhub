# HH-DEV08 — Quotation & Negotiation Engine v0.8.0

Prerequisite: DEV07 committed and working. This is a backend-only increment, not production billing. The PRD and SRS leave the fee model, VAT, contractual terms and invoice issuer pending approval. This release uses a synthetic 5% platform fee, zero tax placeholder (not a VAT determination), ZAR, half-up to cents, and exact integer-cent arithmetic. Create/revise is limited to local/testing environments. No payment, invoice, acceptance or booking API exists here.

## Installation
1. Stop Laravel, close any old testing terminal, start Docker Desktop. From the master root run `git status --short`, then `docker compose up -d --wait postgres`.
2. Extract the archive to Downloads/HaulHub_DEV08_Quotation_Update. Set `$update = "$env:USERPROFILE\Downloads\HaulHub_DEV08_Quotation_Update"`. Verify `Test-Path "$update\Install-DEV08.ps1"` then inspect and run `powershell.exe -NoProfile -ExecutionPolicy Bypass -File "$update\Install-DEV08.ps1" -ProjectRoot (Get-Location).Path`. Installer preflights all files and refuses different existing files.
3. Add `require __DIR__.'/quotations.php';` once at the bottom of backend/routes/api.php, preserving all previous routes.
4. In backend, `php artisan config:clear`; verify actual DB using `php artisan tinker --execute="dump(app()->environment(), config('database.default'), \Illuminate\Support\Facades\DB::selectOne('select current_database() as name')->name, filled(config('app.key')));"` (local, pgsql, haulhub_dev, true). Then `php artisan migrate`.
5. In a new backend testing terminal set `$env:APP_ENV = 'testing'`, `$env:DB_CONNECTION = 'pgsql'`, `$env:DB_DATABASE = 'haulhub_test'`, `$env:APP_KEY = (php -r "echo 'base64:'.base64_encode(random_bytes(32));")`. Clear config, repeat actual DB verification (testing, pgsql, haulhub_test, true). Run `php artisan migrate --env=testing` and `php artisan test --filter=HaulHubQuotationTest`. Close terminal. Never run migrate:fresh/reset.
6. Review Git status, stage only files in this package plus backend/routes/api.php, review staged changes and commit/push v0.8.0 after successful tests.

## API
All routes require session authentication, CSRF on mutations, rate limits and role/tenant permission checks. Base: `/api/v1/organisations/{organisation}/loads/{load}/quotations`.

| Method | Suffix | Purpose |
|---|---|---|
| GET | / | Paginated latest offers (shipper owns load; carrier sees only own thread) |
| POST | / | Create carrier thread and revision 1; 201, duplicate 409 |
| GET | /{bid} | Paginated revision history, participants only |
| POST | /{bid}/revisions | Carrier revision or shipper counteroffer; 201 |
| POST | /{bid}/reject | Shipper rejects carrier offer; 200 |
| POST | /{bid}/withdraw | Carrier withdraws thread; 200 |

Example create: `{ "freight_amount": "1000.10", "terms": "Synthetic general freight terms", "expires_at": "2027-01-15T10:00:00+02:00" }`. Use future dates within load expiry. Revision requires current integer `revision`, termination requires current `revision` and `reason`. Amount must be a positive two-decimal string up to 99999999.99. Server calculates fees and tax; DB generates total. Example total 1050.11, fee 50.01. No actual tax invoice. Successful create/revision includes bid_id, revision id, revision number, side, commercial amounts, terms, expiry and status. `is_carrier_offer` only identifies proposer, not booking eligibility. No private freight street/contact fields or user identifiers are returned. Do not place private information in free-text terms. History remains accessible to active authorised participants even if carrier verification expires; new offers/revisions require eligibility. Carrier without existing thread must be eligible to query listings. Pagination defaults 20, max 50.

## Integrity
Migration adds immutable proposer_side and pricing_policy columns to bid_versions, marks pre-existing records legacy and seeds 2 permissions. Legacy offers are view-only and cannot be awarded. Database booking trigger refuses non-carrier proposals. Prior baseline DEV04 smoke script was designed for the original schema; its raw legacy offer booking scenario is not compatible after DEV08. Do not rerun it unchanged; DEV08 tests exercise new semantics. Existing rows and original bid-version immutability trigger preserved. All quote mutations lock the two organisation rows in UUID order, then load, bid and revision; recheck permissions and eligibility. One thread per carrier/load. Concurrent duplicate creation or stale revision returns 409, not replay of original response. No reopening terminal threads. Expiry computed at read; no scheduler yet. Carrier may revise or answer a shipper counteroffer, shipper may counter only carrier offer. Carrier withdrawal closes thread; shipper can reject carrier offer. Load cancellation remains blocked once any bid exists, even terminal, as in DEV07. Coordinated cancellation deferred. DEV09 must recheck all eligibility and lock order, use only current unexpired carrier offer, create immutable snapshot and booking in a single transaction; no acceptance endpoint yet.

## QA
Eight feature tests (isolated PostgreSQL only, rollback fixtures) cover permissions, decimal rounding, duplicate threads, invalid data rollback, revision negotiation, confidentiality, expiry, suspension, rejection, withdrawal and booking trigger. PHP lint, standalone arithmetic checks and archive integrity performed in preparation environment; Laravel and live PostgreSQL unavailable there. Full suite must pass locally. Concurrent stress testing, live HTTP and frontend integration remain outstanding. Existing test harness bypasses actual CSRF; production approval of pricing, email and security remains outstanding. No real transactions or sensitive data.
