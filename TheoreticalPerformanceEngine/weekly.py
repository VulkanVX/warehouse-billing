"""Scheduled and manual commands for the embedded owner and the PostgreSQL profile."""
from lab import *
import datetime as dt,fcntl
from zoneinfo import ZoneInfo
UTC=dt.timezone.utc
def iso(t):
    return t.astimezone(UTC).strftime("%Y-%m-%dT%H:%M:%S.%fZ")
def monday(t=None):
    local=(t or dt.datetime.now(UTC)).astimezone(ZoneInfo("Europe/Vilnius"))
    due=(local-dt.timedelta(days=local.weekday())).replace(hour=8,minute=0,second=0,microsecond=0)
    return iso(due-dt.timedelta(days=7) if local<due else due)
@contextlib.contextmanager
def tx(c):
    try:
        c.execute('begin immediate')
        yield
        c.execute('commit')
    except BaseException:
        if c.in_transaction:c.rollback()
        raise
def amount(n):
    return f"{n//100}.{n%100:02d}"
def pages(c,pending):
    if pending is not None:
        for i in range(0,len(pending),500):
            yield pending[i:i+500]
        return
    after=0
    while True:
        ids=[i for i, in c.execute("""select client_id from (
            select distinct client_id from orders where invoice_id is null and status='arrived'
              and client_id>? order by client_id limit 500)
            union select client_id from (
            select distinct client_id from invoices where paid_at is null and client_id>?
              order by client_id limit 500) order by client_id limit 500""",(after,after))]
        if not ids:break
        yield ids
        if len(ids)<500:break
        after=ids[-1]

def issue(c,group):
    count=paid=opened=collected=0
    with tx(c):
        for cid in group:
            balance=c.execute('select balance_cents from clients where id=?',(cid,)).fetchone()[0]
            ready="client_id=? and status='arrived' and invoice_id is null"
            try:
                total,lines=c.execute('select sum(amount_cents),count(*) from orders where '+ready,(cid,)).fetchone()
            except sqlite3.OperationalError as ex:
                if 'integer overflow' in str(ex):raise OverflowError(cid)
                raise
            if lines:
                inv=c.execute('select coalesce(max(id),0)+1 from invoices').fetchone()[0]
                c.execute('insert into invoices(id,client_id,number,issued_at,total_cents) values(?,?,?,?,?)',
                        (inv,cid,'INV-'+str(inv),iso(dt.datetime.now(UTC)),total))
                if c.execute('update orders set invoice_id=? where '+ready,(inv,cid)).rowcount!=lines:
                    raise RuntimeError("link mismatch")
                count+=1
            old=balance
            while balance:
                bill=c.execute('select id,total_cents from invoices where paid_at is null and client_id=? order by issued_at,id limit 1',(cid,)).fetchone()
                if not bill or bill[1]>balance:break
                number,cost=bill
                paid+=1;collected+=cost;balance-=cost
                c.execute("""insert into wallet_entries(client_id,kind,delta_cents,balance_after_cents,invoice_id)
                     values(?,'settlement',?,?,?)""",(cid,-cost,balance,number))
                if c.execute("update invoices set paid_at=? where id=? and paid_at is null",
                             (iso(dt.datetime.now(UTC)),number)).rowcount!=1:raise RuntimeError("payment mismatch")
            if old!=balance:c.execute('update clients set balance_cents=? where id=?',(balance,cid))
            opened+=c.execute('select count(*) from invoices where client_id=? and paid_at is null',(cid,)).fetchone()[0]
    return (count,paid,opened,collected)
def embedded_week(scheduled=True,group=100,clock=None,interrupt=0):
    # File descriptor lifetime is the scheduler lease. The API uses the SQLite
    # writer lock, never this lease. Each group commits its own complete invoices.
    with open(str(FILE)+".lease","a") as lease,contextlib.closing(db()) as c:
        if scheduled:
            try:fcntl.flock(lease,fcntl.LOCK_EX|fcntl.LOCK_NB)
            except BlockingIOError:return None
        due=monday(clock)
        row=c.execute("select pending from billing_runs where due_at=?",(due,)).fetchone() if scheduled else None
        pending=json.loads(row[0]) if row else None
        if pending==[]:return None
        failures=[];total=[0]*4;clients=groups=0
        def apply(ids):
            nonlocal groups
            try:result=issue(c,ids)
            except (OverflowError,sqlite3.IntegrityError):
                if len(ids)>1:
                    for cid in ids:apply([cid])
                else:failures.extend(ids)
                return
            for i,n in enumerate(result):total[i]+=n
            groups+=1
            if interrupt and groups==interrupt:raise InterruptedError("after group")
            if os.environ.get("YIELD_US"):time.sleep(int(os.environ["YIELD_US"])/1e6)
        for page in pages(c,pending):
            clients+=len(page)
            for i in range(0,len(page),group):apply(page[i:i+group])
        if scheduled:
            with tx(c):
                c.execute("insert into billing_runs values(?,?) on conflict(due_at) do update set pending=excluded.pending",
                         (due,json.dumps(failures,separators=(',',':'))))
        return dict(clients=clients,issued=total[0],paid=total[1],open=total[2],failed=len(failures),collected=amount(total[3]))
def pg_command(scheduled=True,group=100):
    prefix=["bash","stack","exec","-T"]
    if os.getenv("INDEX_BILL")=="1":
        prefix+=["-e","PGOPTIONS=-c enable_seqscan=off"]
    prefix+=["app","php"]
    if scheduled and group!=100:
        assert group in (1,10,20,25,50,200,250,500)
        file="/tmp/tpe-week-"+str(group)+".php"
        php=(HERE.parent/"app/Billing/WeeklyRun.php").read_text()
        assert 'WALLETS_PER_TRANSACTION = 100;' in php
        stack("exec","-T","app","sh","-c","cat >"+file,data=php.replace('WALLETS_PER_TRANSACTION = 100;',f'WALLETS_PER_TRANSACTION = {group};'))
        prefix+=["-d","auto_prepend_file="+file]
    return prefix+["artisan","invoices:generate","--json"]+(["--if-due"] if scheduled else [])
def bill(mode,scheduled=True,group=100):
    if mode=="E":return embedded_week(scheduled,group if scheduled else 500)
    response=cmd(pg_command(scheduled,group))
    return json.loads(response) if response else None
def reconcile(mode):
    if mode!="E":
        assert "reconcile" in stack("exec","-T","app","php","artisan","billing:reconcile")
        return
    with contextlib.closing(db()) as c:
        c.execute("begin")
        assert c.execute("pragma integrity_check").fetchall()==[("ok",)]
        assert not c.execute("pragma foreign_key_check").fetchall()
        checks=[
          """select id from (select id,balance_after_cents b,sum(delta_cents) over
          (partition by client_id order by id rows unbounded preceding) s from wallet_entries) where b!=s""",
          """select id from clients c where balance_cents<>coalesce((select balance_after_cents from wallet_entries
          where client_id=c.id order by id desc limit 1),0)""",
          """select id from invoices i where total_cents is not (select sum(amount_cents) from orders where invoice_id=i.id)""",
          """select i.id from invoices i left join wallet_entries w on w.invoice_id=i.id
          where (paid_at is null)<>(w.id is null) or delta_cents<>-total_cents"""]
        for query in checks:
            if c.execute(query+" limit 1").fetchone():raise ValueError(query)
if __name__=="__main__":
    mode,what=sys.argv[1:3]
    if what=="reconcile":reconcile(mode);print("Reconciled")
    elif what in ("manual","due"):
        result=bill(mode,what=="due",int(sys.argv[3]) if len(sys.argv)>3 else 100)
        if result:
            print(json.dumps(result,separators=(',',':')))
            sys.exit(int(bool(result["failed"])))
    else:raise SystemExit("use due, manual or reconcile")
