# HaulHub 2.0 — HH-DEV14 Notifications & Communication Services
Release v0.14.0 | Development update | Based on HH-DEV13 (`f08cd44` as reported)

## Purpose and scope
This update implements a development-only asynchronous notification worker, durable per-recipient inbox, read status, optional development email, shipment-scoped plain-text messages, abuse reports, and administrative communication health. It uses existing PostgreSQL outbox and notifications tables, existing Laravel database queue infrastructure, and the existing organisation, booking and access-control models. No external email providers, SMS, WhatsApp, push delivery, attachments, real-time chat or new Composer/npm dependencies are introduced.

## Install and migrate (Windows PowerShell)
From the existing master directory, stop the running API and any workers. Make sure the working tree is clean. Clear temporary APP_ENV, DB_CONNECTION, DB_DATABASE and APP_KEY environment overrides (not the `.env` file). Start Docker PostgreSQL with `docker compose up -d --wait postgres`.

```powershell
$update = "$env:USERPROFILE\Downloads\HaulHub_DEV14_Notifications_Update"
Test-Path "$update\Install-DEV14.ps1"
powershell.exe -NoProfile -ExecutionPolicy Bypass -File "$update\Install-DEV14.ps1" -ProjectRoot (Get-Location).Path
Test-Path "backend/routes/notifications.php"
```
The installer preflights prerequisites, refuses differing destination files, copies eleven update files and verifies hashes. It never runs DB commands or edits existing files. Register `require __DIR__.'/notifications.php';` once at the bottom of `backend/routes/api.php`, preserving existing endpoints. In the backend directory:

```powershell
php artisan config:clear
php artisan tinker --execute="dump(app()->environment(), config('database.default'), \Illuminate\Support\Facades\DB::selectOne('select current_database() as name')->name, filled(config('app.key')));"
```
Expected local, pgsql, haulhub_dev, true. Only then run `php artisan migrate`. Migration: `2026_12_06_000008_add_haulhub_notification_controls`. Forward-only; never use migrate:fresh/reset. Existing notification records lacking scope are preserved but hidden. Existing supported unprocessed outbox records may be materialised; unknown types become terminal failures. No historical events are backfilled for tables that lacked outbox publishers.

## Architecture and event catalogue
- Existing DEV11/13 outbox writes are consumed, not duplicated. New AFTER triggers publish minimal aggregate references for verification decisions; submitted/counter/rejected/withdrawn/expired quotations; booking confirmation; assignment confirmation; cancellation/release; development invoice, settlement and adjustment records; shipment messages and abuse reports. All new event writes are in the transaction that creates the underlying fact. No private content or recipient address is in trigger payloads. No external side effects happen in business transactions.
- Event resolution uses an allowlist and actual DB relationships rather than JSON payload. Quote events reach the opposite commercial party as appropriate; losing carriers receive a generic rejection without winner identity. Booking events reach booked parties. Assignments reach both parties and the exact approved actively assigned driver with `shipment.drive`. Shipment lifecycle events reach commercial parties, with independent platform administrators also eligible for POD review and newly reported incidents/disputes. Finance records reach the relevant invoice party only, never an unrelated carrier or broker. Verification decisions reach the organisation owner. Message alerts reach eligible booking-party users except sender; reports reach independent platform admins. No automatic alerts for credential expiry, broadcast messaging, direct broker notifications or security token delivery are added.
- The same user can receive at most one notification per outbox event. If multiple scopes qualify, the first matching scope is stored; removing that scope hides the notice even if another scope would otherwise qualify. Membership and role assignment must predate the event; visibility checks current compatible roles, organisation/account state, owner relationship, exact active driver assignment and independent administrative scope. Restoring the original grant may restore visibility. No continuous real-time push. The service intentionally does not expose outbox payloads, private cargo details, amounts, message text or evidence in notifications.
- `FOR UPDATE SKIP LOCKED` claims bounded rows (up to 100 events and 100 email attempts per batch); per-event savepoints ensure all recipient inserts and the processed marker commit together. Unique `(event_id,recipient_user_id)` and unique email delivery rows prevent duplicates. Known orphan events are processed with zero recipients; unsupported events go straight to terminal failure. Other failures back off 60, 120, 240, 480 seconds and stop on the fifth attempt. Log warnings contain IDs and error categories, not raw exceptions or sensitive content. Health endpoint reports queue counts; terminal failures require operator investigation. No automatic terminal requeue or external paging service is implemented.
- Mandatory in-app notices; optional user email preference default false. Email preference must have been enabled when event occurred and still enabled when email is attempted. Recheck current visible scope at attempt time. In local environment use explicitly validated `log` mailer; in testing use validated `array` mailer. The generic email does not include business details or links, and local logs can contain the email address. Never configure a real transport for this release. `logged` means accepted by development transport, not actually delivered. Email can be skipped on revocation or opt-out. A crash between log output and status commit could duplicate a log record; real provider exactly-once delivery is not guaranteed or attempted. Worker is restricted to local/testing; privileged DB access and concurrent revocation races require DEV16 hardening.
- Messages are append-only, stored as plain text, with a UUID client_message_id unique per shipment/sender. Matching replay returns original receipt; changed body with same key returns 409. Only active authorised shipper/transporter booking parties can read/write, not driver-only or broker-only accounts. Cancelled threads are read-only; closed threads remain available for post-delivery enquiries. Report abuse preserves an immutable report; an independent platform administrator can read the report and message through a scoped review queue. Full moderation workflow, resolution state, content redaction and policy/retention remain future work. Render messages as text, never unescaped HTML in DEV15.

## API (all prefixed /api/v1, session and CSRF on writes)
| Method | Path | Purpose |
|---|---|---|
| GET | /notifications?page=1&unread=1 | Inbox and visible unread count (25 per page) |
| PATCH | /notifications/{notification} | Mark own visible notice read (idempotent) |
| POST | /notifications/read-all | Mark all own currently visible notices read |
| GET | /notifications/preferences | Current preferences |
| PATCH | /notifications/preferences | Set `email_enabled` boolean |
| GET | /organisations/{organisation}/shipments/{shipment}/messages | Shipment message list |
| POST | /organisations/{organisation}/shipments/{shipment}/messages | `client_message_id` UUID and `body` (1–10,000 chars) |
| POST | /organisations/{organisation}/shipments/{shipment}/messages/{message}/report | `reason` (1–1,000 chars) |
| GET | /admin/command/{platform}/communications/health | Platform-only aggregate health |
| GET | /admin/command/{platform}/communications/reports | Independent report review |

## Isolated tests
Use a separate backend PowerShell terminal, with Docker running. Set `$env:APP_ENV = 'testing'`, `$env:DB_CONNECTION = 'pgsql'`, `$env:DB_DATABASE = 'haulhub_test'`, `$env:APP_KEY = (php -r "echo 'base64:'.base64_encode(random_bytes(32));")`. Clear config, verify `testing`, `pgsql`, `haulhub_test`, `true` using the tinker command above, then `php artisan migrate --env=testing`. Run separate filters (Windows pipe parsing):

```powershell
php artisan test --filter=HaulHubNotificationTest
php artisan test --filter=HaulHubQuotationTest
php artisan test --filter=HaulHubFinanceTest
```
Expected ten DEV14 tests, eight quotation tests and eight finance tests (26 total). New tests exercise actual booking, assignment, shipment, finance issuance, and verification paths; the two regressions cover additional quote terminal and finance adjustment/settlement triggers. Tests refuse other database names, isolate test outbox and email work by deferring pre-existing pending rows in the rollback transaction, and clean test files. Queue command test uses a fake queue; email test uses the in-memory array mailer. Concurrent multi-connection tests and a real queue worker smoke are not covered. Preserve the local correction to DEV12's idempotency test. No existing files are overwritten.

## Local worker smoke (only after restoring development environment)
Clear the four temporary overrides and config, confirm local/pgsql/haulhub_dev/key present. The worker command is auto-discovered under `app/Console/Commands`. Use:

```powershell
php artisan haulhub:notifications:process --limit=25 --no-email
php artisan haulhub:notifications:process --queue --limit=25 --no-email
php artisan queue:work database --queue=haulhub-notifications --stop-when-empty --tries=1 --timeout=60
```
First command processes a synchronous bounded batch and prints JSON counters; zero is valid when no work. The second queues one batch using the existing Laravel `jobs` table; the third processes only this named queue and exits. Requires database queue retry_after > 60 seconds, default 90. An actual queued batch will process committed eligible rows only. Worker may report terminal failed events (inspect warnings). No email unless `--no-email` is omitted; email remains development-only. For ongoing local processing, optional manual scheduling in `routes/console.php`: `\Illuminate\Support\Facades\Schedule::command('haulhub:notifications:process --queue --no-email')->everyMinute()->withoutOverlapping(5);`, then run `php artisan schedule:work` and a separate `php artisan queue:work database --queue=haulhub-notifications --tries=1 --timeout=60`. Do not run scheduling or long-running worker in the test environment. These are optional local processes; production supervision/metrics/queue authentication remain DEV16/17.

## Release checks and limitations
PHP lint passed for all ten PHP files in the preparation environment. Schema and API conventions reviewed against DEV04–DEV13 source archives and PRD/SRS. PostgreSQL runtime, Laravel dependencies and PowerShell are not available here, so migrations, PHPUnit feature tests and actual queue execution require local verification. No production readiness claim. Remaining: React live API integration (DEV15), real email provider and secure delivery/retention policy, moderation operations, automated malware scanning, concurrency and security tests, production financial policy and deployment approvals. Test data in logs and queue records must be managed according to future retention policy.
