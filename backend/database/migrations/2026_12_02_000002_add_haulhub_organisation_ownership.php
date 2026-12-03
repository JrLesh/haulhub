<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
return new class extends Migration {
    public function up(): void {
        if (DB::connection()->getDriverName() !== 'pgsql') throw new RuntimeException('PostgreSQL required.');
        DB::unprepared(<<<'SQL'
CREATE TABLE haulhub.organisation_owners (
    org_id uuid PRIMARY KEY REFERENCES haulhub.organisations(id),
    membership_id uuid NOT NULL UNIQUE,
    created_at timestamptz NOT NULL DEFAULT now(),
    FOREIGN KEY (membership_id,org_id) REFERENCES haulhub.memberships(id,org_id)
);
CREATE UNIQUE INDEX ux_verification_pending ON haulhub.verification_records(org_id) WHERE status='pending';
SQL);
    }
    public function down(): void { throw new RuntimeException('Forward-only migration. Use a reviewed corrective migration.'); }
};
