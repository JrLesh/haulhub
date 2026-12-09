<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            throw new RuntimeException('PostgreSQL required.');
        }
        // Stop rather than silently modifying immutable approval history.
        $duplicate = DB::table('haulhub.finance_requests')
            ->where('kind', 'issue')->where('status', 'pending')
            ->select('booking_id')->groupBy('booking_id')->havingRaw('count(*) > 1')->first();
        if ($duplicate) {
            throw new RuntimeException('Duplicate pending invoice issuance requests exist. Resolve them through independent financial review before retrying this migration.');
        }
        // Global per booking: different actors, idempotency keys and platform organisations cannot bypass it.
        DB::statement("CREATE UNIQUE INDEX ux_finance_pending_issue_booking ON haulhub.finance_requests (booking_id) WHERE kind = 'issue' AND status = 'pending'");
    }

    public function down(): void {
        throw new RuntimeException('Forward-only migration. Use a reviewed corrective migration.');
    }
};
