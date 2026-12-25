"""Recheck the supplied result bundle without access to the build machine."""
from pathlib import Path
import json,sys,csv,hashlib,collections
root=Path(sys.argv[1])
def read(k):return json.loads((root/k).read_text())
def require(ok,where):
    if not ok:raise ValueError(where)
def file_sha(p):
    with open(p,"rb") as f:return hashlib.file_digest(f,"sha256").hexdigest()
if (root/"SHA256SUMS").exists():
    for line in (root/"SHA256SUMS").read_text().splitlines():
        digest,k=line.split("  ",1);require(file_sha(root/k)==digest,k)
original=read("historical/summary.json")
require(original["verified_after_restart"] and original["weekly"]["issued"]==150000,"historic")
checks=0
for folder in ["curve","tuning","decision","peak","variants","layers","extended","final"]:
    for file in sorted((root/folder).glob("*.json")):
        v=json.loads(file.read_text())
        if "spec" not in v:continue
        issued=completed=new=errors=0
        with file.with_suffix(".tsv").open() as f:
            for r in csv.DictReader(f,delimiter="\t"):
                if int(r["index"])<0:continue
                issued+=1
                if int(r["status"]) and int(r["error"])==0:completed+=1
                if int(r["error"])!=0 or int(r["status"])!=(409 if r['kind']=='reject' else 200):errors+=1
                if int(r["status"])!=200 or r['kind']!='charge':continue
                new+=1
                require(json.loads(r["body"])["client_id"]==int(r["client"]),file)
                require(int(r["send"])>=int(r["due"]) and int(r["end"])>=int(r["send"]),file)
        require((issued,completed,new,errors)==(v["offered"],v["completed"],v["scheduled"]["n"],v["errors"]),file)
        if folder=="decision":
            require(errors==0 and v["stable"],file)
            if v['billing']:
                require(v['billing']['summary']['issued']==10000,file)
        checks+=1
for mode in 'ABCXE':
    for k in ('idle','bill'):
        require(len(list((root/'decision').glob(f"{k}-*-{mode}.json")))==5,(mode,k))
if (root/"main/oracle-A.json").exists():
    ref=read('main/oracle-A.json')
    for m in 'BCXE':require(read(f'main/oracle-{m}.json')==ref,m)
if (root/'soak/summary.json').exists():
    s=read('soak/summary.json')
    require(s['counters']['offered']==30*28720 and len(s['windows'])==120,"soak minutes")
    ok=seen=0
    with (root/'soak/continuous.tsv').open() as f:
        for r in csv.DictReader(f,delimiter='\t'):
            if int(r["index"])>=0:seen+=1
            if int(r["status"])==200 and int(r["error"])==0:ok+=1
    require(seen==s['counters']['offered'] and ok==s['counters']['http_200_including_warmup'],"soak counts")
print("Checked",checks,"trial logs, five matched rounds, historical restart and available acknowledgment records.")
