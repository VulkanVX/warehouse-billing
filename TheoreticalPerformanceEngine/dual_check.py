"""Only stop and restart our own fresh Compose demo pair. Never target a user's running stack."""
from pathlib import Path
import subprocess as sp,os,sys,re,time,json,urllib.request
from playwright.sync_api import sync_playwright,expect
root=Path(__file__).resolve().parent.parent
project=sys.argv[1]
if not __debug__ or not re.fullmatch('wb-week-ui[a-z0-9-]*',project):
    raise ValueError("Use a fresh wb-week-ui project with assertions enabled")
dest=Path(os.environ.get("UI_OUTPUT","screenshots"))
dest.mkdir(parents=True,exist_ok=True)
url={"demo":"http://127.0.0.1:8090/","tpe-demo":"http://127.0.0.1:8090/tpe/"}
def dc(*args):
    return sp.check_output(['docker','compose','-p',project,'-f','compose.dual.yaml',*args],text=True,cwd=root).strip()
def ready(key):
    for _ in range(60):
        try:
            with urllib.request.urlopen(url[key]+"ready?stack=1",timeout=1) as r:
                if json.load(r)['stack']==("traditional" if key=='demo' else 'optimized'):return
        except OSError:pass
        time.sleep(.25)
    raise RuntimeError("Unavailable "+key)
assert dc('port','gateway','8090')=='127.0.0.1:8090'
for svc in url:
    cid=dc('ps','-q',svc)
    assert cid
    home=sp.check_output(["docker","inspect","-f",'{{index .Config.Labels "com.docker.compose.project.working_dir"}}',cid],text=True)
    assert Path(home.strip()).resolve()==root
    ready(svc)

with sync_playwright() as pw:
    browser=pw.chromium.launch(headless=True,**({"executable_path":os.environ["CHROME"]} if os.getenv("CHROME") else {}))
    p=browser.new_page(viewport={"width":1440,"height":920})
    p.set_default_timeout(12000)
    errors=[];sent=[]
    p.on("pageerror",lambda e: errors.append(str(e)))
    def observe(req):
        if req.url.startswith("http"):sent.append((req.url,req.method,req.post_data or ""))
    p.on("request",observe)
    def shot(name):p.screenshot(path=str(dest/(name+".png")))
    def sel(frame,mode):return frame.locator(f'#stack-toggle button[data-stack="{mode}"]')
    def live(svc):
        expect(p).to_have_url(re.compile('^'+re.escape(url[svc])+'(?:#.*)?$'),timeout=25000)
        expect(p.locator('#status')).to_have_text("Live · PostgreSQL",timeout=20000)
        expect(p.locator('#stack-badge')).to_have_attribute('data-stack',"traditional" if svc=='demo' else 'optimized')
        assert len(p.context.pages)==1
    try:
        p.goto((root/"demo/index.html").as_uri())
        expect(p.locator('#tour-progress')).to_have_attribute('aria-valuetext','Step 1 of 12')
        for w in (320,390,760,1024,1440):
            p.set_viewport_size({'width':w,'height':910})
            for mode in ('traditional','optimized'):expect(sel(p,mode)).to_be_in_viewport()
            assert p.evaluate("document.documentElement.scrollWidth <= innerWidth")
            if w in (390,1440):shot(f"standalone-{w}")
        assert not sent
        sel(p,'optimized').click();live('tpe-demo');shot("tpe")
        sel(p,'traditional').click();live('demo');shot("traditional")
        first_wallet=p.locator('#clients tr[data-client="1"]')
        expect(first_wallet).to_contain_text('100.00')
        p.locator('#who').select_option(value='1')
        p.locator('#amount').fill('5.00')
        with p.expect_response(url['demo']+'play') as debit:
            p.locator('#p-charge').click()
        assert debit.value.json()['reply']['body']['balance']=='95.00'
        expect(first_wallet).to_contain_text('95.00')
        sel(p,'optimized').click();live('tpe-demo')
        expect(first_wallet).to_contain_text('100.00')
        print("PASS Traditional 100 to 95 EUR, then fresh TPE wallet at 100 EUR",flush=True)
        with p.expect_response(url['tpe-demo']+'play') as watch:p.locator('#p-bill').click()
        expect(p.locator('#result')).to_contain_text('3 invoices created')
        with p.expect_response(url['tpe-demo']+'play') as watch:p.get_by_role('button',name='Add money',exact=True).click()
        assert 'resident Laravel worker' in json.dumps(watch.value.json())
        prev=len(sent)
        print("PASS file offline, both choices visible, manual switches, TPE payment",flush=True)
        peer=sel(p,'traditional')
        expect(peer).to_have_attribute('data-ready','true',timeout=17000)
        dc("stop","demo")
        expect(peer).to_have_attribute('data-ready','false',timeout=22000)
        expect(p.locator('#stack-notice')).to_contain_text('Staying on TPE')
        live("tpe-demo")
        dc("start","demo");ready("demo")
        expect(peer).to_have_attribute('data-ready','true',timeout=17000)
        assert not any(u.endswith('/start') for u,m,d in sent[prev:])
        print("PASS inactive service stopped and restored with the active warehouse preserved",flush=True)
        dc("stop","tpe-demo")
        live("demo")
        expect(p.locator("#stack-notice")).to_contain_text("went offline")
        assert not any('"do":"http"' in data or '"do":"twice"' in data for _,_,data in sent[prev:])
        shot("failover")
        p.goto(url['tpe-demo'])
        live('demo')
        expect(p.locator('#stack-notice')).to_contain_text('went offline')
        print("PASS TPE stopped, Traditional takes over in one tab, no payment replay",flush=True)
        dc("start","tpe-demo");ready("tpe-demo")
        dc("stop","demo")
        live("tpe-demo")
        expect(p.locator("#stack-notice")).to_contain_text("went offline")
        shot("reverse")
        dc("stop","tpe-demo")
        f=p.frame_locator('#offline-view[data-fallback] iframe')
        expect(f.locator('#stack-notice')).to_contain_text('went offline',timeout=30000)
        expect(f.locator('#p-bill')).to_be_visible()
        before=len(sent)
        f.locator('#p-bill').click()
        expect(f.locator('#result')).to_contain_text('3 invoices created')
        assert not any(m=='POST' and u.endswith('/play') for u,m,_ in sent[before:])
        shot("simulation")
        probe=browser.new_page()
        probe.goto(url['demo'])
        expect(probe.locator('#stack-notice')).to_contain_text('fresh simulation',timeout=12000)
        assert probe.request.post(url['demo']+'play',data={}).status in (502,503,504)
        probe.close()
        print("PASS reverse failover, both down, bill in fresh local simulation",flush=True)
        dc("start","tpe-demo");ready("tpe-demo")
        sel(f,'optimized').click()
        expect(p.locator('#offline-view[data-fallback]')).to_have_count(0,timeout=14000)
        live('tpe-demo')
        p.locator('#options').click();p.locator('#stop').click()
        expect(p.locator('#status')).to_have_text('Closed')
        assert not errors,errors
        print("PASS explicit recovery from simulation to same origin and session cleanup",flush=True)
    except BaseException:
        print("errors",errors,"last request paths",[(u,m) for u,m,d in sent[-8:]],flush=True)
        shot('failure')
        raise
    finally:
        browser.close()
        dc("start","demo","tpe-demo")
