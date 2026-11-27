# HaulHub Unified v1.0 — HH-UI11
Connecting Freight. Moving Business.

This is the integrated **frontend simulation**, not a production service. All operational views share one in-memory state. No real login, GPS, payment, upload or backend exists. Use fictional information only. Refresh or Reset demonstration clears all operational changes.

## Start
- Extract the whole ZIP. Open this folder in Visual Studio Code.
- Open `preview.html` in a browser for the self-contained, tested operational workspace (no npm needed).
- For the complete multi-file experience, use VS Code Live Server on `account/website/index.html`, then Sign in / Register, then Open unified demo workspace. Alternatively open `index.html` for the operations app. Website and account pages are separate documents, do not transfer an authenticated session, and do not persist operational records.
- From the workspace account selector choose any of 13 fictional accounts: 2 shippers, 3 carriers, 5 drivers, 1 broker and 2 administrative staff. The selector is not access security.

## Test the integrated transaction
1. Select HaulHub Broker A; open Quotations, expand Q-301 / Negotiate or award, request R9,500.
2. Select Example Carrier A; Quotations, revise Q-301 to R9,500.
3. Return to broker; accept latest version under the existing mandate (tick confirmation). Total R9,975, including R475 fee.
4. Carrier A > Shipments > SH-1046; assign DEMO-102 and Demo Driver B.
5. Driver B > Shipments; complete all sample checks and parked confirmation. Progress through collection, transit, arrival, then submit sample POD.
6. Example Logistics > Shipments > confirm sample delivery. Carrier A > close shipment. Any open disputes must first be resolved by staff.
7. Demo Super Admin > Transactions and System health to inspect the same transaction.

## Structure
- `src/model.js`: Exchange; `drive-model.js`: assignments and delivery; `broker-model.js`: mandates and contracts; `command-model.js`: governance; `unified-model.js`: cross-domain guards, fleet ownership and shared seed; `unified.js`: role-based workspace; `command.css`: shared UI.
- `account/`: public site and simulated onboarding from HH-UI03/04, with demo workspace handoff.
- `docs/`: executable domain and browser tests, QA, integration notes, screenshots and planning references.

## Tests
`node docs/test_model.cjs` (Node.js). `python docs/test_preview.py` (Python Playwright and Chromium; set CHROMIUM to the executable path). `python docs/build_preview.py` regenerates embedded preview. Tested with Chromium set_content, not multi-file HTTP navigation.

## Scope limitations
The unified UI consolidates core freight workflows, not every standalone UI feature: draft editing, full standalone analytics, account preferences, document centre and independent driver credential registration are not ported. New vehicles remain pending; there is no independent vehicle approval screen yet. Dispatch is supported for all sample carriers. Records and histories are in memory only. Static fleet matching is now based on shared operational vehicles, not geographic routing. No date-window scheduling. Public registration does not create new operational demo actors. See docs/INTEGRATION.md.
