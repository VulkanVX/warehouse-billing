PRAGMA journal_mode=WAL;
PRAGMA synchronous=FULL;
PRAGMA foreign_keys=ON;
BEGIN;
CREATE TABLE clients(id INTEGER PRIMARY KEY,name TEXT NOT NULL,balance_cents INTEGER NOT NULL CHECK(balance_cents>=0)) STRICT;
CREATE TABLE invoices(
 id INTEGER PRIMARY KEY,client_id INTEGER NOT NULL REFERENCES clients,
 number TEXT NOT NULL UNIQUE,issued_at TEXT NOT NULL,total_cents INTEGER NOT NULL CHECK(total_cents>0),paid_at TEXT,
 UNIQUE(client_id,id)) STRICT;
CREATE TABLE orders(id INTEGER PRIMARY KEY,client_id INTEGER NOT NULL REFERENCES clients,
 amount_cents INTEGER NOT NULL CHECK(amount_cents>0),status TEXT NOT NULL CHECK(status IN ('arrived','ordered','problem')),
 invoice_id INTEGER,CHECK(invoice_id IS NULL OR status='arrived'),
 FOREIGN KEY(client_id,invoice_id) REFERENCES invoices(client_id,id)) STRICT;
CREATE TABLE wallet_entries(id INTEGER PRIMARY KEY,client_id INTEGER NOT NULL REFERENCES clients,kind TEXT NOT NULL,
 delta_cents INTEGER NOT NULL,balance_after_cents INTEGER NOT NULL CHECK(balance_after_cents>=0),
 invoice_id INTEGER UNIQUE,created_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%f000Z','now')),
 CHECK((kind IN ('opening','top-up') AND delta_cents>0) OR (kind IN ('settlement','charge') AND delta_cents<0)),
 CHECK((kind='settlement')=(invoice_id IS NOT NULL)),FOREIGN KEY(client_id,invoice_id) REFERENCES invoices(client_id,id)) STRICT;
CREATE TABLE request_receipts(client_id INTEGER NOT NULL REFERENCES clients,key TEXT NOT NULL CHECK(length(key) BETWEEN 1 AND 128),
 operation TEXT NOT NULL CHECK(operation IN ('charge','top-up')),amount_cents INTEGER NOT NULL CHECK(amount_cents>0),
 status INTEGER NOT NULL CHECK(status IN (200,409)),response_body TEXT NOT NULL,
 created_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%f000Z','now')),PRIMARY KEY(client_id,key)) STRICT, WITHOUT ROWID;
CREATE TABLE billing_runs(due_at TEXT PRIMARY KEY,pending TEXT NOT NULL) STRICT;
CREATE INDEX orders_ready ON orders(client_id,id) WHERE status='arrived' AND invoice_id IS NULL;
CREATE INDEX orders_invoice ON orders(invoice_id,id) WHERE invoice_id IS NOT NULL;
CREATE INDEX invoices_open ON invoices(client_id,issued_at,id) WHERE paid_at IS NULL;
CREATE INDEX invoices_history ON invoices(client_id,issued_at DESC,id DESC);
CREATE INDEX wallet_history ON wallet_entries(client_id,id);
CREATE UNIQUE INDEX one_opening ON wallet_entries(client_id) WHERE kind='opening';
CREATE TRIGGER freeze_wallet BEFORE UPDATE ON wallet_entries BEGIN SELECT RAISE(ABORT,'immutable'); END;
CREATE TRIGGER keep_wallet BEFORE DELETE ON wallet_entries BEGIN SELECT RAISE(ABORT,'immutable'); END;
CREATE TRIGGER freeze_receipt BEFORE UPDATE ON request_receipts BEGIN SELECT RAISE(ABORT,'immutable'); END;
CREATE TRIGGER keep_receipt BEFORE DELETE ON request_receipts BEGIN SELECT RAISE(ABORT,'immutable'); END;
CREATE TRIGGER freeze_order BEFORE UPDATE ON orders WHEN OLD.invoice_id IS NOT NULL BEGIN SELECT RAISE(ABORT,'immutable'); END;
CREATE TRIGGER keep_order BEFORE DELETE ON orders WHEN OLD.invoice_id IS NOT NULL BEGIN SELECT RAISE(ABORT,'immutable'); END;
CREATE TRIGGER freeze_invoice BEFORE UPDATE ON invoices WHEN OLD.paid_at IS NOT NULL OR NEW.paid_at IS NULL
 OR (OLD.client_id,OLD.id,OLD.issued_at,OLD.total_cents,OLD.number)<>(NEW.client_id,NEW.id,NEW.issued_at,NEW.total_cents,NEW.number)
 OR NOT EXISTS(SELECT 1 FROM wallet_entries WHERE invoice_id=OLD.id AND delta_cents=-OLD.total_cents)
 BEGIN SELECT RAISE(ABORT,'invalid payment'); END;
CREATE TRIGGER keep_invoice BEFORE DELETE ON invoices BEGIN SELECT RAISE(ABORT,'immutable'); END;
COMMIT;
