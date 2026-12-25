"""Independent cents model. Report and save the first failing prefix."""
import hashlib
from compat import *
class Model:
    def __init__(self):
        self.b={1:6500,2:5000,3:0,4:0}
        self.open={2:[(2,8000)]}
        self.seen={}
        self.changes=[]
    def apply(self,c,op,n,k):
        if k and (c,k) in self.seen:
            a,b,result=self.seen[c,k]
            return result if (a,b)==(op,n) else (409,'idempotency_conflict')
        unpaid=self.open.setdefault(c,[])
        if op=='charge' and n>self.b[c]:
            result=(409,('insufficient_funds',self.b[c],n,n-self.b[c]))
        elif op=='top-up' and self.b[c]+n>2**63-1:
            result=(409,'balance_limit')
        else:
            delta=n if op=='top-up' else -n
            self.b[c]+=delta
            self.changes.append((c,op,delta,self.b[c]))
            settled=[]
            while op=='top-up' and unpaid and self.b[c]>=unpaid[0][1]:
                i,v=unpaid.pop(0)
                self.b[c]-=v
                settled.append(i)
                self.changes.append((c,'settlement',-v,self.b[c]))
            result=(200,(c,self.b[c],settled))
        if k:self.seen[c,k]=(op,n,result)
        return result
def cents(v):
    x,y=v.split('.')
    assert len(y)==2 and x.isdigit() and y.isdigit()
    return int(x)*100+int(y)
def normalized(r):
    status,b=r
    j=json.loads(b)
    if status==200:return (200,(j["client_id"],cents(j["balance"]),j.get("settled_invoice_ids",[])))
    if j['code']=='insufficient_funds':
        return (409,(j["code"],*(cents(j[k]) for k in ["balance","requested","shortfall"])))
    return (status,j['code'])
def run(m,seed=182,intents=320):
    reset(m,fixture=True)
    bill(m)
    rng=random.Random(seed)
    trace=[]
    responses=[]
    oracle=Model()
    observed={}
    with serve(m,GROUP=16) as (url,_):
        for i in range(intents):
            cid=rng.randrange(1,5)
            op=rng.choice(['charge','charge','top-up'])
            n=rng.choice([1,100,1000,3000,8000,20000,2**63-1])
            k=rng.choice([None,f"key-{i}",f"reused-{i%11}"])
            if i>=4 and i%7==0:cid,op,n,k=trace[rng.randrange(len(trace))]
            trace.append((cid,op,n,k))
            expected=oracle.apply(cid,op,n,k)
            try:
                result=request(url,cid,f'{n//100}.{n%100:02d}',k,op)
                assert normalized(result)==expected,(result,expected)
                if k and expected!=(409,'idempotency_conflict'):
                    assert observed.setdefault((cid,k),result)==result
                if i%19==0:
                    state=json.loads(request(url,cid,op='')[1])
                    assert cents(state['balance'])==oracle.b[cid]
                    assert [x['id'] for x in state['invoices'] if x['status']=='open']==[a for a,_ in oracle.open[cid]]
                responses.append(result[1])
            except Exception:
                (OUT/f"counterexample-{m}.json").write_text(json.dumps(trace))
                raise
    fields=inspect(m,'select client_id,kind,delta_cents,balance_after_cents from wallet_entries where id>5 order by id')
    assert fields=='|'.join(str(x) for row in oracle.changes for x in row)
    assert inspect(m,'select count(*) from request_receipts')==str(len(observed))
    assert inspect(m,'select pending from billing_runs')=='[]'
    reconcile(m)
    (OUT/f"oracle-{m}.json").write_text(json.dumps(dict(seed=seed,inputs=trace,responses=[s.decode() for s in responses])))
    return hashlib.sha256(b'\n'.join(responses)).hexdigest()
if __name__=="__main__":
    hashes={}
    for mode in 'ABCXE':
        hashes[mode]=run(mode)
        print(mode,hashes[mode],flush=True)
    assert len(set(hashes.values()))==1
    print("Model, ledger, receipts and byte streams agree")
