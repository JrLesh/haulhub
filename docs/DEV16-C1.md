# HH-DEV16-C1 — Invoice issuance integrity (candidate)

Based on the uploaded b804a1c archive with the applied DEV16-B backend patch (user-confirmed commit 16efff5). Incremental finance-only change; shipment scheduling is deferred to DEV16-C2.

## Controls

- One pending issuance request per booking, regardless of administrator, idempotency key or platform. A partial PostgreSQL unique index enforces this invariant even for direct inserts. The service keeps its existing booking lock and checks for an existing pending issuance request before insert. Idempotency replay is checked first, so the original valid key still returns its original response; retries with a new key conflict while pending.
- Existing invoice records already block issuance proposals and approval. This safeguard remains; the existing unique invoice-per-booking/kind index remains. The new index does not govern payments, reversals or adjustments. A rejected issuance frees the slot for a new request with a fresh key if no invoices exist. This is not a complete finance concurrency audit or proof of production payment readiness.
- Only two fixed, non-sensitive invoice conflict messages are exposed through the API. Other errors retain the existing generic response; no arbitrary SQL or exception text is exposed.
- Forward-only migration, no deletion or rewriting of historical approvals. If multiple pending issue requests exist, migration fails rather than silently repairing the records. Independently reject redundant proposals in the existing workspace before retrying. A lone legacy pending proposal for an already invoiced booking can be rejected through the existing review workflow; approval remains blocked. Do not alter audit history with SQL.

## Verification

1. Stop writers (API server and queue worker), check clean repository and apply the patch only after git apply --check succeeds.
2. Set testing environment and verify the actual database is haulhub_test, then migrate and run HaulHubFinanceTest (now 10 tests). New regression checks same-key replay, different actors/platforms, a direct DB uniqueness failure, rejected request retry, final issuance and prevention of redundant requests. It is not a simultaneous multi-connection load test. No frontend files changed.
3. Restore local environment overrides explicitly. Confirm Laravel is local and actual database is haulhub_dev. Inspect pending issue requests and resolve duplicates independently before migration. Create a fresh private database backup outside Git before migrating. Verify the index exists and prior financial balances remain unchanged. No new live financial transaction is required.
4. Stage only the five intended files, review diff, commit and push after verification. Keep finance development/testing-only. Shipment scheduling policy, other access control work and production readiness remain pending.
