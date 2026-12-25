"""Separate instrumented Laravel routers. Time to headers, not time to full body."""
from study import *
def php(mode):
    svc='app' if mode=='A' else 'b'
    entry="export APP_CONFIG_CACHE=/srv/warehouse/storage/framework/http-config.php; php artisan config:cache >/dev/null && exec php -d opcache.enable_cli=1 -d opcache.validate_timestamps=0 -S 0.0.0.0:8000 -t public /tmp/profile.php"
    cid=stack("run","--rm","--no-deps","-d","-p","127.0.0.1::8000","-v",str(HERE/"php/profile.php")+":/tmp/profile.php:ro",svc,"sh","-c",entry).splitlines()[-1]
    assert len(cid)==64
    try:
        port=cmd(["docker","port",cid,"8000/tcp"]).split(':')[-1]
        url=f"http://127.0.0.1:{port}"
        time.sleep(2)
        reset(mode)
        sql("select pg_stat_statements_reset();")
        path=OUT/(mode+"-instrumented.tsv")
        job=probe(url,600,1,0,1000,"layers",path)
        assert not job.wait()
        rows=list(records(path))
        assert not any(r['status']!=200 or not r['trace'] for r in rows),rows[:1]
        measured=[r for r in rows if r["index"]>=0]
        traces=[list(map(int,r['trace'].split(','))) for r in measured]
        s={k:stats([x[b]-x[a] for x in traces]) for k,a,b in
           [('router_to_headers',0,4),('autoload',0,1),('app_init',1,2),('handle_to_headers',2,3)]}
        s['client']=stats([r['end']-r['send'] for r in measured])
        path.with_suffix('.json').write_text(json.dumps(s,indent=2))
        (OUT/f"{mode}.sql.txt").write_text(sql("""select calls,round(total_exec_time::numeric,3),left(regexp_replace(query,'[[:space:]]+',' ','g'),120)
          from pg_stat_statements where toplevel order by calls desc limit 25;"""))
        print(mode,s['router_to_headers'])
        reconcile(mode)
    finally:
        cmd(['docker','stop',cid])
def planner():
    for i in range(5):
        for setting in (0,1) if i%2==0 else (1,0):
            os.environ["INDEX_BILL"]=str(setting)
            trial("C",f"planner-{setting}-{i}",clients=10000,orders=20,w=16,r=100,weekly=100)
if __name__=="__main__":
    for what in sys.argv[1:]:
        if what=='planner':
            pin(distribution()[0])
            try:planner()
            finally:pin(sorted(os.sched_getaffinity(0)))
        else:php(what)
