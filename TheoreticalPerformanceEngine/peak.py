from study import *
# Raise the in-flight window, then vary worker count independently of offered rate.
# Rates are fixed before the five confirmation trials.
def peak():
    for m in "CE":
        for rate in [2000,4000,8000,16000,32000]:
            s=trial(m,f"headroom-{m}-{rate}",n=rate*3,w=64,r=rate,workers=16,clients=4096,group=32)
            if rate>=8000 and (s['errors'] or not s['stable'] or s['scheduled']['p99']>25):break
    for i in range(5):
        for m in "CE" if i%2==0 else "EC":
            for rate in (2000,4000):
                trial(m,f"confirm-{m}-{rate}-{i}",n=rate*3,w=64,r=rate,workers=16,clients=4096,group=32)
if __name__=="__main__":
    pin(distribution()[0])
    try:peak()
    finally:pin(sorted(os.sched_getaffinity(0)))
