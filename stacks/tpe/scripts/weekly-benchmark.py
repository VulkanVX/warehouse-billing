"""Exercise the optional TPE service on a fresh, disposable PostgreSQL volume."""
import argparse
import concurrent.futures
import http.client
import json
import math
import os
from pathlib import Path
import secrets
import subprocess
import time

SCRIPTS = Path(__file__).resolve().parent
PAYMENTS = 10_000
WORKERS = 4
WEEKLY = ["exec", "-T", "app", "php", "artisan", "invoices:generate", "--if-due", "--json"]
ACTIVE = """
SELECT EXISTS (SELECT FROM pg_locks WHERE locktype = 'advisory'
    AND database = (SELECT oid FROM pg_database WHERE datname = current_database())
    AND classid = 0 AND objid = 7240800 AND objsubid = 1 AND granted)
    AND EXISTS (SELECT FROM invoices)
"""


def require(ok, message):
    if not ok:
        raise RuntimeError(message)


def payment(port, client, operation):
    conn = http.client.HTTPConnection("127.0.0.1", port, timeout=30)
    headers = {"Content-Type": "application/json", "Idempotency-Key": f"weekly-{client}"}
    try:
        start = time.monotonic_ns()
        conn.request("POST", f"/clients/{client}/{operation}", b'{"amount":"0.01"}', headers)
        response = conn.getresponse()
        body = response.read()
        end = time.monotonic_ns()
        require(response.status == 200 and json.loads(body)["client_id"] == client,
                f"Payment {client} returned {response.status} {body!r}")
        return dict(client=client, operation=operation, start=start, end=end, body=body.decode())
    finally:
        conn.close()


def metrics(rows):
    times = sorted((r["end"] - r["start"]) / 1e6 for r in rows)
    results = {f"p{p}_ms": round(times[math.ceil(len(times) * p / 100) - 1], 3) for p in (50, 95, 99)}
    results["p99.9_ms"] = round(times[(999 * len(times) + 999) // 1000 - 1], 3)
    results["max_ms"] = round(times[-1], 3)
    return results


def run(dc, project, clients, orders, directory):
    def compose(*args, **kwargs):
        return subprocess.check_output(dc + list(args), text=True, **kwargs).strip()

    def sql(query):
        return compose("exec", "-T", "db", "psql", "-XqAt", "-U", "warehouse", "-d", "warehouse",
                       "-v", "ON_ERROR_STOP=1", "-v", f"clients={clients}", "-v", f"orders={orders}",
                       input=query)

    port = int(compose("port", "app", "8000").split(":")[-1])
    settings = sql("SHOW server_version; SHOW fsync; SHOW synchronous_commit; SHOW full_page_writes;"
                   " SHOW transaction_isolation;").splitlines()
    require(settings[1:] == ["on", "on", "on", "read committed"], settings)
    mounts = json.loads(subprocess.check_output(
        ["docker", "inspect", "-f", "{{json .Mounts}}", compose("ps", "-q", "db")]))
    volume = next(m["Name"] for m in mounts if m["Destination"] == "/var/lib/postgresql/data"
                  and m["Type"] == "volume")
    require(volume == project + "_pgdata", "Refusing to replace fixtures outside the disposable volume")
    print("Seeding", clients, "clients and", clients * orders, "orders on", volume, flush=True)
    sql("TRUNCATE clients, invoices, invoice_lines, orders, wallet_entries, request_receipts, billing_runs RESTART IDENTITY")
    sql((SCRIPTS / "weekly-seed.sql").read_text())

    def stream(worker):
        # A coprime permutation covers 10,000 wallets evenly spaced through the billing scan.
        rows = []
        for i in range(worker, PAYMENTS, WORKERS):
            k = i * 7919 % PAYMENTS
            client = 1 + k * (clients // PAYMENTS)
            rows.append(payment(port, client, "charge" if k % 2 else "top-up"))
        return rows

    load = os.getloadavg() if hasattr(os, "getloadavg") else None
    started = time.monotonic_ns()
    with subprocess.Popen(dc + WEEKLY, stdout=subprocess.PIPE, text=True) as weekly:
        # Wait for the worker to own the weekly lock AND commit its first invoices.
        while sql(ACTIVE) != "t":
            require(weekly.poll() is None, "Weekly run ended before the first payment")
            time.sleep(0.05)
        print("Weekly billing active. Sending 10,000 payments.", flush=True)
        with concurrent.futures.ThreadPoolExecutor(WORKERS) as pool:
            rows = [r for batch in pool.map(stream, range(WORKERS)) for r in batch]
        overlap = sql(ACTIVE) == "t"
        first, last = min(r["start"] for r in rows), max(r["end"] for r in rows)
        elapsed = (last - first) / 1e9
        print("Payments", round(elapsed, 3), "s", metrics(rows), "still billing", overlap, flush=True)
        output, _ = weekly.communicate()
        bill_seconds = (time.monotonic_ns() - started) / 1e9
        require(weekly.returncode == 0 and overlap, "Weekly billing failed or ended early. Increase fixture size.")
    bill = json.loads(output)
    require(bill == dict(clients=clients, issued=clients, paid=clients, open=0, failed=0,
                         collected=f"{clients * orders // 10}.00"), bill)
    print("Weekly command", round(bill_seconds, 3), "s", bill, flush=True)

    def verify():
        stored = sql("SELECT client_id, response_body FROM request_receipts;")
        receipts = dict(line.split("|", 1) for line in stored.splitlines())
        require(len(receipts) == PAYMENTS and all(receipts[str(r["client"])] == r["body"] for r in rows),
                "HTTP bodies and database receipts differ")
        print(sql((SCRIPTS / "weekly-verify.sql").read_text()), flush=True)
        print(compose("exec", "-T", "app", "php", "artisan", "billing:reconcile"), flush=True)

    verify()
    compose("restart", "db")
    for _ in range(90):
        if subprocess.call(dc + ["exec", "-T", "db", "pg_isready", "-h", "127.0.0.1", "-U", "warehouse"],
                           stdout=subprocess.DEVNULL) == 0:
            break
        time.sleep(1)
    else:
        raise RuntimeError("PostgreSQL did not come back")
    require(compose(*WEEKLY) == "", "Weekly rerun did work")
    for r in (rows[0], rows[PAYMENTS // WORKERS]):
        require(payment(port, r["client"], r["operation"])["body"] == r["body"], "Replay mismatch")
    verify()
    result = dict(postgres=settings[0], volume=volume, initial_load=load, orders_per_client=orders,
                  weekly=bill, weekly_seconds=round(bill_seconds, 3), overlap=len(rows),
                  payment_seconds=round(elapsed, 3), payments_per_second=round(len(rows) / elapsed, 2),
                  latency=metrics(rows), verified_after_restart=True)
    for op in ("charge", "top-up"):
        result[op] = metrics([r for r in rows if r["operation"] == op])
    with (directory / "payments.jsonl").open("w") as out:
        for r in sorted(rows, key=lambda row: row["start"]):
            out.write(json.dumps({**r, "start": r["start"] - started, "end": r["end"] - started}) + "\n")
    (directory / "summary.json").write_text(json.dumps(result, indent=2) + "\n")
    print(json.dumps(result), flush=True)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("output", type=Path, help="new directory for summary and request timings")
    parser.add_argument("--source", type=Path, default=SCRIPTS.parent, help="service checkout to build")
    parser.add_argument("--clients", type=int, default=150000)
    parser.add_argument("--orders", type=int, default=40)
    args = parser.parse_args()
    if args.clients < PAYMENTS or args.clients % PAYMENTS or not 1 <= args.orders <= 199:
        parser.error("Use a positive multiple of 10000 clients and 1 to 199 orders per client")
    args.output.mkdir(parents=True)
    os.environ["BILLING_PORT"] = "0"
    project = "wb-tpe-week-" + secrets.token_hex(6)
    dc = ["docker", "compose", "-p", project, "-f", str(args.source.resolve() / "compose.yaml")]
    try:
        subprocess.run(dc + ["up", "-d", "--wait", "--build", "app"], check=True)
        run(dc, project, args.clients, args.orders, args.output)
    finally:
        subprocess.run(dc + ["down", "-v", "--rmi", "local"], check=True)


if __name__ == "__main__":
    main()
