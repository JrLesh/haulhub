# HaulHub 2.0 | HH-DEV13 — Administration & Dispute Services

Release v0.13.0; requires DEV01–DEV12 (including locally corrected Finance test). Additive backend update. Does not replace existing modules or implement React screens.

## Install (Windows PowerShell)

Stop Laravel. From the master project root, check `git status --short`; resolve unrelated changes before installing. Ensure Docker Desktop is running, then `docker compose up -d --wait postgres`. Extract the ZIP into Downloads/HaulHub_DEV13_Admin_Update. Set `$update = "$env:USERPROFILE\Downloads\HaulHub_DEV13_Admin_Update"`. Check `Test-Path "$update\Install-DEV13.ps1"`. Review and execute `powershell.exe -NoProfile -ExecutionPolicy Bypass -File "$update\Install-DEV13.ps1" -ProjectRoot (Get-Location).Path`. Installer preflights all paths and hashes, copies only absent files and verifies hashes; does not run migrations. A copying failure can leave partial files; re-running skips identical files. Verify `Test-Path backend/routes/command.php` before adding `require __DIR__.'/command.php';` once to backend/routes/api.php. Preserve prior routes.

From backend, remove temporary environment overrides APP_ENV, DB_CONNECTION, DB_DATABASE, APP_KEY using `Remove-Item Env:<NAME> -ErrorAction SilentlyContinue` for each. Run `php artisan config:clear` and `php artisan tinker --execute="dump(app()->environment(), config('database.default'), \Illuminate\Support\Facades\DB::selectOne('select current_database() as name')->name, filled(config('app.key')));"`. Only if local, pgsql, haulhub_dev, true, run `php artisan migrate`. Expected migration 2026_12_03_000007_add_haulhub_command_controls. Do not reset databases.

Separate test terminal in backend: set `$env:APP_ENV = 'testing'`, `$env:DB_CONNECTION = 'pgsql'`, `$env:DB_DATABASE = 'haulhub_test'`, `$env:APP_KEY = (php -r "echo 'base64:'.base64_encode(random_bytes(32));")`. Clear config and repeat the tinker check, requiring testing, pgsql, haulhub_test, true. Run `php artisan migrate --env=testing`. Execute individually:

- `php artisan test --filter=HaulHubCommandTest` (8 new tests)
- `php artisan test --filter=HaulHubFinanceTest` (8 existing tests, keep DEV12 local assertion fix)
- `php artisan test --filter=HaulHubShipmentTest` (9 existing tests)

Target 25 passed. Tests use isolated DB, transactional fixtures and synthetic files; no real money. Close test terminal or remove temporary environment overrides before running normal app. Do not stage secrets. Commit the six added files and modified routes/api.php after passing tests.

## API contract

All paths below have `/api/v1` prefix, authenticated web session, CSRF for writes, request IDs and throttling. Command endpoints require `command.manage` on active platform organisation. Platform administration is global as in earlier modules (not a separate tenant-specific staff portal). Listings page 50 items; `page` from 1 to 100000, `has_more`. No password hashes, token values, session payloads, document storage paths or audit metadata are returned by directory/audit endpoints. Audit lists omit free-text reason to minimise exposure; authorised case detail includes case notes. Do not include secrets or unnecessary personal information in reasons.

| Method | Path suffix under `/admin/command/{platform}` | Input |
|---|---|---|
| GET | /overview | aggregate counts (pending finance requests platform-specific) |
| GET | /directory/{users or organisations} | page, status, id (optional) |
| GET | /audit | page, org_id, resource_id, action (optional) |
| POST | /users/{user}/status | decision=suspend or reinstate; reason |
| GET | /cases/{incident or dispute} | page, status, severity, owner (optional; default non-resolved) |
| GET | /cases/{kind}/{case} | case and latest available timeline limited to first 200 chronological records |
| POST | /cases/{kind}/{case}/assign | version, owner_user_id, reason |
| POST | /cases/{kind}/{case}/escalate | version, severity, reason |
| POST | /cases/dispute/{case}/resolve | version, reason; finance only; assigned investigator |

Assign/escalate/resolve share one route template with allowlisted action. Case version begins at 1 and increments on every case update, including DEV11 resolution. Case timeline is append-only. Escalation only increases severity. Active administrators with a participant membership cannot view case detail or mutate that case; global directory/queue/aggregate/audit metadata remains visible to platform staff. Staff ownership is assignment metadata for incidents and delivery disputes, not an exclusive access grant: those resolution actions still use existing DEV11 endpoints with existing authorisation and POD requirements. Finance resolution requires assigned independent investigator; does not approve, cancel, issue, adjust or settle any financial record.

GET/POST `/organisations/{organisation}/shipments/{shipment}/finance-disputes` lists or opens finance disputes for the shipper/carrier with `dispute.finance`. POST body `{"reason":"..."}`. No broker or driver access. Delivered or closed shipments only; one unresolved finance dispute per shipment through API; opening takes booking and shipment locks, serialising with DEV12 approval. Reopening after resolution creates new case; historical records persist. Existing delivery dispute, incident and organisation verification/suspension routes remain unchanged. A pending finance approval must still pass DEV12's independent-review and balance rules after resolution. No arbitrary shipment status override.

## Account policy and limitations

Non-platform account transitions active -> suspended -> active; disabled accounts and all accounts with a platform membership (even revoked) excluded. Reasons required. Existing persisted sessions deleted on suspension and reinstatement, pending password reset token deleted. No privilege escalation, new administrator grant, or forced password reset. Current active driver assignments block account status changes pending controlled operational handover. Existing carrier membership rows identify organisations locked before the check, consistent with fleet locking order. In-flight request/session races, concurrent changes in membership and emergency driver handover require dedicated DEV16 hardening. This is not a guarantee that all in-flight requests are stopped. Existing DEV06 organisation suspension is unchanged; operational handover and reinstatement of organisations are not automated by this release.

No MFA, separate staff permission bundles, organisation reinstatement, case attachments, arbitrary financial corrections, fully paginated case timeline, policy configuration UI, legal dispute decisions or production emergency control workflows. Global admin counts are live separate queries, not a point-in-time report. Existing finance restrictions, 5% demonstration fee and zero tax placeholder remain. Notification outbox events contain shipment/case identifiers only; DEV14 must apply recipient authorisation before notification delivery. No actual notifications sent here. No production readiness claim.

## Verification

PHP lint, manifest/hash checks and ZIP integrity verified during preparation; no Laravel dependencies, running PostgreSQL or PowerShell available in preparation environment. Local migration and 25 integration/regression tests required; concurrency and full security tests deferred. Migration is forward-only. The existing case event immutable trigger remains; new case update triggers reject modifications to resolved cases and increment case version. No new tables. Two new permissions. Nine concrete operation patterns on nine HTTP route registrations (assign/escalate/resolve are actions of one route). Existing production policy approval and malware scanner integration remain required.
