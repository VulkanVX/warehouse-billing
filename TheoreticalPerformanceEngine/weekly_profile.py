"""Instrument the original historical workload on a disposable project only."""
from core_history import *
from metrics import cg,container,diff
import threading
def sample():
    values=sql("""SELECT clock_timestamp(),pg_wal_lsn_diff(pg_current_wal_insert_lsn(),'0/0')::bigint,
        w.wal_write,w.wal_sync,round(w.wal_sync_time*1000),round(w.wal_write_time*1000),
        c.num_timed,c.num_requested,c.buffers_written,c.write_time,c.sync_time,
        d.blks_read,d.blks_hit,d.temp_bytes,d.deadlocks,d.xact_commit,d.xact_rollback,
        (SELECT coalesce(max(id),0) FROM invoices), w.wal_fpi,
        (SELECT count(*) FROM pg_stat_activity WHERE wait_event_type='Lock' and datname=current_database())
        FROM pg_stat_wal w,pg_stat_checkpointer c,pg_stat_database d WHERE d.datname=current_database();""").split('|')
    names='ts lsn wal_write wal_sync sync_us write_us timed requested buffers ck_write_ms ck_sync_ms blks_read blks_hit temp_bytes deadlocks commits rollbacks last_id fpi blocked'.split()
    return dict(zip(names,[values[0]]+[int(float(x)) for x in values[1:]],strict=True))
class Trace:
    def __init__(self,mode,target,command):
        self.target=target
        self.command=command
        self.stop=threading.Event()
        self.thread=threading.Thread(target=self.monitor,daemon=True)
        self.groups={k:cg(k) for k in (['db','app']+(['r'] if mode=='R' else []))}
    def services(self):
        return {k:container(c) for k,c in self.groups.items()}
    def monitor(self):
        with (self.target/"progress.jsonl").open("w") as out:
            while not self.stop.wait(2):
                entry=dict(ns=time.monotonic_ns(),db=sample(),load=os.getloadavg(),io=Path("/proc/pressure/io").read_text().splitlines(),
                    service=self.services())
                print(json.dumps(entry),file=out,flush=True)
    def begin(self):
        sql("select pg_stat_statements_reset();")
        self.config=sql("""select name,setting from pg_settings where name in
          ('fsync','synchronous_commit','full_page_writes','wal_sync_method','transaction_isolation','autovacuum','max_wal_size','shared_buffers','checkpoint_timeout','wal_compression','max_parallel_workers_per_gather') order by 1;""")
        self.before=sample()
        self.pre=self.services()
        self.thread.start()
    def finish(self,start,duration):
        self.stop.set()
        self.thread.join()
        usage={k:diff(self.pre[k],v) for k,v in self.services().items()}
        end=sample()
        queries=sql("""SELECT json_agg(q) FROM (select queryid, toplevel,calls,round(total_exec_time::numeric,3) as ms,
           round(max_exec_time::numeric,3) as max_ms, rows, shared_blks_hit,shared_blks_read,shared_blks_dirtied,
           shared_blks_written,temp_blks_written,wal_bytes,left(regexp_replace(query,'[[:space:]]+',' ','g'),175) as sql
           from pg_stat_statements where dbid=(select oid from pg_database where datname=current_database())
           order by total_exec_time desc limit 60)q;""")
        (self.target/'queries.json').write_text(queries)
        t0=time.monotonic()
        sql("checkpoint;")
        drain=time.monotonic()-t0
        data=dict(start_ns=start,weekly=duration,checkpoint=drain,command=self.command,before=self.before,after=end,
                  counters={k:end[k]-self.before[k] for k in end if k!='ts'},usage=usage,settings=self.config)
        (self.target/'recorded.json').write_text(json.dumps(data,indent=2))
        print(self.target.name,'weekly',duration,'drain',drain,usage,flush=True)
if __name__=="__main__":
    from weekly_integrity import guard
    guard()
    if not (HOME/"runtime").is_file() or not sys.argv[1:]:
        sys.exit("Run bash stack runtime on an idle, disposable TPE lab and supply R:name:base or R:name:fast")
    pin(distribution()[0])
    try:
        for i,item in enumerate(sys.argv[1:]):
            mode,name,variant=item.split(':')
            if not name.isalnum() or mode not in ('A','R') or variant not in ('base','fast','one','two','three','four','five'):
                raise ValueError(item)
            target=OUT/name
            target.mkdir(exist_ok=False)
            if i:
                stack('restart','app','r')
                time.sleep(2)
                pin(distribution()[0])
            command=list(orig.WEEKLY)
            if variant=='fast':command[2:2]=['-e','TPE_WEEKLY=1']
            if variant in ('one','two','three','four','five'):
                width=('one','two','three','four','five').index(variant)+1
                command[2:2]=['-e','TPE_WEEKLY=1','-e',f'TPE_WEEKLY_WORKERS={width}']
            run(mode,target=target,command=command,observer=Trace(mode,target,command))
    finally:pin(sorted(os.sched_getaffinity(0)))
