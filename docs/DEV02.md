# HH-DEV02 — React foundation update (0.2.0)

This is an additive frontend update for the existing HaulHub Engineering Foundation repository, not a replacement repository. It preserves the DEV01 backend, Docker configuration, prototype, Git history and environment secrets. Only the included frontend paths and this document are intended to be copied. Stop the frontend server before copying. Keep any custom frontend edits backed up in Git before merging.

## Install on Windows

1. Extract the ZIP, and confirm the extracted `HaulHub_DEV02_Frontend_Update` directory contains `frontend` and `docs`.
2. In a PowerShell terminal at the existing HaulHub root (where `compose.yaml` lives), set `$update` to the extracted directory path. The example assumes Downloads:

```powershell
$update = "$env:USERPROFILE\Downloads\HaulHub_DEV02_Frontend_Update"
if (!(Test-Path "$update\frontend\src\App.tsx")) { throw "Check extracted update path" }
Copy-Item -Path "$update\frontend\*" -Destination .\frontend -Recurse -Force
Copy-Item -LiteralPath "$update\docs\DEV02.md" -Destination .\docs\DEV02.md
cd frontend
npm.cmd install
npm.cmd run build
npm.cmd run dev
```

Open http://127.0.0.1:5173/. React Router uses hash routes; navigating between roles resets the route to overview but preserves shared in-memory records. If the actual build fails, stop and resolve before committing. The update intentionally omits package-lock.json; npm install updates the existing lockfile. Do not delete the backend or its `.env` files. Do not reinitialise Git.

## Core demo smoke scenario

Select the broker, open Quotations, request a revision of Q-301 to 9500 ZAR. Switch to Carrier A, revise the quotation to the same rate. Switch to the broker and accept the latest version. Switch to Carrier A, Shipments, assign DEMO-102 and Driver B to SH-1046. Switch to Driver B and complete inspection, collection, transit and arrival, confirming parked status for each action. Submit sample POD. Switch to Example Logistics and confirm receipt, then Carrier A closes shipment. Broker mandates page displays a gross brokerage fee of R475 and total of R9,975. Command can review shared data. Use fictional data only. Refresh resets the demo. The scenario is a suggested local UI smoke check; it has not been executed in a React browser in the packaging environment.

## Implementation notes

- `src/domain` holds five existing Unified model modules converted from script/CommonJS to ES modules, plus TypeScript declarations and domain types. The declarations are manually authored and should be kept in sync when models change.
- `store.tsx` centralises actor, shared in-memory state and feedback; mutations run on a clone and are committed only after success. This is not a secure boundary.
- `App.tsx` implements role-dependent navigation, routes, overview, freight search/publish/bid, versioned quotes, shipment operations, read-only fleet, mandates and administration. Secondary screens, public website, authentication and advanced filters/analytics are not yet migrated from the preserved prototype.
- `components/ui.tsx` contains reusable layout primitives. `services/api.ts` contains the existing `/up` health check only; no production business APIs yet. Vite retains the DEV01 health proxy.
- Monetary amounts in domain records are integer cents; UI inputs use ZAR. Booking limits and fees are demonstration policies only.
- No live credentials, personal data, GPS, storage or payments. Role selector and frontend restrictions are not real authentication/authorisation. Do not deploy this as a public application.

## QA evidence

- Original integrated domain workflow ported to Node's built-in test runner and executed successfully, including role guards, verification/suspension, stale and duplicate award rejection, dispatch ownership, pre-trip and incident gates, POD, closure, dispute gate, commercial snapshot and second-carrier dispatch.
- JavaScript model syntax checks passed. TypeScript transpile-only syntax checks performed using the installed compiler; this is not full semantic type checking.
- npm registry access in packaging environment failed with EAI_AGAIN. React dependencies could not be installed here; real `tsc --noEmit`, Vite production build and browser UI smoke test must be performed locally. No screenshot or actual live React render is claimed.
- Optional repeat of the domain tests: `npm.cmd run test:domain`. Not necessary for initial installation because the packaged tests were already run; required when domain rules are changed.

## Commit after local verification

From root, inspect `git status --short`, `git check-ignore .env backend/.env` (both must be ignored), then stage only the frontend and this documentation. Inspect `git --no-pager diff --cached --name-only` for unexpected secrets or dependencies before committing.

```powershell
git add frontend docs/DEV02.md
git --no-pager diff --cached --name-only
git commit -m "Build HaulHub React workspace foundation"
git push
```
