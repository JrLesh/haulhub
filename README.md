# HaulHub 2.0 — Engineering Foundation v1.0

HH-DEV01 · One master repository. This archive is a prepared starter, not a deployed or installed full-stack application. Preserve the full prototype under `prototype/` while migrating it incrementally into `frontend/` and the future Laravel `backend/`.

Start with [Windows setup](docs/SETUP_WINDOWS.md). For the original interactive application, open `prototype/preview.html`. Planning documents remain in `prototype/docs/planning/`; editable SQL and ERD reference files are in `docs/database/`. Do not run the freight schema against the Laravel development database until migrations are reconciled.

## Structure
- `frontend/`: minimal React + TypeScript + Vite starter and existing brand tokens.
- `backend-setup/`: local Laravel configuration template and bootstrap instructions. `backend/` is created on your computer by Composer.
- `prototype/`: preserved original unified demo and planning materials.
- `docs/database/`: previous database engineering design, not applied.
- `compose.yaml`: loopback-only local PostgreSQL service with persistent volume.
- `scripts/check-environment.ps1`: optional tool discovery.
- `.env.example`, `.gitignore`: local configuration and secret exclusions.

## Important boundaries
The starter is not yet the React migration. No real authentication, API business logic, payments, production security or data persistence has been implemented. Docker and Composer must be installed locally. Keep the repo private until commercial and security reviews are complete. Do not use sample data as real customer information.

See [QA notes](docs/QA.md) for what was actually verified.
