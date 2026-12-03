# HH-DEV06 — Organisation & Verification Services v0.6.0

Incremental backend update for DEV05. Requires Laravel 13, PostgreSQL 16, migrated DEV04 and DEV05. No Composer or npm changes. Do not overwrite `.env`, providers, bootstrap, or existing source files. This is a local development foundation, not a production compliance service.

## Installation

From the master directory, with Laravel stopped and Docker running:

```powershell
$update = "$env:USERPROFILE\Downloads\HaulHub_DEV06_Organisation_Update"
Test-Path "$update\Install-DEV06.ps1"
powershell.exe -NoProfile -ExecutionPolicy Bypass -File "$update\Install-DEV06.ps1" -ProjectRoot (Get-Location).Path
```

The archive contains files at its root, not a second nested folder. The installer only copies the eight allowlisted source/documentation files and refuses conflicting existing files. Append the following line once at the end of `backend/routes/api.php`, preserving the existing health and identity routes:

```php
require __DIR__.'/organisations.php';
```

Run `docker compose up -d --wait postgres` from the root, then `cd backend`, `php artisan config:clear`. Confirm normal configuration before migrating:

```powershell
php artisan tinker --execute="dump(app()->environment(), config('database.default'), config('database.connections.pgsql.database'), filled(config('app.key')));"
php artisan migrate
```

Expected: local, pgsql, haulhub_dev, true. Migration adds `haulhub.organisation_owners` and a unique partial index for pending verification cases. Existing organisations are not assigned owners automatically. If duplicate pending cases exist, migration intentionally fails; review data rather than delete it. Forward-only. Never run migrate:fresh.

## API contracts

All paths below are under `/api/v1`. Use existing cookie session, `Accept: application/json`, and `X-CSRF-TOKEN` on mutations. Obtain token from `/auth/csrf` and replace after login. A verified active session is required on all new routes. Anonymous -> 401, verified role/ownership required -> 403, validation -> 422, state conflicts -> 409. Standard DEV03 response envelope.

| Method/path | Inputs / access |
|---|---|
| POST /organisations | name, kind (shipper/carrier/broker), optional registration_no; verified account; 201 |
| GET /organisations/{organisation} | member; returns status and computed carrier eligibility |
| POST /organisations/{organisation}/invitations | owner; email, role; 202; 48h token sent via email |
| DELETE /organisations/{organisation}/invitations/{invitation} | owner; unused invitation only |
| POST /invitations/{invitation}/accept | verified invitee; token, exact email binding; 201 |
| GET /organisations/{organisation}/members | owner; paginated list |
| DELETE /organisations/{organisation}/members/{membership} | owner; revoke non-owner |
| POST /organisations/{organisation}/documents | owner; multipart document, PDF/JPEG/PNG <=10 MiB; 201 quarantined |
| POST /organisations/{organisation}/verifications | owner; document_ids (1–20 distinct UUIDs), 201 pending |
| GET /admin/verifications | platform admin; paginated pending queue |
| GET /admin/organisations/{organisation}/verifications/{verification}/documents | admin; evidence metadata |
| GET /admin/organisations/{organisation}/documents/{document}/download | admin; clean only, hash checked, attachment |
| POST /admin/organisations/{organisation}/verifications/{verification}/review | independent admin; decision approved/rejected, reason, valid_days 1–365 for approval |
| POST /admin/organisations/{organisation}/suspend | admin; reason |

Creation assigns a scoped role to the creator and a separate owner record. Company types are not verified just because an account is created. Only owners may invite or revoke. Invitations are hashed, single-use, bound to verified email and cannot grant administrator or ownership. Revoked memberships cannot be automatically reactivated. An organisation's latest verification must be approved and unexpired and its status active for carrier eligibility; future freight mutations must explicitly call this check inside their transaction under the organisation lock. No freight API exists yet. Review forbids approving one's own company. A new pending verification supersedes previous eligibility; a suspended company loses workspace access. No automatic renewal, transfer, or reinstatement.

## Operator tasks (only if needed)

A platform administrator cannot self-register. Register and verify an account via DEV05 first, then a trusted local operator can run `php artisan haulhub:initial-admin admin@example.test` (replace address; interactive confirmation). This is restricted to local haulhub_dev and refuses if any platform organisation exists. Do not use real passwords or public administrator grants. Production admin provisioning and MFA are later tasks.

Uploads are stored under `backend/storage/app/private/haulhub-compliance/<organisation UUID>/<document UUID>` with no public links. Never expose this directory or run storage:link against it. Files remain quarantined until a real external malware scan has completed. `php artisan haulhub:record-scan <document UUID> clean --reason="scanner name, scan reference and actual result"` records the result after interactive confirmation and hash validation; use `rejected` when appropriate. This command **does not scan files**. Do not record clean without a real scan. Production scanner integration, content disarm, retention/deletion, orphan reconciliation, quotas beyond the development cap, backups, and secure reviewer workflows remain outstanding. No real sensitive company documents should be used in this development release. PHP upload_max_filesize/post_max_size may need adjustment locally for larger files. The existing log mailer logs invitation codes in local development only; protect logs. If mail fails, revoke unused invitation and reissue. External mail is not configured. No public admin frontend or organisation forms yet.

## Essential tests

Use a dedicated new PowerShell terminal inside backend. Do not point tests at haulhub_dev. Reuse the existing haulhub_test database from DEV05:

```powershell
$env:APP_ENV = 'testing'
$env:DB_CONNECTION = 'pgsql'
$env:DB_DATABASE = 'haulhub_test'
$env:APP_KEY = (php -r "echo 'base64:'.base64_encode(random_bytes(32));")
php artisan config:clear
php artisan tinker --execute="dump(app()->environment(), config('database.default'), config('database.connections.pgsql.database'), filled(config('app.key')));"
php artisan migrate --env=testing
php artisan test --filter=HaulHubOrganisationTest
```

Expected configuration: testing, pgsql, haulhub_test, true. Seven feature tests use guarded PostgreSQL transactions rolled back after each test; synthetic files use a separate test directory and are removed at teardown. Covers verified creation, tenant ownership, invitations and revocation, cross-tenant evidence and quarantine, approval/suspension, upload and invitation issuance. Close test terminal afterwards. If any test fails, do not commit until reviewed. No need to repeat earlier milestone tests at this stage, unless troubleshooting a regression. Live browser integration and real malware scanning are not verified by these tests. Static PHP syntax checked; Laravel runtime and PostgreSQL tests unavailable in preparation environment.

Commit only DEV06 files and modified routes/api.php after successful migration and tests. Do not commit .env, logs, storage/private, temporary keys or test documents. Review staged file names and diff before push.
