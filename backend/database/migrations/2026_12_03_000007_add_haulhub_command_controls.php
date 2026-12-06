<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
return new class extends Migration {
    public function up(): void {
        if(DB::connection()->getDriverName()!=='pgsql') throw new RuntimeException('PostgreSQL required.');
        foreach(['administrator'=>'command.manage','shipper'=>'dispute.finance','transporter'=>'dispute.finance'] as $role=>$permission) {
            $id=DB::table('haulhub.roles')->where('code',$role)->where('scope',$role==='administrator'?'platform':'organisation')->value('id');
            if(!$id) throw new RuntimeException('Missing role: '.$role);
            DB::table('haulhub.permissions')->insertOrIgnore(['code'=>$permission]);
            DB::table('haulhub.role_permissions')->insertOrIgnore(['role_id'=>$id,'permission_id'=>DB::table('haulhub.permissions')->where('code',$permission)->value('id')]);
        }
        DB::unprepared(<<<'SQL'
ALTER TABLE haulhub.incidents ADD COLUMN command_version integer NOT NULL DEFAULT 1 CHECK(command_version>0);
ALTER TABLE haulhub.disputes ADD COLUMN command_version integer NOT NULL DEFAULT 1 CHECK(command_version>0), ADD COLUMN severity text NOT NULL DEFAULT 'medium' CHECK(severity IN ('low','medium','high','critical'));
CREATE FUNCTION haulhub.bump_case_version() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF OLD.status='resolved' THEN RAISE EXCEPTION 'Resolved case is immutable' USING ERRCODE='23514'; END IF;
    NEW.command_version := OLD.command_version+1;
    RETURN NEW;
END;
$$;
CREATE TRIGGER command_incident_version BEFORE UPDATE ON haulhub.incidents FOR EACH ROW EXECUTE FUNCTION haulhub.bump_case_version();
CREATE TRIGGER command_dispute_version BEFORE UPDATE ON haulhub.disputes FOR EACH ROW EXECUTE FUNCTION haulhub.bump_case_version();
SQL);
    }
    public function down(): void { throw new RuntimeException('Forward-only migration. Use a reviewed corrective migration.'); }
};
