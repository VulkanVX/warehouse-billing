"""Small diagnostic. Capture the actual checks on growing invoices, on a fresh lab only."""
import json
import time

import lab
from weekly_integrity import guard, report, snapshot


def probe(direct):
    lab.reset("A", n=5000, orders=10, balance=100)
    lab.sql("SELECT pg_stat_statements_reset();")
    before = lab.sql("SELECT seq_scan,seq_tup_read FROM pg_stat_user_tables WHERE relname='invoices';")
    started = time.monotonic()
    raw = lab.stack("exec", "-T", "-e", "TPE_WEEKLY_WORKERS=1", "-e", f"TPE_WEEKLY={int(direct)}",
                    "app", "php", "artisan", "invoices:generate", "--if-due", "--json")
    elapsed = time.monotonic()-started
    assert json.loads(raw) == report(5000, 5000, 5000, "5000.00")
    after = lab.sql("SELECT seq_scan,seq_tup_read FROM pg_stat_user_tables WHERE relname='invoices';")
    fk = lab.sql("""SELECT calls,round(total_exec_time::numeric,2),left(query,145)
        FROM pg_stat_statements WHERE dbid=(SELECT oid FROM pg_database WHERE datname=current_database())
        AND NOT toplevel AND query LIKE '%FROM ONLY "public"."invoices"%'
        ORDER BY calls DESC LIMIT 1;""")
    print(json.dumps(dict(direct=direct, weekly_s=elapsed, invoices_scan_and_row_delta=[
        int(x)-int(y) for x,y in zip(after.split('|'),before.split('|'))],foreign_key=fk)),flush=True)
    return snapshot()


if __name__ == "__main__":
    guard()
    assert probe(False) == probe(True)
    print("Both serial runs reconciled with identical financial state.")
