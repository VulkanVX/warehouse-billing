"""Independent fixed-rate and closed-loop trials with no shared state between points."""
from weekly import *
from metrics import *
from concurrent.futures import ThreadPoolExecutor
def check(mode,fixture,path,summary):
    # Every acknowledged transfer including warm-up is checked against its stored bytes.
    receipts={}
    for r in records(path):
        if r['kind']=='get' or r['error'] or r['status'] not in (200,409):continue
        k=(r['client'],r['key'])
        assert receipts.setdefault(k,r['body'])==r['body']
    if mode=='E':
        with contextlib.closing(db()) as c:
            got={(i,k):b for i,k,b in c.execute("select client_id,key,response_body from request_receipts")}
            summary["checkpoint"]=list(c.execute("pragma wal_checkpoint(truncate)").fetchone())
            summary['storage_bytes']=FILE.stat().st_size
    else:
        stored=sql("select client_id,key,response_body from request_receipts;")
        got={(int(i),k):b for i,k,b in (s.split('|',2) for s in stored.splitlines())}
    assert got==receipts,(mode,path,len(got),len(receipts))
    summary["receipts"]=len(receipts)
    reconcile(mode)
def stability(s):
    if s['errors'] or not s.get('scheduled'):return False
    q=s['lag_by_quarter']
    return q[-1]<max(0.5,q[0]+0.25) and s['lag']['p99']<2 and s['completed']==s['offered']
def curve_queue(path):
    events=[]
    for r in records(path):
        if r['index']<0:continue
        events.extend([(r["due"],1),(r["send"] or r["end"],-1)])
    queued=high=0
    for _,k in sorted(events,key=lambda e:(e[0],-e[1])):
        queued+=k;high=max(high,queued)
    return high
def trial(mode,name,n=2000,w=12,r=0,clients=1000,orders=0,workers=4,group=16,delay=0,
          scenario="uniform",weekly=0,cpus=None,close=0,unix=False,trace=1,cache=16384,validate=True):
    path=OUT/(name+".tsv")
    target=path.with_suffix(".json")
    if target.exists():return json.loads(target.read_text())
    actual="E" if mode=="directE" else mode
    reset(actual,clients,orders,2000 if (clients,orders)==(150000,40) else 100000000)
    service,client=profile(cpus)
    opts=dict(WORKERS=workers,GROUP=group,DELAY_US=delay,TRACE=trace,CACHE_KIB=cache,TPE_PG=pg_env(unix))
    if mode in ('D','directE'):client=service
    stop=OUT/(name+".stop")
    stop.unlink(missing_ok=True)
    spec=dict(mode=mode,name=name,n=n,w=w,rate=r,clients=clients,orders=orders,workers=workers,
              index_bill=os.getenv("INDEX_BILL","0"),short_busy=os.getenv("SHORT_BUSY","0"),yield_us=os.getenv("YIELD_US",""),
              group=group,delay=delay,scenario=scenario,weekly=weekly,service=service,generator=client,close=close,unix=unix,trace=trace,cache=cache)
    billing={}
    with serve(mode,**opts) as (url,p):
        if p:
            for task in Path(f"/proc/{p.pid}/task").iterdir():os.sched_setaffinity(int(task.name),service)
        meter=Meter(mode,p)
        if weekly and actual!='E':command=pg_command(True,weekly)
        meter.begin()
        controller_start=time.process_time_ns()
        old=os.sched_getaffinity(0)
        os.sched_setaffinity(0,client)
        job=probe(url,n if not weekly else 5000000,w,r,clients,"trial",path,SCENARIO=scenario,CLOSE=close,
                  STOP_FILE=str(stop) if weekly else "",TPE_PG=pg_env(unix))
        os.sched_setaffinity(0,old)
        if weekly:
            try:
                time.sleep(.65)
                assert job.poll() is None
                os.sched_setaffinity(0,service)
                begin=time.monotonic_ns()
                if actual=="E":res=embedded_week(True,weekly)
                else:res=json.loads(cmd(command))
                end=time.monotonic_ns()
                assert res["issued"]==clients and res["paid"]==clients and res["failed"]==0,res
                billing=dict(begin=begin,end=end,seconds=(end-begin)/1e9,summary=res,orders_per_s=clients*orders*1e9/(end-begin),invoices_per_s=clients*1e9/(end-begin))
            finally:
                os.sched_setaffinity(0,old)
                time.sleep(.25);stop.touch()
        assert job.wait(timeout=max(90,n//max(1,r)+30))==0
        count=sum(1 for _ in open(path))-1
        controller=(time.process_time_ns()-controller_start)/1000
        resources=meter.end(count)
        resources["controller_cpu_us"]=controller
    s=summarize(path)
    s.update(spec=spec,resources=resources,billing=billing,max_dispatch_backlog=curve_queue(path))
    if weekly:
        eligible=[row for row in records(path) if row['index']>=0 and begin<=row['due']<end and row['kind']=="charge" and row['status']==200]
        assert eligible
        billing["during"]=stats([row["end"]-row["due"] for row in eligible])
        billing["fully_inside"]=sum(row['end']<=end for row in eligible)
        billing["by_quarter"]=[stats([v["end"]-v["due"] for v in eligible if (v["due"]-begin)*4//(end-begin)==i]) for i in range(4)]
    if validate:check(actual,clients,path,s)
    s["stable"]=stability(s)
    target.write_text(json.dumps(s,indent=2))
    t=billing.get('during',s.get('scheduled',{}))
    print(name,t.get("n"),t.get("p50"),t.get("p99"),"errors",s["errors"],"stable",s["stable"],
          "bill",round(billing.get('seconds',0),2),flush=True)
    return s
def sweep(m,seconds=3):
    hi=0;lo=0;points={}
    def point(r):
        s=trial(m,f"open-{m}-{r}",n=seconds*r,r=r,w=24 if m!='D' else 8,clients=4096)
        points[r]=s
        return s["stable"] and s["scheduled"]["p99"]<25
    for r in [100,500,1000,2000,4000,8000,16000,32000,64000]:
        if point(r):lo=r
        elif r>=2000 or (r>=500 and not lo):
            hi=r;break
    if not lo:point(40)
    for _ in range(2):
        if not hi:break
        mid=((lo+hi)//20)*10
        if mid in points:break
        if point(mid):lo=mid
        else:hi=mid
    for b in (1,5,10,25):
        passes=[x for x,s in points.items() if s['stable'] and s['scheduled']['p99']<=b]
        if b==1 and not passes and 40 not in points:point(40)
        left=max(passes or [0]);right=min([x for x in points if x>left] or [0])
        if right>left+100 and left:
            mid=((left+right)//20)*10
            if mid not in points:point(mid)
def decisive(full):
    count=5 if full else 1
    for i in range(count):
        line="ABCXE" if full else "ABCE"
        modes=line if i%2==0 else line[::-1]
        for m in modes:
            trial(m,f"idle-{i}-{m}",w=1,n=2400 if full else 300)
            trial(m,f"bill-{i}-{m}",w=16,r=100,clients=10000 if full else 2000,orders=20 if full else 10,weekly=100)
def tune():
    for m in "CE":
        for workers in ([1,2,4,8,16] if m=="C" else [1]):
            for streams in ([1,4,16,32] if workers in [1,4] else [16]):
                trial(m,f"scale-{m}-{workers}-{streams}",n=4000,w=streams,workers=workers)
        for kind in ("hot","mix","skew"):
            trial(m,"mix-"+m+"-"+kind,n=4000,w=16,scenario=kind)
        for size in (10,25,50,100,250,500):
            trial(m,f"weekly-{m}-{size}",clients=10000,orders=20,w=16,r=500,weekly=size)
        for opt in ("thread","ccd","physical","smt"):
            p,c=profile(opt)
            pin(p)
            trial(m,"topo-"+m+"-"+opt,n=6000,w=16,cpus=opt,workers=8)
        pin(distribution()[0])
        for option in ("close","trace","unix"):
            if option=="unix" and m=='E':continue
            trial(m,"control-"+m+"-"+option,n=2400,w=1,**{option:0 if option=="trace" else 1})
    for r in [100,1000,4000,12000]:
        for g,delay in [(1,0),(16,0),(16,100),(64,0)]:
            if g==1 and r>4000:continue
            trial('E',f"group-{r}-{g}-{delay}",n=2*r,r=r,w=32,group=g,delay=delay)
if __name__=="__main__":
    envinfo()
    pin(distribution()[0])
    try:
        for action in sys.argv[1:]:
            if action=='decisive':decisive(True)
            elif action=='quick':decisive(False)
            elif action=='tune':tune()
            else:sweep(action)
    finally:pin(sorted(os.sched_getaffinity(0)))
