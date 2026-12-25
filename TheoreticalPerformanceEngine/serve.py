from lab import *
from weekly import monday
import signal
mode=sys.argv[1]
assert mode in ('A','B','C','X','E','R','S')
os.umask(0o077)
if mode=='E' and not FILE.exists():
    reset('E',fixture=True)
    with contextlib.closing(db()) as c:
        # Match the PHP installation migration. A brand new installation
        # never owes the Monday before its creation.
        c.execute("insert into billing_runs values(?, '[]')",(monday(),))
def stop(*args):
    raise KeyboardInterrupt
signal.signal(signal.SIGTERM,stop)
try:
    with serve(mode,WORKERS=os.getenv("WORKERS","4"),GROUP=os.getenv("GROUP","16"),SHORT_BUSY=1) as (url,p):
        print(f"{mode} on {url}/clients/1",flush=True)
        if p:
            raise SystemExit(p.wait())
except KeyboardInterrupt:pass
