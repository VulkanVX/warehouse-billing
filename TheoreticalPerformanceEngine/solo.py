from study import *
# A separate late check. Preserve all earlier series; compare both engines on the same host.
if __name__=="__main__":
    envinfo()
    pin(distribution()[0])
    try:
        for i in range(5):
            for m in "CE" if i%2==0 else "EC":
                trial(m,f"one-{m}-{i}",clients=4096,n=1500,w=1)
        for m in "CE":
            for rate in (100,500,1000):
                trial(m,f"target-{m}-{rate}",clients=4096,n=rate*3,r=rate,w=16)
    finally:pin(sorted(os.sched_getaffinity(0)))
