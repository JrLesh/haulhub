# HH-DEV11 — Shipment & Proof-of-Delivery Services v0.11.0

Incremental backend release based on DEV04–DEV10 archives and PRD/SRS. Reuses existing tables. Adds three scoped permissions and a forward-only POD history trigger. No package dependencies, changes to previous migrations, or React changes.

## Installation (Windows PowerShell)

1. Confirm DEV10 committed, stop Laravel, leave Docker running. From master project root run `git status --short`. Extract ZIP into `Downloads\HaulHub_DEV11_Shipment_Update` (files at archive root).
2. `$update = "$env:USERPROFILE\Downloads\HaulHub_DEV11_Shipment_Update"`; `Test-Path "$update\Install-DEV11.ps1"`. If true, review and run `powershell.exe -NoProfile -ExecutionPolicy Bypass -File "$update\Install-DEV11.ps1" -ProjectRoot (Get-Location).Path`. It preflights conflicts, copies only new files, and never migrates.
3. Append exactly once to `backend/routes/api.php`: `require __DIR__.'/shipments.php';`.
4. Remove temporary test environment overrides in normal PowerShell (`Remove-Item Env:APP_ENV -ErrorAction SilentlyContinue`, repeat for DB_CONNECTION, DB_DATABASE, APP_KEY). Start `docker compose up -d --wait postgres` from root, `cd backend`, `php artisan config:clear`. Verify `php artisan tinker --execute="dump(app()->environment(), config('database.default'), \Illuminate\Support\Facades\DB::selectOne('select current_database() as name')->name, filled(config('app.key')));"` returns local, pgsql, haulhub_dev, true. Run `php artisan migrate`. Expect `2026_12_03_000005_add_haulhub_shipment_permissions`.
5. In a separate backend terminal set `$env:APP_ENV = 'testing'`, `$env:DB_CONNECTION = 'pgsql'`, `$env:DB_DATABASE = 'haulhub_test'`, `$env:APP_KEY = (php -r "echo 'base64:'.base64_encode(random_bytes(32));")`. Clear config, repeat verification (testing, pgsql, haulhub_test, true), then `php artisan migrate --env=testing`. Run `php artisan test --filter=HaulHubShipmentTest` (9 expected) and `php artisan test --filter=HaulHubFleetTest` (10 expected) separately, not pipe regex. Do not reset databases. Tests use isolated test DB, roll back synthetic rows and delete test files. Close test terminal or explicitly remove overrides.
6. After all pass, verify local database migration, stage six new files and routes/api.php; review and commit `feat(shipments): implement HaulHub shipment and proof-of-delivery services v0.11.0` and push.

## API contract

DEV05 authenticated web session, CSRF on mutations. UUID path IDs. Standard JSON response envelope; file download is attachment, not JSON. Participant routes relative to `/api/v1/organisations/{organisation}/shipments/{shipment}`.

| Method | Path | Request / response |
|---|---|---|
| GET | / | Shipment reference/status/version, booked_at, private stop details, events, POD versions, incidents, delivery disputes |
| POST | /events | version, client_event_id UUID, event (collected/in_transit/arrived), optional reason max 500; matching retry returns original receipt while still authorised |
| POST | /pod | multipart document (PDF/JPEG/PNG max 10 MiB), version; quarantined, new evidence version, shipment version increments |
| GET | /pod/{pod}/download | authorised clean evidence attachment only; integrity verified |
| POST | /pod/{pod}/decision | shipper only; version, decision accepted/disputed, reason max 1000 |
| POST | /incidents | kind breakdown/damage/delay/failed_delivery/security/other, severity low/medium/high/critical, notes max 2000 |

Independent platform administrator routes relative to `/api/v1/admin/organisations/{organisation}/shipments/{shipment}`:

- GET `/`: known shipment detail, no unrelated organisation access.
- GET `/pod/{pod}/download`: clean evidence only, integrity verified.
- POST `/pod/{pod}/scan`: result clean/rejected and mandatory reason; record only a trusted external scan result. No automated scan occurs. External operator must inspect exact stored SHA-256 file using an approved isolated scanner before marking clean. Do not use real customer evidence until operational procedure and scanner integration are approved. No quarantined web downloads.
- POST `/cases/{kind}/{case}/resolve`: kind incident/dispute, mandatory reason; delivery dispute resolution requires delivered and accepted replacement evidence. Finance disputes out of scope.
- POST `/close`: version, reason; clean accepted POD, no active reservation, no open delivery dispute. Independent admin only.

## Lifecycle & invariants

Booked (DEV09) -> Assigned (DEV10) -> Collected (assigned driver only; current reservation window and credentials revalidated) -> In transit -> Arrived (driver or dispatcher). Upload POD at Arrived; clean scan is a prerequisite for shipper receipt review, not a delivery confirmation. Accepted POD sets Delivered and completes reservation in one DB transaction. Disputed POD stays Arrived and opens a delivery dispute. New upload supersedes the previous unaccepted version with its review metadata preserved; at most ten versions per shipment. Replacement must be accepted and dispute explicitly resolved before admin closure. Closure does not imply financial settlement. DEV10 pre-collection release and DEV09 cancellation remain unchanged.

Organisation locks in UUID order before shipment lock; optimistic shipment version; append-only shipment and case events; immutable POD identity and guarded status changes; same transaction for audit and outbox. Current driver scope requires active assignment and approved driver account, so driver access/replay ends when assignment completes or is revoked. Dispatcher can progress collected to in transit to arrived, not confirm collection. A user with both transporter and driver grants is treated as dispatcher in this release. Server event timestamps only, no GPS or client captured timestamps. No client-controlled prices, status or scan flags. Timeline starts with booked_at (DEV09 initial booking audited separately). Incident reports leave physical status unchanged; full queues and exceptional dispatch intervention deferred to DEV13. Outbox records are pending until DEV14 consumers exist. Load remains booked, financial history immutable.

Private files live under storage/app/private/haulhub-pod (testing: haulhub-pod-test) with generated pod/{shipment UUID}/{document UUID} keys. Separate from compliance disk. SHA-256, allowlisted MIME, length and quarantine metadata recorded. File cleanup attempted on transaction failure; crash/orphan cleanup, retention, production object storage, malware scanner, signed external scan attestation, capacity limits and monitoring remain production work. No public URLs. No real payments. Planned reservation windows do not guarantee real-world availability during overruns; dispatch monitoring and exceptional reallocation are future work. No actual multi-connection concurrency tests have run.

## Verification

Nine feature tests: full lifecycle/reservation completion; matching retry and stale/skipped transitions; tenant/driver/role isolation; revoked credential; quarantine/MIME/download; dispute and replacement; rejected and tampered evidence; incidents; DB POD history protection. Ten DEV10 regression tests remain necessary because DEV11 changes reservation completion. Five PHP files syntax checked; installer manifest and ZIP checked. Laravel/PG/PowerShell unavailable in preparation container; live tests and migration not executed here. No production readiness claim.
