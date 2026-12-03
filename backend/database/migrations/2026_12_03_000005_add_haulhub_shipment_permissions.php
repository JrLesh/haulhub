<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
return new class extends Migration {
    public function up(): void {
        if(DB::connection()->getDriverName()!=='pgsql') throw new RuntimeException('PostgreSQL required.');
        foreach(['shipper'=>'shipment.manage','transporter'=>'shipment.dispatch','driver'=>'shipment.drive'] as $role=>$permission) {
            $id=DB::table('haulhub.roles')->where('code',$role)->where('scope','organisation')->value('id');
            if(!$id) throw new RuntimeException('Missing role: '.$role);
            DB::table('haulhub.permissions')->insertOrIgnore(['code'=>$permission]);
            DB::table('haulhub.role_permissions')->insertOrIgnore(['role_id'=>$id,'permission_id'=>DB::table('haulhub.permissions')->where('code',$permission)->value('id')]);
        }
        DB::unprepared(<<<'SQL'
CREATE FUNCTION haulhub.protect_pod_history() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF TG_OP='DELETE' THEN RAISE EXCEPTION 'POD history cannot be deleted' USING ERRCODE='23514'; END IF;
    IF (to_jsonb(NEW)-ARRAY['status','reviewed_by','reviewed_at','reason']) IS DISTINCT FROM (to_jsonb(OLD)-ARRAY['status','reviewed_by','reviewed_at','reason']) THEN
        RAISE EXCEPTION 'POD evidence identity is immutable' USING ERRCODE='23514';
    END IF;
    IF OLD.status='pending_review' AND NEW.status IN ('accepted','disputed') THEN RETURN NEW; END IF;
    IF OLD.status IN ('pending_review','disputed') AND NEW.status='superseded' AND ROW(NEW.reviewed_by,NEW.reviewed_at,NEW.reason) IS NOT DISTINCT FROM ROW(OLD.reviewed_by,OLD.reviewed_at,OLD.reason) THEN RETURN NEW; END IF;
    RAISE EXCEPTION 'Invalid POD history change' USING ERRCODE='23514';
END;
$$;
CREATE TRIGGER protect_pod_versions BEFORE UPDATE OR DELETE ON haulhub.pod_versions FOR EACH ROW EXECUTE FUNCTION haulhub.protect_pod_history();
SQL);
    }
    public function down(): void { throw new RuntimeException('Forward-only migration. Use a reviewed corrective migration.'); }
};
