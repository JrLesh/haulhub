# HaulHub 2.0 | HH-DEV07 | Freight marketplace API v0.7.0

Status: implementation prepared; PHP syntax and source/schema review complete; live Laravel/PostgreSQL testing pending. Requires DEV01–DEV06 installed and migrated. No new dependencies, no frontend changes, no replacement of existing source files. Existing `haulhub.loads`, `load_stops`, `idempotency_keys` and `audit_events` are reused. The forward-only migration grants `freight.manage` to the shipper role and `freight.discover` to the transporter role. It does not create new tables.

## Installation

1. Commit DEV06 separately, after reviewing staged files for secrets. Stop the Laravel server. Start Docker Desktop and `docker compose up -d --wait postgres` from the master project root.
2. Extract the ZIP so `Downloads\HaulHub_DEV07_Marketplace_Update\Install-DEV07.ps1` exists. From the master root:

```powershell
$update = "$env:USERPROFILE\Downloads\HaulHub_DEV07_Marketplace_Update"
Test-Path "$update\Install-DEV07.ps1"
powershell.exe -NoProfile -ExecutionPolicy Bypass -File "$update\Install-DEV07.ps1" -ProjectRoot (Get-Location).Path
```

Run the installer only when Test-Path returns True. It checks every destination for conflicts before writing files and skips identical existing files. The installer itself does not change the database or the existing route file.

3. Append `require __DIR__.'/freight.php';` exactly once at the bottom of `backend/routes/api.php`, outside existing groups and after the identity and organisation includes. Preserve every existing route.
4. In a normal (not testing) backend terminal:

```powershell
cd backend
php artisan config:clear
php artisan tinker --execute="dump(app()->environment(), config('database.default'), \Illuminate\Support\Facades\DB::selectOne('select current_database() as name')->name, filled(config('app.key')));"
```

Require `local`, `pgsql`, `haulhub_dev`, `true` before running `php artisan migrate`. Do not reset or recreate the database.

## API contract

All paths are relative to `/api/v1/organisations/{organisation}`. `organisation` and `load` are UUIDs. All endpoints require a valid session, verified active user, active organisation and the permission appropriate to the organisation kind. Shippers need `freight.manage`; carriers need `freight.discover` plus current DEV06 eligibility. Drivers, platform administrators and brokers have no implicit freight access in this release. Shipper organisation approval is not required for freight creation under the current MVP rule; verified email and active shipper membership are required. Session cookies and CSRF are inherited from DEV05. Send `Accept: application/json`, and `X-CSRF-TOKEN` for state-changing requests, using the session from `/api/v1/auth/csrf` and login flow. Existing browser CORS remains GET-only; same-origin or direct HTTP clients can exercise write routes, and React cross-origin session integration is deferred.

| Method/path | Purpose | Successful status |
|---|---|---|
| POST /loads | Create draft; requires UUID `Idempotency-Key` header | 201 |
| GET /loads | Paginated organisation-owned loads | 200 |
| GET /loads/{load} | Owner detail including private stops | 200 |
| PUT /loads/{load} | Replace editable draft content, with expected version | 200 |
| POST /loads/{load}/publish | Publish draft with expected version and expiry | 200 |
| POST /loads/{load}/cancel | Cancel draft or unexpired published load before any bids/bookings | 200 |
| GET /marketplace/loads | Paginated filtered carrier discovery | 200 |
| GET /marketplace/loads/{load} | Eligible carrier's limited view of a discoverable load | 200 |

Success envelope: `{ "data": ..., "meta": { "request_id": "UUID" } }`. List data contains `loads`, `page`, `total`. Errors use DEV03 JSON conventions: 401 anonymous/invalid session, 403 forbidden, 404 absent or non-owned resource, 409 stale version or incompatible state, 419 CSRF, 422 invalid payload, 429 throttle.

Create request example (illustrative future dates; adjust them when using):

```json
{
  "cargo_description": "Synthetic palletised freight",
  "cargo_category": "Palletised goods",
  "equipment_type": "Flatbed",
  "weight_kg": 12000,
  "pickup": {
    "region": "Gauteng", "city": "Midrand", "address": "Synthetic collection address",
    "contact_name": "Test contact", "contact_phone": "0000000000",
    "window_start": "2027-01-15T08:00:00+02:00", "window_end": "2027-01-15T10:00:00+02:00"
  },
  "delivery": {
    "region": "Limpopo", "city": "Polokwane", "address": "Synthetic delivery address",
    "window_start": "2027-01-15T14:00:00+02:00", "window_end": "2027-01-15T16:00:00+02:00"
  }
}
```

Create returns `load_id`, `reference`, `status=draft`, `version=1`. Retry the exact same validated payload with the same idempotency key to recover the original creation response for up to 24 hours; changed payload or expired key returns 409. Use a new key for a genuinely new load. Idempotency keys remain stored; retention/cleanup is a future task. Reference is generated from a full UUID to avoid short-reference collisions. Draft edit sends the same full payload plus `version` from the latest response. Publication sends `{ "version": 1, "expires_at": "2027-01-14T12:00:00+02:00" }`; cancellation sends current `version` and a nonempty `reason` (max 500 characters). Each state mutation increments version. Re-fetch after stale-state or uncertain mutation responses.

Validation: equipment `Interlink`, `Flatbed`, `Rigid truck`; cargo `General freight`, `Palletised goods`, `Standard full truckload`; integer weight 1–34000 kg per prototype MVP. These are catalog defaults, not a road-legal capacity calculation. Stops use one of the nine SA province names, city and address; optional contact and instructions. Date-times must contain seconds and an explicit numeric offset, such as `+02:00`; persisted timestamps are normalised to UTC. Each window must have positive duration and delivery must begin at or after pickup window end. Pickup/delivery addresses must differ (same-city freight is allowed). Publishing requires future pickup and expiry strictly after now and no later than pickup start. No cross-border, hazmat, cold chain or multistop features; text descriptions are not a substitute for actual cargo compliance. No budget field exists in the approved baseline; rates will be handled by DEV08. Do not enter sensitive data into marketplace city/region fields. Actual route feasibility and vehicle legal capacity checks remain future tasks.

Discovery query filters: `equipment_type`, `cargo_category`, `pickup_region`, `delivery_region`, `pickup_city`, `delivery_city` (case-insensitive exact match), `max_weight_kg`, `pickup_from`, `pickup_to` (inclusive pickup-start bounds), `page` (1–10000), `per_page` (1–50; default 20). Only active shipper, published, unexpired, unbooked loads with future pickup appear. Market projection omits shipper organisation ID, creator, private addresses/contact/instructions and cargo description. It does not validate actual vehicle availability until later fleet integration.

## Lifecycle and concurrency

Draft -> published -> booked (DEV09 only); draft/published -> cancelled (before any bids or booking); expired loads become effectively expired at read time and are excluded by discovery. No scheduled status persistence in DEV07. Later quotation/booking commands must independently check `expires_at`, pickup windows, eligibility and status under transaction locks, never rely solely on stored `status`. Existing published records cannot be edited; cancel and create a new load where permitted. Cancellation after bids exist deliberately returns 409 until coordinated bid cancellation is implemented. Booked loads cannot be cancelled here. Organisation row is locked before load row in mutations, rechecking membership and state; idempotency, stops and audit entry commit together. Future multi-organisation operations need a consistent sorted organisation lock order before load locking. No concurrency stress tests or production security certification performed.

## Required verification (isolated test terminal)

Open a separate PowerShell terminal in backend, with Docker running. Reuse `haulhub_test` from DEV05/06:

```powershell
$env:APP_ENV = 'testing'
$env:DB_CONNECTION = 'pgsql'
$env:DB_DATABASE = 'haulhub_test'
$env:APP_KEY = (php -r "echo 'base64:'.base64_encode(random_bytes(32));")
php artisan config:clear
php artisan tinker --execute="dump(app()->environment(), config('database.default'), \Illuminate\Support\Facades\DB::selectOne('select current_database() as name')->name, filled(config('app.key')));"
```

Only if the output is `testing`, `pgsql`, `haulhub_test`, `true`:

```powershell
php artisan migrate --env=testing
php artisan test --filter=HaulHubFreightTest
```

Eight feature tests are expected to pass: authentication/scope, idempotent creation, input validation, versioned lifecycle, tenant isolation, carrier eligibility and private-field exclusion, expired/cancelled/suspended load exclusion, and cancellation with bids. Tests guard the real database name and rollback synthetic records. They do not exercise production cookies or live concurrent HTTP requests; previous milestone tests do not need repeating unless a regression appears. Close testing terminal after tests. Run normal Laravel server only from a normal terminal. Never commit `.env`, keys or logs.

## Commit after tests pass

```powershell
cd "$env:USERPROFILE\Downloads\HaulHub_Engineering_Foundation_v1.0"
git status --short
git add backend/app/Domain/Marketplace/FreightService.php backend/app/Http/Controllers/Api/V1/FreightController.php backend/database/migrations/2026_12_03_000001_add_haulhub_marketplace_permissions.php backend/routes/freight.php backend/routes/api.php backend/tests/Feature/HaulHubFreightTest.php docs/DEV07.md
git --no-pager diff --cached --name-only
git commit -m "feat(marketplace): implement HaulHub freight REST API v0.7.0"
git push origin main
```

Review staged names before committing; stop if unrelated changes appear. DEV08 quotation/negotiation is next, followed by DEV09 transactional booking. React remains demonstration-only until integration, and production document scanning/email and other security hardening remain pending.
