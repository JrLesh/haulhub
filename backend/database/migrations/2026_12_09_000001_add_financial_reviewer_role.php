<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') throw new RuntimeException('PostgreSQL required.');
        $admin = DB::table('haulhub.roles')->where('code', 'administrator')->where('scope', 'platform')->value('id');
        $review = DB::table('haulhub.permissions')->where('code', 'finance.review')->value('id');
        if (!$admin || !$review) throw new RuntimeException('DEV12 roles and permissions required.');
        // Reject unexpected pre-existing definitions instead of merging unknown grants.
        if (DB::table('haulhub.roles')->where('code', 'financial_reviewer')->exists() ||
            DB::table('haulhub.permissions')->where('code', 'finance.propose')->exists()) {
            throw new RuntimeException('Unexpected existing finance role or permission.');
        }
        DB::table('haulhub.roles')->insert(['code'=>'financial_reviewer', 'scope'=>'platform']);
        DB::table('haulhub.permissions')->insert(['code'=>'finance.propose']);
        $reviewer = DB::table('haulhub.roles')->where('code', 'financial_reviewer')->value('id');
        $propose = DB::table('haulhub.permissions')->where('code', 'finance.propose')->value('id');
        DB::table('haulhub.role_permissions')->insert([
            ['role_id'=>$admin, 'permission_id'=>$propose],
            ['role_id'=>$reviewer, 'permission_id'=>$review],
        ]);
        // No platform.access, command.manage or commercial permissions for reviewer.
        // Membership conversion is a separate explicitly confirmed local operation.
    }
    public function down(): void { throw new RuntimeException('Forward-only migration. Use a reviewed corrective migration.'); }
};
