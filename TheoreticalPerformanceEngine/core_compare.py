"""Matched tests on original domain services. Fresh TCP for A/R/S/C, plus reuse separately."""
from metrics import *
from study import trial
import statistics

def observe(name,m,**options):
    r=trial(m,name,clients=10000,**options)
    path=OUT/(name+'.tsv')
    # No hidden retry or idle-pool change. The PHP development server always closes.
    if options.get('close'):
        assert r["new_connections"]==r["sent"],(name,r["new_connections"],r["sent"])
    done=[row for row in records(path) if row['index']>=0]
    assert len(done)==r["offered"]
    if r["errors"]==0:
        assert r["receipts"]==len(done)+options["w"]*8
    # Record the client-side backlog without relying solely on server timing.
    if options.get('r'):
        events=sorted((t,d) for row in done for t,d in [(row['due'],1),(row['end'],-1)])
        count=high=pos=0
        buckets=[]
        tick=events[0][0]
        while tick<=events[-1][0]:
            while pos<len(events) and events[pos][0]<=tick:
                count+=events[pos][1];pos+=1
                high=max(count,high)
            buckets.append(count)
            tick+=10_000_000
        quarter=max(1,len(buckets)//4)
        head,tail=statistics.median(buckets[:quarter]),statistics.median(buckets[-quarter:])
        r['outstanding']={'sample_ms':10,'first_median':head,'last_median':tail,'max':high,
            'stable':r['stable'] and tail<=head+max(2,options['w']//4)}
        path.with_suffix('.json').write_text(json.dumps(r,indent=2))
    return r

def matched():
    os.environ['INDEX_BILL']='1'
    for i in range(5):
        for m in ['ARSC','CSRA','RSCA','ACSR','SCAR'][i]:
            for kind in (["single","billing"] if i%2==0 else ["billing","single"]):
                opts=dict(n=1200,w=1) if kind=='single' else dict(w=16,r=100,weekly=100,orders=20)
                s=observe(f"{kind}-{i}-{m}",m,close=1,**opts)
                assert not s["errors"],s
        for m in ["R","S","C"] if i%2==0 else ["C","S","R"]:
            s=observe(f"reuse-{i}-{m}",m,w=1,n=1200)
            assert not s["errors"] and s["new_connections"]==0,s
def direct():
    # Hold the wallet, key and body sequence fixed. The original domain action
    # runs in one process with the unmodified transaction class and PostgreSQL.
    for i in range(5):
        baseline=list(records(OUT/f"single-{i}-A.tsv"))
        reset("A",10000)
        path=HERE/"php/direct.php"
        args=["exec","-T","-e","TPE_PRIVATE_STUDY=1","app","php","-d","opcache.enable_cli=1",
              "/srv/warehouse/TheoreticalPerformanceEngine/php/direct.php"]
        rows=stack(*args,data="".join(f"{r['client']}\t{r['key']}\n" for r in baseline))
        target=OUT/f"direct-{i}.log"
        target.write_text(rows+"\n")
        elapsed=[]
        for line,old in zip(rows.splitlines(),baseline,strict=True):
            c,k,begin,end,reply=line.split("\t")
            assert (int(c),k,reply)==(old["client"],old["key"],old["body"])
            if old["index"]>=0:elapsed.append(int(end)-int(begin))
        assert int(sql('select count(*) from request_receipts;'))==len(baseline)
        assert "reconcile" in stack("exec","-T","app","php","artisan","billing:reconcile")
        target.with_suffix(".json").write_text(json.dumps(stats(elapsed)))
        print("direct",i,stats(elapsed),flush=True)

def sustained():
    for i in range(5):
        for m in "AR" if i%2==0 else "RA":
            observe(f"hold-{i}-{m}",m,w=32,r=1000,n=12000,close=1)

def pressure():
    for m in "ARSC":
        prev=0
        for r in [100,500,1000,2000,4000,8000,16000]:
            s=observe(f"plateau-{m}-{r}",m,w=32,r=r,n=r*4)
            if r>=2000 and (not s['outstanding']['stable'] or s['scheduled']['p99']>25):
                mid=(r+prev)//2
                observe(f"plateau-{m}-{mid}",m,w=32,r=mid,n=mid*4)
                break
            prev=r
if __name__=="__main__":
    envinfo()
    pin(distribution()[0])
    try:
        for x in sys.argv[1:] or ["matched","pressure"]:
            {"matched":matched,"pressure":pressure,"direct":direct,"sustained":sustained}[x]()
    finally:pin(sorted(os.sched_getaffinity(0)))
