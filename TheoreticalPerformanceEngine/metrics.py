from lab import *
import platform,resource
def topology():
    ccd=collections.defaultdict(dict)
    for i in sorted(os.sched_getaffinity(0)):
        prefix=Path(f"/sys/devices/system/cpu/cpu{i}")
        domain=(prefix/"cache/index3/shared_cpu_list").read_text().strip()
        core=(prefix/"topology/thread_siblings_list").read_text().strip()
        ccd[domain].setdefault(core,[]).append(i)
    return list(ccd.values())
def cores():
    return [[v[0] for v in group.values()] for group in topology()]
def names(xs):
    return ','.join(map(str,xs))
def distribution():
    cc=cores()
    if len(cc)>1 and len(cc[1])>=2:return cc[0],cc[1][:4]
    xs=cc[0]
    return (xs[:-1] or xs),xs[-1:]
def profile(name=None):
    service,client=distribution()
    allcores=sum(cores(),[])
    choices={'thread':service[:1],'ccd':service,'physical':allcores,'smt':sorted(os.sched_getaffinity(0))}
    return choices.get(name,service),client
def cg(service):
    cid=stack("ps","-q",service)
    pid=cmd(["docker","inspect","-f","{{.State.Pid}}",cid])
    path=Path("/sys/fs/cgroup"+Path(f"/proc/{pid}/cgroup").read_text().strip().split(':')[-1])
    return path
def pin(cpus):
    services=["app","b","db"]
    if (HOME/"runtime").exists():services+=["r","s"]
    ids=[stack("ps","-q",s) for s in services]
    assert all(len(i)==64 for i in ids)
    cmd(["docker","update","--cpuset-cpus",names(cpus),*ids])
def envinfo():
    sh="""date -u; uname -a; systemd-detect-virt; grep -m1 'model name' /proc/cpuinfo; lscpu -e=CPU,SOCKET,CORE,NODE,CACHE; free -h
    findmnt -T . -no SOURCE,FSTYPE; lsblk -dno NAME,MODEL|grep nvme;docker version --format '{{.Server.Version}}';docker compose version
    dpkg-query -W libcurl4-openssl-dev libpq-dev libsqlite3-0 libssl-dev g++ cmake; uptime;cat /proc/sys/kernel/perf_event_paranoid; perf stat -e cycles,instructions true || :"""
    p=sp.run(["bash","-c",sh],stdout=sp.PIPE,stderr=sp.STDOUT,text=True)
    (OUT/"hardware.txt").write_text(p.stdout+"\n"+sql("""select version();select name,setting from pg_settings
        where name in ('fsync','synchronous_commit','full_page_writes','shared_buffers','transaction_isolation','wal_sync_method','max_connections','checkpoint_timeout','wal_compression') order by 1;""")+"\n"+str(profile()))
def native(pid):
    d=Path("/proc")/str(pid)
    stat=(d/"stat").read_text().split()
    rss=int(stat[23])*os.sysconf('SC_PAGE_SIZE')
    io=dict(line.split(": ") for line in (d/"io").read_text().splitlines())
    ctx=mig=0
    for f in (d/"task").glob('*/sched'):
        try:
            for l in f.read_text().splitlines():
                if l.startswith('se.nr_migrations'):mig+=int(l.split(':')[1])
                if l.startswith('nr_switches'):ctx+=int(l.split(':')[1])
        except FileNotFoundError:pass
    return dict(cpu_us=(int(stat[13])+int(stat[14]))*1000000/os.sysconf("SC_CLK_TCK"),rss_bytes=rss,wbytes=int(io['write_bytes']),migrations=mig,ctx=ctx)
def container(d):
    mem=dict(line.split() for line in (d/"memory.stat").read_text().splitlines())
    w=sum(int(k.split('=')[1]) for l in (d/"io.stat").read_text().splitlines() for k in l.split() if k.startswith('wbytes='))
    return dict(cpu_us=int((d/"cpu.stat").read_text().split()[1]),anon_bytes=int(mem['anon']),wbytes=w)
def pgwal():
    return [int(x) for x in sql("""select pg_wal_lsn_diff(pg_current_wal_insert_lsn(),'0/0')::bigint,
     wal_write,wal_sync,round(wal_sync_time*1000),round(wal_write_time*1000) from pg_stat_wal;""").split('|')]
def diff(a,b):
    return {k:b[k] if k in ['rss_bytes','anon_bytes'] else b[k]-v for k,v in a.items()}
class Meter:
    def __init__(self,mode,p):
        self.pg=mode in ('A','B','C','D','X','R','S')
        self.p=p
        self.groups={}
        if self.pg:self.groups['db']=cg('db')
        if self.pg and mode!='D':
            self.groups['php']=cg(mode.lower() if mode in ('B','R','S') else 'app')
            if mode in ('B','R','S'):self.groups['billing']=cg('app')
    def snap(self):
        data={k:container(d) for k,d in self.groups.items()}
        if self.p:data['native']=native(self.p.pid)
        return data
    def begin(self):
        if self.pg:self.wal=pgwal()
        self.before=self.snap()
        self.load=os.getloadavg()
    def end(self,count):
        after=self.snap()
        result={k:diff(v,after[k]) for k,v in self.before.items()}
        result['total_cpu_us_per_request']=sum(v['cpu_us'] for v in result.values())/max(1,count)
        result['load']=self.load
        if self.pg:
            result['pg_wal']=dict(zip(['bytes','writes','syncs','sync_us','write_us'],[n-o for n,o in zip(pgwal(),self.wal)]))
        return result
