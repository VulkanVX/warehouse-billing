from weekly import *
import http.client,urllib.parse,threading,concurrent.futures as cf,itertools,random
def request(url,c=1,value='1',key=None,op="charge",body=None,media='application/json',path=None,method=None):
    con=http.client.HTTPConnection('127.0.0.1',urllib.parse.urlparse(url).port,timeout=12)
    path=path or f"/clients/{c}"+('/'+op if op else '')
    if body is None:body=b'' if not op else json.dumps({'amount':value}).encode()
    if isinstance(body,str):body=body.encode()
    try:
        con.putrequest(method or ("POST" if op else "GET"),path)
        con.putheader("Content-Type",media)
        if key is not None:
            for k in key if type(key)==list else [key]:con.putheader('Idempotency-Key',k)
        con.putheader('Content-Length',str(len(body)));con.endheaders(body)
        r=con.getresponse();data=r.read()
        if r.status>=500:
            assert r.getheader("X-Request-ID")==json.loads(data)["request_id"]
        if r.status==405:assert r.getheader("Allow")
        assert "no-store" in r.getheader("Cache-Control","")
        assert ("application/json" if r.status==200 else "application/problem+json") in r.getheader("Content-Type","")
        return r.status,data
    finally:con.close()
def inspect(mode,s):
    if mode=='E':
        with contextlib.closing(db()) as c:return '|'.join('' if v is None else str(v) for row in c.execute(s) for v in row)
    return sql(s+';').replace('\n','|')
def parallel(args):
    gate=threading.Barrier(len(args))
    def go(fn):
        gate.wait();start=time.monotonic_ns();r=fn();return start,time.monotonic_ns(),r
    with cf.ThreadPoolExecutor(len(args)) as pool:return list(pool.map(go,args))
def compare(ref):
    cases=[dict(body=b) for b in ['{}','[]','{"amount":1,"amount":2}',r'{"amount":1,"\u0061mount":2}',
        '{"amount":"0.001"}','{"amount":"1,02"}','{"amount":-1}','{"amount":true}','{"amount":1e4}',
        '{"amount":1.123}','{"amount":"0.00"}','{"amount":92233720368547758.08}',r'{"\u0061mount":"0.\u0030\u0031"}',
        '{"amount":[1,2]}','{"amount":"10","extra":1}','{"amount":01}','{"amount":1.00}',b'\xff',' '*8193]]
    cases+= [dict(c=9876543),dict(key=['a','b']),dict(key='a,b'),dict(key=' '),dict(key='k'*129),
             dict(path='/clients/01/charge'),dict(path='/clients/9223372036854775808'),dict(media='text/plain'),
             dict(method='GET'),dict(op='',method='PUT'),dict(path='/orders'),dict(key='bound',op='top-up',value='92233720368547758.07'),
             dict(c=3,op='top-up',value='92233720368547758.07'),dict(c=3,op='top-up',value='0.01')]
    cases+=[dict(op='',path='/clients/1'+s) for s in ('?limit=0','?limit=010','?limit=101','?cursor=abc','?include_orders=3','?wrong=1')]
    cases+=[dict(key='reject',value=400),dict(key='new',value='20.40'),dict(op='top-up',value=500,key='credit'),
            dict(key='reject',value='400.00'),dict(key='new',value=21),dict(key='new',value='20.40'),dict(key='new',c=2),
            dict(key='new',value='20.40',op='top-up'),dict(value=1),dict(value=1),dict(op='')]
    for mode in 'ABCXE':
        reset(mode,fixture=True)
        with serve(mode,GROUP=16) as (url,_):
            for i,case in enumerate(cases):
                r=request(url,**case)
                if mode=='A':ref.append(r)
                else:assert ref[i]==r,(mode,i,case,ref[i],r)
        reconcile(mode)
        print(mode,len(cases),"byte comparisons against Laravel, then reconcile")
def history(mode):
    reset(mode,fixture=True)
    with serve(mode,GROUP=16) as (url,_):
        assert bill(mode)==dict(clients=3,issued=3,paid=2,open=1,failed=0,collected="47.00")
        assert not bill(mode)
        assert json.loads(request(url,2,30,"pay","top-up")[1])["settled_invoice_ids"]==[2]
        s="insert into orders(client_id,amount_cents,status) values (1,20000,'arrived')"
        def execute(query):
            if mode=="E":
                with contextlib.closing(db()) as c:c.execute(query)
            else:sql(query+';')
        execute(s);bill(mode,False)
        execute(s.replace('20000','10'));bill(mode,False)
        assert json.loads(request(url,1,1,'no-skip','top-up')[1])["settled_invoice_ids"]==[]
        top=request(url,1,200,'both','top-up')
        assert json.loads(top[1])["settled_invoice_ids"]==[4,5]
        assert request(url,1,200,'both','top-up')==top
        cursor='';ids=[]
        for i in range(3):
            path='/clients/1?limit=1&include_orders=0'+cursor
            data=json.loads(request(url,op='',path=path)[1])
            if mode in ('C','X'):assert data==json.loads(request(php,op='',path=path)[1])
            inv=data["invoices"][0]
            assert 'order_ids' not in inv
            ids.append(inv["id"])
            if i==0:
                execute(s);bill(mode,False)
                assert request(url,op='',path='/clients/2?cursor='+data["next_cursor"])[0]==422
            if data["next_cursor"]:cursor='&cursor='+data["next_cursor"]
        assert ids==[5,4,1],ids
        assert json.loads(request(url,op="")[1])["invoices"][-1]["order_ids"]==[1,2]
    reconcile(mode)
    print(mode,"scheduled, manual, oldest-first, stable pages, omitted orders, exact settlement replay")
def race(mode):
    reset(mode,n=32,balance=10000)
    with serve(mode,WORKERS=5,GROUP=16) as (url,_):
        for same in (False,True):
            rs=parallel([lambda k=k:request(url,1+same,80,str(k)) for k in ([1,1] if same else [1,2])])
            assert sorted(x[2][0] for x in rs)==([200,200] if same else [200,409]),rs
            if same:assert rs[0][2]==rs[1][2]
            assert json.loads(request(url,1+same,op="")[1])["balance"]=="20.00"
        for cid in range(3,13):
            ops=[("charge",30),("charge",80),("top-up",25),("charge",10),("get",0)]
            random.Random(cid).shuffle(ops)
            def op(i):
                t,v=ops[i]
                return request(url,cid,v,str(i) if v else None,t if v else '')
            runs=parallel([lambda i=i:op(i) for i in range(len(ops))])
            def valid(order):
                b=10000
                for pos,i in enumerate(order):
                    start,end,(status,data)=runs[i]
                    if any(runs[j][1]<start for j in order[pos+1:]):return False
                    kind,n=ops[i]
                    expected=200
                    if kind=='charge':
                        if b>=n*100:b-=n*100
                        else:expected=409
                    if kind=='top-up':b+=n*100
                    if status!=expected or json.loads(data)["balance"]!=amount(b):return False
                return True
            assert any(valid(p) for p in itertools.permutations(range(5))),runs
    reset(mode,fixture=True);bill(mode)
    with serve(mode,GROUP=16) as (url,_):
        x,y=parallel([lambda:request(url,2,30,'x','top-up'),lambda:request(url,2,10,'y')])
        state=json.loads(request(url,2,op='')[1])
        assert (json.loads(x[2][1])['settled_invoice_ids'],y[2][0],state['balance'],state['invoices'][0]['status']) in [
            ([2],409,'0.00','paid'),([],200,'70.00','open')]
    reconcile(mode)
    print(mode,"simultaneous 80/80, duplicate, 10 small real-time permutations, top-up race")
def crossing():
    reset('C',n=10,balance=10000)
    with serve("C") as (url,_):
        assert request(php,key="a")==request(url,key="a")
        assert request(url,key="b")==request(php,key="b")
        # A concurrent SELECT has already waited on the client when pg_sleep ends.
        stmt="begin;select * from tpe.post(2,'charge',100,'held');select pg_sleep(1.8);commit;"
        job=sp.Popen(['bash','stack','sql','-c',stmt],stdout=sp.PIPE,text=True)
        for _ in range(20):
            if sql("select count(*) from pg_stat_activity where query like 'begin;select * from tpe.post%' and wait_event='PgSleep';")=='1':break
        else:raise AssertionError("holder missing")
        with cf.ThreadPoolExecutor(1) as pool:
            f=pool.submit(request,url,2,1,'held')
            time.sleep(.1)
            assert int(sql("select count(*) from pg_stat_activity where application_name='tpe_c' and wait_event_type='Lock';"))>0
            assert f.result()==(200,job.communicate()[0].splitlines()[0].split('|')[1].encode())
        assert inspect("C","select count(*) from wallet_entries where kind='charge'")=="3"
    reconcile("C")
    print("PHP ↔ native replay and observed PG lock wait on stale-snapshot case")
php="http://127.0.0.1:"+(HOME/"app.port").read_text().strip()
if __name__=="__main__":
    compare([])
    crossing()
    for mode in "ABCXE":history(mode);race(mode)
    print("compatibility passed")
