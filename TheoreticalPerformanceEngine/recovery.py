from compat import *
def write(mode,stmt):
    if mode=='E':
        with contextlib.closing(db()) as c:c.executescript(stmt)
    else:sql(stmt)
def crash(mode):
    # Every acknowledged response is observed outside the storage process.
    reset(mode,n=100,balance=10000)
    log=OUT/("observed-"+mode+".jsonl")
    with serve(mode,GROUP=16) as (url,p), log.open('w') as journal:
        for i in range(1,21):
            for attempt in range(7):
                res=request(url,i,1,'confirmed')
                if res[0]!=503:break
            assert res[0]==200
            print(json.dumps([i,"confirmed",res[1].decode()]),file=journal,flush=True)
        os.fsync(journal.fileno())
        if p:p.kill();p.wait()
    if mode!="E":
        stack("restart","db")
        for _ in range(90):
            if sp.call(["bash","stack","exec","-T","db","pg_isready","-U","warehouse"],stdout=sp.DEVNULL)==0:break
            time.sleep(.2)
        else:raise RuntimeError('restart')
    with serve(mode) as (url,p):
        for line in log.read_text().splitlines():
            cid,k,body=json.loads(line)
            # Existing PHP persistent sockets can fail on the first request after a server restart.
            for attempt in range(7):
                res=request(url,cid,1,k)
                if res[0]!=503:break
            assert res==(200,body.encode()),res
    assert inspect(mode,"select count(*) from wallet_entries where kind='charge'")=='20'
    if mode in ["C","E"]:
        for i,fault in enumerate((["before_sync"] if mode=="E" else [])+["after_sync","lost_ack"]):
            cid=i+30
            with serve(mode,TPE_TEST_FAULT=fault) as (url,p):
                if fault=="lost_ack":assert request(url,cid,1,'fault')[0]==503
                else:
                    try:request(url,cid,1,'fault')
                    except (http.client.RemoteDisconnected,ConnectionResetError):pass
                    else:raise AssertionError("premature success")
                    assert p.wait(timeout=5) in (71,72)
            expected=0 if fault=='before_sync' else 1
            query=f"select count(*) from request_receipts where client_id={cid}"
            assert inspect(mode,query)==str(expected)
            with serve(mode) as (url,_):
                assert request(url,cid,1,'fault')==(200,b'{"client_id":'+str(cid).encode()+b',"currency":"EUR","balance":"99.00"}')
                assert request(url,cid,1,'fault')[0]==200
            assert inspect(mode,query)=="1"
    reconcile(mode)
    print(mode,"external ACK history matched after restart and replay")
def deferred():
    # The function can produce a row before this constraint fires at COMMIT.
    reset('C',n=1,balance=10000)
    sql("""CREATE OR REPLACE FUNCTION tpe.fail_commit() RETURNS trigger language plpgsql AS $$
      BEGIN RAISE EXCEPTION 'injected at commit' USING ERRCODE='40003'; END $$;
      CREATE CONSTRAINT TRIGGER tpe_test_commit AFTER INSERT ON request_receipts
      DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION tpe.fail_commit();""")
    try:
        for mode in ('A','B','C','X'):
            with serve(mode) as (url,_):
                res=request(url,key='fail')
                assert res[0]==503,(mode,res)
        assert sql("select balance_cents from clients;select count(*) from request_receipts;")=="10000\n0"
    finally:
        sql("drop trigger tpe_test_commit on request_receipts;drop function tpe.fail_commit();")
    print("deferred COMMIT error produced no success, no receipt, no debit")
def deadlines():
    for stamp,due in [('2026-03-30 04:59:59','2026-03-23 06:00:00'),('2026-03-30 05:00:00','2026-03-30 05:00:00'),
          ('2026-10-26 05:59:59','2026-10-19 05:00:00'),('2026-10-26 06:00:00','2026-10-26 06:00:00'),
          ('2027-01-01 00:00:00','2026-12-28 06:00:00')]:
        assert monday(dt.datetime.fromisoformat(stamp).replace(tzinfo=UTC))==due.replace(' ','T')+'.000000Z'
    reset("E",n=220,orders=3)
    try:embedded_week(interrupt=1)
    except InterruptedError:pass
    else:raise AssertionError
    assert inspect('E','select count(*) from invoices')=="100"
    assert inspect('E','select count(*) from billing_runs')=="0"
    results=parallel([lambda:embedded_week(),lambda:embedded_week()])
    assert sorted(0 if not x[2] else x[2]['issued'] for x in results)==[0,120]
    assert not embedded_week()
    reconcile("E")
    print("E interrupted group boundary, two schedulers, DST and most recent missed Monday")
def pending(mode):
    reset(mode,n=4)
    write(mode,"""insert into orders(client_id,amount_cents,status) values
          (1,9223372036854775807,'arrived'),(1,1,'arrived'),(2,100,'arrived');""")
    if mode=="E":res=bill(mode)
    else:
        p=sp.run(pg_command(),capture_output=True,text=True)
        assert p.returncode==1
        res=json.loads(p.stdout)
    assert res["failed"]==1 and res["issued"]==1
    write(mode,"update orders set amount_cents=5 where id=1;insert into orders(client_id,amount_cents,status) values(3,10,'arrived');")
    assert bill(mode)['issued']==1
    assert inspect(mode,"select count(*) from invoices where client_id=3")=='0'
    assert bill(mode,False)["issued"]==1
    reconcile(mode)
    print(mode,"overflow isolated, only failed clients retried, late arrival preserved")
def locked():
    reset('C',n=2,orders=5)
    job=sp.Popen(['bash','stack','sql','-c','begin;select id from orders where id=3 for update;select pg_sleep(3);rollback;'],stdout=sp.DEVNULL)
    try:
        for _ in range(15):
            if sql("select count(*) from pg_stat_activity where query like 'begin;select id from orders%' and wait_event='PgSleep';")=='1':break
        else:raise AssertionError
        p=sp.run(pg_command(),capture_output=True,text=True)
        assert p.returncode==1 and json.loads(p.stdout)["issued"]==1
        assert sql("select count(*) from orders where client_id=1 and invoice_id is not null;")=="0"
    finally:job.wait()
    assert bill("C")['issued']==1
    reconcile("C")
    print("locked order prevented partial invoice")
if __name__=="__main__":
    for m in "ABCXE":crash(m)
    deferred()
    deadlines()
    for m in "CE":pending(m)
    locked()
    # Other PHP workers can retain sockets from the last deliberate DB restart.
    stack("restart","app","b")
    time.sleep(2)
    print("recovery passed")
