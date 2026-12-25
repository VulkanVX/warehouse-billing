"""Black box test. Only use fresh disposable demos on loopback."""
import sys,re,os,json
from pathlib import Path
from playwright.sync_api import sync_playwright,expect
dest=Path(os.environ.get("UI_OUTPUT","screenshots"))
dest.mkdir(parents=True,exist_ok=True)
with sync_playwright() as pw:
    browser=pw.chromium.launch(headless=True,**({"executable_path":os.environ["CHROME"]} if os.getenv("CHROME") else {}))
    for mode,port in zip(("traditional","optimized"),sys.argv[1:],strict=True):
        if not re.fullmatch(r"[0-9]{1,5}(/tpe)?",port):
            raise ValueError("Use the numeric loopback port, optionally followed by /tpe")
        url=f"http://127.0.0.1:{port}/"
        p=browser.new_page(viewport={"width":1440,"height":920})
        p.set_default_timeout(12000)
        problems=[]
        p.on("pageerror",lambda e:problems.append(str(e)))
        def button(name):return p.get_by_role("button",name=name,exact=isinstance(name,str))
        def shot(name):p.screenshot(path=str(dest/(mode+"-"+name+".png")))
        def esc():p.keyboard.press("Escape")
        def inspect(text):
            button(re.compile("^Inspect backend")).click()
            dialog=p.get_by_role("dialog")
            expect(dialog).to_contain_text(text)
            return dialog
        try:
            p.goto(url)
            expect(p.locator("#status")).to_have_text("Live · PostgreSQL")
            p.locator('#what-tpe').click()
            guide=p.locator('#tpe-guide')
            expect(guide).to_contain_text('Theoretical Performance Engine')
            for index in range(5):
                tab=guide.locator('nav button').nth(index)
                tab.click()
                expect(tab).to_have_attribute('aria-pressed','true')
            expect(guide.locator('.decision')).to_have_count(6)
            esc()
            badge=p.locator("#stack-badge")
            expect(badge).to_have_attribute("data-stack",mode)
            expect(badge).to_have_text("Traditional" if mode=="traditional" else "TPE · Optimized")
            for width in (320,390,760,1024,1440):
                p.set_viewport_size({"width":width,"height":920})
                expect(badge).to_be_in_viewport()
                assert p.evaluate("document.documentElement.scrollWidth <= innerWidth")
                assert badge.evaluate("e=>e.scrollWidth<=e.clientWidth+1")
                if width in (390,1440):shot(str(width))
            badge.click()
            expect(p.get_by_role("dialog")).to_contain_text("PostgreSQL")
            shot("details");esc()
            button("Bill now").click()
            expect(p.locator("#result")).to_contain_text("3 invoices created")
            with p.expect_response(url+"play") as watch:button("Add money").click()
            document=watch.value.json()
            trace=json.dumps(document["trace"],ensure_ascii=False)
            assert ("TPE · resident Laravel worker" in trace)==(mode=="optimized")
            assert "COMMIT" in trace and "UPDATE invoices" in trace
            d=inspect("5 rows changed")
            expect(d).to_contain_text("COMMIT")
            shot("payment");esc()
            button(re.compile("^Send again")).click()
            inspect("0 rows changed");esc()
            button("Offline demo").click()
            frame=p.frame_locator('#offline-view iframe')
            expect(frame.locator('#tour-progress')).to_have_attribute('aria-valuetext','Step 1 of 12')
            expect(frame.locator('#stack-badge')).to_be_hidden()
            expect(frame.locator('#stack-toggle button')).to_have_count(2)
            frame.locator('#walk').click()
            frame.locator('#jump').select_option(index=60)
            expect(frame.locator('#events [aria-current]')).to_be_in_viewport()
            frame.locator('#live-demo').click()
            expect(badge).to_be_visible()
            expect(p.locator("#status")).to_have_text("Live · PostgreSQL")
            assert not problems,problems
            p.locator("#options").click();p.locator("#stop").click()
            expect(p.locator('#status')).to_have_text('Closed')
            print(mode,"passed: real worker, responsive badge, breakdown, settlement, replay, tours and session close",flush=True)
        except Exception:
            shot('failure')
            raise
        finally:p.close()
    browser.close()
