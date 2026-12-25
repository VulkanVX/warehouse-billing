"""Control only the disposable TPE project. Run from this directory on Linux."""
from pathlib import Path
import contextlib,subprocess as sp,os,sqlite3,json,time,sys,csv,math,statistics,collections,secrets
HERE=Path(__file__).resolve().parent
HOME=Path(os.environ.get("TPE_HOME",HERE.parent.parent/".tpe-local")).resolve()
BIN=HOME/os.getenv("BUILD","Release")
OUT=HOME/"results"/os.getenv("TRIAL","main")
OUT.mkdir(parents=True,exist_ok=True)
FILE=HOME/(os.getenv("DATASET","embedded")+".sqlite")
def cmd(args,data=None):
    return sp.check_output(args,cwd=HERE,text=True,input=data).strip()
def stack(*args,data=None):
    return cmd(["bash","stack",*args],data)
def sql(s):
    return stack("sql",data=s)
def pg_env(unix=False):
    host="127.0.0.1" if not unix else str(HOME/"socket")
    port=5432 if unix else (HOME/"db.port").read_text().strip()
    return f"application_name=tpe_c host={host} port={port} dbname=warehouse user=warehouse password=local-demo-password connect_timeout=3 sslmode=disable options='-c lock_timeout=4000 -c statement_timeout=60000 -c synchronous_commit=on'"
def settings(**kw):
    if kw.get("MODE")=="E":
        key=HOME/"embedded.key"
        if not key.exists():
            with os.fdopen(os.open(key,os.O_WRONLY|os.O_CREAT|os.O_EXCL,0o600),"w") as f:
                f.write(secrets.token_hex(32))
        dsn=""
    else:
        key=HOME/"app.key"
        dsn=pg_env(os.getenv("UNIX")=="1")
    return dict(os.environ)|dict(TPE_PG=dsn,TPE_KEY=key.read_text().strip(),TPE_FILE=str(FILE))|{k:str(v) for k,v in kw.items()}
def db():
    s=sqlite3.connect(FILE,timeout=4,isolation_level=None)
    s.execute("pragma foreign_keys=on")
    s.execute("pragma synchronous=full")
    assert s.execute("pragma journal_mode").fetchone()[0]=="wal"
    return s
def reset(mode,n=1000,orders=0,balance=100000000,fixture=False):
    assert 0<n<=1000000 and 0<=orders<=10000000 and 0<=balance<=2**63-1
    if mode!="E":
        assert (HOME/"project").read_text().startswith("tpe-")
        sql("TRUNCATE clients,orders,wallet_entries,invoices,request_receipts,billing_runs,seed_markers RESTART IDENTITY CASCADE;")
        if fixture:
            stack("exec","-T","app","php","artisan","db:seed","--force");return
        if (n,orders,balance)==(150000,40,2000):
            stack("sql","-v",f"clients={n}","-v",f"orders={orders}",
                  data="INSERT INTO seed_markers(name) VALUES ('demo-v1');\n"+(HERE.parent/"scripts/weekly-seed.sql").read_text())
            return
        sql(f"""INSERT INTO seed_markers(name) VALUES ('demo-v1');
        INSERT INTO clients(name,balance_cents) SELECT 'C'||i,{balance} FROM generate_series(1,{n})i;
        INSERT INTO wallet_entries(client_id,kind,delta_cents,balance_after_cents)
            SELECT id,'opening',balance_cents,balance_cents FROM clients WHERE balance_cents>0;
        INSERT INTO orders(client_id,status,amount_cents)
            SELECT 1+(i-1)/{max(1,orders)},'arrived',10 FROM generate_series(1,{n*orders}) i;
        ANALYZE clients; ANALYZE orders; ANALYZE invoices; CHECKPOINT;""")
        return
    assert FILE.parent==HOME and FILE.stem.startswith("embedded")
    for suffix in ["","-wal","-shm"]:
        Path(str(FILE)+suffix).unlink(missing_ok=True)
    with contextlib.closing(sqlite3.connect(FILE)) as c:
        c.executescript((HERE/"sql/embedded.sql").read_text())
        if fixture:
            rows=[("Austėja",10000),("Mantas",5000),("Ieva",0),("Jonas",1200)]
            items=[(1,2000,"arrived"),(1,1500,"arrived"),(1,5000,"problem"),(2,8000,"arrived"),
                   (3,1200,"ordered"),(3,1200,"problem"),(4,1200,"arrived")]
        else:
            rows=((f"C{i}",balance) for i in range(1,n+1))
            items=((i,10,"arrived") for i in range(1,n+1) for _ in range(orders))
        c.executemany("insert into clients(name,balance_cents) values(?,?)",rows)
        c.execute("insert into wallet_entries(client_id,kind,delta_cents,balance_after_cents) select id,'opening',balance_cents,balance_cents from clients where balance_cents>0")
        c.executemany("insert into orders(client_id,amount_cents,status) values(?,?,?)",items)
        c.commit()
        c.execute("pragma wal_checkpoint(truncate)")
@contextlib.contextmanager
def serve(mode,**kw):
    if mode in ["A","B","R","S"]:
        service='app' if mode=='A' else mode.lower()
        port=(HOME/(service+".port")).read_text().strip()
        yield f"http://127.0.0.1:{port}",None
        return
    if mode in ["D","directE","CPU"]:
        yield ("E" if mode=="directE" else mode),None
        return
    if mode not in ('C','E','X','fixed','validate'):raise ValueError("Unknown mode "+mode)
    p=sp.Popen([BIN/"tpe"],stdout=sp.PIPE,text=True,env=settings(MODE=mode,**kw))
    try:
        port=p.stdout.readline().strip()
        if not port:raise RuntimeError("native startup failed")
        yield f"http://127.0.0.1:{port}",p
    finally:
        if p.poll() is None:p.terminate()
        p.wait()
def probe(url,N,W,R,clients,tag,dst,**kw):
    args=list(map(str,[BIN/"probe",url,N,W,R,clients,tag,dst]))
    with (OUT/"commands.jsonl").open("a") as f:
        options={k:v for k,v in kw.items() if k not in ('TPE_PG','TPE_KEY')}
        if 'TPE_PG' in kw:options['transport']="tcp" if 'host=127.0.0.1' in kw['TPE_PG'] else "unix"
        print(json.dumps(dict(command=args,options=options,seed=kw.get("SEED",8731))),file=f)
    return sp.Popen(args,env=settings(**kw))
def records(path):
    with open(path) as f:
        for r in csv.DictReader(f,delimiter="\t"):
            for k in ("index","stream","client","due","send","first","end","status","error","connect"):
                r[k]=int(r[k])
            yield r
def stats(v):
    if not v:return {}
    v=sorted(v)
    return dict(n=len(v),**{k:round(v[math.ceil(p*len(v))-1]/1e6,6) for p,k in
        [(.50,"p50"),(.95,"p95"),(.99,"p99"),(.999,"p999"),(1,"max")]})
def summarize(path):
    rows=list(records(path))
    measured=[r for r in rows if r["index"]>=0]
    ok=[r for r in measured if r["status"]==200 and r["kind"]=="charge" and not r["error"]]
    result=dict(offered=len(measured),sent=sum(bool(r['send']) for r in measured),
       completed=sum(bool(r['status']) and not r["error"] for r in measured),
       errors=sum(bool(r['error']) or r["status"]!=(409 if r["kind"]=="reject" else 200) for r in measured),
       skips=sum(r["error"]==-1 for r in measured),timeouts=sum(r["error"]==28 for r in measured),
       new_connections=sum(r["connect"] for r in measured),cold=stats([r["end"]-r["due"] for r in rows if r["kind"]=="cold"]))
    if not ok:return result
    for name,start,end in [("scheduled","due","end"),("client","send","end"),("ttfb","send","first"),("lag","due","send")]:
        result[name]=stats([r[end]-r[start] for r in ok if r[end]])
    traces=[list(map(int,r["trace"].split(','))) for r in ok if r["trace"]]
    if traces:
        for name,a,b in [("server",0,4),("decode",0,1),("queue",1,2),("store",2,3),("reply_queue",3,4)]:
            result[name]=stats([v[b]-v[a] for v in traces])
    for kind in ("get","reject","top-up","replay"):
        result[kind]=stats([r["end"]-r["due"] for r in measured if r["kind"]==kind])
    ok.sort(key=lambda r:r["due"])
    width=max(1,len(ok)//4)
    result["lag_by_quarter"]=[stats([r["send"]-r["due"] for r in ok[i*width:(i+1)*width]])["p50"] for i in range(4)]
    result["elapsed"]=(max(r["end"] for r in measured)-min(r["due"] for r in measured))/1e9
    result["ops"]=round(len(ok)/result["elapsed"],2)
    return result
def once(mode,name,n=500,w=1,r=0,clients=1000,**kw):
    reset("E" if mode in ("E","directE","CPU","fixed","validate") else "C",clients)
    path=OUT/(name+".tsv")
    with serve(mode,**kw) as (url,p):
        assert probe(url,n,w,r,clients,"trial",path,**kw).wait()==0
    s=summarize(path)
    path.with_suffix(".json").write_text(json.dumps(s,indent=2))
    print(name,s.get("scheduled"),s["errors"],flush=True)
    if s["errors"]:raise RuntimeError(str(s)[:250])
    return s
if __name__=="__main__":
    for mode in ["A","B","C","D","E","directE"]:
        once(mode,"first-"+mode)
    for control in ("select","write"):
        once("D",control,CONTROL=control)
    for mode in ["fixed","validate","CPU"]:once(mode,mode)
    for control in ("select","write",""):
        once("D","unix-"+(control or "post"),TPE_PG=pg_env(True),CONTROL=control)
