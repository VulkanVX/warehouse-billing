from recovery import *
from schedule import tick
def arrears(mode):
    # Explicit, equal timestamps force the invoice ID tie-breaker.
    reset(mode,n=10,balance=0)
    if mode=='E':
        write(mode,"""BEGIN;
        WITH RECURSIVE n(i) AS (VALUES(1) UNION ALL SELECT i+1 FROM n WHERE i<600)
          INSERT INTO invoices(id,client_id,number,total_cents,issued_at) SELECT i,1,'INV-'||i,1,'2026-01-01T00:00:00.000000Z' FROM n;
        INSERT INTO orders(client_id,amount_cents,status,invoice_id) SELECT 1,1,'arrived',id FROM invoices;
        COMMIT;""")
    else:
        write(mode,"""BEGIN;
        INSERT INTO invoices(client_id,total_cents,issued_at) SELECT 1,1,'2026-01-01 00:00:00+00' FROM generate_series(1,600);
        INSERT INTO orders(client_id,amount_cents,status,invoice_id) SELECT 1,1,'arrived',id FROM invoices;COMMIT;""")
    with serve(mode) as (url,_):
        get=json.loads(request(url,op='',path='/clients/1?limit=2&include_orders=0')[1])
        assert [x['id'] for x in get['invoices']]==[600,599]
        before=time.monotonic_ns()
        response=request(url,value='5.90',key='pay-all',op='top-up')
        elapsed=(time.monotonic_ns()-before)/1e6
        assert json.loads(response[1])['settled_invoice_ids']==list(range(1,591))
        assert request(url,value='5.90',key='pay-all',op='top-up')==response
    reconcile(mode)
    print(mode,"600 tied bills, 590 settled in order, replay verified",round(elapsed,2),"ms")
def visible(mode):
    reset(mode,n=2,balance=10000)
    with serve(mode,GROUP=16) as (url,p):
        if mode=='E':
            with contextlib.closing(db()) as c,cf.ThreadPoolExecutor(1) as pool:
                c.execute('begin immediate')
                c.execute('update clients set balance_cents=5 where id=1')
                pending=pool.submit(request,url,1,1,"wait")
                time.sleep(.1)
                assert not pending.done()
                with contextlib.closing(db()) as other:
                    assert other.execute('select balance_cents from clients where id=1').fetchone()==(10000,)
                c.rollback()
                assert json.loads(pending.result()[1])['balance']=='99.00'
        else:
            job=sp.Popen(['bash','stack','sql','-c',"begin; update clients set balance_cents=1 where id=1;select pg_sleep(1.5);rollback;"],stdout=sp.DEVNULL)
            for _ in range(10):
                if sql("select count(*) from pg_stat_activity where query like 'begin; update clients%' and wait_event='PgSleep';")=='1':break
            else:raise AssertionError
            assert json.loads(request(url,1,op='')[1])["balance"]=="100.00"
            job.wait()
    reconcile(mode)
    print(mode,"reader did not observe intermediate balance")
def grouped_rollback():
    reset('E',n=20,balance=10000)
    write('E',"""CREATE TRIGGER reject_test BEFORE INSERT ON request_receipts
          WHEN NEW.client_id=3 BEGIN SELECT RAISE(ABORT,'injected receipt error');END;""")
    with serve('E',GROUP=16,DELAY_US=500) as (url,p):
        runs=parallel([lambda i=i:request(url,i,1,'same') for i in range(1,17)])
        assert runs[2][2][0]==503
        for cid,(_,_,res) in enumerate(runs,1):
            b=inspect('E',f'select balance_cents from clients where id={cid}')
            assert (b,res[0]) in [('9900',200),('10000',503)]
    reconcile('E')
    print("Atomic group rollback, statuses agree with all balances")
if __name__=="__main__":
    for m in 'ABCXE':arrears(m)
    for m in 'CXE':visible(m)
    grouped_rollback()
    reset("E",fixture=True)
    t=dt.datetime(2026,3,30,5,0,tzinfo=UTC)
    tick("E",t);tick("E",t+dt.timedelta(minutes=5))
    assert inspect('E','select count(*) from billing_runs')=="1"
    assert inspect('E','select count(*) from invoices')=="3"
    print("Scheduler tick and no duplicate")
