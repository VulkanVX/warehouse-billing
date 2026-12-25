"""Weekly comparison on an idle, disposable TPE lab. This replaces its fixtures."""
import json
import re
import subprocess
import time

import lab
from compat import request
from weekly import reconcile


def weekly(optimized, expected):
    command = ["bash", "stack", "exec", "-T", "-e", f"TPE_WEEKLY={int(optimized)}",
               "app", "php", "artisan", "invoices:generate", "--if-due", "--json"]
    result = subprocess.run(command, cwd=lab.HERE, text=True, capture_output=True, timeout=100)
    failed = bool(expected and (expected.get("failed") or expected.get("complete") is False))
    assert result.returncode == int(failed), (result.stdout, result.stderr)
    actual = json.loads(result.stdout) if result.stdout.strip() else None
    assert actual == expected, (actual, expected)


def report(clients, issued, paid, collected, outstanding=0, failed=0):
    return dict(clients=clients, issued=issued, paid=paid, open=outstanding,
                failed=failed, collected=collected)


def snapshot():
    # Ignore sequence gaps after rollback. Identify each bill by its linked orders.
    reconcile("A")
    return json.loads(lab.sql("""
        WITH bills AS (
            SELECT i.client_id, i.total_cents, i.paid_at IS NOT NULL AS paid,
                   min(o.id) AS first_line, array_agg(o.id ORDER BY o.id) AS lines
            FROM invoices i JOIN orders o ON i.id=o.invoice_id AND i.client_id=o.client_id
            GROUP BY i.id
        )
        SELECT json_build_object(
            'balances', (SELECT json_agg(balance_cents ORDER BY id) FROM clients),
            'bills', (SELECT json_agg(b ORDER BY client_id,first_line) FROM bills b),
            'entries', (SELECT json_agg(json_build_array(w.client_id,w.kind,w.delta_cents,
                  w.balance_after_cents,(SELECT min(id) FROM orders WHERE invoice_id=w.invoice_id))
                  ORDER BY w.client_id,w.id) FROM wallet_entries w),
            'unlinked', (SELECT json_agg(id ORDER BY id) FROM orders WHERE invoice_id IS NULL),
            'pending', (SELECT pending::json FROM billing_runs),
            'receipts', (SELECT json_agg(json_build_array(client_id,key,status,response_body)
                        ORDER BY client_id,key) FROM request_receipts));
    """))


def debt(mode, url):
    lab.reset("A", n=6, balance=100000)
    lab.sql("""
        BEGIN;
        INSERT INTO invoices(client_id,issued_at,total_cents)
            SELECT cid, '2020-01-01 00:00:00+00', cents FROM (VALUES
              (2,100001),(2,1),(3,35000),(3,55000),(4,100001),(5,99)) x(cid,cents);
        INSERT INTO orders(client_id,amount_cents,status,invoice_id)
            SELECT client_id,total_cents,'arrived',id FROM invoices ORDER BY id;
        INSERT INTO orders(client_id,amount_cents,status)
            VALUES(2,100,'arrived'), (3,10000,'arrived'), (6,20,'problem'), (6,99,'ordered');
        INSERT INTO orders(client_id,amount_cents,status)
            SELECT 1,1,'arrived' FROM generate_series(1,50000);
        COMMIT;
    """)
    success = request(url, 1, "1.00", "deduct")
    refused = request(url, 1, "1000.00", "short")
    assert (success[0], refused[0]) == (200, 409)
    weekly(mode, report(5, 3, 5, "1500.99", outstanding=4))
    state = snapshot()
    assert state["balances"] == [49900, 100000, 0, 100000, 99901, 100000]
    assert state["unlinked"] == [9, 10] and state["pending"] == []
    assert len(state["bills"]) == 9 and state["bills"][0]["lines"] == list(range(11, 50011))
    assert all(not b["paid"] for b in state["bills"] if b["client_id"] in (2, 4))
    assert [e[2] for e in state["entries"] if e[:2] == [3, "settlement"]] == [-35000, -55000, -10000]
    assert request(url, 1, "1.00", "deduct") == success
    assert request(url, 1, "1000.00", "short") == refused
    weekly(mode, None)
    assert snapshot() == state and len(state["receipts"]) == 2
    return state


def overflow(mode, url):
    lab.reset("A", n=4, balance=2**63-1)
    lab.sql("""
        INSERT INTO orders(client_id,amount_cents,status)
            SELECT id,balance_cents,'arrived' FROM clients WHERE id<4 ORDER BY id;
        INSERT INTO orders(client_id,amount_cents,status) VALUES (3,1,'arrived'),(4,1,'arrived');
    """)
    weekly(mode, report(4, 3, 3, "184467440737095516.15", failed=1))
    state = snapshot()
    assert state["pending"] == [3] and state["unlinked"] == [3, 4]
    assert state["balances"] == [0, 0, 2**63-1, 2**63-2]
    lab.sql("""UPDATE orders SET amount_cents=5 WHERE id=3;
               INSERT INTO orders(client_id,amount_cents,status) VALUES (4,1,'arrived'),(3,3,'arrived');""")
    weekly(mode, report(1, 1, 1, "0.09"))
    end = snapshot()
    assert end["pending"] == [] and end["unlinked"] == [6]
    assert end["balances"] == [0, 0, 2**63-10, 2**63-2]
    return state, end


def locked(mode, url):
    lab.reset("A", n=3, orders=2, balance=100)
    # Hold wallet 1 and one of wallet 2's orders until the command exits.
    with subprocess.Popen(["bash", "stack", "sql"], cwd=lab.HERE, text=True,
                          stdin=subprocess.PIPE, stdout=subprocess.DEVNULL) as lock:
        lock.stdin.write("""SET application_name='tpe_weekly_gate';
            SET idle_in_transaction_session_timeout='45s'; BEGIN;
            SELECT id FROM clients WHERE id=1 FOR NO KEY UPDATE;
            SELECT id FROM orders WHERE id=3 FOR UPDATE;\n""")
        lock.stdin.flush()
        try:
            for _ in range(25):
                if lab.sql("""SELECT count(*) FROM pg_stat_activity WHERE application_name='tpe_weekly_gate'
                            AND state='idle in transaction' AND query LIKE '%orders WHERE id=3%';""") == "1":
                    break
                time.sleep(.05)
            else:
                raise RuntimeError("Lock gate did not start")
            weekly(mode, report(3, 1, 1, "0.20", failed=2))
        finally:
            lock.communicate("ROLLBACK;\n", timeout=10)
        assert lock.returncode == 0
    state = snapshot()
    assert sorted(state["pending"]) == [1, 2] and state["unlinked"] == [1, 2, 3, 4]
    assert state["balances"] == [100, 100, 80]
    weekly(mode, report(2, 2, 2, "0.40"))
    end = snapshot()
    assert end["pending"] == [] and end["balances"] == [80]*3 and end["unlinked"] is None
    return state, end


def interrupted(mode, url):
    lab.reset("A", n=211, orders=2, balance=20)
    lab.sql("""
        CREATE FUNCTION tpe.fail_boundary() RETURNS trigger LANGUAGE plpgsql AS $$
        BEGIN RAISE EXCEPTION 'injected at commit' USING ERRCODE='40003'; END $$;
        CREATE CONSTRAINT TRIGGER fail_boundary AFTER INSERT ON wallet_entries
        DEFERRABLE INITIALLY DEFERRED FOR EACH ROW WHEN (NEW.client_id=150 AND NEW.kind='settlement')
        EXECUTE FUNCTION tpe.fail_boundary();
    """)
    try:
        weekly(mode, {"complete": False, "code": "billing_interrupted"})
    finally:
        lab.sql("DROP TRIGGER fail_boundary ON wallet_entries; DROP FUNCTION tpe.fail_boundary();")
    state = snapshot()
    assert state["pending"] is None and state["balances"] == [0]*100+[20]*111
    assert len(state["bills"]) == 100 and state["unlinked"] == list(range(201, 423))
    paid = request(url, 1, "0.01", "between", "top-up")
    assert paid[0] == 200
    weekly(mode, report(111, 111, 111, "22.20"))
    assert request(url, 1, "0.01", "between", "top-up") == paid
    weekly(mode, None)
    end = snapshot()
    assert end["balances"] == [1]+[0]*210 and end["pending"] == []
    assert len(end["bills"]) == 211 and end["unlinked"] is None and len(end["receipts"]) == 1
    return state, end


def parallel_failure(url):
    """Interrupt one helper while peers commit. Race a second scheduler and HTTP credit."""
    lab.reset("A", n=1100, orders=2, balance=20)
    lab.sql("""
        CREATE FUNCTION tpe.fail_helper() RETURNS trigger LANGUAGE plpgsql AS $$
        BEGIN
            PERFORM pg_sleep(3);
            RAISE EXCEPTION 'injected at commit' USING ERRCODE='40003';
        END $$;
        CREATE CONSTRAINT TRIGGER fail_helper AFTER INSERT ON wallet_entries
        DEFERRABLE INITIALLY DEFERRED FOR EACH ROW WHEN (NEW.client_id=550 AND NEW.kind='settlement')
        EXECUTE FUNCTION tpe.fail_helper();
    """)
    leases = """SELECT count(*) FROM pg_locks WHERE locktype='advisory'
                AND database=(SELECT oid FROM pg_database WHERE datname=current_database())
                AND classid=0 AND objid=7240800 AND objsubid=1 AND granted"""
    try:
        command = ["bash", "stack", "exec", "-T", "-e", "TPE_WEEKLY=1", "-e", "TPE_WEEKLY_WORKERS=5",
                   "app", "php", "artisan", "invoices:generate", "--if-due", "--json"]
        with subprocess.Popen(command, cwd=lab.HERE, text=True, stdout=subprocess.PIPE,
                              stderr=subprocess.PIPE) as run:
            for _ in range(45):
                if lab.sql(leases+" AND mode='ShareLock';") == "5":
                    break
                time.sleep(.05)
            else:
                raise RuntimeError("Parallel workers failed to hold the scheduler lease")
            weekly(False, None)
            assert run.poll() is None
            paid = request(url, 550, "0.01", "racing", "top-up")
            out, err = run.communicate(timeout=20)
            assert run.returncode == 1 and json.loads(out) == {
                "complete": False, "code": "billing_interrupted"}, (out, err)
    finally:
        lab.sql("DROP TRIGGER fail_helper ON wallet_entries; DROP FUNCTION tpe.fail_helper();")
    assert lab.sql(leases) == "0"
    state = snapshot()
    assert state["pending"] is None and paid[0] == 200 and state["balances"][549] == 21
    assert all(not 501 <= b["client_id"] <= 600 for b in state["bills"])
    assert len(state["bills"]) in (600, 700, 800, 900)
    remaining = 1100-len(state["bills"])
    weekly(True, report(remaining, remaining, remaining, f"{remaining//5}.00"))
    assert request(url, 550, "0.01", "racing", "top-up") == paid
    weekly(False, None)
    end = snapshot()
    assert end["pending"] == [] and end["balances"] == [0]*549+[1]+[0]*550
    assert len(end["bills"]) == 1100 and end["unlinked"] is None and len(end["receipts"]) == 1
    print("parallel failed COMMIT, scheduler exclusion, concurrent credit, restart and replay passed")


def guard():
    project = (lab.HOME/"project").read_text().strip()
    if not __debug__ or lab.HOME.name == "service" or not re.fullmatch(r"tpe-[0-9a-f]{12}", project):
        raise RuntimeError("Use a disposable TPE lab with assertions enabled")
    volume = lab.cmd(["docker", "inspect", "-f", "{{json .Mounts}}", lab.stack("ps", "-q", "db")])
    assert any(m["Destination"] == "/var/lib/postgresql/data" and m.get("Name") == project+"_pgdata"
               for m in json.loads(volume))
    assert lab.sql("SELECT current_database(); SHOW fsync; SHOW synchronous_commit; SHOW full_page_writes;") == "warehouse\non\non\non"


if __name__ == "__main__":
    guard()
    with lab.serve("A") as (url, _):
        for case in (debt, overflow, locked, interrupted):
            baseline = case(False, url)
            optimized = case(True, url)
            assert baseline == optimized, case.__name__
            print(case.__name__, "passed on both weekly paths, states match", flush=True)
        parallel_failure(url)
