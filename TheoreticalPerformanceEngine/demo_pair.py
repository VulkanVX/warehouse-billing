"""Compare one active mixed demo load with the other stack stopped or idle.

Linux, local Docker and cgroup v2. Run python3 demo_pair.py > pairs.jsonl.
Quick smoke: python3 demo_pair.py --pairs 1 --requests 100 --idle 5
"""
import argparse
import http.client
import json
import math
import os
from pathlib import Path
import secrets
import statistics
import subprocess
import time

from demo_overhead import snapshot

ROOT = Path(__file__).resolve().parents[1]
PROJECT = "wb-pair-" + secrets.token_hex(6)
SIDES = {"traditional": ["demo", "sandbox", "weekly-db"],
         "optimized": ["tpe-demo", "tpe-sandbox", "tpe-weekly-db"]}


def dc(*args, root=ROOT, project=PROJECT):
    return subprocess.check_output(
        ["docker", "compose", "-p", project, "-f", "compose.dual.yaml", *args],
        cwd=root, env=dict(os.environ, DEMO_PORT="0"), text=True).strip()


def emit(**data):
    print(json.dumps(data, allow_nan=False), flush=True)


def resources(stage, seconds=0):
    paths = {}
    for service in ["gateway", *SIDES["traditional"], *SIDES["optimized"]]:
        pid = subprocess.check_output(["docker", "inspect", "-f", "{{.State.Pid}}",
                                       dc("ps", "-q", service)], text=True).strip()
        group = Path(f"/proc/{pid}/cgroup").read_text().strip().split("::")[-1]
        paths[service] = Path("/sys/fs/cgroup" + group)
    start = {k: snapshot(v)[0] for k, v in paths.items()}
    at = time.monotonic()
    time.sleep(seconds)
    for name, path in paths.items():
        cpu, total, cold = snapshot(path)
        usage = (cpu-start[name]) / 1e4 / (time.monotonic()-at) if seconds else None
        emit(stage=stage, service=name, idle_s=seconds, cpu_percent_one_core=usage,
             memory_mib=total/2**20, working_mib=(total-cold)/2**20)


def call(port, side, action, session="", **body):
    prefix = "/tpe/" if side == "optimized" else "/"
    headers = {"Origin": f"http://127.0.0.1:{port}", "Content-Type": "application/json",
               "X-Session": session}
    conn = http.client.HTTPConnection("127.0.0.1", port, timeout=30)
    try:
        get = action == "ready?stack=1"
        conn.request("GET" if get else "POST", prefix+action,
                     None if get else json.dumps(body), headers)
        res = conn.getresponse()
        if res.status != 200:
            raise RuntimeError(f"{side} {action} returned {res.status}")
        return json.load(res)
    finally:
        conn.close()


def run(port, side, count, *, inspect_result=None):
    started = time.monotonic()
    session = call(port, side, "start", mode="server-load", kind="mixed", count=count)["session"]
    try:
        sent = 0
        while True:
            result = call(port, side, "progress", session)
            assert result["total"] == count and sent <= result["sent"] <= count
            sent = result["sent"]
            if result["state"] != "running":
                break
            if time.monotonic()-started > 600:
                raise TimeoutError("Mixed load did not finish")
            time.sleep(.35)
        wall = time.monotonic()-started
        assert result["state"] == "complete" and sent == count
        assert result["worker_counts"] == [count//4]*4
        totals = result["totals"]
        assert totals["verified"] and totals["receipts"] == totals["entries"] == count
        assert totals["balance"] == "10000.00"
        times = sorted(result["latencies"])
        assert len(times) == count and all(math.isfinite(x) and x > 0 for x in times)
        stats = {f"p{p}_ms": times[math.ceil(count*p/100)-1] for p in (50, 95, 99)}
        if inspect_result is not None:
            # Outside the timed window, while the verified warehouse still exists.
            inspect_result(session, result)
        return dict(active_s=result["ms"]/1000, elapsed_s=result["elapsed_ms"]/1000,
                    wall_s=wall, **stats)
    finally:
        closed = call(port, side, "stop", session)
        assert closed["closed"]


def compare(port, side, pairs, count):
    peer = next(key for key in SIDES if key != side)
    services = SIDES[peer]
    both = True
    results = {False: [], True: []}
    run(port, side, 100)  # Warm the active stack once. Only the peer changes thereafter.
    for pair in range(1, pairs+1):
        for requested in (pair % 2 == 0, pair % 2 == 1):
            if requested != both:
                if requested:
                    dc("up", "--wait", "--no-build", *services)
                else:
                    dc("stop", *services)
                both = requested
            time.sleep(3)  # Exclude startup and gateway DNS refresh from the timers.
            running = set(dc("ps", "--services", "--status", "running").splitlines())
            assert all((name in running) == both for name in services)
            assert call(port, side, "ready?stack=1")["stack"] == side
            if both:
                assert call(port, peer, "ready?stack=1")["stack"] == peer
            result = run(port, side, count)
            results[both].append(result)
            emit(stack=side, pair=pair, peer_running=both, requests=count, verified=True, **result)
    if not both:
        dc("up", "--wait", "--no-build", *services)
    for state, rows in results.items():
        emit(stack=side, peer_running=state, pairs=pairs, requests=count,
             medians={k: statistics.median(r[k] for r in rows) for k in rows[0]})
    resources("after_"+side)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--requests", type=int, default=10000, choices=(100, 1000, 10000))
    parser.add_argument("--pairs", type=int, default=3)
    parser.add_argument("--idle", type=int, default=60)
    parser.add_argument("--stack", choices=SIDES)
    args = parser.parse_args()
    if not __debug__ or args.pairs < 1 or args.idle < 1 or not Path("/sys/fs/cgroup/cgroup.controllers").exists():
        parser.error("Use positive pairs and idle seconds on Linux with cgroup v2 and assertions enabled")
    try:
        dc("up", "--build", "--wait")
        host, port = dc("port", "gateway", "8090").rsplit(":", 1)
        assert host == "127.0.0.1"
        resources("before", args.idle)
        for side in ([args.stack] if args.stack else SIDES):
            compare(int(port), side, args.pairs, args.requests)
    finally:
        dc("down", "-v", "--rmi", "local")


if __name__ == "__main__":
    main()
