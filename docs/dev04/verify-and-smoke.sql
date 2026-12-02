-- HH-DEV04. Local empty development schema only. No persistent fixtures.
DO $$
DECLARE actual text[]; t text; populated boolean;
BEGIN
  SELECT array_agg(tablename::text ORDER BY tablename) INTO actual FROM pg_tables WHERE schemaname='haulhub';
  IF actual IS DISTINCT FROM ARRAY['assignments', 'audit_events', 'bid_versions', 'bids', 'bookings', 'broker_delegations', 'case_events', 'disputes', 'documents', 'driver_credentials', 'drivers', 'idempotency_keys', 'incidents', 'invitations', 'invoice_adjustments', 'invoices', 'load_stops', 'loads', 'membership_roles', 'memberships', 'messages', 'notifications', 'organisations', 'outbox_events', 'permissions', 'pod_versions', 'reviews', 'role_permissions', 'roles', 'settlement_entries', 'shipment_events', 'shipments', 'users', 'vehicle_credentials', 'vehicles', 'verification_documents', 'verification_records']::text[] THEN
    RAISE EXCEPTION 'FAIL: business table names differ from baseline';
  END IF;
  IF (SELECT count(*) FROM information_schema.columns WHERE table_schema='haulhub' AND table_name <> 'invoice_balances') <> 319 THEN
    RAISE EXCEPTION 'FAIL: expected 319 business columns';
  END IF;
  IF (SELECT count(*) FROM pg_constraint c JOIN pg_namespace n ON n.oid=c.connamespace WHERE n.nspname='haulhub' AND c.contype='f') <> 82 THEN
    RAISE EXCEPTION 'FAIL: expected 82 foreign keys';
  END IF;
  IF (SELECT count(*) FROM pg_trigger tr JOIN pg_class c ON c.oid=tr.tgrelid JOIN pg_namespace n ON n.oid=c.relnamespace WHERE n.nspname='haulhub' AND NOT tr.tgisinternal AND tr.tgenabled <> 'D') <> 10 THEN
    RAISE EXCEPTION 'FAIL: expected 10 enabled business triggers';
  END IF;
  IF (SELECT count(*) FROM pg_proc p JOIN pg_namespace n ON n.oid=p.pronamespace WHERE n.nspname='haulhub' AND p.prokind='f') <> 4 THEN
    RAISE EXCEPTION 'FAIL: expected 4 business functions';
  END IF;
  IF NOT EXISTS (SELECT 1 FROM pg_views WHERE schemaname='haulhub' AND viewname='invoice_balances') THEN
    RAISE EXCEPTION 'FAIL: finance view missing';
  END IF;
  IF NOT EXISTS (SELECT 1 FROM pg_extension e JOIN pg_namespace n ON n.oid=e.extnamespace WHERE e.extname='btree_gist' AND n.nspname='public') THEN
    RAISE EXCEPTION 'FAIL: btree_gist extension missing from public';
  END IF;
  IF EXISTS (SELECT 1 FROM unnest(ARRAY['migrations','users','password_reset_tokens','sessions','cache','cache_locks','jobs','job_batches','failed_jobs']) AS x(table_name) WHERE to_regclass('public.' || x.table_name) IS NULL) THEN
    RAISE EXCEPTION 'FAIL: expected Laravel public tables missing';
  END IF;
  FOREACH t IN ARRAY actual LOOP
    EXECUTE format('SELECT EXISTS (SELECT 1 FROM haulhub.%I)', t) INTO populated;
    IF populated THEN RAISE EXCEPTION 'STOP: haulhub.% contains records; use a disposable test database instead', t; END IF;
  END LOOP;
  RAISE NOTICE 'PASS: 37 business tables, 319 columns, 82 FKs, 10 triggers, 4 functions, finance view and Laravel tables verified';
END $$;

-- Run with psql -v ON_ERROR_STOP=1 after 01_schema.sql in a disposable development database.
-- Synthetic test data is rolled back even on success. Tests intentionally exercise DB constraints,
-- not Laravel policies or concurrency across two independent connections.
BEGIN;
SET LOCAL search_path TO haulhub, public;
DO $$
DECLARE
  u uuid; s uuid; c uuid; c2 uuid; l1 uuid; l2 uuid; b1 uuid; b2 uuid; b3 uuid;
  v1 uuid; v2 uuid; v3 uuid; bk1 uuid; bk2 uuid; sh1 uuid; sh2 uuid;
  truck uuid; truck2 uuid; dr uuid; dr2 uuid; inv uuid; pay uuid;
  doc uuid; ver uuid; ev uuid; a uuid; bal numeric;
  test_start timestamptz := now()+interval '1 day';
BEGIN
  INSERT INTO users(email,password_hash,full_name) VALUES ('db-test@example.invalid','not-a-real-credential','Synthetic test') RETURNING id INTO u;
  INSERT INTO organisations(name,kind) VALUES ('Test shipper','shipper') RETURNING id INTO s;
  INSERT INTO organisations(name,kind) VALUES ('Test carrier','carrier') RETURNING id INTO c;
  INSERT INTO organisations(name,kind) VALUES ('Other test carrier','carrier') RETURNING id INTO c2;
  INSERT INTO memberships(user_id,org_id) VALUES (u,s);
  BEGIN
    INSERT INTO memberships(user_id,org_id) VALUES (u,s);
    RAISE EXCEPTION 'FAIL: duplicate membership accepted';
  EXCEPTION WHEN unique_violation THEN NULL; END;
  INSERT INTO loads(shipper_org_id,created_by,reference,cargo_description,cargo_category,equipment_type,weight_kg,status,expires_at,published_at)
    VALUES (s,u,'TEST-LOAD-1','Synthetic pallets','general','flatbed',1000,'published',now()+interval '12 hours',now()) RETURNING id INTO l1;
  INSERT INTO loads(shipper_org_id,created_by,reference,cargo_description,cargo_category,equipment_type,weight_kg,status,expires_at,published_at)
    VALUES (s,u,'TEST-LOAD-2','Synthetic pallets','general','flatbed',1000,'published',now()+interval '12 hours',now()) RETURNING id INTO l2;
  INSERT INTO load_stops(load_id,kind,region,city,address,window_start,window_end) VALUES
    (l1,'pickup','Gauteng','Johannesburg','Synthetic address',test_start,test_start+interval '1 hour'),
    (l1,'delivery','KwaZulu-Natal','Durban','Synthetic address',test_start+interval '8 hours',test_start+interval '9 hours'),
    (l2,'pickup','Gauteng','Johannesburg','Synthetic address',test_start,test_start+interval '1 hour'),
    (l2,'delivery','KwaZulu-Natal','Durban','Synthetic address',test_start+interval '8 hours',test_start+interval '9 hours');
  BEGIN
    INSERT INTO load_stops(load_id,kind,region,city,address,window_start,window_end) VALUES (l1,'pickup','Gauteng','Johannesburg','Duplicate',test_start,test_start+interval '1 hour');
    RAISE EXCEPTION 'FAIL: second pickup accepted';
  EXCEPTION WHEN unique_violation THEN NULL; END;
  INSERT INTO bids(load_id,carrier_org_id) VALUES (l1,c) RETURNING id INTO b1;
  INSERT INTO bids(load_id,carrier_org_id) VALUES (l1,c2) RETURNING id INTO b2;
  INSERT INTO bids(load_id,carrier_org_id) VALUES (l2,c) RETURNING id INTO b3;
  INSERT INTO bid_versions(bid_id,revision,submitted_by,freight_amount,platform_fee,tax_amount,terms,expires_at)
    VALUES (b1,1,u,1000,50,0,'Synthetic terms',now()+interval '1 hour') RETURNING id INTO v1;
  INSERT INTO bid_versions(bid_id,revision,submitted_by,freight_amount,platform_fee,tax_amount,terms,expires_at)
    VALUES (b2,1,u,1000,50,0,'Synthetic terms',now()+interval '1 hour') RETURNING id INTO v2;
  INSERT INTO bid_versions(bid_id,revision,submitted_by,freight_amount,platform_fee,tax_amount,terms,expires_at)
    VALUES (b3,1,u,1000,50,0,'Synthetic terms',now()+interval '1 hour') RETURNING id INTO v3;
  BEGIN
    INSERT INTO bid_versions(bid_id,revision,submitted_by,freight_amount,platform_fee,tax_amount,terms,expires_at)
      VALUES (b1,2,u,1100,50,0,'Duplicate active revision',now()+interval '1 hour');
    RAISE EXCEPTION 'FAIL: multiple live bid versions accepted';
  EXCEPTION WHEN unique_violation THEN NULL; END;
  BEGIN
    UPDATE bid_versions SET freight_amount=1 WHERE id=v1;
    RAISE EXCEPTION 'FAIL: quote amount mutated';
  EXCEPTION WHEN check_violation THEN NULL; END;
  BEGIN
    INSERT INTO bookings(load_id,shipper_org_id,carrier_org_id,bid_id,bid_version_id,accepted_by,freight_amount,platform_fee,tax_amount,terms_snapshot,rounding_policy)
      VALUES (l1,s,c,b1,v1,u,900,50,0,'Synthetic terms','half-up');
    RAISE EXCEPTION 'FAIL: wrong booking snapshot accepted';
  EXCEPTION WHEN check_violation THEN NULL; END;
  INSERT INTO bookings(load_id,shipper_org_id,carrier_org_id,bid_id,bid_version_id,accepted_by,freight_amount,platform_fee,tax_amount,terms_snapshot,rounding_policy)
    VALUES (l1,s,c,b1,v1,u,1000,50,0,'Synthetic terms','half-up') RETURNING id INTO bk1;
  BEGIN
    INSERT INTO bookings(load_id,shipper_org_id,carrier_org_id,bid_id,bid_version_id,accepted_by,freight_amount,platform_fee,tax_amount,terms_snapshot,rounding_policy)
      VALUES (l1,s,c2,b2,v2,u,1000,50,0,'Synthetic terms','half-up');
    RAISE EXCEPTION 'FAIL: duplicate booking accepted';
  EXCEPTION WHEN unique_violation THEN NULL; END;
  UPDATE bid_versions SET status='accepted' WHERE id=v1;
  UPDATE bid_versions SET status='rejected' WHERE id=v2;
  UPDATE loads SET status='booked' WHERE id=l1;
  INSERT INTO bookings(load_id,shipper_org_id,carrier_org_id,bid_id,bid_version_id,accepted_by,freight_amount,platform_fee,tax_amount,terms_snapshot,rounding_policy)
    VALUES (l2,s,c,b3,v3,u,1000,50,0,'Synthetic terms','half-up') RETURNING id INTO bk2;
  UPDATE bid_versions SET status='accepted' WHERE id=v3;
  UPDATE loads SET status='booked' WHERE id=l2;
  INSERT INTO shipments(booking_id,carrier_org_id,reference) VALUES (bk1,c,'TEST-SH-1') RETURNING id INTO sh1;
  INSERT INTO shipments(booking_id,carrier_org_id,reference) VALUES (bk2,c,'TEST-SH-2') RETURNING id INTO sh2;
  INSERT INTO vehicles(carrier_org_id,registration_no,equipment_type,capacity_kg,status) VALUES (c,'TEST1','flatbed',2000,'approved') RETURNING id INTO truck;
  INSERT INTO vehicles(carrier_org_id,registration_no,equipment_type,capacity_kg,status) VALUES (c2,'TEST2','flatbed',2000,'approved') RETURNING id INTO truck2;
  INSERT INTO drivers(carrier_org_id,user_id,status) VALUES (c,u,'approved') RETURNING id INTO dr;
  INSERT INTO drivers(carrier_org_id,user_id,status) VALUES (c2,u,'approved') RETURNING id INTO dr2;
  INSERT INTO assignments(shipment_id,carrier_org_id,vehicle_id,driver_id,assigned_by,reserved_from,reserved_until) VALUES (sh1,c,truck,dr,u,test_start,test_start+interval '10 hours') RETURNING id INTO a;
  BEGIN
    INSERT INTO assignments(shipment_id,carrier_org_id,vehicle_id,driver_id,assigned_by,reserved_from,reserved_until) VALUES (sh2,c,truck,dr,u,test_start,test_start+interval '10 hours');
    RAISE EXCEPTION 'FAIL: overlapping reservation accepted';
  EXCEPTION WHEN exclusion_violation THEN NULL; END;
  BEGIN
    INSERT INTO assignments(shipment_id,carrier_org_id,vehicle_id,driver_id,assigned_by,reserved_from,reserved_until) VALUES (sh2,c,truck2,dr2,u,test_start+interval '2 days',test_start+interval '3 days');
    RAISE EXCEPTION 'FAIL: foreign carrier assets accepted';
  EXCEPTION WHEN foreign_key_violation THEN NULL; END;
  UPDATE assignments SET status='completed',ended_at=now() WHERE id=a;
  INSERT INTO assignments(shipment_id,carrier_org_id,vehicle_id,driver_id,assigned_by,reserved_from,reserved_until) VALUES (sh2,c,truck,dr,u,test_start,test_start+interval '10 hours');
  INSERT INTO shipment_events(shipment_id,actor_user_id,client_event_id,expected_version,event_type,from_status,to_status) VALUES (sh1,u,gen_random_uuid(),1,'assign','booked','assigned') RETURNING id INTO ev;
  BEGIN
    DELETE FROM shipment_events WHERE id=ev;
    RAISE EXCEPTION 'FAIL: history deletion accepted';
  EXCEPTION WHEN check_violation THEN NULL; END;
  BEGIN
    INSERT INTO documents(owner_org_id,uploaded_by,storage_key,mime_type,size_bytes,sha256) VALUES (c,u,'invalid','application/x-msdownload',20,repeat('a',64));
    RAISE EXCEPTION 'FAIL: invalid document accepted';
  EXCEPTION WHEN check_violation THEN NULL; END;
  INSERT INTO documents(owner_org_id,uploaded_by,storage_key,mime_type,size_bytes,sha256) VALUES (c,u,'test-pod','application/pdf',20,repeat('a',64)) RETURNING id INTO doc;
  INSERT INTO verification_records(org_id) VALUES (s) RETURNING id INTO ver;
  BEGIN
    INSERT INTO verification_documents(verification_id,org_id,document_id) VALUES (ver,s,doc);
    RAISE EXCEPTION 'FAIL: cross-tenant verification document accepted';
  EXCEPTION WHEN foreign_key_violation THEN NULL; END;
  INSERT INTO invoices(booking_id,issuer_org_id,recipient_org_id,invoice_no,issued_by,freight_amount,platform_fee,tax_amount,billing_snapshot) VALUES (bk1,c,s,'TEST-INV',u,1000,50,0,'{}') RETURNING id INTO inv;
  INSERT INTO settlement_entries(invoice_id,kind,amount,provider,external_reference,recorded_by,occurred_at) VALUES (inv,'payment',400,'test','test-001',u,now()) RETURNING id INTO pay;
  BEGIN
    INSERT INTO settlement_entries(invoice_id,kind,amount,provider,external_reference,recorded_by,occurred_at) VALUES (inv,'payment',400,'test','test-001',u,now());
    RAISE EXCEPTION 'FAIL: duplicate external settlement accepted';
  EXCEPTION WHEN unique_violation THEN NULL; END;
  SELECT outstanding_amount INTO bal FROM invoice_balances WHERE invoice_id=inv;
  IF bal IS DISTINCT FROM 650::numeric THEN RAISE EXCEPTION 'FAIL: partial payment balance %',bal; END IF;
  INSERT INTO invoice_adjustments(invoice_id,reference,kind,amount,reason,approved_by) VALUES (inv,'TEST-CR','credit',50,'Synthetic correction',u);
  BEGIN
    INSERT INTO settlement_entries(invoice_id,kind,amount,reverses_id,recorded_by,approved_by,reason,occurred_at) VALUES (inv,'reversal',300,pay,u,u,'Mismatch',now());
    RAISE EXCEPTION 'FAIL: mismatched reversal accepted';
  EXCEPTION WHEN check_violation THEN NULL; END;
  INSERT INTO settlement_entries(invoice_id,kind,amount,reverses_id,recorded_by,approved_by,reason,occurred_at) VALUES (inv,'reversal',400,pay,u,u,'Synthetic full reversal',now());
  SELECT outstanding_amount INTO bal FROM invoice_balances WHERE invoice_id=inv;
  IF bal IS DISTINCT FROM 1000::numeric THEN RAISE EXCEPTION 'FAIL: reversal balance %',bal; END IF;
  BEGIN
    UPDATE invoices SET freight_amount=0 WHERE id=inv;
    RAISE EXCEPTION 'FAIL: invoice mutation accepted';
  EXCEPTION WHEN check_violation THEN NULL; END;
  RAISE NOTICE 'PASS: database smoke test scenarios; synthetic transaction will be rolled back';
END $$;
ROLLBACK;
