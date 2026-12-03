<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void {
        if (DB::connection()->getDriverName() !== 'pgsql') throw new RuntimeException('PostgreSQL required.');
        foreach (['shipper'=>'freight.manage','transporter'=>'freight.discover'] as $role=>$permission) {
            $id=DB::table('haulhub.roles')->where('code',$role)->where('scope','organisation')->value('id');
            if (!$id) throw new RuntimeException('Missing DEV05 role: '.$role);
            DB::table('haulhub.permissions')->insertOrIgnore(['code'=>$permission]);
            $p=DB::table('haulhub.permissions')->where('code',$permission)->value('id');
            DB::table('haulhub.role_permissions')->insertOrIgnore(['role_id'=>$id,'permission_id'=>$p]);
        }
    }
    public function down(): void { throw new RuntimeException('Forward-only migration. Use a reviewed corrective migration.'); }
};
