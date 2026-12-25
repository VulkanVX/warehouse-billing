\set ON_ERROR_STOP on
BEGIN;
CREATE SCHEMA IF NOT EXISTS tpe;
CREATE TABLE IF NOT EXISTS tpe.probe(id integer primary key, n bigint not null);
INSERT INTO tpe.probe VALUES(1,0) ON CONFLICT DO NOTHING;
CREATE OR REPLACE FUNCTION tpe.eur(n bigint) RETURNS text
LANGUAGE sql IMMUTABLE STRICT AS $$
 SELECT (n / 100)::text || '.' || lpad((n % 100)::text,2,'0')
$$;

-- Exactly one implicit transaction per call. SQL inside a VOLATILE function can take
-- a new READ COMMITTED snapshot after a lock wait. Do not combine the first two reads.
CREATE OR REPLACE FUNCTION tpe.post(cid bigint, op text, cents bigint, token text)
RETURNS TABLE(http integer, body text) LANGUAGE plpgsql VOLATILE
SET search_path=pg_catalog,public,tpe AS $$
DECLARE
 b bigint; adj bigint; actual bigint; old request_receipts%ROWTYPE;
 inv record; paid bigint[] := '{}'; prior bigint;
BEGIN
 IF cents IS NULL OR cents <= 0 OR op IS NULL OR op NOT IN ('charge','top-up')
    OR current_setting('transaction_isolation') <> 'read committed'
    OR current_setting('synchronous_commit') <> 'on' THEN
   RAISE EXCEPTION 'Invalid posting context';
 END IF;
 SELECT balance_cents INTO b FROM clients WHERE id=cid FOR NO KEY UPDATE;
 IF NOT FOUND THEN
   RETURN QUERY SELECT 404,'{"type":"urn:warehouse:not-found","title":"Not Found","status":404,"code":"not_found"}'::text;
   RETURN;
 END IF;
 IF token IS NOT NULL THEN
   SELECT * INTO old FROM request_receipts WHERE client_id=cid AND key=token;
   IF FOUND THEN
     IF old.operation<>op OR old.amount_cents<>cents THEN
       RETURN QUERY SELECT 409,'{"type":"urn:warehouse:idempotency-conflict","title":"Key already used for a different operation or amount","status":409,"code":"idempotency_conflict"}'::text;
     ELSE
       RETURN QUERY SELECT old.status::integer, old.response_body;
     END IF;
     RETURN;
   END IF;
 END IF;
 IF op='charge' AND b<cents THEN
   http:=409;
   body:=format('{"type":"urn:warehouse:insufficient-funds","title":"Insufficient funds","status":409,"code":"insufficient_funds","currency":"EUR","balance":"%s","requested":"%s","shortfall":"%s"}',tpe.eur(b),tpe.eur(cents),tpe.eur(cents-b));
 ELSIF op='top-up' AND b>9223372036854775807-cents THEN
   http:=409;
   body:='{"type":"urn:warehouse:balance-limit","title":"Top-up would exceed the balance limit","status":409,"code":"balance_limit"}';
 ELSE
   adj:=CASE WHEN op='charge' THEN -cents ELSE cents END;
   prior:=b;
   b:=b+adj;
   WITH changed AS (
     UPDATE clients SET balance_cents=b WHERE id=cid AND balance_cents=prior
     RETURNING id,balance_cents
   )
   INSERT INTO wallet_entries(client_id,kind,delta_cents,balance_after_cents)
     SELECT id,op,adj,balance_cents FROM changed
     RETURNING balance_after_cents INTO STRICT actual;
   IF actual IS DISTINCT FROM b THEN RAISE EXCEPTION 'Posting mismatch'; END IF;
   IF op='top-up' THEN
     prior:=b;
     -- Match SettleOpenInvoices. Inspect the first invoice before locking.
     -- Filtering by price here would allow a later invoice to jump the queue.
     FOR inv IN
       SELECT id,total_cents FROM invoices WHERE client_id=cid AND paid_at IS NULL
       ORDER BY issued_at,id
       LIMIT (SELECT CASE WHEN h.total_cents>prior THEN 0
                          ELSE 1+(prior-h.total_cents) END
              FROM invoices h WHERE h.client_id=cid AND h.paid_at IS NULL
              ORDER BY h.issued_at,h.id LIMIT 1)
       FOR UPDATE
     LOOP
       EXIT WHEN inv.total_cents>b;
       b:=b-inv.total_cents;
       INSERT INTO wallet_entries(client_id,kind,delta_cents,balance_after_cents,invoice_id)
         VALUES(cid,'settlement',-inv.total_cents,b,inv.id)
         RETURNING balance_after_cents INTO STRICT actual;
       IF actual IS DISTINCT FROM b THEN RAISE EXCEPTION 'Settlement mismatch'; END IF;
       -- guard_invoice must observe the payment in a previous statement.
       UPDATE invoices SET paid_at=clock_timestamp() WHERE id=inv.id AND paid_at IS NULL;
       IF NOT FOUND THEN RAISE EXCEPTION 'Settlement missing'; END IF;
       paid:=array_append(paid,inv.id);
       EXIT WHEN b=0;
     END LOOP;
     IF prior<>b THEN
       UPDATE clients SET balance_cents=b WHERE id=cid AND balance_cents=prior
         RETURNING balance_cents INTO STRICT actual;
       IF actual IS DISTINCT FROM b THEN RAISE EXCEPTION 'Balance mismatch'; END IF;
     END IF;
   END IF;
   http:=200;
   body:=format('{"client_id":%s,"currency":"EUR","balance":"%s"%s}',cid,tpe.eur(b),
      CASE WHEN op='charge' THEN '' ELSE ',"settled_invoice_ids":'||array_to_json(paid)::text END);
 END IF;
 IF token IS NOT NULL THEN
   INSERT INTO request_receipts(client_id,key,operation,amount_cents,status,response_body)
     VALUES(cid,token,op,cents,http,body);
   IF NOT FOUND THEN RAISE EXCEPTION 'Receipt missing'; END IF;
 END IF;
 RETURN NEXT;
END $$;
COMMIT;
