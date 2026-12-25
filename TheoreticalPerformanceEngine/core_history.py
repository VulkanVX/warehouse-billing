"""Replay the parent's actual 10k four-stream load against alternative HTTP entry points."""
from lab import *
from metrics import distribution,pin,profile
import importlib.util,concurrent.futures,urllib.parse
source=HERE.parent/'scripts'
spec=importlib.util.spec_from_file_location('weekly_control',source/'weekly-benchmark.py')
orig=importlib.util.module_from_spec(spec)
spec.loader.exec_module(orig)
def verify(rows):
    assert len(rows)==orig.PAYMENTS
    replies={int(i):b for i,b in (s.split('|',1) for s in sql("select client_id,response_body from request_receipts;").splitlines())}
    assert len(replies)==orig.PAYMENTS and all(replies[r['client']]==r['body'] for r in rows)
    checks=stack('sql','-v','clients=150000','-v','orders=40',data=(source/'weekly-verify.sql').read_text())
    assert 'Weekly fixture verified' in checks
    assert 'reconcile' in stack('exec','-T','app','php','artisan','billing:reconcile')
    return checks
def run(mode,prepared=False,*,target=None,command=None,observer=None):
    target=target or OUT/mode
    command=command or orig.WEEKLY
    target.mkdir(exist_ok=True)
    if not prepared:reset(mode,150000,40,2000)
    assert sql("select count(*) from clients;select count(*) from invoices; select count(*) from request_receipts;")=="150000\n0\n0"
    assert sql("show fsync;show full_page_writes;show synchronous_commit;show transaction_isolation;")=="on\non\non\nread committed"
    with serve(mode) as (url,proc):
        if proc:
            for task in Path(f"/proc/{proc.pid}/task").iterdir():os.sched_setaffinity(int(task.name),distribution()[0])
        port=urllib.parse.urlparse(url).port
        def stream(worker):
            os.sched_setaffinity(0,distribution()[1])
            rows=[]
            for i in range(worker,orig.PAYMENTS,orig.WORKERS):
                k=i*7919%orig.PAYMENTS
                rows.append(orig.payment(port,1+k*15,'charge' if k%2 else 'top-up'))
            return rows
        if observer:observer.begin()
        start=time.monotonic_ns()
        with sp.Popen(['bash','stack',*command],stdout=sp.PIPE,text=True) as weekly:
            while sql(orig.ACTIVE)!='t':
                if weekly.poll() is not None:raise RuntimeError('No overlap')
                time.sleep(.05)
            with concurrent.futures.ThreadPoolExecutor(orig.WORKERS) as pool:
                rows=[r for group in pool.map(stream,range(orig.WORKERS)) for r in group]
            active=sql(orig.ACTIVE)=='t'
            elapsed=(max(r['end'] for r in rows)-min(r['start'] for r in rows))/1e9
            print(mode,elapsed,orig.metrics(rows),'lock held',active,flush=True)
            out,_=weekly.communicate()
            duration=(time.monotonic_ns()-start)/1e9
            assert weekly.returncode==0 and active
        bill=json.loads(out)
        assert bill==dict(clients=150000,issued=150000,paid=150000,open=0,failed=0,collected="600000.00")
    with (target/'payments.jsonl').open('w') as f:
        for r in sorted(rows,key=lambda x:x['start']):print(json.dumps(r),file=f)
    if observer:observer.finish(start,duration)
    first=verify(rows)
    stack("restart","db")
    for _ in range(90):
        if sp.call(["bash","stack","exec","-T","db","pg_isready","-U","warehouse"],stdout=sp.DEVNULL)==0:break
        time.sleep(.25)
    else:raise RuntimeError("restart")
    assert not stack(*command)
    with serve(mode) as (url,_):
        for r in (rows[0],rows[orig.PAYMENTS//orig.WORKERS]):
            assert orig.payment(urllib.parse.urlparse(url).port,r['client'],r['operation'])['body']==r['body']
    assert verify(rows)==first
    data=dict(mode=mode,charge=orig.metrics([r for r in rows if r['operation']=='charge']),
        topup=orig.metrics([r for r in rows if r['operation']=='top-up']),mixed=orig.metrics(rows),elapsed=elapsed,weekly=duration,
        count=len(rows),offer="four closed-loop streams, fresh TCP",overlap=active,after_restart=True,check=first,load=os.getloadavg())
    (target/"summary.json").write_text(json.dumps(data,indent=2))
    print(mode,data,flush=True)
if __name__=='__main__':
    pin(distribution()[0])
    try:
        for arg in sys.argv[1:]:
            if arg not in ('A','R','C','S','A+'):raise ValueError(arg)
            # A new database port is allocated after the first restart. Discard
            # old pooled connections between profiles, after verifying replay.
            if arg!=sys.argv[1]:
                stack("restart","app","b","r","s")
                time.sleep(2)
            run(arg[0],arg.endswith('+'))
    finally:pin(sorted(os.sched_getaffinity(0)))
