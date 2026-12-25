"""Replay the source demo's actual 21 Situation plans on the PostgreSQL lab only.

Run from TheoreticalPerformanceEngine after bash stack init. No live demo project is
accessed. All fixtures in this *test* project are overwritten just as in lab.reset.
"""
from pathlib import Path
import concurrent.futures
import contextlib
import datetime as dt
import hashlib
import http.client
import json
import re
import subprocess as sp
import sys
import tempfile
import threading
import urllib.parse

import lab

HERE = Path(__file__).resolve().parent
TOOLS = HERE / "scenarios"


def suite():
    html = (HERE.parent / "demo/index.html").read_text(encoding="utf-8")
    def between(a, b):
        i = html.index(a)
        return html[i:html.index(b, i)]
    definitions = "\n".join([
        between("const example=[", "const setting={from:"),
        between("const pay=(kind,id,amount,key)", "// What happened, in one sentence."),
        between("situations.unshift({group:'Recovery'", " window.addEventListener('pagehide'"),
    ])
    plans = json.loads((TOOLS / "cases.json").read_text(encoding="utf-8"))
    if hashlib.sha256(definitions.encode()).hexdigest() != plans["sourceHash"]:
        raise ValueError("Changed Situation definitions. Review and run node scenarios/extract.cjs")
    assert len(plans["cases"]) == 21
    return plans


def resolve(step, clock, previous, cursor):
    if step == "again":
        return dict(previous, lost=False, loseAck=False)
    if step["do"] == "time":
        t = dt.datetime.fromisoformat(clock)
        if step["to"] == "due":
            due = (t - dt.timedelta(days=t.weekday())).replace(hour=8, minute=0)
            t = due if due > t else due + dt.timedelta(days=7)
        else:
            t += dt.timedelta(minutes=int(step["to"]))
        return dict(step, to=t.strftime("%Y-%m-%d %H:%M"))
    if "__CURSOR__" in step.get("path", ""):
        assert cursor
        return dict(step, path=step["path"].replace("__CURSOR__", cursor))
    return step


def send(url, action, gate=None):
    con = http.client.HTTPConnection("127.0.0.1", urllib.parse.urlsplit(url).port, timeout=15)
    headers = {"Accept": "application/json"}
    if action.get("key"):
        headers["Idempotency-Key"] = action["key"]
    if action["method"] == "POST":
        headers["Content-Type"] = "application/json"
    try:
        if gate:
            gate.wait(timeout=5)
        con.request(action["method"], action["path"], action.get("body"), headers)
        res = con.getresponse()
        raw = res.read().decode()
        body = json.loads(raw)
        assert "no-store" in res.getheader("Cache-Control", "")
        if res.status >= 500:
            assert res.getheader("X-Request-ID") == body["request_id"]
        return {"http": res.status, "body": body}, raw
    finally:
        con.close()


def dispatch(url, action):
    if action["do"] == "twice":
        requests = [dict(method="POST", path="/clients/1/charge",
                         body=json.dumps({"amount": action["amount"]}, separators=(",", ":")), key=k)
                    for k in action["keys"]]
        assert action["client"] == 1
        gate = threading.Barrier(2)
        with concurrent.futures.ThreadPoolExecutor(2) as pool:
            sent = list(pool.map(lambda a: send(url, a, gate), requests))
        return {"replies": [r for r, _ in sent]}, dict(zip(action["keys"], sent))
    r, raw = send(url, action)
    records = {action["key"]: (r, raw)} if action.get("key") else {}
    if action.get("loseAck"):
        # Fault at the client bridge: suppress the successful response. This
        # operation still needs to match its persisted receipt on retry.
        assert r["http"] == 200
        return {"http": 503, "body": {"code": "service_unavailable"}}, records
    return r, records


def canonical(obj):
    if isinstance(obj, list):
        return [canonical(v) for v in obj]
    if not isinstance(obj, dict):
        return obj
    result = {}
    for key, value in obj.items():
        if key in ("created_at", "issued_at", "request_id"):
            continue
        if key in ("next_cursor", "paid_at"):
            value = bool(value)
        result[key] = canonical(value)
    # Either simultaneous tap can win. Check receipt ownership first in replay().
    if "replies" in result:
        result["replies"].sort(key=lambda r: r["http"])
    if "request_receipts" in result:
        for record in result["request_receipts"]:
            if record["key"] in ("tap-1", "tap-2"):
                record["key"] = "winner" if record["status"] == 200 else "loser"
        result["request_receipts"].sort(key=lambda r: (r["client_id"], r["key"]))
    return result


@contextlib.contextmanager
def controller():
    # Keep one CLI observer and its original Playground state. The code is read
    # locally so no overlay or file copying into a service container is needed.
    source = (TOOLS / "controller.php").read_text(encoding="utf-8").removeprefix("<?php")
    with tempfile.TemporaryFile(mode='w+t') as log:
        proc = sp.Popen(["bash", "stack", "exec", "-T", "app", "php", "-r", source],
                        cwd=HERE, stdin=sp.PIPE, stdout=sp.PIPE, stderr=log, text=True, bufsize=1)
        try:
            yield proc
        finally:
            proc.stdin.close()
            try:
                code = proc.wait(timeout=10)
            except sp.TimeoutExpired:
                proc.terminate()
                raise
            if code:
                log.seek(0)
                raise RuntimeError(f"Playground exited {code}\n{log.read()[-1800:]}")


def exchange(proc, message):
    print(json.dumps(message), file=proc.stdin, flush=True)
    line = proc.stdout.readline()
    if not line:
        raise RuntimeError("Unexpected EOF from the isolated Playground")
    return json.loads(line)


def verify(case, steps):
    """Sanity-check the original before treating it as the differential oracle."""
    why = case["why"]
    s = steps[-1]["state"]
    replies = [x["reply"] for x in steps]
    wallets = [int(c["balance_cents"]) for c in s["clients"]]
    codes = [r["http"] for r in replies if "http" in r]
    if why in ("ack", "atomic", "f2"):
        assert codes == [503, 200], codes
        assert len(steps[-2]["state"]["request_receipts"]) == (1 if why == "ack" else 0)
        assert len(s["request_receipts"]) == 1
        assert wallets[1] == (8000 if why == "f2" else 0)
    elif why == "open":
        assert wallets[1] == 5000 and not s["invoices"][1]["paid_at"]
    elif why == "topup":
        assert wallets[1] == 0 and replies[-1]["body"]["settled_invoice_ids"] == [2]
    elif why == "oldest":
        assert replies[-2]["body"]["settled_invoice_ids"] == []
        assert len(replies[-1]["body"]["settled_invoice_ids"]) == 2 and wallets[2] == 0
    elif why == "reserve":
        assert wallets[1] == 3000 and not s["invoices"][1]["paid_at"]
    elif why == "cents":
        assert codes == [200, 200, 200] and wallets[2] == 0
    elif why == "once":
        assert len(s["invoices"]) == 3 and all(not r["summary"]["issued"] for r in replies[-2:])
    elif why == "problem":
        assert len(s["invoices"]) == 4 and wallets[0] == 1500
    elif why == "weekly":
        assert not steps[-2]["state"]["invoices"] and len(s["invoices"]) == 3
    elif why == "lock":
        assert replies[-1]["waiting_writers"] == 2, replies[-1]
        assert sorted(r["http"] for r in replies[-1]["replies"]) == [200, 409] and wallets[0] == 2000
    elif why == "key":
        if len(codes) == 3:
            assert codes == [200, 200, 409] and wallets[1] == 0
        else:
            assert codes == [200]*4 and wallets[0] == 1000
    elif why == "strict":
        assert codes == [422, 422, 422, 200] and wallets[0] == 9850
    elif why == "cursor":
        assert codes == [200, 200, 422] and replies[-3]["body"]["next_cursor"]
        assert replies[-3]["body"]["invoices"][0]["id"] != replies[-2]["body"]["invoices"][0]["id"]
    elif why == "f1":
        assert replies[-2]["runs"][0]["summary"]["complete"] is False
        assert not steps[-2]["state"]["invoices"] and len(s["invoices"]) == 3
    elif why == "f3":
        failed = 3 if "clients" in case else 2
        assert any(p["state"]["billing_runs"][-1]["pending"] == [failed] for p in steps)
        assert not s["billing_runs"][-1]["pending"] and replies[-1]["runs"][0]["summary"]["clients"] == 1
    elif why == "f4":
        assert not replies[1]["violations"] and replies[-1]["violations"]
    elif why == "rules":
        assert all("refused" in item for item in replies[-2:]) and s["orders"][0]["invoice_id"]
    else:
        raise ValueError(why)


def replay(proc, url, data, case):
    start = dict(do="setup", clients=case.get("clients", data["example"]))
    previous, cursor, results = None, None, []
    for step in [start] + case["steps"]:
        action = resolve(step, results[-1]["state"]["clock"] if results else "", previous, cursor)
        response = exchange(proc, action)
        if "dispatch" in response:
            reply, records = dispatch(url, response["dispatch"])
            response = exchange(proc, reply)
            receipts = {r["key"]: r for r in response["state"]["request_receipts"]}
            for key, (r, raw) in records.items():
                if r["http"] == 200 or r["body"].get("code") == "insufficient_funds":
                    assert receipts[key]["response_body"] == raw, (case["title"], key)
        if action.get("method") == "POST":
            previous = action
        cursor = response["reply"].get("body", {}).get("next_cursor") or cursor
        results.append(response)
    verify(case, results)
    return canonical(results)


def comparison_steps(case, steps):
    """Only the overflow fixture can reserve invoice numbers before rolling back."""
    if case['why']!='f3':
        return steps
    result=canonical(steps)
    offset=None
    for step in result:
        state=step['state']
        invoices=state['invoices']
        if not invoices:
            continue
        # The same failed batch can evaluate nextval() before detecting the
        # overflowing total. Sequence allocation is not transactional. Only
        # compare modulo a constant leading gap, with every link intact.
        if offset is None:
            offset=invoices[0]['id']-1
            assert 0<=offset<=3
        ownership={}
        for i,invoice in enumerate(invoices,1):
            raw=invoice['id']
            assert raw==offset+i and invoice['number']==f"INV-{raw}"
            ownership[raw]=invoice['client_id']
            invoice.update(id=i,number=f"INV-{i}")
        assert not state['request_receipts']
        for item in state['orders']+state['wallet_entries']:
            raw=item['invoice_id']
            if raw is not None:
                assert ownership[raw]==item['client_id']
                item['invoice_id']=raw-offset
    return result


def main(modes):
    if not __debug__ or not re.fullmatch(r"tpe-[0-9a-f]{12}", (lab.HOME / "project").read_text().strip()):
        raise RuntimeError("Use normal Python in a disposable TPE study")
    if (lab.HOME.name == "service" or any(m in ("E", "D", "directE") for m in modes)):
        raise ValueError("Requires the test project's shared PostgreSQL database")
    data = suite()
    output = lab.OUT / "situations"
    output.mkdir(exist_ok=True)
    ref = []
    try:
        for mode in dict.fromkeys(["A", *modes]):
            saved = []
            with lab.serve(mode) as (url, _), controller() as proc:
                for i, case in enumerate(data["cases"]):
                    try:
                        actual = replay(proc, url, data, case)
                    except Exception:
                        print("Failure:", mode, i, case["why"], case["title"], flush=True)
                        raise
                    saved.append({"title": case["title"], "why": case["why"], "steps": actual})
                    actual = comparison_steps(case, actual)
                    if mode == "A":
                        ref.append(actual)
                    else:
                        for index, (first, current) in enumerate(zip(ref[i], actual, strict=True)):
                            if first != current:
                                failed = dict(mode=mode, case=case, step=index, expected=first, actual=current)
                                (output / "mismatch.json").write_text(json.dumps(failed, indent=2))
                                raise AssertionError(f"{mode}: scenario {i} step {index}, see mismatch.json")
            (output / f"{mode}.json").write_text(json.dumps(saved, ensure_ascii=False), encoding="utf-8")
            print(mode, "21 situations · 72 actions including preparation · snapshots and receipts checked", flush=True)
    finally:
        lab.sql("""DROP TRIGGER IF EXISTS crash_demo ON wallet_entries;
            DROP TRIGGER IF EXISTS crash_demo ON invoices;
            DROP TRIGGER IF EXISTS tpe_unavailable ON wallet_entries;
            DROP FUNCTION IF EXISTS tpe.unavailable();
            DROP FUNCTION IF EXISTS crash_once();
            DROP SEQUENCE IF EXISTS crash_calls;
            DROP TABLE IF EXISTS demo_controls;""")
        lab.reset("A", fixture=True)


if __name__ == "__main__":
    main(sys.argv[1:] or ["R", "C"])
