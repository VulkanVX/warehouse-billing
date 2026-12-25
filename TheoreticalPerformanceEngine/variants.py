from study import *
def io_sweep():
    # Keep guarantees unchanged. Variation in sync latency affects all local stacks.
    assert sql("show fsync; show full_page_writes; show synchronous_commit;")=="on\non\non"
    old=sql('show wal_sync_method;')
    assert old in ('fdatasync','open_datasync','fsync')
    def change(method):
        sql(f"ALTER SYSTEM SET wal_sync_method='{method}'; SELECT pg_reload_conf();")
        assert sql("show wal_sync_method;")==method
    try:
        for i in range(2):
            for method in (["fdatasync","open_datasync"] if i==0 else ["open_datasync","fdatasync"]):
                change(method)
                trial("C",f"io-{method}-{i}",n=1300,w=1)
    finally:change(old)
def engines():
    for k in range(2):
        for m in "CX" if not k else "XC":
            for w in [1,16]:
                trial(m,f"epoll-{k}-{m}-{w}",n=2000,w=w,workers=8)
    for k in range(2):
        for setting in (["default","short","yield"] if k==0 else ["yield","short","default"]):
            os.environ["SHORT_BUSY"]=str(int(setting!="default"))
            os.environ["YIELD_US"]="200" if setting=="yield" else ""
            trial("E",f"busy-{k}-{setting}",w=16,clients=10000,orders=20,r=500,weekly=100)
    os.environ.pop('SHORT_BUSY',None)
    os.environ.pop('YIELD_US',None)
def history():
    for mode in "CE":
        trial(mode,"basket-"+mode,clients=1,orders=50000,r=100,weekly=100)
    for cache in [128,16384]:
        reset('E',4096)
        with serve('E',CACHE_KIB=cache,GROUP=16) as (url,p):
            for n,prefix in [(2000,'early'),(40000,'fill'),(2000,'late')]:
                path=OUT/f"history-{cache}-{prefix}.tsv"
                assert not probe(url,n,16,0,4096,prefix,path).wait()
                s=summarize(path);assert not s['errors']
                s.update(file_bytes=FILE.stat().st_size,cache_kib=cache,rss=native(p.pid)['rss_bytes'])
                path.with_suffix('.json').write_text(json.dumps(s))
                print(path.name,s['scheduled'],s['file_bytes'])
        reconcile('E')
if __name__=="__main__":
    pin(distribution()[0])
    try:
        for test in sys.argv[1:]:
            {'engines':engines,'io':io_sweep,'history':history}[test]()
    finally:pin(sorted(os.sched_getaffinity(0)))
