"""Continuous 30-minute overload/recovery test. Use a separate SQLite file."""
import os
os.environ["DATASET"]="embedded-soak"
os.environ["TRIAL"]="soak"
from weekly import *
def verify(minutes):
    with contextlib.closing(db()) as c:
        begin=time.monotonic_ns()
        assert c.execute("select 1 from clients limit 1").fetchone()
        recovered=time.monotonic_ns()-begin
        c.execute('create temp table seen(id integer,k text,b text, primary key(id,k)) without rowid')
        c.execute('begin')
        counters=collections.Counter()
        windows=collections.defaultdict(list)
        for r in records(OUT/"continuous.tsv"):
            j=r["index"]
            if j>=0:counters["offered"]+=1
            if r["error"] or r["status"]!=200:
                counters[f"error-{r['error']}-{r['status']}"]+=1
                continue
            c.execute("insert into seen values(?,?,?)",(r["client"],r["key"],r["body"]))
            counters["http_200_including_warmup"]+=1
            if j>=0:
                k=j%28720
                phase="before" if k<2400 else "burst" if k<26400 else "drain" if k<27200 else "recovered"
                windows[j//28720,phase].append(r["end"]-r["due"])
        assert counters["offered"]==minutes*28720
        assert not c.execute("""select * from seen s left join request_receipts r on s.id=r.client_id and s.k=r.key
            where s.b is not r.response_body or r.status<>200 limit 1""").fetchone()
        count=c.execute("select count(*) from request_receipts").fetchone()[0]
        assert count==c.execute("select count(*) from wallet_entries where kind='charge'").fetchone()[0]
        assert count==counters["http_200_including_warmup"]
        c.commit()
        start=time.monotonic_ns()
        result=c.execute("pragma wal_checkpoint(truncate)").fetchone()
        assert result[0]==0
        out=dict(counters=counters,read_after_kill_ns=recovered,final_checkpoint_ns=time.monotonic_ns()-start,
            file_bytes=FILE.stat().st_size,windows={f"{i}-{k}":stats(v) for (i,k),v in windows.items()})
    reconcile('E')
    (OUT/"summary.json").write_text(json.dumps(out,indent=2))
    print("verified",dict(counters),flush=True)
if __name__=="__main__":
    minutes=30
    if "verify" not in sys.argv:
        reset('E',10000)
        with serve('E',GROUP=16,QUEUE=128) as (url,p):
            start=time.monotonic()
            job=probe(url,28720*minutes,64,80,10000,"soak",OUT/"continuous.tsv",SCENARIO="soak")
            while job.poll() is None:
                wal=Path(str(FILE)+"-wal")
                rss=[s for s in Path(f"/proc/{p.pid}/status").read_text().splitlines() if s.startswith("VmRSS:")]
                print(round(time.monotonic()-start,1),wal.stat().st_size if wal.exists() else 0,rss,os.getloadavg(),flush=True)
                try:job.wait(timeout=10)
                except sp.TimeoutExpired:pass
            assert job.returncode==0
            p.kill();p.wait()
            print("duration",time.monotonic()-start,flush=True)
    verify(minutes)
