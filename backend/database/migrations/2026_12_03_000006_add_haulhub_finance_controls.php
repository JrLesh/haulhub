<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
return new class extends Migration {
    public function up(): void {
        if(DB::connection()->getDriverName()!=='pgsql') throw new RuntimeException('PostgreSQL required.');
        foreach(['shipper'=>'finance.view','transporter'=>'finance.view','broker'=>'finance.delegated','administrator'=>'finance.review'] as $role=>$permission){
            $id=DB::table('haulhub.roles')->where('code',$role)->value('id');
            if(!$id) throw new RuntimeException('Missing role: '.$role);
            DB::table('haulhub.permissions')->insertOrIgnore(['code'=>$permission]);
            DB::table('haulhub.role_permissions')->insertOrIgnore(['role_id'=>$id,'permission_id'=>DB::table('haulhub.permissions')->where('code',$permission)->value('id')]);
        }
        DB::unprepared(<<<'SQL'
ALTER TABLE haulhub.invoices ADD COLUMN demo_kind text CHECK (demo_kind IN ('receivable','payable'));
CREATE UNIQUE INDEX ux_demo_invoice_booking_kind ON haulhub.invoices(booking_id,demo_kind) WHERE demo_kind IS NOT NULL;
CREATE TABLE haulhub.finance_requests (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    platform_org_id uuid NOT NULL REFERENCES haulhub.organisations(id),
    booking_id uuid NOT NULL REFERENCES haulhub.bookings(id),
    invoice_id uuid REFERENCES haulhub.invoices(id),
    kind text NOT NULL CHECK(kind IN ('issue','payment','reversal','adjustment')),
    payload jsonb NOT NULL,
    requested_by uuid NOT NULL REFERENCES haulhub.users(id),
    status text NOT NULL DEFAULT 'pending' CHECK(status IN ('pending','approved','rejected')),
    reviewed_by uuid REFERENCES haulhub.users(id),
    reviewed_at timestamptz,
    review_reason text,
    result jsonb,
    created_at timestamptz NOT NULL DEFAULT now(),
    CHECK ((kind='issue')=(invoice_id IS NULL)),
    CHECK ((status='pending' AND reviewed_by IS NULL AND reviewed_at IS NULL AND review_reason IS NULL AND result IS NULL) OR
           (status<>'pending' AND reviewed_by IS NOT NULL AND reviewed_by<>requested_by AND reviewed_at IS NOT NULL AND review_reason IS NOT NULL AND result IS NOT NULL))
);
CREATE INDEX ix_finance_requests_queue ON haulhub.finance_requests(platform_org_id,status,created_at);
CREATE FUNCTION haulhub.protect_finance_request() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF TG_OP='DELETE' THEN RAISE EXCEPTION 'Finance request history is immutable' USING ERRCODE='23514'; END IF;
    IF OLD.status<>'pending' OR NEW.status='pending' OR
        (to_jsonb(NEW)-ARRAY['status','reviewed_by','reviewed_at','review_reason','result']) IS DISTINCT FROM
        (to_jsonb(OLD)-ARRAY['status','reviewed_by','reviewed_at','review_reason','result']) THEN
        RAISE EXCEPTION 'Invalid finance request update' USING ERRCODE='23514'; END IF;
    RETURN NEW;
END; $$;
CREATE TRIGGER protect_finance_requests BEFORE UPDATE OR DELETE ON haulhub.finance_requests FOR EACH ROW EXECUTE FUNCTION haulhub.protect_finance_request();
-- Serialize balance-affecting writes even when invoked outside the service. Legacy rows are untouched.
CREATE FUNCTION haulhub.check_demo_invoice_balance() RETURNS trigger LANGUAGE plpgsql SET search_path=haulhub,public AS $$
DECLARE inv invoices%ROWTYPE; outstanding numeric; net numeric; delta numeric;
BEGIN
    SELECT * INTO inv FROM invoices WHERE id=NEW.invoice_id FOR UPDATE;
    IF inv.demo_kind IS NULL THEN RETURN NEW; END IF;
    SELECT outstanding_amount,net_settlements INTO outstanding,net FROM invoice_balances WHERE invoice_id=NEW.invoice_id;
    IF TG_TABLE_NAME='settlement_entries' THEN
        delta=CASE WHEN NEW.kind='payment' THEN NEW.amount ELSE -NEW.amount END;
        IF outstanding-delta<0 OR net+delta<0 THEN RAISE EXCEPTION 'Settlement exceeds permitted balance' USING ERRCODE='23514'; END IF;
    ELSE
        delta=CASE WHEN NEW.kind='credit' THEN -NEW.amount ELSE NEW.amount END;
        IF outstanding+delta<0 OR outstanding+delta+net>999999999999.99 THEN RAISE EXCEPTION 'Adjustment exceeds permitted balance' USING ERRCODE='23514'; END IF;
    END IF;
    RETURN NEW;
END; $$;
CREATE TRIGGER check_demo_settlement BEFORE INSERT ON haulhub.settlement_entries FOR EACH ROW EXECUTE FUNCTION haulhub.check_demo_invoice_balance();
CREATE TRIGGER check_demo_adjustment BEFORE INSERT ON haulhub.invoice_adjustments FOR EACH ROW EXECUTE FUNCTION haulhub.check_demo_invoice_balance();
SQL);
    }
    public function down(): void { throw new RuntimeException('Forward-only migration. Use a reviewed corrective migration.'); }
};
