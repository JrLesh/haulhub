# HaulHub — Data dictionary v1.0
Source of truth: `01_schema.sql`. Column definitions and constraints below are generated from the same model. All identifiers are UUIDs unless stated; timestamps use timestamptz.

## 01 Identity & access
### `users`
Account identity and authentication state

| Column | PostgreSQL definition | Meaning |
|---|---|---|
| `id` | `uuid PRIMARY KEY DEFAULT gen_random_uuid()` | Unique row identifier |
| `email` | `text NOT NULL UNIQUE CHECK (email = lower(btrim(email)) AND length(email)>0)` | Normalised login email |
| `password_hash` | `text NOT NULL` | Framework-generated password hash; never plaintext |
| `full_name` | `text NOT NULL` | Display name |
| `email_verified_at` | `timestamptz` | Email verification timestamp |
| `status` | `text NOT NULL DEFAULT 'active' CHECK (status IN ('active','suspended','disabled'))` | Account state |
| `created_at` | `timestamptz NOT NULL DEFAULT now()` | Server creation timestamp |

**Additional constraints and indexes:**

### `organisations`
Shipper, carrier or broker legal organisation

| Column | PostgreSQL definition | Meaning |
|---|---|---|
| `id` | `uuid PRIMARY KEY DEFAULT gen_random_uuid()` | Unique row identifier |
| `name` | `text NOT NULL` | Trading name |
| `kind` | `text NOT NULL CHECK (kind IN ('shipper','carrier','broker','platform'))` | Organisation type |
| `registration_no` | `text` | Company registration identifier, where applicable |
| `status` | `text NOT NULL DEFAULT 'active' CHECK (status IN ('active','suspended','disabled'))` | Operational account state |
| `created_at` | `timestamptz NOT NULL DEFAULT now()` | Server creation timestamp |

**Additional constraints and indexes:**

### `memberships`
Organisation-scoped user access

| Column | PostgreSQL definition | Meaning |
|---|---|---|
| `id` | `uuid PRIMARY KEY DEFAULT gen_random_uuid()` | Unique row identifier |
| `user_id` | `uuid NOT NULL REFERENCES users(id)` | Member account |
| `org_id` | `uuid NOT NULL REFERENCES organisations(id)` | Organisation |
| `status` | `text NOT NULL DEFAULT 'active' CHECK (status IN ('invited','active','revoked'))` | Membership state |
| `created_at` | `timestamptz NOT NULL DEFAULT now()` | Server creation timestamp |

**Additional constraints and indexes:**
- `UNIQUE (user_id, org_id)`
- `UNIQUE (id, org_id)`
- `CREATE INDEX ix_memberships_org ON memberships (org_id, status);`

### `roles`
Permission bundles

| Column | PostgreSQL definition | Meaning |
|---|---|---|
| `id` | `uuid PRIMARY KEY DEFAULT gen_random_uuid()` | Unique row identifier |
| `code` | `text NOT NULL UNIQUE` | Role code, e.g. shipper_admin |
| `scope` | `text NOT NULL CHECK (scope IN ('organisation','platform'))` | Role scope |
| `created_at` | `timestamptz NOT NULL DEFAULT now()` | Server creation timestamp |

**Additional constraints and indexes:**

### `permissions`
Named backend policy capabilities

| Column | PostgreSQL definition | Meaning |
|---|---|---|
| `id` | `uuid PRIMARY KEY DEFAULT gen_random_uuid()` | Unique row identifier |
| `code` | `text NOT NULL UNIQUE` | Permission code |
| `created_at` | `timestamptz NOT NULL DEFAULT now()` | Server creation timestamp |

**Additional constraints and indexes:**

### `role_permissions`
Permission membership of a role

| Column | PostgreSQL definition | Meaning |
|---|---|---|
| `id` | `uuid PRIMARY KEY DEFAULT gen_random_uuid()` | Unique row identifier |
| `role_id` | `uuid NOT NULL REFERENCES roles(id)` | Role |
| `permission_id` | `uuid NOT NULL REFERENCES permissions(id)` | Permission |
| `created_at` | `timestamptz NOT NULL DEFAULT now()` | Server creation timestamp |

**Additional constraints and indexes:**
- `UNIQUE (role_id, permission_id)`

### `membership_roles`
Roles granted to a membership

| Column | PostgreSQL definition | Meaning |
|---|---|---|
| `id` | `uuid PRIMARY KEY DEFAULT gen_random_uuid()` | Unique row identifier |
| `membership_id` | `uuid NOT NULL REFERENCES memberships(id)` | Member |
| `role_id` | `uuid NOT NULL REFERENCES roles(id)` | Granted role |
| `assigned_by` | `uuid REFERENCES users(id)` | Granting actor; nullable for initial bootstrap |
| `created_at` | `timestamptz NOT NULL DEFAULT now()` | Server creation timestamp |

**Additional constraints and indexes:**
- `UNIQUE (membership_id, role_id)`

### `invitations`
Expiring one-time organisation invitations

| Column | PostgreSQL definition | Meaning |
|---|---|---|
| `id` | `uuid PRIMARY KEY DEFAULT gen_random_uuid()` | Unique row identifier |
| `org_id` | `uuid NOT NULL REFERENCES organisations(id)` | Inviting organisation |
| `email` | `text NOT NULL CHECK (email=lower(btrim(email)))` | Normalised invitee address |
| `role_id` | `uuid NOT NULL REFERENCES roles(id)` | Proposed role |
| `invited_by` | `uuid NOT NULL REFERENCES users(id)` | Authorising actor |
| `token_hash` | `text NOT NULL UNIQUE` | Hash of one-time token |
| `expires_at` | `timestamptz NOT NULL` | Expiry |
| `used_at` | `timestamptz` | Consumption time |
| `created_at` | `timestamptz NOT NULL DEFAULT now()` | Server creation timestamp |

**Additional constraints and indexes:**
- `CHECK (used_at IS NULL OR used_at <= expires_at)`

### `broker_delegations`
Explicit time-limited assistance authorisation

| Column | PostgreSQL definition | Meaning |
|---|---|---|
| `id` | `uuid PRIMARY KEY DEFAULT gen_random_uuid()` | Unique row identifier |
| `broker_org_id` | `uuid NOT NULL REFERENCES organisations(id)` | Broker organisation |
| `client_org_id` | `uuid NOT NULL REFERENCES organisations(id)` | Represented shipper or carrier |
| `granted_by` | `uuid NOT NULL REFERENCES users(id)` | Client authorising actor |
| `scope` | `text NOT NULL` | Approved permission scope |
| `expires_at` | `timestamptz NOT NULL` | Authorisation expiry |
| `revoked_at` | `timestamptz` | Revocation timestamp |
| `created_at` | `timestamptz NOT NULL DEFAULT now()` | Server creation timestamp |

**Additional constraints and indexes:**
- `CHECK (broker_org_id <> client_org_id)`

## 05 Compliance
### `documents`
Private file metadata, never public URLs

| Column | PostgreSQL definition | Meaning |
|---|---|---|
| `id` | `uuid PRIMARY KEY DEFAULT gen_random_uuid()` | Unique row identifier |
| `owner_org_id` | `uuid NOT NULL REFERENCES organisations(id)` | Owning tenant |
| `uploaded_by` | `uuid NOT NULL REFERENCES users(id)` | Uploader |
| `storage_key` | `text NOT NULL UNIQUE` | Opaque private object identifier |
| `mime_type` | `text NOT NULL CHECK (mime_type IN ('application/pdf','image/jpeg','image/png'))` | Detected content type |
| `size_bytes` | `bigint NOT NULL CHECK (size_bytes BETWEEN 1 AND 10485760)` | File size; 10 MiB proposed limit |
| `sha256` | `char(64) NOT NULL CHECK (sha256 ~ '^[0-9a-f]{64}$')` | SHA-256 digest |
| `scan_state` | `text NOT NULL DEFAULT 'quarantined' CHECK (scan_state IN ('quarantined','clean','rejected'))` | Scan decision |
| `scanned_at` | `timestamptz` | Scan completion time |
| `created_at` | `timestamptz NOT NULL DEFAULT now()` | Server creation timestamp |

**Additional constraints and indexes:**
- `UNIQUE (id, owner_org_id)`
- `CHECK (scan_state='quarantined' OR scanned_at IS NOT NULL)`

### `verification_records`
Organisation verification decision and expiry

| Column | PostgreSQL definition | Meaning |
|---|---|---|
| `id` | `uuid PRIMARY KEY DEFAULT gen_random_uuid()` | Unique row identifier |
| `org_id` | `uuid NOT NULL REFERENCES organisations(id)` | Reviewed organisation |
| `status` | `text NOT NULL DEFAULT 'pending' CHECK (status IN ('pending','approved','rejected','expired','suspended'))` | Decision state |
| `reviewed_by` | `uuid REFERENCES users(id)` | Reviewer |
| `reviewed_at` | `timestamptz` | Decision timestamp |
| `reason` | `text` | Decision reason |
| `expires_at` | `timestamptz` | Validity end |
| `created_at` | `timestamptz NOT NULL DEFAULT now()` | Server creation timestamp |

**Additional constraints and indexes:**
- `UNIQUE (id, org_id)`
- `CHECK (status='pending' OR (reviewed_by IS NOT NULL AND reviewed_at IS NOT NULL AND reason IS NOT NULL))`
- `CHECK (status<>'approved' OR (expires_at IS NOT NULL AND expires_at>reviewed_at))`
- `CREATE INDEX ix_verifications_org ON verification_records (org_id, created_at DESC, id);`

### `verification_documents`
Evidence attached to a verification

| Column | PostgreSQL definition | Meaning |
|---|---|---|
| `id` | `uuid PRIMARY KEY DEFAULT gen_random_uuid()` | Unique row identifier |
| `verification_id` | `uuid NOT NULL` | Verification record |
| `org_id` | `uuid NOT NULL` | Common tenant |
| `document_id` | `uuid NOT NULL` | Private evidence document |
| `created_at` | `timestamptz NOT NULL DEFAULT now()` | Server creation timestamp |

**Additional constraints and indexes:**
- `FOREIGN KEY (verification_id, org_id) REFERENCES verification_records(id, org_id)`
- `FOREIGN KEY (document_id, org_id) REFERENCES documents(id, owner_org_id)`
- `UNIQUE (verification_id, document_id)`

### `incidents`
Operational incident with separate status

| Column | PostgreSQL definition | Meaning |
|---|---|---|
| `id` | `uuid PRIMARY KEY DEFAULT gen_random_uuid()` | Unique row identifier |
| `shipment_id` | `uuid NOT NULL REFERENCES shipments(id)` | Affected shipment |
| `reported_by` | `uuid NOT NULL REFERENCES users(id)` | Reporting actor |
| `owner_user_id` | `uuid REFERENCES users(id)` | Assigned case owner |
| `kind` | `text NOT NULL` | Incident category |
| `severity` | `text NOT NULL CHECK (severity IN ('low','medium','high','critical'))` | Triage severity |
| `notes` | `text NOT NULL` | Initial details |
| `status` | `text NOT NULL DEFAULT 'open' CHECK (status IN ('open','investigating','resolved'))` | Case state |
| `resolved_at` | `timestamptz` | Resolution time |
| `resolution` | `text` | Resolution reason |
| `created_at` | `timestamptz NOT NULL DEFAULT now()` | Server creation timestamp |

**Additional constraints and indexes:**
- `CHECK (status<>'resolved' OR (resolved_at IS NOT NULL AND resolution IS NOT NULL))`
- `CREATE INDEX ix_incident_queue ON incidents (status, severity, created_at);`

### `disputes`
Delivery or finance dispute case

| Column | PostgreSQL definition | Meaning |
|---|---|---|
| `id` | `uuid PRIMARY KEY DEFAULT gen_random_uuid()` | Unique row identifier |
| `shipment_id` | `uuid NOT NULL REFERENCES shipments(id)` | Affected shipment |
| `raised_by` | `uuid NOT NULL REFERENCES users(id)` | Reporting actor |
| `owner_user_id` | `uuid REFERENCES users(id)` | Case owner |
| `kind` | `text NOT NULL CHECK (kind IN ('delivery','finance'))` | Dispute category |
| `reason` | `text NOT NULL` | Dispute reason |
| `status` | `text NOT NULL DEFAULT 'open' CHECK (status IN ('open','investigating','resolved'))` | Case state |
| `resolved_at` | `timestamptz` | Resolution time |
| `resolution` | `text` | Resolution details |
| `created_at` | `timestamptz NOT NULL DEFAULT now()` | Server creation timestamp |

**Additional constraints and indexes:**
- `CHECK (status<>'resolved' OR (resolved_at IS NOT NULL AND resolution IS NOT NULL))`
- `CREATE INDEX ix_dispute_closure ON disputes (shipment_id, kind) WHERE status<>'resolved';`
- `CREATE INDEX ix_dispute_queue ON disputes (status, created_at);`

### `case_events`
Append-only case timeline and evidence links

| Column | PostgreSQL definition | Meaning |
|---|---|---|
| `id` | `uuid PRIMARY KEY DEFAULT gen_random_uuid()` | Unique row identifier |
| `incident_id` | `uuid REFERENCES incidents(id)` | Incident when applicable |
| `dispute_id` | `uuid REFERENCES disputes(id)` | Dispute when applicable |
| `actor_user_id` | `uuid NOT NULL REFERENCES users(id)` | Case actor |
| `document_id` | `uuid REFERENCES documents(id)` | Optional evidence |
| `event_type` | `text NOT NULL` | Action code |
| `notes` | `text NOT NULL` | Decision or update |
| `created_at` | `timestamptz NOT NULL DEFAULT now()` | Server creation timestamp |

**Additional constraints and indexes:**
- `CHECK ((incident_id IS NOT NULL)::integer + (dispute_id IS NOT NULL)::integer = 1)`
- `CREATE INDEX ix_case_incident ON case_events (incident_id, created_at);`
- `CREATE INDEX ix_case_dispute ON case_events (dispute_id, created_at);`

## 02 Marketplace
### `loads`
Freight request and lifecycle

| Column | PostgreSQL definition | Meaning |
|---|---|---|
| `id` | `uuid PRIMARY KEY DEFAULT gen_random_uuid()` | Unique row identifier |
| `shipper_org_id` | `uuid NOT NULL REFERENCES organisations(id)` | Owning shipper |
| `created_by` | `uuid NOT NULL REFERENCES users(id)` | Creating actor |
| `reference` | `text NOT NULL UNIQUE` | Public-facing load reference |
| `cargo_description` | `text NOT NULL` | Non-sensitive freight description |
| `cargo_category` | `text NOT NULL` | Supported cargo classification |
| `equipment_type` | `text NOT NULL` | Required equipment |
| `weight_kg` | `numeric(12,2) NOT NULL CHECK (weight_kg>0)` | Cargo mass |
| `status` | `text NOT NULL DEFAULT 'draft' CHECK (status IN ('draft','published','booked','expired','cancelled'))` | Load lifecycle |
| `version` | `integer NOT NULL DEFAULT 1 CHECK (version>0)` | Optimistic concurrency version |
| `expires_at` | `timestamptz` | Bidding deadline |
| `published_at` | `timestamptz` | Publication time |
| `created_at` | `timestamptz NOT NULL DEFAULT now()` | Server creation timestamp |

**Additional constraints and indexes:**
- `UNIQUE (id, shipper_org_id)`
- `CHECK (status<>'published' OR (expires_at IS NOT NULL AND published_at IS NOT NULL AND expires_at>published_at))`
- `CREATE INDEX ix_load_market ON loads (equipment_type, expires_at, id) WHERE status='published';`
- `CREATE INDEX ix_load_owner ON loads (shipper_org_id, status, created_at DESC);`

### `load_stops`
Single pickup and delivery per load

| Column | PostgreSQL definition | Meaning |
|---|---|---|
| `id` | `uuid PRIMARY KEY DEFAULT gen_random_uuid()` | Unique row identifier |
| `load_id` | `uuid NOT NULL REFERENCES loads(id)` | Parent load |
| `kind` | `text NOT NULL CHECK (kind IN ('pickup','delivery'))` | Stop role |
| `region` | `text NOT NULL` | Public search region |
| `city` | `text NOT NULL` | Public search city |
| `address` | `text NOT NULL` | Restricted exact location |
| `contact_name` | `text` | Restricted contact |
| `contact_phone` | `text` | Restricted phone |
| `instructions` | `text` | Restricted stop instructions |
| `window_start` | `timestamptz NOT NULL` | Earliest service time |
| `window_end` | `timestamptz NOT NULL` | Latest service time |
| `created_at` | `timestamptz NOT NULL DEFAULT now()` | Server creation timestamp |

**Additional constraints and indexes:**
- `UNIQUE (load_id, kind)`
- `CHECK (window_end>window_start)`
- `CREATE INDEX ix_stops_search ON load_stops (kind, region, city, window_start, load_id);`

### `bids`
Carrier offer identity for a load

| Column | PostgreSQL definition | Meaning |
|---|---|---|
| `id` | `uuid PRIMARY KEY DEFAULT gen_random_uuid()` | Unique row identifier |
| `load_id` | `uuid NOT NULL REFERENCES loads(id)` | Target freight request |
| `carrier_org_id` | `uuid NOT NULL REFERENCES organisations(id)` | Offering carrier |
| `created_at` | `timestamptz NOT NULL DEFAULT now()` | Server creation timestamp |

**Additional constraints and indexes:**
- `UNIQUE (load_id, carrier_org_id)`
- `UNIQUE (id, load_id, carrier_org_id)`
- `CREATE INDEX ix_bids_carrier ON bids (carrier_org_id, created_at DESC);`

### `bid_versions`
Versioned offer terms and revision state

| Column | PostgreSQL definition | Meaning |
|---|---|---|
| `id` | `uuid PRIMARY KEY DEFAULT gen_random_uuid()` | Unique row identifier |
| `bid_id` | `uuid NOT NULL REFERENCES bids(id)` | Stable offer identity |
| `revision` | `integer NOT NULL CHECK (revision>0)` | Revision number |
| `submitted_by` | `uuid NOT NULL REFERENCES users(id)` | Submitting actor |
| `freight_amount` | `numeric(14,2) NOT NULL CHECK (freight_amount>0)` | Base freight in ZAR |
| `platform_fee` | `numeric(14,2) NOT NULL CHECK (platform_fee>=0)` | Disclosed fee |
| `tax_amount` | `numeric(14,2) NOT NULL CHECK (tax_amount>=0)` | Disclosed tax |
| `total_amount` | `numeric(14,2) GENERATED ALWAYS AS (freight_amount+platform_fee+tax_amount) STORED` | Computed customer total |
| `currency` | `char(3) NOT NULL DEFAULT 'ZAR' CHECK (currency='ZAR')` | MVP currency |
| `terms` | `text NOT NULL` | Quoted commercial terms |
| `expires_at` | `timestamptz NOT NULL` | Offer expiry |
| `status` | `text NOT NULL DEFAULT 'submitted' CHECK (status IN ('submitted','accepted','rejected','withdrawn','expired','superseded'))` | Revision state |
| `created_at` | `timestamptz NOT NULL DEFAULT now()` | Server creation timestamp |

**Additional constraints and indexes:**
- `UNIQUE (bid_id, revision)`
- `UNIQUE (id, bid_id)`
- `CREATE UNIQUE INDEX ux_bid_live ON bid_versions (bid_id) WHERE status IN ('submitted','accepted');`
- `CREATE INDEX ix_bid_expiry ON bid_versions (expires_at) WHERE status='submitted';`

### `bookings`
Immutable award and commercial snapshot

| Column | PostgreSQL definition | Meaning |
|---|---|---|
| `id` | `uuid PRIMARY KEY DEFAULT gen_random_uuid()` | Unique row identifier |
| `load_id` | `uuid NOT NULL UNIQUE` | Awarded load |
| `shipper_org_id` | `uuid NOT NULL` | Booking shipper |
| `carrier_org_id` | `uuid NOT NULL` | Awarded carrier |
| `bid_id` | `uuid NOT NULL` | Awarded offer |
| `bid_version_id` | `uuid NOT NULL UNIQUE` | Accepted revision |
| `accepted_by` | `uuid NOT NULL REFERENCES users(id)` | Award actor |
| `freight_amount` | `numeric(14,2) NOT NULL CHECK (freight_amount>0)` | Agreed base amount |
| `platform_fee` | `numeric(14,2) NOT NULL CHECK (platform_fee>=0)` | Agreed fee |
| `tax_amount` | `numeric(14,2) NOT NULL CHECK (tax_amount>=0)` | Agreed tax |
| `total_amount` | `numeric(14,2) GENERATED ALWAYS AS (freight_amount+platform_fee+tax_amount) STORED` | Agreed total |
| `currency` | `char(3) NOT NULL DEFAULT 'ZAR' CHECK (currency='ZAR')` | Currency |
| `terms_snapshot` | `text NOT NULL` | Immutable accepted terms |
| `rounding_policy` | `text NOT NULL` | Disclosed rounding rule |
| `created_at` | `timestamptz NOT NULL DEFAULT now()` | Server creation timestamp |

**Additional constraints and indexes:**
- `FOREIGN KEY (load_id, shipper_org_id) REFERENCES loads(id, shipper_org_id)`
- `FOREIGN KEY (bid_id, load_id, carrier_org_id) REFERENCES bids(id, load_id, carrier_org_id)`
- `FOREIGN KEY (bid_version_id, bid_id) REFERENCES bid_versions(id, bid_id)`
- `UNIQUE (id, carrier_org_id)`
- `CHECK (shipper_org_id <> carrier_org_id)`
- `CREATE INDEX ix_bookings_carrier ON bookings (carrier_org_id, created_at DESC);`
- `CREATE INDEX ix_bookings_shipper ON bookings (shipper_org_id, created_at DESC);`

## 03 Fleet
### `vehicles`
Carrier truck and trailer equipment record

| Column | PostgreSQL definition | Meaning |
|---|---|---|
| `id` | `uuid PRIMARY KEY DEFAULT gen_random_uuid()` | Unique row identifier |
| `carrier_org_id` | `uuid NOT NULL REFERENCES organisations(id)` | Owning carrier |
| `registration_no` | `text NOT NULL CHECK (registration_no=upper(btrim(registration_no)))` | Normalised registration |
| `equipment_type` | `text NOT NULL` | Equipment class |
| `capacity_kg` | `numeric(12,2) NOT NULL CHECK (capacity_kg>0)` | Maximum cargo mass |
| `status` | `text NOT NULL DEFAULT 'pending' CHECK (status IN ('pending','approved','suspended','retired'))` | Eligibility state |
| `created_at` | `timestamptz NOT NULL DEFAULT now()` | Server creation timestamp |

**Additional constraints and indexes:**
- `UNIQUE (carrier_org_id, registration_no)`
- `UNIQUE (id, carrier_org_id)`
- `CREATE INDEX ix_vehicles_carrier ON vehicles (carrier_org_id, status);`

### `drivers`
Carrier driver and linked account

| Column | PostgreSQL definition | Meaning |
|---|---|---|
| `id` | `uuid PRIMARY KEY DEFAULT gen_random_uuid()` | Unique row identifier |
| `carrier_org_id` | `uuid NOT NULL REFERENCES organisations(id)` | Owning carrier |
| `user_id` | `uuid NOT NULL REFERENCES users(id)` | Driver account |
| `status` | `text NOT NULL DEFAULT 'pending' CHECK (status IN ('pending','approved','suspended','retired'))` | Eligibility state |
| `created_at` | `timestamptz NOT NULL DEFAULT now()` | Server creation timestamp |

**Additional constraints and indexes:**
- `UNIQUE (carrier_org_id, user_id)`
- `UNIQUE (id, carrier_org_id)`
- `CREATE INDEX ix_drivers_carrier ON drivers (carrier_org_id, status);`

### `vehicle_credentials`
Vehicle eligibility evidence and expiry

| Column | PostgreSQL definition | Meaning |
|---|---|---|
| `id` | `uuid PRIMARY KEY DEFAULT gen_random_uuid()` | Unique row identifier |
| `vehicle_id` | `uuid NOT NULL` | Vehicle |
| `carrier_org_id` | `uuid NOT NULL` | Common tenant |
| `document_id` | `uuid NOT NULL` | Supporting evidence |
| `kind` | `text NOT NULL` | Credential type |
| `status` | `text NOT NULL CHECK (status IN ('pending','approved','rejected','revoked'))` | Review state |
| `expires_at` | `timestamptz NOT NULL` | Validity end |
| `reviewed_by` | `uuid REFERENCES users(id)` | Reviewer |
| `reviewed_at` | `timestamptz` | Decision timestamp |
| `created_at` | `timestamptz NOT NULL DEFAULT now()` | Server creation timestamp |

**Additional constraints and indexes:**
- `FOREIGN KEY (vehicle_id, carrier_org_id) REFERENCES vehicles(id, carrier_org_id)`
- `FOREIGN KEY (document_id, carrier_org_id) REFERENCES documents(id, owner_org_id)`
- `CHECK (status<>'approved' OR (reviewed_by IS NOT NULL AND reviewed_at IS NOT NULL AND expires_at>reviewed_at))`
- `CREATE INDEX ix_vehicle_creds ON vehicle_credentials (vehicle_id, kind, expires_at);`

### `driver_credentials`
Driver permits and licence evidence

| Column | PostgreSQL definition | Meaning |
|---|---|---|
| `id` | `uuid PRIMARY KEY DEFAULT gen_random_uuid()` | Unique row identifier |
| `driver_id` | `uuid NOT NULL` | Driver |
| `carrier_org_id` | `uuid NOT NULL` | Common tenant |
| `document_id` | `uuid NOT NULL` | Supporting evidence |
| `kind` | `text NOT NULL` | Credential type |
| `status` | `text NOT NULL CHECK (status IN ('pending','approved','rejected','revoked'))` | Review state |
| `expires_at` | `timestamptz NOT NULL` | Validity end |
| `reviewed_by` | `uuid REFERENCES users(id)` | Reviewer |
| `reviewed_at` | `timestamptz` | Decision timestamp |
| `created_at` | `timestamptz NOT NULL DEFAULT now()` | Server creation timestamp |

**Additional constraints and indexes:**
- `FOREIGN KEY (driver_id, carrier_org_id) REFERENCES drivers(id, carrier_org_id)`
- `FOREIGN KEY (document_id, carrier_org_id) REFERENCES documents(id, owner_org_id)`
- `CHECK (status<>'approved' OR (reviewed_by IS NOT NULL AND reviewed_at IS NOT NULL AND expires_at>reviewed_at))`
- `CREATE INDEX ix_driver_creds ON driver_credentials (driver_id, kind, expires_at);`

## 04 Shipment operations
### `shipments`
Operational lifecycle for one booking

| Column | PostgreSQL definition | Meaning |
|---|---|---|
| `id` | `uuid PRIMARY KEY DEFAULT gen_random_uuid()` | Unique row identifier |
| `booking_id` | `uuid NOT NULL UNIQUE` | Parent booking |
| `carrier_org_id` | `uuid NOT NULL` | Booked carrier |
| `reference` | `text NOT NULL UNIQUE` | Shipment reference |
| `status` | `text NOT NULL DEFAULT 'booked' CHECK (status IN ('booked','assigned','collected','in_transit','arrived','delivered','closed','cancelled'))` | Physical lifecycle |
| `version` | `integer NOT NULL DEFAULT 1 CHECK (version>0)` | Optimistic concurrency version |
| `created_at` | `timestamptz NOT NULL DEFAULT now()` | Server creation timestamp |

**Additional constraints and indexes:**
- `FOREIGN KEY (booking_id, carrier_org_id) REFERENCES bookings(id, carrier_org_id)`
- `UNIQUE (id, carrier_org_id)`
- `CREATE INDEX ix_shipments_carrier ON shipments (carrier_org_id, status, created_at DESC);`

### `assignments`
Truck and driver reservations

| Column | PostgreSQL definition | Meaning |
|---|---|---|
| `id` | `uuid PRIMARY KEY DEFAULT gen_random_uuid()` | Unique row identifier |
| `shipment_id` | `uuid NOT NULL` | Assigned shipment |
| `carrier_org_id` | `uuid NOT NULL` | Common carrier |
| `vehicle_id` | `uuid NOT NULL` | Assigned vehicle |
| `driver_id` | `uuid NOT NULL` | Assigned driver |
| `assigned_by` | `uuid NOT NULL REFERENCES users(id)` | Dispatcher |
| `reserved_from` | `timestamptz NOT NULL` | Reservation start |
| `reserved_until` | `timestamptz NOT NULL` | Reservation end |
| `status` | `text NOT NULL DEFAULT 'active' CHECK (status IN ('active','revoked','completed'))` | Reservation state |
| `ended_at` | `timestamptz` | Revocation or completion time |
| `end_reason` | `text` | Reason for termination |
| `created_at` | `timestamptz NOT NULL DEFAULT now()` | Server creation timestamp |

**Additional constraints and indexes:**
- `FOREIGN KEY (shipment_id, carrier_org_id) REFERENCES shipments(id, carrier_org_id)`
- `FOREIGN KEY (vehicle_id, carrier_org_id) REFERENCES vehicles(id, carrier_org_id)`
- `FOREIGN KEY (driver_id, carrier_org_id) REFERENCES drivers(id, carrier_org_id)`
- `CHECK (reserved_until>reserved_from)`
- `CHECK (status='active' OR ended_at IS NOT NULL)`
- `EXCLUDE USING gist (vehicle_id WITH =, tstzrange(reserved_from,reserved_until,'[)') WITH &&) WHERE (status='active')`
- `EXCLUDE USING gist (driver_id WITH =, tstzrange(reserved_from,reserved_until,'[)') WITH &&) WHERE (status='active')`
- `CREATE UNIQUE INDEX ux_assignment_active ON assignments (shipment_id) WHERE status='active';`
- `CREATE INDEX ix_driver_jobs ON assignments (driver_id, status, reserved_from);`

### `shipment_events`
Append-only state and tracking event log

| Column | PostgreSQL definition | Meaning |
|---|---|---|
| `id` | `uuid PRIMARY KEY DEFAULT gen_random_uuid()` | Unique row identifier |
| `shipment_id` | `uuid NOT NULL REFERENCES shipments(id)` | Parent shipment |
| `actor_user_id` | `uuid NOT NULL REFERENCES users(id)` | Authenticated actor |
| `client_event_id` | `uuid NOT NULL` | Client-generated retry ID |
| `expected_version` | `integer NOT NULL CHECK (expected_version>0)` | Version supplied by caller |
| `event_type` | `text NOT NULL` | Domain event code |
| `from_status` | `text NOT NULL` | Prior state |
| `to_status` | `text NOT NULL` | Resulting state |
| `latitude` | `numeric(9,6) CHECK (latitude BETWEEN -90 AND 90)` | Optional permitted latitude |
| `longitude` | `numeric(9,6) CHECK (longitude BETWEEN -180 AND 180)` | Optional permitted longitude |
| `captured_at` | `timestamptz` | Client location capture time |
| `reason` | `text` | Transition or exception reason |
| `created_at` | `timestamptz NOT NULL DEFAULT now()` | Server creation timestamp |

**Additional constraints and indexes:**
- `UNIQUE (shipment_id, client_event_id)`
- `CHECK ((latitude IS NULL)=(longitude IS NULL))`
- `CHECK (latitude IS NULL OR captured_at IS NOT NULL)`
- `CREATE INDEX ix_shipment_timeline ON shipment_events (shipment_id, created_at, id);`

### `pod_versions`
Versioned proof of delivery and decision

| Column | PostgreSQL definition | Meaning |
|---|---|---|
| `id` | `uuid PRIMARY KEY DEFAULT gen_random_uuid()` | Unique row identifier |
| `shipment_id` | `uuid NOT NULL REFERENCES shipments(id)` | Delivery shipment |
| `document_id` | `uuid NOT NULL REFERENCES documents(id)` | Private file metadata |
| `version` | `integer NOT NULL CHECK (version>0)` | Evidence revision |
| `submitted_by` | `uuid NOT NULL REFERENCES users(id)` | Submitting actor |
| `status` | `text NOT NULL DEFAULT 'pending_review' CHECK (status IN ('pending_review','accepted','disputed','superseded'))` | Receipt decision |
| `reviewed_by` | `uuid REFERENCES users(id)` | Authorised receipt reviewer |
| `reviewed_at` | `timestamptz` | Decision time |
| `reason` | `text` | Decision or dispute reason |
| `created_at` | `timestamptz NOT NULL DEFAULT now()` | Server creation timestamp |

**Additional constraints and indexes:**
- `UNIQUE (shipment_id, version)`
- `CHECK (status NOT IN ('accepted','disputed') OR (reviewed_by IS NOT NULL AND reviewed_at IS NOT NULL))`
- `CREATE UNIQUE INDEX ux_pod_current ON pod_versions (shipment_id) WHERE status IN ('pending_review','accepted','disputed');`

## 06 Finance
### `invoices`
Issued immutable invoice record; not a payment instruction

| Column | PostgreSQL definition | Meaning |
|---|---|---|
| `id` | `uuid PRIMARY KEY DEFAULT gen_random_uuid()` | Unique row identifier |
| `booking_id` | `uuid NOT NULL REFERENCES bookings(id)` | Source booking |
| `issuer_org_id` | `uuid NOT NULL REFERENCES organisations(id)` | Legal issuer, policy pending |
| `recipient_org_id` | `uuid NOT NULL REFERENCES organisations(id)` | Invoice recipient |
| `invoice_no` | `text NOT NULL` | Issuer reference |
| `issued_by` | `uuid NOT NULL REFERENCES users(id)` | Authorised issuer actor |
| `freight_amount` | `numeric(14,2) NOT NULL CHECK (freight_amount>=0)` | Base freight |
| `platform_fee` | `numeric(14,2) NOT NULL CHECK (platform_fee>=0)` | Platform fee |
| `tax_amount` | `numeric(14,2) NOT NULL CHECK (tax_amount>=0)` | Tax |
| `total_amount` | `numeric(14,2) GENERATED ALWAYS AS (freight_amount+platform_fee+tax_amount) STORED` | Issued total |
| `currency` | `char(3) NOT NULL DEFAULT 'ZAR' CHECK (currency='ZAR')` | Currency |
| `issued_at` | `timestamptz NOT NULL DEFAULT now()` | Issue time |
| `billing_snapshot` | `jsonb NOT NULL` | Issued party details and commercial terms |
| `created_at` | `timestamptz NOT NULL DEFAULT now()` | Server creation timestamp |

**Additional constraints and indexes:**
- `UNIQUE (issuer_org_id, invoice_no)`
- `CHECK (issuer_org_id<>recipient_org_id)`
- `CHECK (freight_amount+platform_fee+tax_amount>0)`
- `CREATE INDEX ix_invoices_booking ON invoices (booking_id);`

### `invoice_adjustments`
Linked debit or credit correction records

| Column | PostgreSQL definition | Meaning |
|---|---|---|
| `id` | `uuid PRIMARY KEY DEFAULT gen_random_uuid()` | Unique row identifier |
| `invoice_id` | `uuid NOT NULL REFERENCES invoices(id)` | Original invoice |
| `reference` | `text NOT NULL` | Correction reference |
| `kind` | `text NOT NULL CHECK (kind IN ('debit','credit'))` | Adjustment sign |
| `amount` | `numeric(14,2) NOT NULL CHECK (amount>0)` | Adjustment total in ZAR |
| `reason` | `text NOT NULL` | Correction reason |
| `approved_by` | `uuid NOT NULL REFERENCES users(id)` | Authorised approver |
| `created_at` | `timestamptz NOT NULL DEFAULT now()` | Server creation timestamp |

**Additional constraints and indexes:**
- `UNIQUE (invoice_id, reference)`

### `settlement_entries`
Append-only external/manual settlement ledger

| Column | PostgreSQL definition | Meaning |
|---|---|---|
| `id` | `uuid PRIMARY KEY DEFAULT gen_random_uuid()` | Unique row identifier |
| `invoice_id` | `uuid NOT NULL REFERENCES invoices(id)` | Applied invoice |
| `kind` | `text NOT NULL CHECK (kind IN ('payment','reversal'))` | Payment adds; reversal subtracts |
| `amount` | `numeric(14,2) NOT NULL CHECK (amount>0)` | Positive absolute ZAR amount |
| `provider` | `text` | External provider identifier |
| `external_reference` | `text` | External transaction reference |
| `reverses_id` | `uuid` | Original payment for full reversal |
| `recorded_by` | `uuid NOT NULL REFERENCES users(id)` | Recording actor |
| `approved_by` | `uuid REFERENCES users(id)` | Correction approver |
| `reason` | `text` | Adjustment reason |
| `occurred_at` | `timestamptz NOT NULL` | Externally observed timestamp |
| `created_at` | `timestamptz NOT NULL DEFAULT now()` | Server creation timestamp |

**Additional constraints and indexes:**
- `UNIQUE (id, invoice_id)`
- `FOREIGN KEY (reverses_id, invoice_id) REFERENCES settlement_entries(id, invoice_id)`
- `UNIQUE (reverses_id)`
- `CHECK ((provider IS NULL)=(external_reference IS NULL))`
- `CHECK ((kind='payment' AND reverses_id IS NULL) OR (kind='reversal' AND reverses_id IS NOT NULL AND reverses_id<>id AND approved_by IS NOT NULL AND reason IS NOT NULL))`
- `CREATE UNIQUE INDEX ux_settlement_ref ON settlement_entries (provider, external_reference) WHERE external_reference IS NOT NULL;`
- `CREATE INDEX ix_settlement_invoice ON settlement_entries (invoice_id, occurred_at);`

## 07 Communication
### `messages`
Shipment-scoped communication thread entries

| Column | PostgreSQL definition | Meaning |
|---|---|---|
| `id` | `uuid PRIMARY KEY DEFAULT gen_random_uuid()` | Unique row identifier |
| `shipment_id` | `uuid NOT NULL REFERENCES shipments(id)` | Thread shipment |
| `sender_user_id` | `uuid NOT NULL REFERENCES users(id)` | Authenticated sender |
| `body` | `text NOT NULL CHECK (length(btrim(body)) BETWEEN 1 AND 10000)` | Plain message text |
| `created_at` | `timestamptz NOT NULL DEFAULT now()` | Server creation timestamp |

**Additional constraints and indexes:**
- `CREATE INDEX ix_messages_thread ON messages (shipment_id, created_at, id);`

### `reviews`
One review per booked organisation after delivery

| Column | PostgreSQL definition | Meaning |
|---|---|---|
| `id` | `uuid PRIMARY KEY DEFAULT gen_random_uuid()` | Unique row identifier |
| `shipment_id` | `uuid NOT NULL REFERENCES shipments(id)` | Reviewed shipment |
| `reviewer_org_id` | `uuid NOT NULL REFERENCES organisations(id)` | Reviewing party |
| `reviewed_org_id` | `uuid NOT NULL REFERENCES organisations(id)` | Other booked party |
| `actor_user_id` | `uuid NOT NULL REFERENCES users(id)` | Submitting actor |
| `rating` | `smallint NOT NULL CHECK (rating BETWEEN 1 AND 5)` | Rating |
| `comment` | `text` | Review comment |
| `visibility` | `text NOT NULL DEFAULT 'visible' CHECK (visibility IN ('visible','hidden'))` | Moderation state |
| `created_at` | `timestamptz NOT NULL DEFAULT now()` | Server creation timestamp |

**Additional constraints and indexes:**
- `UNIQUE (shipment_id, reviewer_org_id)`
- `CHECK (reviewer_org_id<>reviewed_org_id)`

### `notifications`
Durable per-recipient notification

| Column | PostgreSQL definition | Meaning |
|---|---|---|
| `id` | `uuid PRIMARY KEY DEFAULT gen_random_uuid()` | Unique row identifier |
| `event_id` | `uuid NOT NULL REFERENCES outbox_events(id)` | Source domain event |
| `recipient_user_id` | `uuid NOT NULL REFERENCES users(id)` | Recipient |
| `subject` | `text NOT NULL` | Notification heading |
| `body` | `text NOT NULL` | Safe display body |
| `read_at` | `timestamptz` | Read timestamp |
| `created_at` | `timestamptz NOT NULL DEFAULT now()` | Server creation timestamp |

**Additional constraints and indexes:**
- `UNIQUE (event_id, recipient_user_id)`
- `CREATE INDEX ix_notifications_unread ON notifications (recipient_user_id, created_at DESC) WHERE read_at IS NULL;`

## 08 Infrastructure
### `audit_events`
Append-only security and business audit log

| Column | PostgreSQL definition | Meaning |
|---|---|---|
| `id` | `uuid PRIMARY KEY DEFAULT gen_random_uuid()` | Unique row identifier |
| `actor_user_id` | `uuid REFERENCES users(id)` | Actor; null for system |
| `org_id` | `uuid REFERENCES organisations(id)` | Represented tenant; null for platform system |
| `resource_type` | `text NOT NULL` | Resource class |
| `resource_id` | `uuid` | Affected resource identifier (polymorphic) |
| `action` | `text NOT NULL` | Action name |
| `reason` | `text` | Required for sensitive changes by service |
| `request_id` | `text NOT NULL` | Correlation identifier |
| `metadata` | `jsonb NOT NULL DEFAULT '{}'::jsonb` | Redacted action context |
| `created_at` | `timestamptz NOT NULL DEFAULT now()` | Server creation timestamp |

**Additional constraints and indexes:**
- `CREATE INDEX ix_audit_resource ON audit_events (resource_type, resource_id, created_at);`
- `CREATE INDEX ix_audit_tenant ON audit_events (org_id, created_at DESC);`

### `outbox_events`
Durable domain events for asynchronous dispatch

| Column | PostgreSQL definition | Meaning |
|---|---|---|
| `id` | `uuid PRIMARY KEY DEFAULT gen_random_uuid()` | Unique row identifier |
| `event_type` | `text NOT NULL` | Event name |
| `aggregate_type` | `text NOT NULL` | Resource class |
| `aggregate_id` | `uuid NOT NULL` | Resource identifier |
| `payload` | `jsonb NOT NULL` | Minimal non-secret event payload |
| `attempts` | `integer NOT NULL DEFAULT 0 CHECK (attempts>=0)` | Retry counter |
| `available_at` | `timestamptz NOT NULL DEFAULT now()` | Earliest dispatch time |
| `processed_at` | `timestamptz` | Successful publication time |
| `last_error` | `text` | Sanitised failure detail |
| `created_at` | `timestamptz NOT NULL DEFAULT now()` | Server creation timestamp |

**Additional constraints and indexes:**
- `CREATE INDEX ix_outbox_ready ON outbox_events (available_at, id) WHERE processed_at IS NULL;`

### `idempotency_keys`
Retry-safe response records

| Column | PostgreSQL definition | Meaning |
|---|---|---|
| `id` | `uuid PRIMARY KEY DEFAULT gen_random_uuid()` | Unique row identifier |
| `actor_user_id` | `uuid NOT NULL REFERENCES users(id)` | Authenticated actor |
| `org_id` | `uuid NOT NULL REFERENCES organisations(id)` | Active tenant |
| `operation` | `text NOT NULL` | Operation code |
| `request_key` | `text NOT NULL` | Client supplied idempotency key |
| `payload_hash` | `char(64) NOT NULL CHECK (payload_hash ~ '^[0-9a-f]{64}$')` | Canonical request digest |
| `response_status` | `smallint CHECK (response_status BETWEEN 200 AND 599)` | Stored response status |
| `response_body` | `jsonb` | Minimal safe response |
| `expires_at` | `timestamptz NOT NULL` | Retention deadline |
| `created_at` | `timestamptz NOT NULL DEFAULT now()` | Server creation timestamp |

**Additional constraints and indexes:**
- `UNIQUE (actor_user_id, org_id, operation, request_key)`
- `CHECK ((response_status IS NULL)=(response_body IS NULL))`
- `CREATE INDEX ix_idempotency_expiry ON idempotency_keys (expires_at);`
