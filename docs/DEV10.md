# HH-DEV10 — Fleet & Driver Management v0.10.0

Incremental Laravel backend update, based on the DEV04 schema and DEV05–DEV09 update archives. Existing migrations are not edited. No new dependencies or tables. Two permissions are seeded (`fleet.manage` for transporter and `driver.jobs` for driver). No changes to React or existing booking service.

## Installation (Windows PowerShell)

1. Stop Laravel; leave Docker running. Ensure DEV09 was committed and verify Git status. Open the master directory.
2. Extract the ZIP into `Downloads\HaulHub_DEV10_Fleet_Update` (the archive contains files at its root, not an extra parent directory).
3. `$update = "$env:USERPROFILE\Downloads\HaulHub_DEV10_Fleet_Update"` then `Test-Path "$update\Install-DEV10.ps1"`. If true, review and run `powershell.exe -NoProfile -ExecutionPolicy Bypass -File "$update\Install-DEV10.ps1" -ProjectRoot (Get-Location).Path`. Installer refuses differing existing files and does not migrate.
4. Append exactly once to `backend/routes/api.php`: `require __DIR__.'/fleet.php';`.
5. In a normal terminal remove temporary test variables (`APP_ENV`, `DB_CONNECTION`, `DB_DATABASE`, `APP_KEY`) if previously set for testing. Start PostgreSQL with `docker compose up -d --wait postgres` from the root. `cd backend`, `php artisan config:clear`, and verify the actual DB and key with `php artisan tinker --execute="dump(app()->environment(), config('database.default'), \Illuminate\Support\Facades\DB::selectOne('select current_database() as name')->name, filled(config('app.key')));"`. Require local, pgsql, haulhub_dev, true. Run `php artisan migrate`; expect `2026_12_03_000004_add_haulhub_fleet_permissions`.
6. Open a separate test terminal in backend. Set `$env:APP_ENV = 'testing'`, `$env:DB_CONNECTION = 'pgsql'`, `$env:DB_DATABASE = 'haulhub_test'`, `$env:APP_KEY = (php -r "echo 'base64:'.base64_encode(random_bytes(32));")`. Clear config and repeat the same verification, requiring testing, pgsql, haulhub_test, true. Run `php artisan migrate --env=testing`. Run `php artisan test --filter=HaulHubFleetTest` (10 tests expected), and `php artisan test --filter=HaulHubBookingTest` (9 tests expected). Run separately on Windows; do not use a pipe regex. The new suite guards against fixture writes outside haulhub_test and rolls back transactions; synthetic files are removed. Close test terminal. No database reset.
7. Once verified, stage only the new files and the modified `backend/routes/api.php`, inspect staged changes, commit `feat(fleet): implement HaulHub fleet and driver management v0.10.0` and push to main.

## API contract

All endpoints require the DEV05 web session, CSRF for mutations and correct scoped permissions. All IDs are UUIDs. Dates require ISO 8601 offsets (`2026-12-08T08:00:00+02:00`). Lists accept page/per_page (max 50). Standard DEV03 API envelopes. Relative paths below start with `/api/v1/organisations/{organisation}`.

| Method | Path | Input / result |
|---|---|---|
| GET | /fleet/{kind} | records (kind=vehicle or driver) |
| POST | /fleet/vehicle | registration_no, equipment_type (Interlink/Flatbed/Rigid truck), capacity_kg integer 1–34000; pending asset |
| POST | /fleet/driver | user_id (active verified carrier driver member); pending asset |
| GET | /fleet/{kind}/{asset}/credentials | credential metadata |
| POST | /fleet/{kind}/{asset}/credentials | kind, document_id, expires_at; pending credential |
| POST | /fleet/{kind}/{asset}/deactivate | status=suspended or retired, reason; no active assignments |
| GET | /dispatch/shipments | carrier-scoped shipment status, version, active assignment, equipment and weight |
| POST | /dispatch/shipments/{shipment}/assign | vehicle_id, driver_id, version, reserved_from, reserved_until; 201 assignment receipt |
| POST | /dispatch/shipments/{shipment}/release | version, reason; revoked assignment, booked shipment and incremented version |
| GET | /driver/jobs | only current user's active assigned shipments, no contact details |

Admin paths start `/api/v1/admin/organisations/{organisation}/fleet`:

- GET `/{kind}/credentials`: pending credential review queue.
- POST `/{kind}/credentials/{credential}/review`: decision approved/rejected for pending, revoked for approved, and reason. No self-organisation review. Clean file with verified SHA-256 required for approval. Use existing DEV06 admin document download to inspect evidence; use existing owner upload and trusted operator external scan recording. This does not scan documents automatically.

## Rules / decisions

- Two development baseline credential kinds per asset: vehicle registration and roadworthiness; driver licence and professional_permit. This is not a complete legal compliance checklist. No actual licence authority or roadworthiness database checks. Operator review is required. No sensitive real files until privacy controls are approved.
- Pending assets become approved after both required credentials are approved and current. Approval does not imply dispatch eligibility: approved assets require clean, approved credentials covering the entire reservation, driver membership and verified carrier covering the reservation end. Renewals submit a new credential; old valid evidence remains usable until expiry or explicit revocation. Revoke an approved credential via the same admin review endpoint. Revocation blocks subsequent assignments, but does not automatically change an existing shipment. Operators must resolve affected pre-collection reservations; in-transit exception handling is later. Suspended/retired assets cannot be automatically reinstated in DEV10. Asset specifications are immutable through this API; corrections require replacement or a later controlled workflow.
- A reservation must start in the future (or now), no later than the pickup window start, and end at or after delivery window end. Weight <= registered payload capacity and exact equipment match. Capacity is a declared value, not a certified legal axle or gross weight check. No travel-time validation, actual location tracking or driving-hours checks.
- Assign only booked shipments; one active assignment per shipment, optimistic shipment version and database transaction. PostgreSQL exclusion constraints guard overlapping intervals for the same asset row. The service additionally serialises requests with advisory locks for normalised registration and driver user identity across carrier organisations; cross-carrier checking is an application safeguard, not a global database constraint, and cannot detect duplicate user identities. Multi-connection load/stress tests are outstanding.
- Release only assigned shipments, before collection; this preserves history and moves the shipment back to booked. Reassign via release and new assign. DEV09 shipper cancellation remains unchanged (release first, then cancel). No actual collection or completion endpoint yet. Active assignment conflicts are schedule based, not a live guarantee that a delayed vehicle is physically available.
- No actual billing or frontend integration. No new pricing decisions. Driver job listings intentionally omit private addresses and contact details until DEV11 authorisation design. New assignments do not grant drivers commercial booking access. No general dispatch access for driver-only accounts.

## QA

PHP syntax lint performed on all five PHP files; compatibility reviewed against archived schema and prior source. Laravel dependencies, PostgreSQL and PowerShell are not available in the preparation environment, so migration, installer execution, tests and browser checks have not been run here. Tests cover registration and role scope, evidence review/revocation, tenant isolation, assignment and driver visibility, capacity/credential/time validation, overlap, release/cancellation, suspension/revocation, cross-carrier overlap and database exclusion. Booking regression tests confirm prior commercial lifecycle. The full system remains development-only.
