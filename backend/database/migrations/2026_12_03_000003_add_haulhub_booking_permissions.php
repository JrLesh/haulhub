<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void {
        if(DB::connection()->getDriverName()!=='pgsql') throw new RuntimeException('PostgreSQL required.');
        // Retain DEV08 trigger semantics and add pricing policy and latest-revision checks.
        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION haulhub.check_booking_snapshot() RETURNS trigger LANGUAGE plpgsql SET search_path=haulhub,public AS $$
DECLARE v bid_versions%ROWTYPE;
BEGIN
  SELECT * INTO v FROM bid_versions WHERE id=NEW.bid_version_id FOR UPDATE;
  IF NOT FOUND OR v.status<>'submitted' OR v.proposer_side<>'carrier' OR v.expires_at<=clock_timestamp() OR
     NEW.rounding_policy IS DISTINCT FROM v.pricing_policy OR
     EXISTS (SELECT 1 FROM bid_versions WHERE bid_id=v.bid_id AND revision>v.revision) OR
     (NEW.freight_amount,NEW.platform_fee,NEW.tax_amount,NEW.currency,NEW.terms_snapshot)
     IS DISTINCT FROM (v.freight_amount,v.platform_fee,v.tax_amount,v.currency,v.terms) THEN
    RAISE EXCEPTION 'Booking requires a valid matching carrier offer' USING ERRCODE='23514';
  END IF;
  RETURN NEW;
END;
$$;
SQL);
        foreach(['shipper'=>'booking.manage','transporter'=>'booking.view'] as $role=>$permission) {
            $id=DB::table('haulhub.roles')->where('code',$role)->where('scope','organisation')->value('id');
            if(!$id) throw new RuntimeException('Missing required role: '.$role);
            DB::table('haulhub.permissions')->insertOrIgnore(['code'=>$permission]);
            DB::table('haulhub.role_permissions')->insertOrIgnore(['role_id'=>$id,'permission_id'=>DB::table('haulhub.permissions')->where('code',$permission)->value('id')]);
        }
    }
    public function down(): void { throw new RuntimeException('Forward-only migration. Use a reviewed corrective migration.'); }
};
