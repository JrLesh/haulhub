# HH-DEV05 — Identity foundation v0.5.0

## Scope and dependencies
Requires committed DEV04, Laravel 13, PHP 8.4+ with PDO PostgreSQL, PostgreSQL 16 and a valid APP_KEY. Keep existing `public.users`, `public.sessions`, default migrations, and all 37 business tables. The new forward-only migration creates two framework/identity infrastructure tables in `public`: `haulhub_sessions` (UUID user IDs) and `haulhub_identity_tokens` (hashed, expiring, purpose-bound one-time codes), and seeds five roles plus two narrow permissions into existing `haulhub` tables. It does not create real users or organisations. Do not run the DEV04 exact-empty-schema fixture test after DEV05 seeds roles; run it before installing DEV05 if not already passed.

## Installation
1. Stop Laravel (Ctrl+C); Docker must be running. Extract the ZIP so Install-DEV05.ps1, backend and docs are in the same directory. From the master project root, review `git status --short`, then run `powershell.exe -NoProfile -ExecutionPolicy Bypass -File "$update\Install-DEV05.ps1" -ProjectRoot (Get-Location).Path` after setting `$update` to the extracted directory. The script only copies new or identical files and refuses conflicting files.
2. In `backend/bootstrap/providers.php`, add `App\Providers\HaulHubIdentityServiceProvider::class,` to the existing returned array. Keep AppServiceProvider and other providers. Do not add duplicate entries.
3. At the bottom of existing `backend/routes/api.php`, outside the DEV03 group, add `require __DIR__.'/identity.php';` once. Preserve `/health` and `/ready`.
4. In `backend/.env`, ensure `APP_ENV=local`, `SESSION_DRIVER=database`, `SESSION_SECURE_COOKIE=false` (local HTTP only), `SESSION_HTTP_ONLY=true`, `SESSION_SAME_SITE=lax`, `SESSION_LIFETIME=120`, `MAIL_MAILER=log`. Never copy credentials or APP_KEY into Git. Keep SESSION_DOMAIN unset or null; local host-only cookies. Provider sets `session.table` and `auth.providers.users.model`; default web guard must use users provider. Do not set a different auth guard. The old `public.sessions` table is preserved, but existing scaffold sessions are no longer recognised.
5. From backend: `php artisan config:clear`, `php artisan env` (local), `php artisan migrate`. If an error appears, stop; no fresh/rollback/reset. New migration should be Ran in `php artisan migrate:status`.

## Required verification (isolated PostgreSQL)
From the master root, create a separate database once: `docker compose exec postgres createdb -U haulhub_dev haulhub_test`. If it already exists, reuse only if you know it is the dedicated test database. Do not drop it automatically. From backend, use a fresh PowerShell terminal:

```powershell
$env:DB_CONNECTION = 'pgsql'
$env:DB_DATABASE = 'haulhub_test'
php artisan migrate --env=testing
if ($LASTEXITCODE -ne 0) { throw 'Test database migration failed' }
php artisan test --filter=HaulHubIdentityTest
```

Close this terminal after tests (or remove DB_CONNECTION and DB_DATABASE process overrides). Do not start the normal dev server from a terminal with test DB overrides. Tests refuse to write unless the configured and actual database are both `haulhub_test`; fixture writes use transactions and are rolled back. The test DB intentionally retains migrated schema and seeded roles. Feature tests use array sessions and cache, stub mail delivery, and Laravel's test harness bypasses CSRF; they do not verify real cookies, SMTP, or rate-limit behaviour. If PHPUnit config overrides PostgreSQL settings, stop and review rather than removing the test guard. No dev data is needed.

From a normal backend terminal, `php artisan serve --host=127.0.0.1 --port=8000`. Run the following in a different normal PowerShell terminal to verify live database sessions and CSRF without creating accounts:

```powershell
$base = 'http://127.0.0.1:8000/api/v1'
$csrf = Invoke-RestMethod "$base/auth/csrf" -SessionVariable hh
$csrf.data.csrf_token.Length
try { Invoke-RestMethod "$base/auth/login" -Method Post -WebSession $hh -ContentType 'application/json' -Body '{}' -ErrorAction Stop } catch { [int]$_.Exception.Response.StatusCode }
try { Invoke-RestMethod "$base/auth/me" -WebSession $hh -ErrorAction Stop } catch { [int]$_.Exception.Response.StatusCode }
```
Expected: positive token length, 419 for missing CSRF, 401 for unauthenticated profile. Do not paste tokens or cookies into chats. A 403/other response should be reviewed (Laravel 13 also checks request origin). For an authenticated HTTP client send `X-CSRF-TOKEN` with the returned token and use the same cookie jar; refresh after login/logout/reset. GET `/up` and existing health routes are unchanged.

## API contract
Base `/api/v1`. All identity endpoints use Laravel web middleware (cookie encryption, sessions and CSRF) plus existing request IDs. Responses follow DEV03 envelope; no password hashes in response. Use same-origin requests, `Accept: application/json`, and JSON for POST. DEV03 CORS intentionally remains read-only; no direct cross-origin identity requests from Vite. A same-origin frontend proxy or deployed reverse proxy and actual auth UI will be integrated later.

| Method and path | Request | Success |
|---|---|---|
| GET `/auth/csrf` | none | 200 `csrf_token` |
| POST `/auth/register` | full_name,email,password,password_confirmation | 202 generic; no login or role |
| POST `/auth/email/resend` | email | 202 generic |
| POST `/auth/email/verify` | email,token | 200 verified |
| POST `/auth/login` | email,password | 200 safe profile, memberships, new csrf_token |
| GET `/auth/me` | authenticated session | 200 safe profile |
| POST `/auth/logout` | CSRF, cookie | 200 signed out, new csrf_token |
| POST `/auth/password/reset-request` | email | 202 generic |
| POST `/auth/password/reset` | email,token,password,password_confirmation | 200 new csrf_token; sign in again |
| GET `/organisations/{organisation}/workspace-access` | session; UUID organisation | 200 if membership and workspace.access; otherwise 401/403 |

Validation errors 422, invalid credentials 401, missing/invalid session 401, missing permission 403, CSRF failure 419 (origin checks may reject separately), throttled requests 429. Verification/reset codes: 64 lowercase hex chars, 30 minutes, SHA-256 digest stored, user row lock and transactional consume; one active code per purpose, minimum 60 seconds before replacement. Local `MAIL_MAILER=log` writes codes to private Laravel logs; never share or commit logs. Production requires real private mail delivery, TLS, secure cookies and hardening. Generic response bodies do not guarantee timing indistinguishability; synchronous email timing, delivery retries and broader abuse controls need security review. Passwords min 12 characters, max 72 bytes for bcrypt compatibility. Public registration cannot set roles, org, status or verification. No remember-me cookies. Password reset deletes database sessions and invalidates password fingerprints; concurrent already-authorised operations are not cancelled. A successful login is allowed before email verification but permissions remain unavailable until verified. User status, membership status, organisation status and role scope/kind are rechecked on protected requests. Platform role has no admin operation endpoints; MFA is not implemented and must be enforced before privileged production access.

## Decisions and limitations
- `haulhub.users` is the authoritative identity store, not the default Laravel scaffold; no account migration is implied. New sessions use `public.haulhub_sessions` so UUIDs do not conflict with default bigint IDs.
- Role codes: shipper (shipper org), transporter/driver (carrier org), broker (broker org), administrator (platform org). Narrow `workspace.access` and `platform.access` permissions only; no automatic grants. DEV06 owns organisation onboarding, invitations and role assignment; no real organisation membership can be created through these endpoints. The scope probe is not a business transaction.
- React stays in demonstration mode; do not present its account switcher as secure authentication. Direct browser auth UI and production CORS/TLS/mail configuration are not included. API contract is provisional. Full transaction authorization, admin MFA, password breach checks, production rate limits, concurrent session behaviour, logging retention and security review remain open.
- Static checks: PHP syntax lint only in authoring environment; no Laravel dependencies or live PostgreSQL available there. Local isolated tests and live CSRF check are required before accepting DEV05.

## Commit (master root; after verification)
Stage exactly the incoming identity files and the two manually modified Laravel files. Review staged diff for credentials. Example:

```powershell
git add backend/app/Models/HaulHubUser.php backend/app/Providers/HaulHubIdentityServiceProvider.php backend/app/Domain/Identity backend/app/Http/Controllers/Api/V1/IdentityController.php backend/app/Http/Middleware/RequireHaulHubSession.php backend/app/Http/Middleware/RequireHaulHubPermission.php backend/database/migrations/2026_12_02_000001_add_haulhub_identity_infrastructure.php backend/routes/identity.php backend/routes/api.php backend/bootstrap/providers.php backend/tests/Feature/HaulHubIdentityTest.php docs/DEV05.md
git --no-pager diff --cached --name-only
git commit -m "feat(auth): implement HaulHub identity and access foundation v0.5.0"
git push origin main
```
