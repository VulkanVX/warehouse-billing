"""Opt-in local foreground scheduler. Deduplication is owned by bill(), not the clock loop."""
from weekly import *
def tick(mode,instant):
    local=instant.astimezone(ZoneInfo('Europe/Vilnius'))
    if local.minute%5==0:
        outcome=bill(mode)
        if outcome is not None:print(json.dumps(outcome),flush=True)
    if local.hour==3 and local.minute==0:reconcile(mode)
if __name__=="__main__":
    while True:
        t=dt.datetime.now(UTC)
        try:tick(sys.argv[1],t)
        except Exception as e:
            print("Scheduled work failed",type(e).__name__,file=sys.stderr,flush=True)
        if "--once" in sys.argv:break
        time.sleep(60-time.time()%60)
