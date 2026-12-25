"""Test the actual shell entry points with a new project and empty volumes."""
from compat import *
import tempfile,signal
def run():
    base=Path(tempfile.mkdtemp(prefix="fresh-",dir=HOME))
    env=dict(os.environ,TPE_HOME=str(base))
    def tpe(*args):
        return sp.check_output(["bash","tpe",*args],text=True,env=env,cwd=HERE).strip()
    try:
        for mode in ("E","C"):
            proc=sp.Popen(['bash','tpe','run',mode],text=True,stdout=sp.PIPE,env=env,start_new_session=True)
            try:
                line=proc.stdout.readline().strip()
                if not line:raise RuntimeError('launch failed '+str(base))
                print(line)
                url=line.split(' on ')[1].split('/clients')[0]
                first=request(url,key='new')
                assert first[0]==200 and request(url,key='new')==first
                assert not tpe("bill",mode,"due")
                assert not json.loads(request(url,op='')[1])["invoices"]
                manual=json.loads(tpe("bill",mode,"manual"))
                assert manual==dict(clients=3,issued=3,paid=2,open=1,failed=0,collected="47.00")
                state=json.loads(request(url,op="")[1])
                assert state['balance']=="64.00" and state['invoices'][0]['order_ids']==[1,2]
                assert request(url,key="new")==first
                assert tpe("reconcile",mode)=="Reconciled"
                print(mode,"fresh Monday skipped, manual issue, ledger, links and replay passed")
            finally:
                if proc.poll() is None:os.killpg(proc.pid,signal.SIGTERM)
                proc.wait()
    finally:
        if (base/'service/project').is_file():tpe("clean-service")
if __name__=="__main__":run()
