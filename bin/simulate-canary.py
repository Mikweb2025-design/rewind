#!/usr/bin/env python3
"""Decoy files (tripwires) end to end on a TEST account. Run on a test instance only.
A: ransomware encrypts only a decoy (encrypted copy "<decoy>.locked") -> the device is frozen at once, the rewind removes the copy
B: ransomware overwrites a decoy in place -> frozen, the rewind brings the original content back
C: the owner deletes a decoy in the web interface -> only a warning, the decoy is back at once, nothing frozen
Usage: simulate-canary.py [--user alice]"""
import argparse, hashlib, os, subprocess, sys, time
sys.path.insert(0, os.path.dirname(__file__))
from lib_nc import Client

ap = argparse.ArgumentParser()
ap.add_argument('--user', default='alice')
a = ap.parse_args()
c = Client(a.user, os.environ.get('NC_PASS', 'alice-test-pw-123'), ua='RewindCanarySim/1.0')
CONTAINER = os.environ.get('NC_CONTAINER', 'nc-rewind')
PDF = '!Rewind-canary (do not edit).pdf'
DOCX = '!Rewind-canary (do not edit).docx'
BROWSER = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36'
sha = lambda b: hashlib.sha256(b or b'').hexdigest()
fails = []


def occ(*args):
    return subprocess.run(['docker', 'exec', '-u', 'www-data', CONTAINER, 'php', 'occ', *args], capture_output=True, text=True).stdout


def check(cond, msg):
    print(('  ok   ' if cond else '  FAIL ') + msg)
    if not cond:
        fails.append(msg)


def encrypt(data):
    return subprocess.run(['openssl', 'enc', '-aes-256-cbc', '-salt', '-pbkdf2', '-pass', 'pass:attacker'], input=data, capture_output=True).stdout


def status():
    st, s = c.api('GET', '/api/status')
    assert st == 200, s
    return s


def latest_incident():
    s = status()
    return s, (s['incidents'][0] if s['incidents'] else None)


def reset():
    c.api('POST', '/api/unfreeze', {})
    s = status()  # also places missing decoys
    for i in s['incidents']:
        c.api('POST', f"/api/incident/{i['id']}/dismiss", {})


occ('config:app:set', 'rewind', 'mode', '--value=client')
occ('config:app:set', 'rewind', 'canary', '--value=1', '--type=boolean')
reset()
time.sleep(1)
orig_pdf, orig_docx = c.get(PDF), c.get('Documents/' + DOCX)
check(orig_pdf is not None and orig_pdf.startswith(b'%PDF'), 'decoy pdf placed in the root')
check(orig_docx is not None and orig_docx.startswith(b'PK\x03\x04'), 'decoy docx placed in Documents')
if orig_pdf is None or orig_docx is None:
    sys.exit(1)

print('--- A: encrypted copy of a single decoy ---')
time.sleep(2)
T = int(time.time())
time.sleep(1)
t0 = time.time()
s1 = c.put(PDF + '.locked', encrypt(orig_pdf))
s2 = c.delete(PDF)
s3 = c.put('after-attack.txt', 'x')
print(f'  PUT copy {s1}, DELETE decoy {s2}, next write {s3} ({time.time() - t0:.1f}s)')
check(s1 in (201, 204), 'the encrypted copy itself is written (it is what trips the wire)')
check(s2 == 403 and s3 == 403, 'the device is frozen at once: deleting the decoy and the next write are refused')
s, inc = latest_incident()
check(s['frozen'], 'account reports frozen')
check(inc is not None and 'canary' in inc['reasons'] and inc['score'] == 100, f"incident with reason canary, score 100 ({inc and {k: inc[k] for k in ('score', 'status', 'reasons', 'files')}})")
check(inc is not None and inc['files'] <= 2, 'no volume needed: 1-2 changes')
st, pv = c.api('POST', '/api/rewind/preview', {'folder': '/', 'ts': T})
print('  preview', pv.get('counts'), 'problems', pv.get('problems'))
check(st == 200 and pv['problems'] == 0 and pv['counts']['trash'] == 1 and pv['total'] == 1, 'preview: only the encrypted copy goes to the trash, no decoy noise')
st, r = c.api('POST', '/api/rewind', {'folder': '/', 'ts': inc['started'] - 1, 'incident': inc['id']})
check(st == 200 and r['status'] == 'done', f'rewind {r.get("status")}')
check(c.get(PDF + '.locked') is None and sha(c.get(PDF)) == sha(orig_pdf), 'copy gone, decoy untouched')
st, act = c.api('GET', '/api/activity?days=1')
paths = [p for it in act['items'] for p in it['sample']]
check(not any(p.endswith(DOCX) for p in paths), 'untripped decoys are hidden from the activity view')
reset()

print('--- B: decoy overwritten in place ---')
time.sleep(2)
T2 = int(time.time())
time.sleep(1)
s1 = c.put('Documents/' + DOCX, encrypt(orig_docx))
s2 = c.put('Documents/next.docx', b'PK\x03\x04' + os.urandom(2000))
print(f'  PUT over decoy {s1}, next write {s2}')
check(s1 in (201, 204) and s2 == 403, 'frozen right after the overwrite')
s, inc = latest_incident()
check(inc is not None and 'canary' in inc['reasons'], 'incident with reason canary')
st, r = c.api('POST', '/api/rewind', {'folder': '/Documents', 'ts': inc['started'] - 1, 'incident': inc['id']})
check(st == 200 and r['status'] == 'done' and r['done'] >= 1, f'rewind {r.get("status")} {r.get("counts")}')
check(sha(c.get('Documents/' + DOCX)) == sha(orig_docx), 'original decoy content is back (from its version)')
reset()

print('--- C: owner deletes a decoy in the web interface ---')
time.sleep(1)
st, _ = c.req('DELETE', c.dav(PDF), headers={'User-Agent': BROWSER})
check(st == 204, f'delete allowed ({st})')
s, inc = latest_incident()
check(not s['frozen'], 'nothing frozen')
check(inc is not None and inc['reasons'] == ['canary_touched'] and inc['status'] == 'open', f"warning only ({inc and {k: inc[k] for k in ('score', 'status', 'reasons')}})")
check(c.get(PDF) is not None, 'the decoy is back at once')
check(c.put('after-web-delete.txt', 'ok') in (201, 204), 'writing still works')
reset()
c.delete('after-web-delete.txt')

print('ALL OK' if not fails else f'{len(fails)} FAILED: {fails}')
sys.exit(1 if fails else 0)
