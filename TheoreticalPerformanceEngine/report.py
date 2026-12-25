"""Rebuild a self-contained HTML report and JSON from archived timings. Standard library only."""
import sys,json,collections,csv,math,statistics,html,os
from pathlib import Path
src,dst=map(Path,sys.argv[1:3])
dst.mkdir(parents=True,exist_ok=True)
def load(p):
    with open(p) as f:return json.load(f)
def table(headers,rows):
    return '<div class="scroll"><table><thead><tr>'+''.join('<th>'+html.escape(str(i))+'</th>' for i in headers)+'</tr></thead><tbody>'+''.join('<tr>'+''.join('<td>'+html.escape(str(x))+'</td>' for x in row)+'</tr>' for row in rows)+'</tbody></table></div>'
def fmt(v):
    if isinstance(v,str):return v
    if isinstance(v,int):return f'{v:,}'
    if v is None:return "—"
    return f'{v:.3f}' if abs(v)>=0.01 else f'{v:.5f}'
def nearest(v,p):
    return sorted(v)[math.ceil(len(v)*p)-1]
def show(v):
    if not v:return '—'
    return f"{fmt(min(v))} – {fmt(max(v))}"
def values(v):return ' · '.join(map(fmt,v))
def chart(xy,xtitle,ytitle):
    dots=[d for group in xy.values() for d in group]
    if not dots:return '<p>No observations yet.</p>'
    width=940;height=320
    a,b=min(d[0] for d in dots),max(d[0] for d in dots)
    u=10**math.floor(math.log10(min([d[1] for d in dots]+[1])))
    v=10**math.ceil(math.log10(max([d[1] for d in dots]+[10])))
    def x(t):return 74+820*(math.log(t/a)/max(1e-8,math.log(b/a)))
    def y(t):return 262-222*math.log(t/u)/math.log(v/u)
    palette={'A':'#1c597f','B':'#6f46b4','C':'#008065','D':'#687782','E':'#b95415','X':'#bd335b'}
    out=['<svg viewBox="0 0 940 320" role="img" aria-label="'+xtitle+' versus '+ytitle+'">']
    for tick in range(int(math.log10(u)),int(math.log10(v))+1):
        m=10**tick
        out.append(f'<path d="M74 {y(m)}H895" stroke="#d7e3e7"/><text x="64" y="{y(m)+4}" text-anchor="end">{m:g}</text>')
    ticks=[t*10**k for k in range(-2,6) for t in (1,2,5)]
    for m in ticks:
        if a<=m<=b:out.append(f'<text x="{x(m)}" y="282" text-anchor="middle">{m:g}</text>')
    out.append(f'<text x="21" y="23">{ytitle}</text><text x="470" y="308" text-anchor="middle">{xtitle} · log scale</text>')
    for i,(name,obs) in enumerate(sorted(xy.items())):
        color=palette.get(name,'#00765f')
        pts=' '.join(f"{x(xx)},{y(yy)}" for xx,yy,ok,label in sorted(obs))
        out.append(f'<polyline points="{pts}" fill="none" stroke="{color}" stroke-width="1.7" opacity=".7"/>')
        out.append(f'<text x="{540+i*54}" y="22" style="fill:{color};font-weight:bold">{name}</text>')
        for xx,yy,ok,label in obs:
            out.append(f'<circle cx="{x(xx)}" cy="{y(yy)}" r="4.3" stroke-width="2" stroke="{color}" fill="{color if ok else "white"}"><title>{html.escape(label)}</title></circle>')
    return '<div class="scroll">'+''.join(out)+'</svg></div>'
def why(title,body):
    return f'<details><summary>Why · {title}</summary><p>{body}</p></details>'
measurements={}
for file in sorted(src.rglob("*.json"),key=lambda f:f.relative_to(src).as_posix()):
    if file.stat().st_size>2_000_000:continue
    data=load(file)
    if isinstance(data,dict) and ("scheduled" in data or "router_to_headers" in data or file.name=="summary.json"):
        measurements[file.relative_to(src).as_posix()[:-5]]=data
def select(prefix):
    return [v for k,v in measurements.items() if k.startswith(prefix)]
def decision(kind,m):
    return [r for r in select("decision/"+kind+"-") if r["spec"]["mode"]==m]
def during(r):
    return r.get("billing",{}).get("during",r["scheduled"])
def histogram(rows):
    groups=collections.Counter()
    for x in rows:groups[next((b for b in [.25,.5,.75,1,1.5,2,3,5,10,25,50,100,250,500,1000,2500] if x<=b),"larger")]+=1
    return dict(groups)
hist={}
for k,v in measurements.items():
    if not k.startswith(("decision/","peak/","curve/","final/","extended/")):continue
    path=src/(k+".tsv")
    if not path.exists():continue
    b=v.get("billing",{})
    rows=[]
    with path.open() as f:
        for r in csv.DictReader(f,delimiter="\t"):
            if int(r["index"])<0 or int(r["status"])!=200 or r["kind"]!="charge":continue
            due=int(r["due"])
            if b and not b["begin"]<=due<b["end"]:continue
            rows.append((int(r["end"])-due)/1e6)
    if not rows:continue
    assert len(rows)==during(v)["n"]
    assert abs(nearest(rows,.99)-during(v)["p99"])<1e-5
    hist[k]=histogram(rows)
summary={"measurements":measurements,"histograms_ms_inclusive_upper":hist}
(dst/"summary.json").write_text(json.dumps(summary,ensure_ascii=False,indent=1),encoding="utf-8",newline="\n")
page=['''<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Warehouse Billing • Performance lab</title><style>
*{box-sizing:border-box}body{margin:0;color:#163343;background:#f1f5f6;font:15px/1.53 "Segoe UI",system-ui,sans-serif;font-variant-numeric:tabular-nums}
header{background:#113442;color:#fff;padding:16px 5%;font-weight:700;font-size:19px}header b{color:#7aebc4}main{max-width:1180px;margin:auto;padding:20px}
nav{display:flex;flex-wrap:wrap;gap:12px}a{color:#006d59;font-weight:650}h1{font-size:clamp(25px,4vw,36px);line-height:1.16;letter-spacing:-.7px}h2{font-size:21px;margin:2px 0 12px}
section{padding:22px;background:#fff;border:1px solid #d6e0e4;border-radius:12px;margin:18px 0}p{max-width:96ch}small{color:#456777}
details{margin-top:14px;border-radius:8px;background:#e8f7f1;padding:12px 16px}summary{cursor:pointer;font-weight:650;color:#006e59}table{width:100%;border-collapse:collapse;font-size:14px}.scroll{overflow:auto;scrollbar-color:#67958f #edf4f5}td,th{padding:9px 10px;text-align:right;border-bottom:1px solid #dae4e6;white-space:nowrap}th{background:#f0f5f6}td:first-child,th:first-child{text-align:left;font-weight:650}svg{width:100%;min-width:660px}svg text{font:13px system-ui;fill:#375565}.cap{color:#00765f;font-weight:700;font-size:12px;letter-spacing:1.6px}code{font:14px Consolas,monospace}
@media(max-width:600px){main{padding:12px}section{padding:13px}}@media print{section{break-inside:avoid}.scroll{overflow:visible}table{font-size:10px}td,th{padding:3px}}
</style><header><b>◇</b> Warehouse Billing &nbsp; / &nbsp; Performance lab</header><main>
<div class="cap">TPE &nbsp; · &nbsp; LOCAL EXPERIMENT &nbsp; · &nbsp; v1.5 BASELINE</div>
<h1>What does a confirmed payment cost?</h1>
<p>Choose by the deployment constraint. Keep PostgreSQL for existing integrations. Try the isolated Laravel adapter first. Compare the native worker pool for services that can own a separate HTTP process. SQLite has a smaller footprint and one writer shared with billing.</p>
<nav><a href="#layers">Payment path</a><a href="#week">Weekly load</a><a href="#rates">Rate sweep</a><a href="#limits">Limits</a></nav>
<section id="layers"><h2>One charge, one durable answer</h2>
<p>Validate cents and key → lock the wallet → check the receipt in a fresh snapshot → post the debit and ledger entry → save the exact response → complete commit → return the body. Concurrent clients may share a disk flush. Each response waits for its own commit.</p>''']
names={'A':'A · Laravel','B':'B · Laravel + SQL','C':'C · C++ + PostgreSQL','X':'X · epoll + PostgreSQL','D':'D · direct libpq','E':'E · C++ + SQLite'}
order='ABCXE'
samples=[('fixed','Fixed HTTP'),('validate','HTTP + validation'),('select','SELECT 1 · TCP'),('unix-select','SELECT 1 · socket'),
 ('write','Durable row · TCP'),('unix-write','Durable row · socket'),('first-D','Full direct · TCP'),('unix-post','Full direct · socket'),
 ('first-C','Native HTTP · PostgreSQL'),('first-directE','Full direct · SQLite'),('first-E','Native HTTP · SQLite'),('first-B','Laravel + SQL'),('first-A','Laravel')]
rows=[]
for k,label in samples:
    s=measurements.get("main/"+k)
    if s:
        rows.append([label,s["scheduled"]["n"],fmt(s['cold'].get('p50')),fmt(s["scheduled"]["p50"]),fmt(s["scheduled"]["p99"]),
            fmt(s.get("server",{}).get("p50")),fmt(s["ttfb"]["p50"]) if k in ["first-A","first-B","first-C","first-E","fixed","validate"] else '—'])
page+=[table(["Initial controls · ms","n","First","p50","p99","Server p50","TTFB p50"],rows),
       '<p>One stream. Cold includes client initialization. Native HTTP server time ends when the reply is queued. Direct calls have no HTTP. The PHP development server closes connections. The first 500-request samples are controls, not service-level objectives.</p>',
       why("Do timestamps add up?", "For one traced native response the ordered timestamps cover decode, work queue, storage and return queue. The client also sees network scheduling and body delivery. PostgreSQL execution and WAL waits are inside storage time. Never add separate percentiles or read a p99 difference as a component cost."),'</section>']
page.append('<section id="week"><h2>Scheduled charges during the weekly command</h2><p>Each row covers independent runs. The client offered 100 new debits per second. The interval starts at scheduled arrival and ends when the last response byte arrives. Each new database held 10,000 wallets and 200,000 ready orders.</p>')
rows=[]
for m in order:
    r=decision("bill",m)
    if not r:continue
    vals=[during(v) for v in r]
    rows.append([names[m],values([v["n"] for v in vals]),show([v["p50"] for v in vals]),values([v["p99"] for v in vals]),
                 show([v["p999"] for v in vals]),fmt(max(v["max"] for v in vals)),show([v['billing']['seconds'] for v in r])])
page.append(table(["Mode","n by run","p50 ms","p99 ms by run","p99.9 ms*","Max ms","Billing s"],rows))
page.append('<small>* Sparse tail. Below 1,000 observations p99.9 equals the maximum. All per-run values and histograms accompany this page.</small>')
rows=[]
for m in order:
    r=decision("idle",m)
    if not r:continue
    rows.append([names[m],values([v['scheduled']['p50'] for v in r]),show([v['scheduled']['p99'] for v in r]),
                 show([v['resources']['total_cpu_us_per_request'] for v in r]),show([v['ops'] for v in r])])
page.append('<h3>One active request without billing</h3>'+table(["Mode","p50 ms by run","p99 ms","CPU µs / request","New debits / s"],rows))
page.append(why("Keep both backends?", "PostgreSQL preserves shared receipts, SQL integrations, independent wallet locks and the existing Artisan scheduler. SQLite uses FULL synchronization with a single writer. Grouping queued requests can share a commit, but invoice work can stall unrelated wallets. A move requires rebuilding imports, operations, backup and recovery."))
if select("final/one-"):
    later=[]
    for m in "CE":
        series=select("final/one-"+m+"-")
        later.append([names[m],values([s['scheduled']['p50'] for s in series]),values([s['scheduled']['p99'] for s in series])])
    page.append("<h3>Separate repeat after the soak</h3>"+table(["One active request","p50 ms by run","p99 ms by run"],later))
page.append('</section><section id="rates"><h2>Open arrival rate and latency</h2><p>Each point is a three-second schedule. Filled circles passed the error and queue checks. Hollow circles include a backlog or failures. Hover for details. D is a database control. It has no HTTP.</p>')
xy=collections.defaultdict(list);limits=[]
for m in 'ABCXDE':
    rr=[v for v in select('curve/open-') if v["spec"]["mode"]==m]
    if not rr:continue
    for v in rr:
        r=v["spec"]["rate"];t=v['scheduled']['p99']
        xy[m].append((r,t,v['stable'],f"{m} · {r}/s · {t:.3f} ms · {v['errors']} errors or skips"))
    limits.append([names[m]]+[max([v["spec"]["rate"] for v in rr if v["stable"] and v["scheduled"]["p99"]<=b] or ["—"]) for b in [1,5,10,25]])
page.append(chart(xy,'Offered requests per second','p99 ms · log scale'))
page.append(table(['Highest passing point / s','≤ 1 ms','≤ 5 ms','≤ 10 ms','≤ 25 ms'],limits))
page.append('<p>These are observed points, not sustained capacity. An isolated pass may lie above a failed rate. At saturation the generator records lag and drops scheduled work over two seconds late. A missing point means there was no passing sample. See the separate wider-window trials below.</p>')
peaks=[]
for m in 'CE':
    for r in [2000,4000]:
        points=select(f"peak/confirm-{m}-{r}-")
        if points:peaks.append([names[m],fmt(r),str(sum(p["stable"] and p["scheduled"]["p99"]<=25 for p in points))+'/'+str(len(points)),
                       values([p["scheduled"]["p99"] for p in points]),sum(p['skips'] for p in points)])
page.append(table(["64 streams","Offered / s","Pass ≤ 25 ms","p99 ms by run","Skipped"],peaks))
if select("extended/near-"):
    near=[]
    for m in "CE":
        ss=select(f"extended/near-{m}-")
        near.append([names[m],values([v["scheduled"]["p50"] for v in ss]),
                     values([v["scheduled"]["p99"] for v in ss]),str(sum(v['stable'] and v['scheduled']['p99']<1 for v in ss))+'/'+str(len(ss))])
    page.append('<h3>Repeat at 500/s after a single sub-millisecond p99</h3>'+table(["16 streams","p50 ms","p99 ms","Pass < 1 ms"],near))
if select("extended/large-"):
    large=[]
    for v in select("extended/large-"):
        t=during(v)
        large.append([names[v["spec"]["mode"]],t["n"],fmt(t["p50"]),fmt(t["p99"]),fmt(t["max"]),
           fmt(v['billing']['seconds']),fmt(v['billing']['orders_per_s']),v['errors']])
    page.append('<h3>Large fixture · continuous 100/s</h3><p>One late run per engine on 150,000 clients and six million orders. All 150,000 invoices had to be paid. The original historical test used a different, four-stream payment schedule.</p>'+table(["Mode","n","p50 ms","p99 ms","Max ms","Billing s","Orders / s","Errors"],large))
page.append('</section><section><h2>Billing speed and payment tail</h2><p>The transaction-size sweep used 500 charges per second. Larger groups amortize commit costs. A blocked wallet can make the tail much worse. The two paths use different storage and command implementations.</p>')
points=collections.defaultdict(list)
rows=[]
for k,v in measurements.items():
    if k.startswith("tuning/weekly-") or k.startswith("variants/busy-") or k.startswith("layers/planner-"):
        m=v['spec']['mode'];speed=v['billing']['orders_per_s'];p=during(v)['p99']
        label=k.split('/')[-1]
        rows.append([label,fmt(speed),fmt(v['billing']['seconds']),fmt(p),v['errors']])
        if k.startswith("tuning/weekly-"):points[m].append((speed,p,v['stable'],f"{label} · {speed:.0f} orders/s · p99 {p:.2f} ms"))
page.append(chart(points,"Orders billed per second","Payment p99 ms · log scale"))
page.append('<details><summary>Measurements · transaction sizes, writer hand-off and planner</summary>'+table(["Trial","Orders / s","Billing s","p99 ms","Errors or skips"],rows)+'</details>')
page.append(why('Try a different query plan?', 'An empty invoice table can make a scan appear inexpensive. As it grows, the foreign-key lookup repeats for every linked order. The CLI-only index preference keeps constraints active. Planner 0 uses the default. Planner 1 discourages sequential scans in that command only. Recheck on mature data before changing defaults.'))
page.append('</section><section id="limits"><h2>Conditions and limits</h2>')
soak=measurements.get("soak/summary")
if soak:
    rows=[]
    for label in ('before','burst','drain','recovered'):
        xx=[r for k,r in soak['windows'].items() if k.endswith('-'+label)]
        rows.append([label,len(xx),sum(x['n'] for x in xx),show([x['p99'] for x in xx])])
    page.append(table(["Each minute","Windows","HTTP 200","p99 ms across windows"],rows))
    page.append('<p>80/s for 30 seconds, 24,000/s for one second, then 80/s for 29 seconds. The first 10 seconds after the burst are the drain window. The other 19 seconds show recovery. The generator dropped '+fmt(soak["counters"].get("error--1-0",0))+' expired sends. The burst rate exceeded sustainable service capacity.</p>')
    page.append(f'<p>Overload trial · {soak["counters"]["offered"]:,} scheduled. The external journal matched {soak["counters"]["http_200_including_warmup"]:,} acknowledged payments including warm-up after a process kill. See the raw windows for missed deadlines.</p>')
page.append('''<p>Linux on Ryzen 9 9950X, persistent local storage, strict commit. Background activity varied. The browser demo and production data were never used. The variants share a CPU set for the matched tests, but execution paths, process boundaries and network hops differ. CPU and storage counters have different scopes. Read the protocol and raw data before drawing conclusions.</p>
<p>The results apply to the tested host and observation windows. Process recovery cannot establish survival of a power failure. This experiment provides no production SLA.</p>
</section></main></html>''')
(dst/'report.html').write_text('\n'.join(page),encoding="utf-8",newline="\n")
print("Measurements",len(measurements),"histograms verified",len(hist))
