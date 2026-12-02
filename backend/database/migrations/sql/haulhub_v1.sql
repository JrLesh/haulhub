-- HaulHub 2.0 | HH-DB-001 | PostgreSQL 16+ proposed baseline
-- HH-DEV04: executed only by the Laravel migration inside its PostgreSQL transaction.
CREATE EXTENSION IF NOT EXISTS btree_gist WITH SCHEMA public;
CREATE SCHEMA haulhub;
SET LOCAL search_path TO haulhub, public;

-- Account identity and authentication state
CREATE TABLE users (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    email text NOT NULL UNIQUE CHECK (email = lower(btrim(email)) AND length(email)>0),
    password_hash text NOT NULL,
    full_name text NOT NULL,
    email_verified_at timestamptz,
    status text NOT NULL DEFAULT 'active' CHECK (status IN ('active','suspended','disabled')),
    created_at timestamptz NOT NULL DEFAULT now()
);

-- Shipper, carrier or broker legal organisation
CREATE TABLE organisations (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    name text NOT NULL,
    kind text NOT NULL CHECK (kind IN ('shipper','carrier','broker','platform')),
    registration_no text,
    status text NOT NULL DEFAULT 'active' CHECK (status IN ('active','suspended','disabled')),
    created_at timestamptz NOT NULL DEFAULT now()
);

-- Organisation-scoped user access
CREATE TABLE memberships (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    user_id uuid NOT NULL REFERENCES users(id),
    org_id uuid NOT NULL REFERENCES organisations(id),
    status text NOT NULL DEFAULT 'active' CHECK (status IN ('invited','active','revoked')),
    created_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (user_id, org_id),
    UNIQUE (id, org_id)
);
CREATE INDEX ix_memberships_org ON memberships (org_id, status);

-- Permission bundles
CREATE TABLE roles (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    code text NOT NULL UNIQUE,
    scope text NOT NULL CHECK (scope IN ('organisation','platform')),
    created_at timestamptz NOT NULL DEFAULT now()
);

-- Named backend policy capabilities
CREATE TABLE permissions (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    code text NOT NULL UNIQUE,
    created_at timestamptz NOT NULL DEFAULT now()
);

-- Permission membership of a role
CREATE TABLE role_permissions (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    role_id uuid NOT NULL REFERENCES roles(id),
    permission_id uuid NOT NULL REFERENCES permissions(id),
    created_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (role_id, permission_id)
);

-- Roles granted to a membership
CREATE TABLE membership_roles (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    membership_id uuid NOT NULL REFERENCES memberships(id),
    role_id uuid NOT NULL REFERENCES roles(id),
    assigned_by uuid REFERENCES users(id),
    created_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (membership_id, role_id)
);

-- Expiring one-time organisation invitations
CREATE TABLE invitations (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    org_id uuid NOT NULL REFERENCES organisations(id),
    email text NOT NULL CHECK (email=lower(btrim(email))),
    role_id uuid NOT NULL REFERENCES roles(id),
    invited_by uuid NOT NULL REFERENCES users(id),
    token_hash text NOT NULL UNIQUE,
    expires_at timestamptz NOT NULL,
    used_at timestamptz,
    created_at timestamptz NOT NULL DEFAULT now(),
    CHECK (used_at IS NULL OR used_at <= expires_at)
);

-- Explicit time-limited assistance authorisation
CREATE TABLE broker_delegations (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    broker_org_id uuid NOT NULL REFERENCES organisations(id),
    client_org_id uuid NOT NULL REFERENCES organisations(id),
    granted_by uuid NOT NULL REFERENCES users(id),
    scope text NOT NULL,
    expires_at timestamptz NOT NULL,
    revoked_at timestamptz,
    created_at timestamptz NOT NULL DEFAULT now(),
    CHECK (broker_org_id <> client_org_id)
);

-- Private file metadata, never public URLs
CREATE TABLE documents (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    owner_org_id uuid NOT NULL REFERENCES organisations(id),
    uploaded_by uuid NOT NULL REFERENCES users(id),
    storage_key text NOT NULL UNIQUE,
    mime_type text NOT NULL CHECK (mime_type IN ('application/pdf','image/jpeg','image/png')),
    size_bytes bigint NOT NULL CHECK (size_bytes BETWEEN 1 AND 10485760),
    sha256 char(64) NOT NULL CHECK (sha256 ~ '^[0-9a-f]{64}$'),
    scan_state text NOT NULL DEFAULT 'quarantined' CHECK (scan_state IN ('quarantined','clean','rejected')),
    scanned_at timestamptz,
    created_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (id, owner_org_id),
    CHECK (scan_state='quarantined' OR scanned_at IS NOT NULL)
);

-- Organisation verification decision and expiry
CREATE TABLE verification_records (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    org_id uuid NOT NULL REFERENCES organisations(id),
    status text NOT NULL DEFAULT 'pending' CHECK (status IN ('pending','approved','rejected','expired','suspended')),
    reviewed_by uuid REFERENCES users(id),
    reviewed_at timestamptz,
    reason text,
    expires_at timestamptz,
    created_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (id, org_id),
    CHECK (status='pending' OR (reviewed_by IS NOT NULL AND reviewed_at IS NOT NULL AND reason IS NOT NULL)),
    CHECK (status<>'approved' OR (expires_at IS NOT NULL AND expires_at>reviewed_at))
);
CREATE INDEX ix_verifications_org ON verification_records (org_id, created_at DESC, id);

-- Evidence attached to a verification
CREATE TABLE verification_documents (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    verification_id uuid NOT NULL,
    org_id uuid NOT NULL,
    document_id uuid NOT NULL,
    created_at timestamptz NOT NULL DEFAULT now(),
    FOREIGN KEY (verification_id, org_id) REFERENCES verification_records(id, org_id),
    FOREIGN KEY (document_id, org_id) REFERENCES documents(id, owner_org_id),
    UNIQUE (verification_id, document_id)
);

-- Freight request and lifecycle
CREATE TABLE loads (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    shipper_org_id uuid NOT NULL REFERENCES organisations(id),
    created_by uuid NOT NULL REFERENCES users(id),
    reference text NOT NULL UNIQUE,
    cargo_description text NOT NULL,
    cargo_category text NOT NULL,
    equipment_type text NOT NULL,
    weight_kg numeric(12,2) NOT NULL CHECK (weight_kg>0),
    status text NOT NULL DEFAULT 'draft' CHECK (status IN ('draft','published','booked','expired','cancelled')),
    version integer NOT NULL DEFAULT 1 CHECK (version>0),
    expires_at timestamptz,
    published_at timestamptz,
    created_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (id, shipper_org_id),
    CHECK (status<>'published' OR (expires_at IS NOT NULL AND published_at IS NOT NULL AND expires_at>published_at))
);
CREATE INDEX ix_load_market ON loads (equipment_type, expires_at, id) WHERE status='published';
CREATE INDEX ix_load_owner ON loads (shipper_org_id, status, created_at DESC);

-- Single pickup and delivery per load
CREATE TABLE load_stops (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    load_id uuid NOT NULL REFERENCES loads(id),
    kind text NOT NULL CHECK (kind IN ('pickup','delivery')),
    region text NOT NULL,
    city text NOT NULL,
    address text NOT NULL,
    contact_name text,
    contact_phone text,
    instructions text,
    window_start timestamptz NOT NULL,
    window_end timestamptz NOT NULL,
    created_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (load_id, kind),
    CHECK (window_end>window_start)
);
CREATE INDEX ix_stops_search ON load_stops (kind, region, city, window_start, load_id);

-- Carrier offer identity for a load
CREATE TABLE bids (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    load_id uuid NOT NULL REFERENCES loads(id),
    carrier_org_id uuid NOT NULL REFERENCES organisations(id),
    created_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (load_id, carrier_org_id),
    UNIQUE (id, load_id, carrier_org_id)
);
CREATE INDEX ix_bids_carrier ON bids (carrier_org_id, created_at DESC);

-- Versioned offer terms and revision state
CREATE TABLE bid_versions (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    bid_id uuid NOT NULL REFERENCES bids(id),
    revision integer NOT NULL CHECK (revision>0),
    submitted_by uuid NOT NULL REFERENCES users(id),
    freight_amount numeric(14,2) NOT NULL CHECK (freight_amount>0),
    platform_fee numeric(14,2) NOT NULL CHECK (platform_fee>=0),
    tax_amount numeric(14,2) NOT NULL CHECK (tax_amount>=0),
    total_amount numeric(14,2) GENERATED ALWAYS AS (freight_amount+platform_fee+tax_amount) STORED,
    currency char(3) NOT NULL DEFAULT 'ZAR' CHECK (currency='ZAR'),
    terms text NOT NULL,
    expires_at timestamptz NOT NULL,
    status text NOT NULL DEFAULT 'submitted' CHECK (status IN ('submitted','accepted','rejected','withdrawn','expired','superseded')),
    created_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (bid_id, revision),
    UNIQUE (id, bid_id)
);
CREATE UNIQUE INDEX ux_bid_live ON bid_versions (bid_id) WHERE status IN ('submitted','accepted');
CREATE INDEX ix_bid_expiry ON bid_versions (expires_at) WHERE status='submitted';

-- Immutable award and commercial snapshot
CREATE TABLE bookings (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    load_id uuid NOT NULL UNIQUE,
    shipper_org_id uuid NOT NULL,
    carrier_org_id uuid NOT NULL,
    bid_id uuid NOT NULL,
    bid_version_id uuid NOT NULL UNIQUE,
    accepted_by uuid NOT NULL REFERENCES users(id),
    freight_amount numeric(14,2) NOT NULL CHECK (freight_amount>0),
    platform_fee numeric(14,2) NOT NULL CHECK (platform_fee>=0),
    tax_amount numeric(14,2) NOT NULL CHECK (tax_amount>=0),
    total_amount numeric(14,2) GENERATED ALWAYS AS (freight_amount+platform_fee+tax_amount) STORED,
    currency char(3) NOT NULL DEFAULT 'ZAR' CHECK (currency='ZAR'),
    terms_snapshot text NOT NULL,
    rounding_policy text NOT NULL,
    created_at timestamptz NOT NULL DEFAULT now(),
    FOREIGN KEY (load_id, shipper_org_id) REFERENCES loads(id, shipper_org_id),
    FOREIGN KEY (bid_id, load_id, carrier_org_id) REFERENCES bids(id, load_id, carrier_org_id),
    FOREIGN KEY (bid_version_id, bid_id) REFERENCES bid_versions(id, bid_id),
    UNIQUE (id, carrier_org_id),
    CHECK (shipper_org_id <> carrier_org_id)
);
CREATE INDEX ix_bookings_carrier ON bookings (carrier_org_id, created_at DESC);
CREATE INDEX ix_bookings_shipper ON bookings (shipper_org_id, created_at DESC);

-- Carrier truck and trailer equipment record
CREATE TABLE vehicles (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    carrier_org_id uuid NOT NULL REFERENCES organisations(id),
    registration_no text NOT NULL CHECK (registration_no=upper(btrim(registration_no))),
    equipment_type text NOT NULL,
    capacity_kg numeric(12,2) NOT NULL CHECK (capacity_kg>0),
    status text NOT NULL DEFAULT 'pending' CHECK (status IN ('pending','approved','suspended','retired')),
    created_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (carrier_org_id, registration_no),
    UNIQUE (id, carrier_org_id)
);
CREATE INDEX ix_vehicles_carrier ON vehicles (carrier_org_id, status);

-- Carrier driver and linked account
CREATE TABLE drivers (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    carrier_org_id uuid NOT NULL REFERENCES organisations(id),
    user_id uuid NOT NULL REFERENCES users(id),
    status text NOT NULL DEFAULT 'pending' CHECK (status IN ('pending','approved','suspended','retired')),
    created_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (carrier_org_id, user_id),
    UNIQUE (id, carrier_org_id)
);
CREATE INDEX ix_drivers_carrier ON drivers (carrier_org_id, status);

-- Vehicle eligibility evidence and expiry
CREATE TABLE vehicle_credentials (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    vehicle_id uuid NOT NULL,
    carrier_org_id uuid NOT NULL,
    document_id uuid NOT NULL,
    kind text NOT NULL,
    status text NOT NULL CHECK (status IN ('pending','approved','rejected','revoked')),
    expires_at timestamptz NOT NULL,
    reviewed_by uuid REFERENCES users(id),
    reviewed_at timestamptz,
    created_at timestamptz NOT NULL DEFAULT now(),
    FOREIGN KEY (vehicle_id, carrier_org_id) REFERENCES vehicles(id, carrier_org_id),
    FOREIGN KEY (document_id, carrier_org_id) REFERENCES documents(id, owner_org_id),
    CHECK (status<>'approved' OR (reviewed_by IS NOT NULL AND reviewed_at IS NOT NULL AND expires_at>reviewed_at))
);
CREATE INDEX ix_vehicle_creds ON vehicle_credentials (vehicle_id, kind, expires_at);

-- Driver permits and licence evidence
CREATE TABLE driver_credentials (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    driver_id uuid NOT NULL,
    carrier_org_id uuid NOT NULL,
    document_id uuid NOT NULL,
    kind text NOT NULL,
    status text NOT NULL CHECK (status IN ('pending','approved','rejected','revoked')),
    expires_at timestamptz NOT NULL,
    reviewed_by uuid REFERENCES users(id),
    reviewed_at timestamptz,
    created_at timestamptz NOT NULL DEFAULT now(),
    FOREIGN KEY (driver_id, carrier_org_id) REFERENCES drivers(id, carrier_org_id),
    FOREIGN KEY (document_id, carrier_org_id) REFERENCES documents(id, owner_org_id),
    CHECK (status<>'approved' OR (reviewed_by IS NOT NULL AND reviewed_at IS NOT NULL AND expires_at>reviewed_at))
);
CREATE INDEX ix_driver_creds ON driver_credentials (driver_id, kind, expires_at);

-- Operational lifecycle for one booking
CREATE TABLE shipments (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    booking_id uuid NOT NULL UNIQUE,
    carrier_org_id uuid NOT NULL,
    reference text NOT NULL UNIQUE,
    status text NOT NULL DEFAULT 'booked' CHECK (status IN ('booked','assigned','collected','in_transit','arrived','delivered','closed','cancelled')),
    version integer NOT NULL DEFAULT 1 CHECK (version>0),
    created_at timestamptz NOT NULL DEFAULT now(),
    FOREIGN KEY (booking_id, carrier_org_id) REFERENCES bookings(id, carrier_org_id),
    UNIQUE (id, carrier_org_id)
);
CREATE INDEX ix_shipments_carrier ON shipments (carrier_org_id, status, created_at DESC);

-- Truck and driver reservations
CREATE TABLE assignments (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    shipment_id uuid NOT NULL,
    carrier_org_id uuid NOT NULL,
    vehicle_id uuid NOT NULL,
    driver_id uuid NOT NULL,
    assigned_by uuid NOT NULL REFERENCES users(id),
    reserved_from timestamptz NOT NULL,
    reserved_until timestamptz NOT NULL,
    status text NOT NULL DEFAULT 'active' CHECK (status IN ('active','revoked','completed')),
    ended_at timestamptz,
    end_reason text,
    created_at timestamptz NOT NULL DEFAULT now(),
    FOREIGN KEY (shipment_id, carrier_org_id) REFERENCES shipments(id, carrier_org_id),
    FOREIGN KEY (vehicle_id, carrier_org_id) REFERENCES vehicles(id, carrier_org_id),
    FOREIGN KEY (driver_id, carrier_org_id) REFERENCES drivers(id, carrier_org_id),
    CHECK (reserved_until>reserved_from),
    CHECK (status='active' OR ended_at IS NOT NULL),
    EXCLUDE USING gist (vehicle_id WITH =, tstzrange(reserved_from,reserved_until,'[)') WITH &&) WHERE (status='active'),
    EXCLUDE USING gist (driver_id WITH =, tstzrange(reserved_from,reserved_until,'[)') WITH &&) WHERE (status='active')
);
CREATE UNIQUE INDEX ux_assignment_active ON assignments (shipment_id) WHERE status='active';
CREATE INDEX ix_driver_jobs ON assignments (driver_id, status, reserved_from);

-- Append-only state and tracking event log
CREATE TABLE shipment_events (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    shipment_id uuid NOT NULL REFERENCES shipments(id),
    actor_user_id uuid NOT NULL REFERENCES users(id),
    client_event_id uuid NOT NULL,
    expected_version integer NOT NULL CHECK (expected_version>0),
    event_type text NOT NULL,
    from_status text NOT NULL,
    to_status text NOT NULL,
    latitude numeric(9,6) CHECK (latitude BETWEEN -90 AND 90),
    longitude numeric(9,6) CHECK (longitude BETWEEN -180 AND 180),
    captured_at timestamptz,
    reason text,
    created_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (shipment_id, client_event_id),
    CHECK ((latitude IS NULL)=(longitude IS NULL)),
    CHECK (latitude IS NULL OR captured_at IS NOT NULL)
);
CREATE INDEX ix_shipment_timeline ON shipment_events (shipment_id, created_at, id);

-- Versioned proof of delivery and decision
CREATE TABLE pod_versions (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    shipment_id uuid NOT NULL REFERENCES shipments(id),
    document_id uuid NOT NULL REFERENCES documents(id),
    version integer NOT NULL CHECK (version>0),
    submitted_by uuid NOT NULL REFERENCES users(id),
    status text NOT NULL DEFAULT 'pending_review' CHECK (status IN ('pending_review','accepted','disputed','superseded')),
    reviewed_by uuid REFERENCES users(id),
    reviewed_at timestamptz,
    reason text,
    created_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (shipment_id, version),
    CHECK (status NOT IN ('accepted','disputed') OR (reviewed_by IS NOT NULL AND reviewed_at IS NOT NULL))
);
CREATE UNIQUE INDEX ux_pod_current ON pod_versions (shipment_id) WHERE status IN ('pending_review','accepted','disputed');

-- Operational incident with separate status
CREATE TABLE incidents (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    shipment_id uuid NOT NULL REFERENCES shipments(id),
    reported_by uuid NOT NULL REFERENCES users(id),
    owner_user_id uuid REFERENCES users(id),
    kind text NOT NULL,
    severity text NOT NULL CHECK (severity IN ('low','medium','high','critical')),
    notes text NOT NULL,
    status text NOT NULL DEFAULT 'open' CHECK (status IN ('open','investigating','resolved')),
    resolved_at timestamptz,
    resolution text,
    created_at timestamptz NOT NULL DEFAULT now(),
    CHECK (status<>'resolved' OR (resolved_at IS NOT NULL AND resolution IS NOT NULL))
);
CREATE INDEX ix_incident_queue ON incidents (status, severity, created_at);

-- Delivery or finance dispute case
CREATE TABLE disputes (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    shipment_id uuid NOT NULL REFERENCES shipments(id),
    raised_by uuid NOT NULL REFERENCES users(id),
    owner_user_id uuid REFERENCES users(id),
    kind text NOT NULL CHECK (kind IN ('delivery','finance')),
    reason text NOT NULL,
    status text NOT NULL DEFAULT 'open' CHECK (status IN ('open','investigating','resolved')),
    resolved_at timestamptz,
    resolution text,
    created_at timestamptz NOT NULL DEFAULT now(),
    CHECK (status<>'resolved' OR (resolved_at IS NOT NULL AND resolution IS NOT NULL))
);
CREATE INDEX ix_dispute_closure ON disputes (shipment_id, kind) WHERE status<>'resolved';
CREATE INDEX ix_dispute_queue ON disputes (status, created_at);

-- Append-only case timeline and evidence links
CREATE TABLE case_events (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    incident_id uuid REFERENCES incidents(id),
    dispute_id uuid REFERENCES disputes(id),
    actor_user_id uuid NOT NULL REFERENCES users(id),
    document_id uuid REFERENCES documents(id),
    event_type text NOT NULL,
    notes text NOT NULL,
    created_at timestamptz NOT NULL DEFAULT now(),
    CHECK ((incident_id IS NOT NULL)::integer + (dispute_id IS NOT NULL)::integer = 1)
);
CREATE INDEX ix_case_incident ON case_events (incident_id, created_at);
CREATE INDEX ix_case_dispute ON case_events (dispute_id, created_at);

-- Issued immutable invoice record; not a payment instruction
CREATE TABLE invoices (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    booking_id uuid NOT NULL REFERENCES bookings(id),
    issuer_org_id uuid NOT NULL REFERENCES organisations(id),
    recipient_org_id uuid NOT NULL REFERENCES organisations(id),
    invoice_no text NOT NULL,
    issued_by uuid NOT NULL REFERENCES users(id),
    freight_amount numeric(14,2) NOT NULL CHECK (freight_amount>=0),
    platform_fee numeric(14,2) NOT NULL CHECK (platform_fee>=0),
    tax_amount numeric(14,2) NOT NULL CHECK (tax_amount>=0),
    total_amount numeric(14,2) GENERATED ALWAYS AS (freight_amount+platform_fee+tax_amount) STORED,
    currency char(3) NOT NULL DEFAULT 'ZAR' CHECK (currency='ZAR'),
    issued_at timestamptz NOT NULL DEFAULT now(),
    billing_snapshot jsonb NOT NULL,
    created_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (issuer_org_id, invoice_no),
    CHECK (issuer_org_id<>recipient_org_id),
    CHECK (freight_amount+platform_fee+tax_amount>0)
);
CREATE INDEX ix_invoices_booking ON invoices (booking_id);

-- Linked debit or credit correction records
CREATE TABLE invoice_adjustments (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    invoice_id uuid NOT NULL REFERENCES invoices(id),
    reference text NOT NULL,
    kind text NOT NULL CHECK (kind IN ('debit','credit')),
    amount numeric(14,2) NOT NULL CHECK (amount>0),
    reason text NOT NULL,
    approved_by uuid NOT NULL REFERENCES users(id),
    created_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (invoice_id, reference)
);

-- Append-only external/manual settlement ledger
CREATE TABLE settlement_entries (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    invoice_id uuid NOT NULL REFERENCES invoices(id),
    kind text NOT NULL CHECK (kind IN ('payment','reversal')),
    amount numeric(14,2) NOT NULL CHECK (amount>0),
    provider text,
    external_reference text,
    reverses_id uuid,
    recorded_by uuid NOT NULL REFERENCES users(id),
    approved_by uuid REFERENCES users(id),
    reason text,
    occurred_at timestamptz NOT NULL,
    created_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (id, invoice_id),
    FOREIGN KEY (reverses_id, invoice_id) REFERENCES settlement_entries(id, invoice_id),
    UNIQUE (reverses_id),
    CHECK ((provider IS NULL)=(external_reference IS NULL)),
    CHECK ((kind='payment' AND reverses_id IS NULL) OR (kind='reversal' AND reverses_id IS NOT NULL AND reverses_id<>id AND approved_by IS NOT NULL AND reason IS NOT NULL))
);
CREATE UNIQUE INDEX ux_settlement_ref ON settlement_entries (provider, external_reference) WHERE external_reference IS NOT NULL;
CREATE INDEX ix_settlement_invoice ON settlement_entries (invoice_id, occurred_at);

-- Shipment-scoped communication thread entries
CREATE TABLE messages (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    shipment_id uuid NOT NULL REFERENCES shipments(id),
    sender_user_id uuid NOT NULL REFERENCES users(id),
    body text NOT NULL CHECK (length(btrim(body)) BETWEEN 1 AND 10000),
    created_at timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX ix_messages_thread ON messages (shipment_id, created_at, id);

-- One review per booked organisation after delivery
CREATE TABLE reviews (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    shipment_id uuid NOT NULL REFERENCES shipments(id),
    reviewer_org_id uuid NOT NULL REFERENCES organisations(id),
    reviewed_org_id uuid NOT NULL REFERENCES organisations(id),
    actor_user_id uuid NOT NULL REFERENCES users(id),
    rating smallint NOT NULL CHECK (rating BETWEEN 1 AND 5),
    comment text,
    visibility text NOT NULL DEFAULT 'visible' CHECK (visibility IN ('visible','hidden')),
    created_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (shipment_id, reviewer_org_id),
    CHECK (reviewer_org_id<>reviewed_org_id)
);

-- Append-only security and business audit log
CREATE TABLE audit_events (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    actor_user_id uuid REFERENCES users(id),
    org_id uuid REFERENCES organisations(id),
    resource_type text NOT NULL,
    resource_id uuid,
    action text NOT NULL,
    reason text,
    request_id text NOT NULL,
    metadata jsonb NOT NULL DEFAULT '{}'::jsonb,
    created_at timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX ix_audit_resource ON audit_events (resource_type, resource_id, created_at);
CREATE INDEX ix_audit_tenant ON audit_events (org_id, created_at DESC);

-- Durable domain events for asynchronous dispatch
CREATE TABLE outbox_events (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    event_type text NOT NULL,
    aggregate_type text NOT NULL,
    aggregate_id uuid NOT NULL,
    payload jsonb NOT NULL,
    attempts integer NOT NULL DEFAULT 0 CHECK (attempts>=0),
    available_at timestamptz NOT NULL DEFAULT now(),
    processed_at timestamptz,
    last_error text,
    created_at timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX ix_outbox_ready ON outbox_events (available_at, id) WHERE processed_at IS NULL;

-- Durable per-recipient notification
CREATE TABLE notifications (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    event_id uuid NOT NULL REFERENCES outbox_events(id),
    recipient_user_id uuid NOT NULL REFERENCES users(id),
    subject text NOT NULL,
    body text NOT NULL,
    read_at timestamptz,
    created_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (event_id, recipient_user_id)
);
CREATE INDEX ix_notifications_unread ON notifications (recipient_user_id, created_at DESC) WHERE read_at IS NULL;

-- Retry-safe response records
CREATE TABLE idempotency_keys (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    actor_user_id uuid NOT NULL REFERENCES users(id),
    org_id uuid NOT NULL REFERENCES organisations(id),
    operation text NOT NULL,
    request_key text NOT NULL,
    payload_hash char(64) NOT NULL CHECK (payload_hash ~ '^[0-9a-f]{64}$'),
    response_status smallint CHECK (response_status BETWEEN 200 AND 599),
    response_body jsonb,
    expires_at timestamptz NOT NULL,
    created_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (actor_user_id, org_id, operation, request_key),
    CHECK ((response_status IS NULL)=(response_body IS NULL))
);
CREATE INDEX ix_idempotency_expiry ON idempotency_keys (expires_at);

-- Prevent silent modification/deletion of historical facts. Production retention and
-- privileged maintenance need a separately approved procedure and database role.
CREATE FUNCTION reject_history_mutation() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
  RAISE EXCEPTION 'Historical record is immutable: %', TG_TABLE_NAME USING ERRCODE='23514';
END;
$$;
CREATE TRIGGER protect_bookings BEFORE UPDATE OR DELETE ON bookings FOR EACH ROW EXECUTE FUNCTION reject_history_mutation();
CREATE TRIGGER protect_shipment_events BEFORE UPDATE OR DELETE ON shipment_events FOR EACH ROW EXECUTE FUNCTION reject_history_mutation();
CREATE TRIGGER protect_case_events BEFORE UPDATE OR DELETE ON case_events FOR EACH ROW EXECUTE FUNCTION reject_history_mutation();
CREATE TRIGGER protect_invoices BEFORE UPDATE OR DELETE ON invoices FOR EACH ROW EXECUTE FUNCTION reject_history_mutation();
CREATE TRIGGER protect_invoice_adjustments BEFORE UPDATE OR DELETE ON invoice_adjustments FOR EACH ROW EXECUTE FUNCTION reject_history_mutation();
CREATE TRIGGER protect_settlement_entries BEFORE UPDATE OR DELETE ON settlement_entries FOR EACH ROW EXECUTE FUNCTION reject_history_mutation();
CREATE TRIGGER protect_audit_events BEFORE UPDATE OR DELETE ON audit_events FOR EACH ROW EXECUTE FUNCTION reject_history_mutation();
-- Preserve quoted commercial terms while permitting status-only transitions.
CREATE FUNCTION protect_bid_terms() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
  IF TG_OP='DELETE' THEN RAISE EXCEPTION 'Bid revisions cannot be deleted' USING ERRCODE='23514'; END IF;
  IF (to_jsonb(NEW)-'status'-'total_amount') IS DISTINCT FROM (to_jsonb(OLD)-'status'-'total_amount') THEN
    RAISE EXCEPTION 'Create a new bid revision instead' USING ERRCODE='23514';
  END IF;
  IF OLD.status<>'submitted' AND NEW.status<>OLD.status THEN
    RAISE EXCEPTION 'Terminal bid revision cannot transition' USING ERRCODE='23514';
  END IF;
  RETURN NEW;
END;
$$;
CREATE TRIGGER protect_bid_versions BEFORE UPDATE OR DELETE ON bid_versions FOR EACH ROW EXECUTE FUNCTION protect_bid_terms();

-- Verify snapshot consistency; application must also lock load/bid and recheck eligibility.
CREATE FUNCTION check_booking_snapshot() RETURNS trigger LANGUAGE plpgsql SET search_path=haulhub,public AS $$
DECLARE v bid_versions%ROWTYPE;
BEGIN
  SELECT * INTO v FROM bid_versions WHERE id=NEW.bid_version_id FOR UPDATE;
  IF NOT FOUND OR v.status<>'submitted' OR v.expires_at<=now() OR
     (NEW.freight_amount,NEW.platform_fee,NEW.tax_amount,NEW.currency,NEW.terms_snapshot)
     IS DISTINCT FROM (v.freight_amount,v.platform_fee,v.tax_amount,v.currency,v.terms) THEN
    RAISE EXCEPTION 'Booking requires a valid matching submitted offer' USING ERRCODE='23514';
  END IF;
  RETURN NEW;
END;
$$;
CREATE TRIGGER check_booking_terms BEFORE INSERT ON bookings FOR EACH ROW EXECUTE FUNCTION check_booking_snapshot();

-- Full reversals only; partial payments can be recorded as separate payment entries.
CREATE FUNCTION check_settlement_reversal() RETURNS trigger LANGUAGE plpgsql SET search_path=haulhub,public AS $$
DECLARE original settlement_entries%ROWTYPE;
BEGIN
  IF NEW.kind='reversal' THEN
    SELECT * INTO original FROM settlement_entries WHERE id=NEW.reverses_id;
    IF NOT FOUND OR original.kind<>'payment' OR original.invoice_id<>NEW.invoice_id OR original.amount<>NEW.amount THEN
      RAISE EXCEPTION 'Reversal must match original payment' USING ERRCODE='23514';
    END IF;
  END IF;
  RETURN NEW;
END;
$$;
CREATE TRIGGER check_reversal BEFORE INSERT ON settlement_entries FOR EACH ROW EXECUTE FUNCTION check_settlement_reversal();

-- Internal finance projection, not exposed directly to end users.
CREATE VIEW invoice_balances AS
SELECT i.id AS invoice_id, i.currency, i.total_amount,
       coalesce(a.net_adjustments,0) AS net_adjustments,
       coalesce(s.net_settlements,0) AS net_settlements,
       i.total_amount+coalesce(a.net_adjustments,0)-coalesce(s.net_settlements,0) AS outstanding_amount
FROM invoices i
LEFT JOIN (SELECT invoice_id, sum(CASE WHEN kind='debit' THEN amount ELSE -amount END) net_adjustments FROM invoice_adjustments GROUP BY invoice_id) a ON a.invoice_id=i.id
LEFT JOIN (SELECT invoice_id, sum(CASE WHEN kind='payment' THEN amount ELSE -amount END) net_settlements FROM settlement_entries GROUP BY invoice_id) s ON s.invoice_id=i.id;
