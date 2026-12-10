# DEV16-F4 — Local backup and recovery drill

Scope: synthetic local development data only; never run against production or a remote Docker host. Fixed source is `haulhub_dev` in `haulhub-local-postgres-1`, using the local development role. This drill does not change application configuration. It never drops or overwrites a database. Stop Laravel, queue workers, scheduled tasks and other database clients; keep PostgreSQL running. Keep all writers stopped until the drill exits. The connection check and inventory comparisons are additional safeguards, not a replacement for quiescence.

From the repository root in PowerShell, create a protected local destination outside the checkout (use a private non-synchronised folder with restricted Windows ACLs; BitLocker or equivalent is recommended):

```powershell
$backupRoot = "$HOME\Downloads\HaulHub_Backups"
New-Item -ItemType Directory -Force -Path $backupRoot | Out-Null
php scripts/haulhub-recovery-drill.php --local-drill "$backupRoot"
```

The script creates a new timestamp/random-suffixed folder, makes a full PostgreSQL custom-format dump and copies each DB-referenced compliance/POD file into separate private trees. It verifies the canonical key, size and SHA-256 against database metadata, including quarantined and rejected evidence. It refuses missing, changed or duplicate references. Unreferenced/orphan storage files are not included; their recovery/retention requires a separate policy. It records inventory and selected critical business row counts in `manifest.json`, plus `manifest.sha256` and the dump hash. A partial folder is not a successful recovery; only `recovery-result.json` and the successful exit indicate verified completion.

The drill copies the saved dump back to a private temporary container path, checks its SHA-256 and archive catalogue, creates a new `haulhub_recovery_<timestamp>_<random>` database from template0 and restores with `pg_restore --exit-on-error --single-transaction`. No `--clean`, `--create`, drop or app database switching. It compares restored row counts and document inventory, then copies and independently verifies recovered evidence into `recovered-documents`. The separate database is on the same local server and is retained even after failure for controlled inspection; it is not an independent disaster-recovery server. Do not point the running app at it. Restored sessions and identity tokens are sensitive; never expose or use them. Do not run the drill repeatedly without managing retained copies/databases.

A local plaintext logical backup is not production backup protection. Do not upload the backup, manifest, documents, .env or database contents to GitHub/chat or cloud sync. `.env`, app encryption keys, infrastructure secrets, roles/global objects and external services are not backed up by this script. Production must separately manage encrypted off-site immutable backups, least-privileged access, key escrow and recovery, retention and deletion, monitored schedules, PITR/WAL, independent-server restores, session revocation and verified recovery objectives. Hashes detect accidental changes, not malicious replacement; manifests require authenticated protection in production. Selected row counts and document checksums are not exhaustive row-by-row or application-level validation. Proposed initial recovery objectives for review: RPO 24 hours and RTO 4 hours; neither is measured or approved yet. Never treat this drill as production approval.

Optional standalone helper checks: `php scripts/haulhub-recovery-drill-test.php` (no Docker or database). PostgreSQL 16 reference: https://www.postgresql.org/docs/16/backup-dump.html and https://www.postgresql.org/docs/16/app-pgrestore.html .
