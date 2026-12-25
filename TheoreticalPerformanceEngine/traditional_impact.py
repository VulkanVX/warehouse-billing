"""Measure Traditional with TPE stopped or idle. Run on a local Linux Docker host."""
import argparse
import contextlib
import functools
import json
import secrets
import statistics
import subprocess
import time
from pathlib import Path

import demo_pair as demo
from demo_overhead import snapshot


@contextlib.contextmanager
def project(directory):
    name = 'wb-impact-' + secrets.token_hex(6)
    dc = functools.partial(demo.dc, root=directory, project=name)
    try:
        dc('up', '--build', '--wait')
        host, port = dc('port', 'gateway', '8090').rsplit(':', 1)
        assert host == '127.0.0.1'
        yield dc, name, int(port)
    finally:
        dc('down', '-v', '--rmi', 'local')


def groups(dc, project_name):
    # Resolve containers before timing. No Docker commands in the measurement window.
    ids = dc('ps', '-q').split()
    info = json.loads(subprocess.check_output(['docker', 'inspect', *ids]))
    paths = {}
    for c in info:
        labels = c['Config']['Labels']
        if labels['com.docker.compose.project'] != project_name:
            raise RuntimeError('Unexpected project')
        pid = c['State']['Pid']
        group = Path(f'/proc/{pid}/cgroup').read_text().strip().split('::')[-1]
        paths[labels['com.docker.compose.service']] = Path('/sys/fs/cgroup' + group)
    return paths


def sample(paths):
    data = {}
    for service, path in paths.items():
        usage, total, cold = snapshot(path)
        data[service] = dict(cpu=usage, working=total-cold)
    for resource in ('cpu', 'io', 'memory'):
        line = Path(f'/proc/pressure/{resource}').read_text().splitlines()[0]
        data[resource] = int(line.split('total=')[1])
    cpu = list(map(int, Path('/proc/stat').read_text().splitlines()[0].split()[1:9]))
    data.update(total=sum(cpu), idle=cpu[3]+cpu[4], ns=time.monotonic_ns())
    return data


def metrics(paths, a, b):
    dt = (b['ns'] - a['ns']) / 1e9
    cpu = {s: round((b[s]['cpu']-a[s]['cpu'])/1e6, 5) for s in paths}
    return dict(observed_s=dt, cpu_s=cpu, peer_cpu_s=sum(cpu.get(s, 0) for s in demo.SIDES['optimized']),
                memory_mib={s: round(b[s]['working']/2**20, 2) for s in paths},
                host_busy_pct=round(100*(1-(b['idle']-a['idle'])/(b['total']-a['total'])), 2),
                pressure_pct={s: round((b[s]-a[s])/(dt*1e4), 3) for s in ('cpu', 'io', 'memory')})


def summarize(rows, x, y):
    """Treat each pair of 10k runs as one observation."""
    by_pair = {}
    for r in rows:
        assert r['verified']
        group = by_pair.setdefault(r['pair'], {})
        assert r['label'] not in group
        group[r['label']] = r
    results = {}
    for metric in ('elapsed_s', 'active_s', 'p50_ms', 'p95_ms', 'p99_ms', 'wall_s'):
        first, second = [[runs[state][metric] for runs in by_pair.values()] for state in (x, y)]
        changes = [100*(b/a-1) for a, b in zip(first, second)]
        results[metric] = dict(first=statistics.median(first), second=statistics.median(second),
                               paired_pct=statistics.median(changes), slower=sum(c>0 for c in changes),
                               above_10pct=sum(c>=10 for c in changes), changes_pct=changes)
    return results


def compare(current, reference, pairs, count, settle):
    peer = demo.SIDES['optimized']
    running = True
    rows = []
    # A = reference with TPE up, B = current with TPE up, C = current with TPE stopped.
    # B and C trade first position. In the crossover the reference project stays
    # online, and A and B have the same number of background containers.
    orders = ['ABC', 'CBA', 'BAC', 'CAB'] if reference else ['CB', 'BC', 'BC', 'CB']
    for i in range(pairs):
        for position, label in enumerate(orders[i % 4], 1):
            state = label != 'C'
            changed = running != state
            if changed:
                if state:
                    current[0]('up', '--no-build', '--wait', *peer)
                else:
                    current[0]('stop', *peer)
                running = state
            dc, name, port = reference if label == 'A' else current
            time.sleep(settle)
            paths = groups(dc, name)
            assert all((worker in paths) == state for worker in peer)
            assert demo.call(port, 'traditional', 'ready?stack=1')['stack'] == 'traditional'
            if state:
                assert demo.call(port, 'optimized', 'ready?stack=1')['stack'] == 'optimized'
            demo.run(port, 'traditional', min(count, 1000))
            before = sample(paths)
            result = demo.run(port, 'traditional', count)
            after = sample(paths)
            row = dict(pair=i+1, position=position, label=label, on=state, changed=changed,
                       requests=count, verified=True, **result, **metrics(paths, before, after))
            demo.emit(**row)
            rows.append(row)
    if reference:
        demo.emit(comparison='reference vs current, both up', summary=summarize(rows, 'A', 'B'))
    demo.emit(comparison='peer stopped vs idle', summary=summarize(rows, 'C', 'B'))


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--pairs', type=int, default=8)
    parser.add_argument('--requests', type=int, choices=[100, 1000, 10000], default=10000)
    parser.add_argument('--settle', type=int, default=5)
    parser.add_argument('--reference', type=Path, help='Also build a trusted local reference checkout')
    args = parser.parse_args()
    if not __debug__ or args.pairs<2 or args.pairs%2 or args.settle<3 or not Path('/sys/fs/cgroup/cgroup.controllers').exists():
        parser.error('Use an even pair count, >=3 seconds, Python assertions and local Linux cgroup v2 Docker')
    if args.reference and not (args.reference/'compose.dual.yaml').is_file():
        parser.error('Reference must contain compose.dual.yaml')
    with contextlib.ExitStack() as stack:
        reference = stack.enter_context(project(args.reference.resolve())) if args.reference else None
        current = stack.enter_context(project(demo.ROOT))
        compare(current, reference, args.pairs, args.requests, args.settle)


if __name__ == '__main__':
    main()
