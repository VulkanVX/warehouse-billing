"""Embed the checked-in study in the standalone file. Pass --write to refresh it."""
import json
from pathlib import Path
import statistics
import sys

repo = Path(__file__).resolve().parents[1]
study = repo / 'TheoreticalPerformanceEngine'


def load(name):
    return json.loads((study/name).read_text(encoding="utf-8"))


def samples(core, workload, mode):
    rows = [core["profiles"][f"{workload}-{i}-{mode}"] for i in range(5)]
    return [dict(p50=r["timing"]["p50"], p95=r["timing"]["p95"], p99=r["timing"]["p99"],
                 cpu=round(r["cpu_us"]/1000, 6), errors=r["errors"],
                 passed=r["stable"] and r["errors"] == 0 and r["timing"]["p99"] <= 25) for r in rows]


def demo_trials():
    comparison = load('demo-comparison.json')
    def idle(label):
        samples = comparison[label]['resources']
        if len(samples) != 4 or any(s['idle_s'] != 60 for s in samples):
            raise ValueError('Expected gateway and three idle TPE containers over one minute')
        return [round(sum(r[k] for r in samples), 3) for k in ('working_mib','cpu_percent_one_core')]
    def pair(label, engine):
        trials = [r for r in comparison[label]['runs'] if r['stack'] == engine and 'peer_running' in r]
        rows = []
        for state in (False,True):
            sample = [r for r in trials if r['peer_running'] == state]
            if sorted(r['pair'] for r in sample) != [1,2,3] or not all(
                    r['requests'] == 10000 and r['verified'] for r in sample):
                raise ValueError('Expected three verified mixed payment trials per mode')
            rows.append({k:round(statistics.median(r[k] for r in sample),3)
                         for k in ('elapsed_s','p50_ms','p95_ms','p99_ms')})
        return rows
    return dict(resources=[idle('idle0'),idle('candidate-comparison')],
                traditional=pair('pairs','traditional'),optimized=pair('candidate-comparison','optimized'))


def results():
    core = load('core-results.json')
    weekly = load('weekly-results.json')
    controls = load('summary.json')['measurements']
    data = {k: [samples(core,k,m) for m in 'AR'] for k in ('single','billing','hold')}
    data["layers"] = [controls["main/"+k]["scheduled"]["p50"] for k in (
        "fixed","validate","select","write","first-D","first-C","first-B","first-A")]
    data["early"] = [[r["weekly"],r["elapsed"],r["mixed"]] for r in
                     (core["historical"][m] for m in 'AR')]
    data["weekly"] = [weekly["runs"][k] for k in ('control','adaptive')]
    overhead = [json.loads(row) for row in (study/'demo-overhead.jsonl').read_text().splitlines()]
    data['idle'] = [row['medians'] for row in overhead if 'medians' in row]
    data['demo'] = demo_trials()
    for k in ('control','adaptive'):
        for field, value in weekly['medians'][k].items():
            if statistics.median(r[field] for r in weekly['runs'][k]) != value:
                raise ValueError(f'Inconsistent weekly report for {k} {field}')
    return json.dumps(data, ensure_ascii=True, separators=(',',':'), allow_nan=False).replace('<','\\u003c')


if __name__ == '__main__':
    path = repo/'demo/index.html'
    text = path.read_text(encoding='utf-8')
    marker = 'const tpeMeasurements='
    if text.count(marker) != 1:
        raise SystemExit("Missing or repeated measurement block")
    before, row = text.split(marker)
    existing, rest = row.split('\n',1)
    new = results()+';'
    if sys.argv[1:] == ['--write']:
        path.write_bytes((before+marker+new+'\n'+rest).encode('utf-8'))
    elif existing != new:
        raise SystemExit("Refresh the TPE guide with python3 scripts/demo-metrics.py --write")
    print('TPE guide matches the stored HTTP, scheduler and layer measurements.')
