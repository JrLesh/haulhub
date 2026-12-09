# HH-DEV16-B — Finance-only reviewer access (candidate)

Baseline: b804a1c0e18d308c5691a34532e5db3f4dfe8f00. This is the first incremental security hardening patch, not the completed v0.16.0 release.

## Changes and boundaries

- Add platform-scoped `financial_reviewer`, granted only `finance.review`. Administrators retain `finance.review` and gain `finance.propose`. All finance proposal endpoints check `finance.propose`; approval re-checks the original proposer's current permission. The independent-person and booking-participant checks remain in place.
- The existing `haulhub:development-reviewer` command now provisions only the fixed synthetic reviewer@example.test account, or converts its original audited DEV15 administrator membership. It requires interactive confirmation, local environment, loopback PostgreSQL haulhub_dev, a verified active user, one existing active platform, and a different verified active administrator. It rejects unexpected membership states and clears the converted reviewer's database sessions. It does not create a new platform or modify prior financial records.
- The reviewer sees a dedicated finance review workspace, not Command administration or financial proposal controls. Backend grants, not UI visibility, enforce authority. Administrator remains a broad role; a reviewer who had separate commercial access would need to be assessed separately. The conversion refuses mixed memberships.
- Migration is forward-only and creates roles/permissions only; it does not silently demote users. Apply and explicitly run the revised command in the development database after testing. Any still-pending proposals by the demoted reviewer cannot be approved because the requester no longer has proposal rights; reject and reissue as appropriate. Historical approved requests remain unchanged.
- Production administrator lifecycle, MFA, wider tenant isolation, duplicate issue proposals, other hardening tasks, and production finance are not delivered in this patch. Existing development/testing-only finance gate is preserved. Do not publish the dev server.

## Verification gates

Preparation: PHP syntax check; TypeScript/TSX parsing; ten standalone live API tests; patch application against exact exported baseline. Full Laravel feature tests, PHP 8.5/Node 24 execution, real React/Vite typecheck/build, migration and local membership conversion require the user's environment.

1. Confirm clean baseline and review patch with `git apply --stat` and `git apply --check`. Apply only if the check succeeds. Stop the Laravel server and queue worker before changing database roles.
2. Run the migration against isolated `haulhub_test` first. Confirm Laravel's actual database is `haulhub_test` and APP_ENV is testing before executing any migration or test. Never use migrate:fresh on development. Use an independent test key; never change the development APP_KEY. Run `php artisan test --filter=HaulHubFinanceTest` and `php artisan test --filter=HaulHubIdentityTest`. The new finance feature test checks permitted review/read, denied proposals and administration, self-approval rejection, and revoked membership denial. Existing finance tests cover the existing financial workflow.
3. In frontend, run `node --test tests/live-api.test.mjs` and `npm run build`. If dependencies are missing, restore them using the committed lockfile; do not change versions merely to test.
4. After tests pass, use a fresh development terminal with APP_ENV local and actual database haulhub_dev. Back up the development database before migrating; use `pg_dump` in the PostgreSQL container and copy the file out (avoid Windows PowerShell binary redirection). Keep the dump private and outside Git. Apply the pending migration, then run `php artisan haulhub:development-reviewer` and confirm. Verify membership roles and login again. The command must refuse noninteractive or nonlocal use. Do not run the old initial-admin command.
5. Review existing finance summary as both accounts. Confirm reviewer cannot open nonfinancial admin endpoints and proposal controls are absent. No need to create a new invoice/payment merely to check the already reconciled shipment. The existing reconciled Pretoria transaction must remain unchanged.
6. Commit only after checks pass. Do not commit logs, database dumps, private evidence, or .env. No version tag until DEV16 acceptance.
