<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
return new class extends Migration {
    public function up(): void {
        if (DB::connection()->getDriverName() !== 'pgsql') throw new RuntimeException('PostgreSQL required.');
        DB::unprepared(<<<'SQL'
ALTER TABLE haulhub.outbox_events ADD COLUMN failed_at timestamptz;
CREATE INDEX ix_hh_outbox_pending ON haulhub.outbox_events(available_at,id) WHERE processed_at IS NULL AND failed_at IS NULL;
ALTER TABLE haulhub.notifications ADD COLUMN recipient_org_id uuid REFERENCES haulhub.organisations(id),
    ADD COLUMN required_permission text,
    ADD COLUMN assignment_id uuid REFERENCES haulhub.assignments(id),
    ADD COLUMN owner_only boolean NOT NULL DEFAULT false,
    ADD COLUMN independent_shipment_id uuid REFERENCES haulhub.shipments(id),
    ADD CONSTRAINT ck_hh_notification_scope CHECK ((recipient_org_id IS NULL)=(required_permission IS NULL));
CREATE INDEX ix_hh_notification_inbox ON haulhub.notifications(recipient_user_id,created_at DESC,id);
CREATE TABLE haulhub.notification_preferences (
    user_id uuid PRIMARY KEY REFERENCES haulhub.users(id),
    email_enabled boolean NOT NULL DEFAULT false,
    updated_at timestamptz NOT NULL DEFAULT now()
);
CREATE TABLE haulhub.notification_deliveries (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    notification_id uuid NOT NULL UNIQUE REFERENCES haulhub.notifications(id),
    status text NOT NULL DEFAULT 'pending' CHECK(status IN ('pending','logged','skipped','failed')),
    attempts integer NOT NULL DEFAULT 0 CHECK(attempts>=0),
    available_at timestamptz NOT NULL DEFAULT now(),
    completed_at timestamptz,
    last_error text,
    created_at timestamptz NOT NULL DEFAULT now(),
    CHECK ((status='pending')=(completed_at IS NULL))
);
CREATE INDEX ix_hh_email_pending ON haulhub.notification_deliveries(available_at,id) WHERE status='pending';
-- Each notification is scoped to the original recipient's current compatible grant.
-- Old unscoped notifications remain stored but are not exposed.
CREATE VIEW haulhub.visible_notifications AS
SELECT n.* FROM haulhub.notifications n
JOIN haulhub.outbox_events e ON e.id=n.event_id
JOIN haulhub.users u ON u.id=n.recipient_user_id AND u.status='active' AND u.email_verified_at IS NOT NULL
WHERE EXISTS (
    SELECT 1 FROM haulhub.memberships m
    JOIN haulhub.organisations o ON o.id=m.org_id AND o.status='active'
    JOIN haulhub.membership_roles mr ON mr.membership_id=m.id
    JOIN haulhub.roles r ON r.id=mr.role_id
    JOIN haulhub.role_permissions rp ON rp.role_id=r.id
    JOIN haulhub.permissions p ON p.id=rp.permission_id
    WHERE m.user_id=n.recipient_user_id AND m.org_id=n.recipient_org_id AND m.status='active'
      AND m.created_at<=e.created_at AND mr.created_at<=e.created_at AND p.code=n.required_permission
      AND ((r.scope='organisation' AND ((o.kind='shipper' AND r.code='shipper') OR
           (o.kind='carrier' AND r.code IN ('transporter','driver')) OR (o.kind='broker' AND r.code='broker')))
        OR (r.scope='platform' AND o.kind='platform' AND r.code='administrator'))
      AND (NOT n.owner_only OR EXISTS (SELECT 1 FROM haulhub.organisation_owners ow WHERE ow.membership_id=m.id AND ow.org_id=m.org_id))
)
AND (n.assignment_id IS NULL OR EXISTS (
    SELECT 1 FROM haulhub.assignments a JOIN haulhub.drivers d ON d.id=a.driver_id
    WHERE a.id=n.assignment_id AND a.status='active' AND d.status='approved'
      AND a.carrier_org_id=n.recipient_org_id AND d.user_id=n.recipient_user_id
))
AND (n.independent_shipment_id IS NULL OR NOT EXISTS (
    SELECT 1 FROM haulhub.shipments s JOIN haulhub.bookings b ON b.id=s.booking_id
    JOIN haulhub.memberships m ON m.org_id IN (b.shipper_org_id,b.carrier_org_id)
    WHERE s.id=n.independent_shipment_id AND m.user_id=n.recipient_user_id AND m.status='active'
));
CREATE FUNCTION haulhub.protect_notification_content() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF TG_OP='DELETE' THEN RAISE EXCEPTION 'Notification history is immutable' USING ERRCODE='23514'; END IF;
    IF (to_jsonb(NEW)-'read_at') IS DISTINCT FROM (to_jsonb(OLD)-'read_at') OR
       (OLD.read_at IS NOT NULL AND NEW.read_at IS DISTINCT FROM OLD.read_at) THEN
        RAISE EXCEPTION 'Notification content is immutable' USING ERRCODE='23514';
    END IF;
    RETURN NEW;
END; $$;
CREATE TRIGGER protect_notification_content BEFORE UPDATE OR DELETE ON haulhub.notifications FOR EACH ROW EXECUTE FUNCTION haulhub.protect_notification_content();
-- Shipment message threads are append-only. Abuse reports are separate from shipment status.
ALTER TABLE haulhub.messages ADD COLUMN client_message_id uuid;
CREATE UNIQUE INDEX ux_hh_message_retry ON haulhub.messages(shipment_id,sender_user_id,client_message_id) WHERE client_message_id IS NOT NULL;
CREATE TRIGGER protect_message_history BEFORE UPDATE OR DELETE ON haulhub.messages FOR EACH ROW EXECUTE FUNCTION haulhub.reject_history_mutation();
CREATE TABLE haulhub.message_reports (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    message_id uuid NOT NULL REFERENCES haulhub.messages(id),
    reporter_user_id uuid NOT NULL REFERENCES haulhub.users(id),
    reporter_org_id uuid NOT NULL REFERENCES haulhub.organisations(id),
    reason text NOT NULL CHECK(length(btrim(reason)) BETWEEN 1 AND 1000),
    created_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE(message_id,reporter_user_id)
);
CREATE TRIGGER protect_message_report_history BEFORE UPDATE OR DELETE ON haulhub.message_reports FOR EACH ROW EXECUTE FUNCTION haulhub.reject_history_mutation();
-- Earlier modules did not publish these events. Publish in the same DB transaction.
-- DEV11/DEV13 already publish tracking and case events, so do not duplicate those.
CREATE FUNCTION haulhub.publish_notification_event() RETURNS trigger LANGUAGE plpgsql SET search_path=haulhub,public AS $$
DECLARE et text; ag text; aid uuid;
BEGIN
    CASE TG_TABLE_NAME
    WHEN 'verification_records' THEN
        IF NEW.status NOT IN ('approved','rejected') OR OLD.status=NEW.status THEN RETURN NEW; END IF;
        et:='verification.'||NEW.status; ag:='verification'; aid:=NEW.id;
    WHEN 'bid_versions' THEN
        IF NEW.proposer_side NOT IN ('carrier','shipper') THEN RETURN NEW; END IF;
        IF TG_OP='INSERT' THEN
            IF NEW.status<>'submitted' THEN RETURN NEW; END IF;
            et:=CASE WHEN NEW.proposer_side='carrier' THEN 'quotation.carrier_offer' ELSE 'quotation.shipper_counter' END;
        ELSE
            IF OLD.status<>'submitted' OR NEW.status NOT IN ('rejected','withdrawn','expired') THEN RETURN NEW; END IF;
            et:='quotation.'||NEW.status;
        END IF;
        ag:='bid_version'; aid:=NEW.id;
    WHEN 'bookings' THEN et:='booking.confirmed'; ag:='booking'; aid:=NEW.id;
    WHEN 'assignments' THEN
        IF NEW.status<>'active' THEN RETURN NEW; END IF;
        et:='assignment.confirmed'; ag:='assignment'; aid:=NEW.id;
    WHEN 'shipment_events' THEN
        IF NEW.event_type NOT IN ('cancel','assignment_released') THEN RETURN NEW; END IF;
        et:=CASE WHEN NEW.event_type='cancel' THEN 'shipment.cancelled' ELSE 'shipment.assignment_released' END;
        ag:='shipment'; aid:=NEW.shipment_id;
    WHEN 'invoices' THEN
        IF NEW.demo_kind IS NULL THEN RETURN NEW; END IF;
        et:='finance.invoice_issued'; ag:='invoice'; aid:=NEW.id;
    WHEN 'settlement_entries' THEN
        et:=CASE WHEN NEW.kind='payment' THEN 'finance.payment_recorded' ELSE 'finance.reversal_recorded' END;
        ag:='settlement'; aid:=NEW.id;
    WHEN 'invoice_adjustments' THEN et:='finance.adjustment_recorded'; ag:='adjustment'; aid:=NEW.id;
    WHEN 'messages' THEN et:='message.received'; ag:='message'; aid:=NEW.id;
    WHEN 'message_reports' THEN et:='message.reported'; ag:='message_report'; aid:=NEW.id;
    ELSE RETURN NEW;
    END CASE;
    INSERT INTO outbox_events(event_type,aggregate_type,aggregate_id,payload) VALUES(et,ag,aid,'{}'::jsonb);
    RETURN NEW;
END; $$;
CREATE TRIGGER hh_notify_verification AFTER UPDATE OF status ON haulhub.verification_records FOR EACH ROW EXECUTE FUNCTION haulhub.publish_notification_event();
CREATE TRIGGER hh_notify_quote AFTER INSERT ON haulhub.bid_versions FOR EACH ROW EXECUTE FUNCTION haulhub.publish_notification_event();
CREATE TRIGGER hh_notify_quote_status AFTER UPDATE OF status ON haulhub.bid_versions FOR EACH ROW EXECUTE FUNCTION haulhub.publish_notification_event();
CREATE TRIGGER hh_notify_booking AFTER INSERT ON haulhub.bookings FOR EACH ROW EXECUTE FUNCTION haulhub.publish_notification_event();
CREATE TRIGGER hh_notify_assignment AFTER INSERT ON haulhub.assignments FOR EACH ROW EXECUTE FUNCTION haulhub.publish_notification_event();
CREATE TRIGGER hh_notify_shipment_event AFTER INSERT ON haulhub.shipment_events FOR EACH ROW EXECUTE FUNCTION haulhub.publish_notification_event();
CREATE TRIGGER hh_notify_invoice AFTER INSERT ON haulhub.invoices FOR EACH ROW EXECUTE FUNCTION haulhub.publish_notification_event();
CREATE TRIGGER hh_notify_settlement AFTER INSERT ON haulhub.settlement_entries FOR EACH ROW EXECUTE FUNCTION haulhub.publish_notification_event();
CREATE TRIGGER hh_notify_adjustment AFTER INSERT ON haulhub.invoice_adjustments FOR EACH ROW EXECUTE FUNCTION haulhub.publish_notification_event();
CREATE TRIGGER hh_notify_message AFTER INSERT ON haulhub.messages FOR EACH ROW EXECUTE FUNCTION haulhub.publish_notification_event();
CREATE TRIGGER hh_notify_report AFTER INSERT ON haulhub.message_reports FOR EACH ROW EXECUTE FUNCTION haulhub.publish_notification_event();
SQL);
    }
    public function down(): void { throw new RuntimeException('Forward-only migration. Use a reviewed corrective migration.'); }
};
