# HH-DEV16-C2 — Shipment scheduling (candidate)

Incremental update against the uploaded DEV16 baseline plus the applied DEV16-B and DEV16-C1 patches (user-confirmed checkpoint 068ce6d).

## Policy

- Collection requires the existing approved driver, active assignment, eligible carrier, approved vehicle and required clean credentials. The server clock must be within the reservation [start,end) and at or after the booked pickup start. No client timestamp or reason can bypass the gate. Early pickup needs a future authorised rescheduling/exception workflow; none is added here.
- Late collection is allowed while the existing reservation and credential checks pass; after reservation end contact dispatch. In-transit and arrival reporting retain existing role, assignment and sequence checks and remain possible after the planned time or reservation expiry, so a delay does not prevent recording actual freight progress. This does not extend the reservation or authorise driving with expired credentials. Rechecking compliance during transit, safe extension/recovery of expired reservations and operational delay escalation remain separate work.
- Progress events store the same server timestamp used for the gate (UTC, seconds). Same-key replay still precedes checks and returns the original receipt; a rejected request does not write a progress event. Other event types retain their existing timestamp behavior.
- The shipment timeline derives early/on_time/late from the recorded collection or arrival timestamp and the corresponding booked load stop window (inclusive end for reporting). Existing historical rows are not modified; historical classifications are retrospective and rely on the recorded time and booked stop data. No claim is made that arrival equals POD acceptance or that a delay creates an incident automatically. Pickup appears before delivery.
- The API exposes only explicitly allowlisted, fixed conflict messages; other errors retain generic responses. No permissions or financial policy changes. No migration or database reset.

## Acceptance

1. Apply the LF patch after git apply --check. Verify the expected five files. Stop the local API and queue worker during verification.
2. Set testing environment overrides; confirm actual PostgreSQL database is haulhub_test. Run HaulHubShipmentTest (12 tests), then dependent finance, command and notification suites because they execute shipment progress. The test cases cover pre-reservation, pre-pickup, exact pickup start, late collection, early and late arrival, reservation end, replay and unchanged version after rejection.
3. Run npm.cmd run build; timeline changes are presentation-only. API client tests may be deferred to final regression because the API client is unchanged.
4. Clear testing environment overrides, clear config cache, verify local and haulhub_dev. Start services and inspect existing shipment timelines read-only. No migration or new financial transaction required. Commit only intended files after acceptance.
