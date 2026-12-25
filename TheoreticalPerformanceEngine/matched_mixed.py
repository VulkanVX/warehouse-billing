"""Matched 10,000-payment trials using a single local Compose deployment."""
import argparse
import hashlib
import json
import re
import subprocess
import time
from pathlib import Path

import demo_pair as demo
from traditional_impact import groups, project, sample

SIDES = ('traditional', 'optimized')
COUNT = 10_000


def query(dc, side, db, sql):
    service = demo.SIDES[side][1]
    return dc('exec', '-T', service, 'psql', '-XqAt', '-v', 'ON_ERROR_STOP=1',
              '-U', 'presenter', '-d', db, '-c', sql)


def verify(dc, side, session):
    """Check all intents, wallet histories and final balances independently of the UI."""
    assert re.fullmatch('[a-f0-9]{32}', session)
    db = 'demo_' + session
    counts = query(dc, side, db, """
        SELECT count(*), count(*) FILTER (WHERE balance_cents = 10000) FROM clients;
        SELECT count(*), count(*) FILTER (WHERE kind='charge' AND delta_cents=-1),
               count(*) FILTER (WHERE kind='top-up' AND delta_cents=1) FROM wallet_entries;
        SELECT count(*), count(*) FILTER (WHERE amount_cents=1 AND status=200)
        FROM request_receipts;
    """)
    assert counts.splitlines() == ['100|100', '10100|5000|5000', '10000|10000'], counts
    # Ignore physical insertion order across unrelated wallets and timestamps.
    bodies = query(dc, side, db, """
        SELECT key,client_id,operation,response_body FROM request_receipts
        ORDER BY substring(key from 6)::int;
    """)
    rows = bodies.splitlines()
    assert len(rows) == COUNT
    for i, line in enumerate(rows):
        key, client, operation, body = line.split('|', 3)
        credit = (i+i//100) % 2 == 0
        assert key == f'load-{i}' and int(client) == 1+i%100
        assert operation == ('top-up' if credit else 'charge')
        expected = '100.00' if (i//100)%2 else ('100.01' if credit else '99.99')
        reply = json.loads(body)
        assert reply['client_id'] == int(client) and reply['balance'] == expected
    journal = query(dc, side, db, """
        SELECT client_id,kind,delta_cents,balance_after_cents
        FROM wallet_entries ORDER BY client_id,id;
    """)
    return hashlib.sha256((bodies+'\n'+journal).encode()).hexdigest()


def run(args, dc, name, port):
    if args.cpus:
        ids = dc('ps', '-q').split()
        assert len(ids) == 7
        subprocess.run(['docker', 'update', '--cpuset-cpus', args.cpus, *ids],
                       stdout=subprocess.DEVNULL, check=True)
    paths = groups(dc, name)
    assert set(paths) == {'gateway', *demo.SIDES['traditional'], *demo.SIDES['optimized']}
    settings = [query(dc, s, 'postgres', '''
        SHOW server_version; SHOW shared_buffers; SHOW synchronous_commit;
        SHOW fsync; SHOW full_page_writes; SHOW transaction_isolation;
    ''').splitlines() for s in SIDES]
    assert settings[0] == settings[1] and settings[0][2:] == ['on', 'on', 'on', 'read committed']
    cpu = next(line.split(':', 1)[1].strip() for line in Path('/proc/cpuinfo').read_text().splitlines()
               if line.startswith('model name'))
    demo.emit(host=cpu, cpus=args.cpus, postgres=settings[0], requests=COUNT, warmup=1000,
              pairs=args.pairs, workers=4, fixture='mixed', storage='tmpfs')
    expected = None
    for i in range(args.pairs):
        # Balance both first position and the order of the two-run blocks.
        order = SIDES if i % 4 in (0, 3) else SIDES[::-1]
        for position, side in enumerate(order, 1):
            for engine in SIDES:
                assert demo.call(port, engine, 'ready?stack=1')['stack'] == engine
            time.sleep(2)
            demo.run(port, side, 1000)
            details = {}

            def inspect(session, result):
                end = sample(paths)
                cpu_s = {s: round((end[s]['cpu']-start[s]['cpu'])/1e6, 6) for s in paths}
                latencies = result['latencies']
                peak = max(latencies)
                details.update(cpu_s=cpu_s, worker_counts=result['worker_counts'], totals=result['totals'],
                               digest=verify(dc, side, session), peak_ms=peak, peak_request=1+latencies.index(peak))
                if args.raw:
                    (args.raw/f'{i+1}-{side}.json').write_text(json.dumps(latencies))

            start = sample(paths)
            timings = demo.run(port, side, COUNT, inspect_result=inspect)
            if expected is None:
                expected = details['digest']
            assert expected == details['digest'], 'Financial outputs differ between trials'
            demo.emit(pair=i+1, position=position, stack=side, **timings, **details)


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--pairs', type=int, default=8)
    parser.add_argument('--cpus', help='Same logical CPU set for all containers, e.g. 0-7')
    parser.add_argument('--raw', type=Path, help='New directory for the per-request latency samples')
    args = parser.parse_args()
    if not __debug__ or args.pairs < 2 or args.pairs % 2 or not Path('/sys/fs/cgroup/cgroup.controllers').exists():
        parser.error('Use an even pair count, enabled assertions and local Linux cgroup v2 Docker')
    if args.raw:
        args.raw.mkdir(parents=True, exist_ok=False)
    with project(demo.ROOT) as active:
        run(args, *active)
