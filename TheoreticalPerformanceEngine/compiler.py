from lab import *
import lab
def run(bin,mode,i,seed,n,w):
    name=f"{bin}-{mode}-{i}"
    if mode=='E':reset('E',4096)
    lab.BIN=HOME/bin
    path=OUT/(name+'.tsv')
    with serve(mode,GROUP=16,WORKERS=4) as (url,p):
        lab.BIN=HOME/'Release'
        assert not probe(url,n,w,0,4096,"holdout",path,SEED=seed).wait()
    s=summarize(path)
    assert not s['errors']
    path.with_suffix('.json').write_text(json.dumps(s,indent=2))
    print(name,s['scheduled'],flush=True)
if sys.argv[1]=='train':
    for mode in ('validate','E'):run("Profile",mode,"train",437,6000,8)
else:
    for i in range(2):
        versions=["Release","Native","Lto","Profile","Count"]
        for version in versions if not i else reversed(versions):
            run(version,'validate',i,198613,20000,4)
            run(version,'E',i,198613,3000,16)
    for mode in ("E","C"):
        for transport in ("tcp","uds"):
            opts={}
            path=OUT/f"{mode}-{transport}.tsv"
            if transport=="uds":
                opts['TPE_HTTP_SOCKET']=str(HOME/f"bench-{mode}.sock")
                Path(opts['TPE_HTTP_SOCKET']).unlink(missing_ok=True)
            reset(mode,4096)
            with serve(mode,GROUP=16,**opts) as (url,p):
                assert not probe(url,1200,1,0,4096,"local",path,**opts).wait()
            s=summarize(path)
            assert not s['errors'],s
            path.with_suffix('.json').write_text(json.dumps(s,indent=2))
            print(mode,transport,s['scheduled'],flush=True)
            if opts:Path(opts['TPE_HTTP_SOCKET']).unlink()
