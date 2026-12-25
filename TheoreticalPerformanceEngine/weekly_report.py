"""Recheck every latency sample and rebuild this release's final paired comparison offline."""
import json
import math
import statistics
import sys
from pathlib import Path


def quantiles(rows):
    times = sorted((r['end']-r['start'])/1e6 for r in rows)
    return {f'p{p}_ms': round(times[math.ceil(p*len(rows)/100)-1], 3) for p in (50, 95, 99)}


def read_run(source, name):
    folder = source/name
    summary = json.loads((folder/'summary.json').read_text())
    record = json.loads((folder/'recorded.json').read_text())
    assert summary['mode'] == 'R' and summary['overlap'] and summary['after_restart']
    assert summary['check'] == ('clients=150000 orders=6000000 invoices=150000 receipts=10000 '
                                'billed_cents=60000000 wallet_cents=240000000\nWeekly fixture verified.')
    assert record['weekly'] == summary['weekly']
    assert ('TPE_WEEKLY=1' in record['command']) == name.startswith('adaptive')
    settings = dict(x.split('|') for x in record['settings'].splitlines())
    assert all(settings[k] == 'on' for k in ('fsync','synchronous_commit','full_page_writes'))
    assert settings['transaction_isolation'] == 'read committed'
    rows = [json.loads(x) for x in (folder/'payments.jsonl').read_text().splitlines()]
    assert len(rows) == summary['count'] == 10000
    assert {r['client'] for r in rows} == set(range(1,150001,15))
    for r in rows:
        assert record['start_ns'] < r['start'] < r['end'] <= record['start_ns'] + record['weekly']*1e9
        assert json.loads(r['body'])['client_id'] == r['client']
    for label, op in [('charge','charge'), ('topup','top-up')]:
        group = [r for r in rows if r['operation'] == op]
        assert len(group) == 5000 and quantiles(group) == summary[label]
    assert quantiles(rows) == summary['mixed']
    assert (max(r['end'] for r in rows)-min(r['start'] for r in rows))/1e9 == summary['elapsed']
    return dict(name=name, start=record['before']['ts'], weekly_s=summary['weekly'],
                http_s=summary['elapsed'], **summary['mixed'], charge=summary['charge'], topup=summary['topup'],
                db_cpu_s=record['usage']['db']['cpu_us']/1e6, wal_gib=record['counters']['lsn']/2**30,
                checkpoint_s=record['checkpoint'], deadlocks=record['counters']['deadlocks'])


def report(source, dest):
    if not __debug__:
        raise RuntimeError("Enable assertions to verify raw measurements.")
    data = {k: [read_run(source, f'{k}{i}') for i in range(1,4)] for k in ('control','adaptive')}
    medians = {k: {field: statistics.median(r[field] for r in runs)
                   for field in ('weekly_s','http_s','p50_ms','p95_ms','p99_ms','db_cpu_s','wal_gib')}
               for k, runs in data.items()}
    old, new = medians.values()
    reduction = 100*(1-new['weekly_s']/old['weekly_s'])
    dest.mkdir(parents=True, exist_ok=True)
    (dest/'weekly-results.json').write_text(json.dumps(dict(medians=medians, runs=data), indent=2)+'\n')
    print(json.dumps(medians))
    scale = max(row['weekly_s'] for group in data.values() for row in group)
    bars = ''
    rows = ''
    for key, title in [('control','Original schedule'),('adaptive','Adaptive TPE')]:
        m = medians[key]
        bars += f'<div class="bar {key}"><strong>{title}</strong><i style="width:{100*m["weekly_s"]/scale:.2f}%"></i><b>{m["weekly_s"]:.2f} s</b></div>'
        for i, sample in enumerate(data[key]):
            cells = ''.join(f'<td>{sample[k]:.2f}</td>' for k in m)
            rows += f'<tr><th>{title} {i+1}</th>{cells}</tr>'
    body = f"""<!doctype html><html lang="en"><meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Warehouse Billing · Weekly performance</title>
<style>
*{{box-sizing:border-box}}body{{margin:0;background:#f4f7fa;color:#173548;font:16px/1.5 system-ui,sans-serif}}
main{{margin:auto;max-width:980px;padding:4vw 18px 48px}}header{{border-top:5px solid #633ab7;padding-top:22px}}
h1{{line-height:1.13;font-size:clamp(29px,5vw,47px);letter-spacing:-.04em;margin:10px 0}}
h2{{margin:0 0 14px;font-size:20px}}p{{max-width:82ch;margin:12px 0 0}}small{{color:#4b6170}}
article{{background:white;padding:clamp(14px,3vw,26px);border:1px solid #d5e0e9;border-radius:12px;margin:20px 0}}
.bar{{display:grid;grid-template-columns:158px 1fr 85px;align-items:center;margin:14px 0;gap:12px}}
.bar i{{height:20px;border-radius:4px;background:#336fb1}}.adaptive i{{background:#7240bf}}
.scroll{{overflow-x:auto}}table{{border-collapse:collapse;white-space:nowrap;font-size:14px;width:100%}}
th,td{{padding:10px 8px;text-align:right;border-bottom:1px solid #e1e9f1;font-variant-numeric:tabular-nums}}
th:first-child{{text-align:left}}tbody tr:nth-child(n+4){{background:#f6f2ff}}
summary{{cursor:pointer;font-weight:650}}@media(max-width:580px){{.bar{{grid-template-columns:1fr 70px;gap:4px}}.bar strong{{grid-column:span 2}}}}
</style><main><header><small>WAREHOUSE BILLING &nbsp; / &nbsp; POSTGRESQL 17 &nbsp; / &nbsp; 3 PAIRED TRIALS</small>
<h1>Weekly billing finished {reduction:.1f}% sooner</h1>
<p>Same resident Laravel HTTP service. Only scheduled billing changed. Each run covered 150,000 wallets, six million orders and 10,000 overlapping HTTP payments.</p></header>
<article><h2>Median weekly command time</h2>{bars}
<p>Median payment p99 moved from <b>{old['p99_ms']:.2f}</b> to <b>{new['p99_ms']:.2f} ms</b>. The 10,000-request window took {old['http_s']:.2f} and {new['http_s']:.2f} seconds. These windows are inside the weekly time.</p>
<p>PostgreSQL used {old['db_cpu_s']:.1f} and {new['db_cpu_s']:.1f} CPU seconds respectively. Parallel work can consume more CPU and up to four additional connections.</p></article>
<article><h2>Every run</h2><div class="scroll"><table><thead><tr><th>Schedule · pair</th><th>Weekly s</th><th>10k s</th><th>p50 ms</th><th>p95 ms</th><th>p99 ms</th><th>DB CPU s</th><th>WAL GiB</th></tr></thead><tbody>{rows}</tbody></table></div>
<p><small>Fresh TCP, four closed-loop streams, 5,000 debits and 5,000 credits. Nearest-rank percentiles. Medians use three individual runs per setting. The headline compares the two weekly medians.</small></p></article>
<article><h2>What changed</h2><p>The scheduler prefers the existing index during each billing transaction and links the locked rows within one statement. It starts serially, then allows up to five disjoint groups and returns to a single lane when it sees recent resident HTTP traffic. Each commit still covers at most 100 wallets.</p>
<p>All six runs reconciled after a PostgreSQL restart. Each had €600,000 collected, €2,400,000 remaining, 150,000 paid invoices and 10,000 matching receipts. Every replay check returned the original response.</p></article>
<details><summary>Measurement limits</summary><p>The original 60.12 s and 100.80 s observations used the same Artisan path and different HTTP processes. They lack the SQL trace needed for exact attribution. A later fresh-database run reproduced a costly sequential scan for a foreign-key check. Fixed parallelism also raised tail latency, which led to the HTTP activity check.</p>
<p>Shared Linux host. The fixture, post-run checkpoint, reconciliation and restart are outside the weekly timer. Session activity, storage, scheduled work and concurrent builds can affect results. No guarantee for other hardware or sustained traffic. See docs/weekly-tpe.md and weekly-results.json in the source ZIP.</p></details></main></html>"""
    (dest/'weekly-report.html').write_text(body+'\n',encoding='utf-8')


if __name__ == '__main__':
    report(Path(sys.argv[1]),Path(sys.argv[2]))
