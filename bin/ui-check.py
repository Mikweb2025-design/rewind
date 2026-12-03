#!/usr/bin/env python3
"""Browser check of the Security Center on a TEST instance (Playwright, headless Chromium): every tab renders in light/dark and at 390px,
no JS console errors, the radar canvas animates, the attack drill runs end to end, the lockdown dialog opens.
Usage: ui-check.py [--drill] [--shots DIR]   (env NC_URL, NC_USER, NC_PASS)"""
import os, sys, time
from playwright.sync_api import sync_playwright

URL = os.environ.get('NC_URL', 'http://localhost:8096')
USER, PW = os.environ.get('NC_USER', 'admin'), os.environ.get('NC_PASS', 'admin-test-pw-123')
SHOTS = sys.argv[sys.argv.index('--shots') + 1] if '--shots' in sys.argv else None
fails = 0
errors = []


def check(ok, msg):
    global fails
    print(('PASS ' if ok else 'FAIL ') + msg)
    fails += 0 if ok else 1


with sync_playwright() as p:
    b = p.chromium.launch()
    for scheme, size in [('light', (1280, 900)), ('dark', (1280, 900)), ('dark', (390, 844))]:
        ctx = b.new_context(viewport={'width': size[0], 'height': size[1]}, color_scheme=scheme)
        pg = ctx.new_page()
        pg.on('console', lambda m: errors.append(m.text) if m.type == 'error' else None)
        pg.on('pageerror', lambda e: errors.append(str(e)))
        pg.goto(URL + '/login')
        pg.fill('input[name=user]', USER)
        pg.fill('input[name=password]', PW)
        pg.click('button[type=submit]')
        pg.wait_for_url('**/apps/**', timeout=30000)
        pg.goto(URL + '/index.php/apps/rewind/')
        pg.wait_for_selector('.rw-hero', timeout=15000)
        tag = f'{scheme}-{size[0]}'
        check(pg.locator('.rw-tab').count() == 3, f'[{tag}] three tabs')
        pg.click('#rw-tab-security')
        pg.wait_for_selector('.rw-chk', timeout=15000)
        check(pg.locator('.rw-sec-gauge').count() >= 1 and pg.locator('.rw-chk').count() >= 5, f'[{tag}] score gauge and check cards')
        time.sleep(1.2)
        if SHOTS and tag == 'dark-1280':
            pg.screenshot(path=f'{SHOTS}/real-security.png', full_page=False)
        if size[0] == 390:
            check(pg.evaluate('document.documentElement.scrollWidth <= window.innerWidth + 1'), f'[{tag}] no horizontal scroll on the security tab')
        pg.click('#rw-tab-radar')
        pg.wait_for_selector('.rw-sec-radar canvas', timeout=15000)
        time.sleep(1.0)
        h1 = pg.evaluate("(function(){var c=document.querySelector('.rw-sec-radar canvas'); return c.toDataURL().length + ':' + c.toDataURL().slice(-80);})()")
        time.sleep(1.5)
        h2 = pg.evaluate("(function(){var c=document.querySelector('.rw-sec-radar canvas'); return c.toDataURL().length + ':' + c.toDataURL().slice(-80);})()")
        check(h1 != h2, f'[{tag}] the radar canvas animates')
        if size[0] == 390:
            check(pg.evaluate('document.documentElement.scrollWidth <= window.innerWidth + 1'), f'[{tag}] no horizontal scroll on the radar tab')
        pg.click('#rw-tab-protect')
        pg.wait_for_selector('#rw-machine', timeout=10000)
        if tag == 'dark-1280':
            pg.click('#rw-tab-security')
            pg.wait_for_selector('.rw-lock-card .rw-btn-danger')
            pg.click('.rw-lock-card .rw-btn-danger')
            pg.wait_for_selector('.rw-lock-list', timeout=10000)
            check(pg.locator('.rw-lock-list li').count() == 5, f'[{tag}] lockdown dialog lists what happens')
            if SHOTS:
                pg.screenshot(path=f'{SHOTS}/real-lockdown.png')
            pg.keyboard.press('Escape')
            if '--drill' in sys.argv:
                pg.wait_for_selector('.rw-adrill .rw-btn-go')
                pg.click('.rw-adrill .rw-btn-go')
                pg.wait_for_selector('.rw-ad-card', timeout=90000)
                txt = pg.inner_text('.rw-ad-card')
                check('12' in txt and pg.locator('.rw-ad-card.rw-lv-good').count() == 1, f'[{tag}] attack drill ran in the browser: ' + txt.replace('\n', ' | ')[:160])
                if SHOTS:
                    pg.locator('.rw-adrill').screenshot(path=f'{SHOTS}/real-drill.png')
                pg.click('.rw-tab >> nth=0')
            pg.goto(URL + '/settings/admin/rewind')
            pg.wait_for_selector('.rw-channels', timeout=15000)
            check(pg.locator('.rw-exfil').count() == 1 and pg.locator('.rw-integrity').count() == 1, f'[{tag}] admin page has exfil, channels and integrity')
            pg.click('.rw-integrity .primary')
            pg.wait_for_selector('.rw-ig-ok, .rw-ig-broken', timeout=60000)
            check(pg.locator('.rw-ig-ok').count() >= 1, f'[{tag}] verify integrity button reports OK')
        ctx.close()
    b.close()
real = [e for e in errors if 'favicon' not in e and 'Failed to load resource' not in e]
check(real == [], 'no JS console errors: ' + '; '.join(real[:4]))
print('FAILED' if fails else 'ALL OK')
sys.exit(1 if fails else 0)
