<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    // PostgreSQL supports transactional DDL; the framework owns the transaction.
    public $withinTransaction = true;

    public function up(): void
    {
        $db = DB::connection();
        if ($db->getDriverName() !== 'pgsql') {
            throw new RuntimeException('HaulHub business schema requires PostgreSQL.');
        }
        if (!$db->getPdo()->inTransaction()) {
            throw new RuntimeException('The HaulHub baseline requires a migration transaction.');
        }
        $context = $db->selectOne("SELECT current_schema() AS schema_name, current_setting('server_version_num')::integer AS version_num", [], false);
        if ($context->schema_name !== 'public' || (int) $context->version_num < 160000) {
            throw new RuntimeException('Use PostgreSQL 16+ with the public schema first in the connection search path.');
        }
        $namespace = $db->selectOne("SELECT count(*) AS total FROM pg_namespace WHERE nspname = 'haulhub'", [], false);
        if ((int) $namespace->total !== 0) {
            throw new RuntimeException('Existing haulhub schema detected. Review its origin; do not drop or re-import it.');
        }
        $extension = $db->selectOne("SELECT n.nspname AS schema_name FROM pg_extension e JOIN pg_namespace n ON n.oid = e.extnamespace WHERE e.extname = 'btree_gist'", [], false);
        if ($extension !== null && $extension->schema_name !== 'public') {
            throw new RuntimeException('Existing btree_gist extension is not in public; review with a database administrator.');
        }
        $sql = file_get_contents(__DIR__.'/sql/haulhub_v1.sql');
        if ($sql === false || !$db->unprepared($sql)) {
            throw new RuntimeException('Unable to apply the HaulHub database baseline.');
        }
        // SET LOCAL in the SQL is scoped to this migration's transaction.
        // Framework migrations and infrastructure tables remain in public.
    }

    public function down(): void
    {
        throw new RuntimeException('HaulHub baseline is forward-only. Use a reviewed corrective migration or an approved backup restore; never drop live business data.');
    }
};
