"""Build the portable original-core comparison from the raw evidence directory."""
from pathlib import Path
import math,sys,statistics,csv,json,html
source,target=map(Path,sys.argv[1:3])
target.mkdir(exist_ok=True,parents=True)
base=source/'core'
def load(path):return json.loads(path.read_text(encoding="utf-8"))
def nearest(samples,p):
    return round(sorted(samples)[math.ceil(len(samples)*p)-1]/1e6,6)
def pct(a,b):
    return 100*(1-b/a)
def show(number):
    return f"{number:.3f}"
def series(xs):
    return " · ".join(map(show,xs))
def spread(xs):
    return f"{show(min(xs))} – {show(max(xs))}"
def table(labels,rows):
    def row(tag,cells):
        return "<tr>"+''.join(f"<{tag}>{html.escape(str(cell))}</{tag}>" for cell in cells)+"</tr>"
    return '<div class="scroll"><table><thead>'+row('th',labels)+'</thead><tbody>'+''.join(row('td',v) for v in rows)+'</tbody></table></div>'
def read_run(file):
    summary=load(file);timing=summary['billing']
    with file.with_suffix('.tsv').open(encoding="utf-8") as f:
        rows=[r for r in csv.DictReader(f,delimiter='\t') if int(r["index"])>=0]
    assert len(rows)==summary['offered']
    errors=sum(int(r['status'])!=200 or int(r['error'])!=0 for r in rows)
    assert errors==summary['errors']
    included=[r for r in rows if r['status']=='200' and r['error']=='0' and
              (not timing or timing['begin']<=int(r['due'])<timing['end'])]
    ns=[int(r['end'])-int(r['due']) for r in included]
    tail=timing.get('during',summary['scheduled'])
    assert len(ns)==tail['n']
    for k,p in [('p50',.50),('p99',.99),('p999',.999),('max',1)]:
        assert abs(nearest(ns,p)-tail[k])<.000002,file
    assert summary["receipts"]==summary['scheduled']['n']+summary['spec']['w']*8
    if summary["spec"]["close"]:assert summary['sent']==summary['new_connections']
    return dict(timing=tail,stable=summary.get("outstanding",summary)["stable"],errors=errors,
          cpu_us=summary['resources']['total_cpu_us_per_request'],sent=summary['sent'],
          connections=summary['new_connections'],seconds=timing.get("seconds"),rate=summary['ops'])
runs={p.stem:read_run(p) for p in sorted(base.glob('*.json')) if not p.name.startswith("direct-")}
def collect(kind,m,n,field="p50"):
    def value(r):return r['timing'][field] if field in r['timing'] else r[field]
    return [value(runs[f"{kind}-{i}-{m}"]) for i in range(n)]
def paired(k,field,m):
    a=collect(k,"A",5,field);r=collect(k,m,5,field)
    values=[pct(x,y) for x,y in zip(a,r)]
    return dict(median=statistics.median(values),wins=sum(x>0 for x in values),changes=values)
deltas={m:dict(single=paired("single","p50",m),billing=paired("billing","p99",m),cpu=paired("single","cpu_us",m)) for m in 'RSC'}
def history(m):
    directory=source/'historical'/m
    v=load(directory/'summary.json')
    rows=[json.loads(line) for line in (directory/'payments.jsonl').read_text().splitlines()]
    assert len(rows)==len(set(r['client'] for r in rows))==10000 and v['overlap'] and v['after_restart']
    for name in ['mixed','charge','topup']:
        ns=[r['end']-r['start'] for r in rows if name=='mixed' or name==r['operation'].replace('-','')]
        assert abs(nearest(ns,.99)-v[name]['p99_ms'])<.00051
    return v
historical={m:history(m) for m in 'AR'}
direct=[]
for i in range(5):
    rows=(base/f'direct-{i}.log').read_text().splitlines()
    with (base/f'single-{i}-A.tsv').open() as f:
        ref=list(csv.DictReader(f,delimiter='\t'))
    el=[]
    for row,r in zip(rows,ref,strict=True):
        cid,key,t,u,reply=row.split('\t')
        assert (cid,key,reply)==(r['client'],r['key'],r['body'])
        if int(r['index'])>=0:el.append(int(u)-int(t))
    direct.append(nearest(el,.5))
summary=dict(profiles=runs,paired_savings_percent=deltas,historical=historical,direct_laravel_p50=direct)
(target/'core-results.json').write_text(json.dumps(summary,indent=2),encoding="utf-8",newline="\n")
name={'A':'Traditional · A','R':'TPE · Resident · R','S':'Resident + SQL · S','C':'Native + SQL · C'}
def comparison(key):
    v=deltas['R'][key]
    return f"{v['median']:.1f}% lower · {v['wins']}/5 wins"
def bars():
    data=[collect("billing",m,5,"p99") for m in "AR"]
    limit=max(max(v) for v in data)
    graph=['<div class="bars">']
    for i in range(5):
        graph.append(f'<div class="pair"><b>Run {i+1}</b><div>')
        for mode,values in zip('AR',data):
            value=values[i]
            graph.append(f'<div class="line"><i class="{mode}" style="width:{87*value/limit:.2f}%"></i><span>{value:.2f}</span></div>')
        graph.append('</div></div>')
    return ''.join(graph)+'</div>'
a,r=(historical[x] for x in "AR")
page=['''<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Warehouse Billing · The original core</title>
<style>
*{box-sizing:border-box}body{margin:0;color:#153746;background:#f2f6f7;font:15px/1.53 "Segoe UI",system-ui,sans-serif;font-variant-numeric:tabular-nums}header{background:#123343;color:white;padding:16px 5%;font-size:19px;font-weight:700}header span{color:#7eefc6}main{max-width:1070px;margin:auto;padding:20px}h1{font-size:clamp(25px,4vw,36px);line-height:1.18;margin-bottom:8px;letter-spacing:-.7px}h2{font-size:21px;margin:0 0 12px}.lead{max-width:88ch}section{border:1px solid #d6e0e4;background:white;border-radius:12px;padding:22px;margin:18px 0}.badge{display:inline-block;padding:4px 12px;border-radius:6px;color:white;font-size:13px;font-weight:650}.A{background:#2364ab}.R{background:#703dc4}.bars{margin:24px 0}.pair{display:grid;grid-template-columns:60px 1fr;align-items:center;margin-bottom:12px;font-size:13px}.line{display:flex;align-items:center;gap:6px;height:20px}.line i{height:13px;display:inline-block;border-radius:2px}.scroll{overflow:auto;scrollbar-color:#67958f #edf4f5}table{width:100%;border-collapse:collapse;font-size:14px}td,th{white-space:nowrap;padding:9px;text-align:right;border-bottom:1px solid #e4ebee}td:first-child,th:first-child{text-align:left;font-weight:600}th{background:#f1f5f6}details{background:#e8f7f1;border-radius:8px;padding:12px;margin:14px 0 0}summary{cursor:pointer;color:#006953;font-weight:700}.tag{color:#00765f;font-weight:700;letter-spacing:1.5px;font-size:12px}small{color:#426372}p{max-width:94ch}@media(max-width:600px){main{padding:10px}section{padding:14px}}
</style><header><span>◇</span> Warehouse Billing &nbsp; / &nbsp; Original core</header><main>
<div class="tag">ENGINEERING STUDY · RYZEN 9 9950X · LINUX</div>
<h1>What changes when Laravel stays warm?</h1>
<p class="lead">Both profiles execute the original controllers, wallet and ledger classes, order rules, scheduler and PostgreSQL transactions. The optimized worker boots Laravel once per process. No business rules move to another store.</p>
<span class="badge A">Traditional</span> <span class="badge R">TPE · Optimized</span>''']
page.append('<section><h2>New debit during weekly billing · p99 in ms</h2><p>Lower is better. A fresh TCP connection for every request keeps connection policy equal. Each run starts with 10,000 wallets and 200,000 ready orders. The generator offers 100 new debits per second.</p>'+bars())
page.append('<b>Median paired p99 change · '+comparison('billing')+'</b><p>Each pair uses 100 × (A − R) / A. We take the median of those five relative changes. The longer purple bar is a real regression. Background disk and CPU activity varied.</p>')
page.append(table(['Metric','Traditional · five runs','TPE · five runs'],[[k,series(collect('billing','A',5,k)),series(collect('billing','R',5,k))] for k in ['n','p50','p99','p999','max','seconds']]))
page.append('<small>The interval starts at scheduled client arrival and ends at the complete body. The command window includes CLI startup. A few hundred samples per window give an uncertain p99.9, often equal to the maximum.</small></section>')
page.append('<section><h2>Single active request · 1,200 new debits per run</h2>')
page.append(table(['Path','p50 ms · fresh TCP','p50 ms · reuse','CPU µs / op · fresh'],[
    [name[m],series(collect('single',m,5)),spread(collect('reuse',m,5)) if m!='A' else 'Connection closes',spread(collect('single',m,5,'cpu_us'))] for m in 'ARSC']))
page.append('<p>TPE R p50 · '+comparison('single')+'. CPU per operation · '+comparison('cpu')+'. CPU includes PostgreSQL and warm-up. The controls S and C use the SQL function. Only R keeps all original Laravel payment classes in the request path.</p>')
page.append('<details><summary>Why measure the original charge without HTTP?</summary><p>The same Charge::execute method produced the same receipts in a dedicated CLI session. Its five standalone p50 values were '+series(direct)+' ms. This control ran later. Different storage waits can make it slower than an HTTP sample. The observations cannot be subtracted as exact component timings.</p></details></section>')
page.append('<section><h2>Original 10,000-payment workload</h2><p>Four sequential streams, equal shares of top-ups and charges, six million orders and 150,000 invoices. The weekly lock was held at both ends of the payment window. The saved replies and ledger were rechecked after PostgreSQL restarted.</p>')
page.append(table(['Measurement','Traditional','TPE · Optimized'],[
    ['Charge p50 / p99 · ms',*[f"{j['charge']['p50_ms']:.3f} / {j['charge']['p99_ms']:.3f}" for j in (a,r)]],
    ['Top-up p50 / p99 · ms',*[f"{j['topup']['p50_ms']:.3f} / {j['topup']['p99_ms']:.3f}" for j in (a,r)]],
    ['Payment window · s',*[show(x['elapsed']) for x in (a,r)]],
    ['Completed payments / s',*[f"{10000/x['elapsed']:,.0f}" for x in (a,r)]],
    ['Full billing command · s',*[show(x['weekly']) for x in (a,r)]]]))
page.append(f"<p>The payment window shrank by {pct(a['elapsed'],r['elapsed']):.1f}%. Billing itself took {100*(r['weekly']/a['weekly']-1):.1f}% longer in this pair. Both ran the same weekly command. This one pair cannot establish a billing improvement or identify the cause of the slowdown.</p></section>")
page.append('<section><h2>Throughput and queueing</h2><p>Highest passing four-second offers in the exploratory sweep, in requests per second. A controller that falls behind can make a fast individual request appear slow to a customer. We include that wait. Default connection behavior differs here.</p>')
rows=[]
for m in 'ARSC':
    points=[(int(k.split('-')[-1]),v) for k,v in runs.items() if k.startswith('plateau-'+m+'-')]
    rows.append([name[m]]+[max([r for r,v in points if v['stable'] and v['timing']['p99']<=t] or ['—']) for t in (1,5,10,25)])
page.append(table(['Profile','≤ 1 ms','≤ 5 ms','≤ 10 ms','≤ 25 ms'],rows))
page.append('<h3>Longer checks at 1,000/s with fresh TCP</h3>')
page.append(table(['Profile','p99 ms · five 12-second trials','Stable ≤ 25 ms','Skipped or failed'],[
    [name[m],series(collect('hold',m,5,'p99')),str(sum(v and p<=25 for v,p in zip(collect('hold',m,5,'stable'),collect('hold',m,5,'p99'))))+'/5',sum(collect('hold',m,5,'errors'))] for m in 'AR']))
page.append('<p>These are tested operating points. They do not establish an absolute capacity ceiling. A passing run requires no unexpected responses or drops, bounded dispatch delay and no material growth in outstanding work. Timings for failed runs include successful debits only.</p></section></main></html>')
(target/'core-report.html').write_text(''.join(page),encoding="utf-8",newline='\n')
print("Raw logs checked",len(runs),"matched savings",deltas['R'])
