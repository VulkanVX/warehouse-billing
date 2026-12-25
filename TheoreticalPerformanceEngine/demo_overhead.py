"""Linux-only idle resource and regular API check in a new disposable Compose project."""
import concurrent.futures
import json
import os
import runpy
import secrets
import statistics
import subprocess as sp
import time
from pathlib import Path

root = Path(__file__).resolve().parents[1]
bench = runpy.run_path(str(root/'scripts/weekly-benchmark.py'))
extra = ['gateway', 'tpe-demo', 'tpe-sandbox', 'tpe-weekly-db']
project = 'wb-overhead-'+secrets.token_hex(6)
env = dict(os.environ, BILLING_PORT='0', DEMO_PORT='0')


def shell(*args, data=None):
    return sp.check_output(args, cwd=root, env=env, input=data, text=True).strip()


def dc(*args, data=None):
    return shell('docker', 'compose', '-p', project, *args, data=data)


def sql(query):
    return dc('exec','-T','db','psql','-XqAt','-v','ON_ERROR_STOP=1','-U','warehouse','-d','warehouse',data=query)


def cgroup(service):
    pid = shell('docker','inspect','-f','{{.State.Pid}}',dc('ps','-q',service))
    return Path('/sys/fs/cgroup'+Path(f'/proc/{pid}/cgroup').read_text().strip().split(':')[-1])


def snapshot(path):
    cpu = dict(line.split() for line in (path/'cpu.stat').read_text().splitlines())
    mem = dict(line.split() for line in (path/'memory.stat').read_text().splitlines())
    return int(cpu['usage_usec']), int((path/'memory.current').read_text()), int(mem['inactive_file'])


def idle():
    paths = {s:cgroup(s) for s in extra}
    start = {k:snapshot(p)[0] for k,p in paths.items()}
    at = time.monotonic()
    time.sleep(30)
    for k,p in paths.items():
        cpu, total, cold = snapshot(p)
        print(json.dumps(dict(service=k, cpu_percent_one_core=(cpu-start[k])/1e4/(time.monotonic()-at),
                              memory_mib=total/2**20, working_mib=(total-cold)/2**20)),flush=True)


def trial(port, both, pair):
    # The migration's due marker stays intact. Only the API receives traffic.
    sql("""TRUNCATE clients, invoices, orders, wallet_entries, request_receipts RESTART IDENTITY CASCADE;
        INSERT INTO clients (name,balance_cents) SELECT 'Fixture '||i,2000 FROM generate_series(1,10000)i;
        INSERT INTO wallet_entries (client_id,kind,delta_cents,balance_after_cents)
            SELECT id,'opening',2000,2000 FROM clients;
        ANALYZE clients; CHECKPOINT;""")
    def stream(w):
        return [bench['payment'](port, i+1, 'charge' if i%2 else 'top-up') for i in range(w,10000,4)]
    with concurrent.futures.ThreadPoolExecutor(4) as pool:
        rows = [r for group in pool.map(stream, range(4)) for r in group]
    duration = (max(r['end'] for r in rows)-min(r['start'] for r in rows))/1e9
    receipts = dict(x.split('|',1) for x in sql('SELECT client_id,response_body FROM request_receipts;').splitlines())
    assert len(receipts) == 10000 and all(receipts[str(r['client'])] == r['body'] for r in rows)
    assert sql('SELECT sum(balance_cents) FROM clients; SELECT count(*) FROM wallet_entries;') == '20000000\n20000'
    assert 'reconcile' in dc('exec','-T','app','php','artisan','billing:reconcile')
    result = dict(pair=pair,both=both,seconds=duration,**bench['metrics'](rows))
    print(json.dumps(result),flush=True)
    return result


def main():
    if not __debug__ or not Path('/sys/fs/cgroup/cgroup.controllers').exists():
        raise RuntimeError('Run with Python assertions and local Linux cgroup v2 Docker')
    try:
        dc('up','--build','--wait')
        mounts = json.loads(shell('docker','inspect','-f','{{json .Mounts}}',dc('ps','-q','db')))
        assert any(m.get('Name') == project+'_pgdata' and m['Destination'] == '/var/lib/postgresql/data' for m in mounts)
        port = int(dc('port','app','8000').split(':')[-1])
        assert sql('SHOW fsync; SHOW synchronous_commit; SHOW full_page_writes;') == 'on\non\non'
        idle()
        results = []
        both = True
        for pair in range(1,6):
            for requested in (pair%2==1,pair%2==0):
                if requested != both:
                    if requested:
                        dc('up','--no-build','--wait',*extra)
                    else:
                        dc('stop',*extra)
                    both = requested
                time.sleep(5)
                results.append(trial(port,both,pair))
        for mode in (False,True):
            print(json.dumps(dict(both=mode,medians={k:statistics.median(r[k] for r in results if r['both']==mode)
                for k in ('seconds','p50_ms','p95_ms','p99_ms')})))
    finally:
        dc('down','-v','--rmi','local')


if __name__ == '__main__':
    main()
