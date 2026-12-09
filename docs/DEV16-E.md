# HH-DEV16-E — Live workspace refinement

Baseline: 7945c50 (reconstructed from DEV16 baseline plus B, C1, C2 and D1 patches).

- Role-aware overview with existing authorised read endpoints: command counts, recent bookings, driver jobs, finance reviewer balances. Quick actions come from the existing permission-filtered navigation. No synthetic fallback values or new privileges.
- SAST display for explicit-offset timestamps; PostgreSQL +00 offsets supported. Offset-free strings remain unchanged rather than guessing their timezone. ZAR monetary fields use locale-aware formatting where currency is declared; IDs, input values and API payloads are unchanged.
- Human-readable statuses, shipment timeline with schedule classifications, finance balance cards by invoice kind, improved loading text and mobile sidebar close/backdrop/Escape controls. Footer identifies DEV16 candidate, not a released version.
- The administrator organisation profile already uses the command directory endpoint filtered by organisation ID; no backend route change. Confirm its behaviour in browser.
- No backend changes, migrations, new packages or database mutations. Role permissions continue to be enforced by the server.

Local acceptance: run `node --test tests/live-api.test.mjs tests/live-presentation.test.mjs` and `npm.cmd run build`. Inspect shipper bookings, completed shipment timeline, reviewer balances, administrator profile, and a narrow viewport (e.g. 390px). Verify no new write operations are necessary. Existing manual UUID workflows, broader accessibility audit, and comprehensive redesign remain future work.
