"""Black-box cutover in an empty Compose project. No demo databases or user data."""
import os,subprocess as sp,secrets,json,http.client,time
from pathlib import Path
src=Path(__file__).resolve().parent.parent

def test():
    # A generated project name and loopback port guarantee a separate pgdata volume.
    project="tpe-cutover-"+secrets.token_hex(6)
    secret=secrets.token_urlsafe(32)
    env=dict(os.environ,BILLING_PORT="0",DEMO_PORT="0",TPE_BEARER=secret,TPE_WEEKLY="1")
    def dc(*args,optimized=False):
        call=["docker","compose","-p",project,"-f","compose.yaml"]
        if optimized:call+=["-f","compose.resident.yaml"]
        return sp.check_output(call+list(args),cwd=src,env=env,text=True).strip()
    def sql(stmt):
        return dc("exec","-T","db","psql","-qXAt","-v","ON_ERROR_STOP=1","-U","warehouse","-c",stmt)
    def switch(optimized,first=False):
        dc("up","-d","--wait","--build",*([] if first else ["--no-deps"]),"app","scheduler",optimized=optimized)
        for service in ("app","scheduler"):
            enabled=dc("exec","-T",service,"php","-r","echo getenv('TPE_WEEKLY') ?: 'off';",optimized=optimized)
            assert enabled==("1" if optimized else "off")
        return int(dc("port","app","8000").split(':')[-1])
    def call(port,path="/clients/1/charge",key="once",auth=None,origin=None,amount="1.00"):
        hdr={"Idempotency-Key":key,"Content-Type":"application/json"}
        if auth:hdr["Authorization"]="Bearer "+auth
        if origin:hdr['Origin']=origin
        c=http.client.HTTPConnection('127.0.0.1',port,timeout=10)
        try:
            if path.endswith(("charge","top-up")):c.request("POST",path,json.dumps({"amount":amount}),hdr)
            else:c.request("GET",path,headers=hdr)
            r=c.getresponse()
            return r.status,r.read()
        finally:c.close()
    try:
        port=switch(False,True)
        db=dc("ps","-q","db")
        def verify_core():
            rows=dc("exec","-T","app","sh","-c","find app routes -type f | sort | xargs sha256sum")
            import hashlib
            for line in rows.splitlines():
                digest,name=line.split("  ",1)
                assert hashlib.sha256((src/name).read_bytes()).hexdigest()==digest
            return rows
        original=verify_core()
        early=call(port)
        assert early[0]==200 and json.loads(early[1])['balance']=='99.00'
        refused=call(port,key='decline',amount='9999')
        assert refused[0]==409
        dc("exec","-T","app","php","artisan","invoices:generate","--json")
        before=call(port,"/clients/1?limit=1")
        print("Traditional receipt, 409 and invoice stored",flush=True)
        port=switch(True)
        assert db==dc("ps","-q","db") and original==verify_core()
        assert call(port,key="guard")[0]==401
        assert call(port,key="guard",auth="wrong")[0]==401
        assert call(port,key="guard",auth=secret,origin="https://outside.invalid")[0]==403
        assert sql("select count(*) from request_receipts where key='guard'")=="0"
        assert call(port,auth=secret)==early
        assert call(port,key='decline',amount='9999',auth=secret)==refused
        assert call(port,"/clients/1?limit=1",auth=secret)==before
        late=call(port,key='second',auth=secret)
        assert late[0]==200 and json.loads(late[1])['balance']=='63.00'
        settled=call(port,'/clients/2/top-up','credit',secret,amount='30')
        assert json.loads(settled[1])['settled_invoice_ids']==[2]
        print("Resident API verified authentication, browser origin, original PHP files, GET, receipts and settlement",flush=True)
        port=switch(False)
        assert db==dc("ps","-q","db") and original==verify_core()
        assert call(port,key='second')==late
        assert call(port,'/clients/2/top-up','credit',amount='30')==settled
        assert sql("select count(*) from wallet_entries where kind='charge';select count(*) from request_receipts;")=="2\n4"
        assert 'reconcile' in dc("exec","-T","app","php","artisan","billing:reconcile")
        print("Rollback verified. Same PostgreSQL container, two debits, four receipts, books reconcile.")
    finally:
        dc("down","-v","--rmi","local",optimized=True)
if __name__=="__main__":test()
