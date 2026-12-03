#!/usr/bin/env python3
"""Security Center end to end on a TEST instance (WebDAV + OCS + occ): lockdown (app passwords, sessions, links, frozen writes, only an
administrator lifts it), tamper-evident journal (occ rewind:verify catches a changed journal row and a changed chain record) and the
attack drill (occ rewind:drill-attack). Usage: scenario-security.py  (env NC_URL, NC_CONTAINER, NC_PASS, NC_DB)"""
import json, os, subprocess, sys, time, urllib.parse, urllib.request
sys.path.insert(0, os.path.dirname(__file__))
from lib_nc import Client

PW = os.environ.get('NC_PASS', 'alice-test-pw-123')
C = os.environ.get('NC_CONTAINER', 'nc-rewind')
DB = os.environ.get('NC_DB', '/var/www/html/data/nc.db')
fails = 0


def check(ok, msg):
    global fails
    print(('PASS ' if ok else 'FAIL ') + msg)
    fails += 0 if ok else 1


def occ(*a, env=None):
    cmd = ['docker', 'exec'] + sum([['-e', e] for e in (env or [])], []) + ['-u', 'www-data', C, 'php', 'occ', *a]
    r = subprocess.run(cmd, capture_output=True, text=True)
    return r.returncode, r.stdout + r.stderr


def sql(q):
    r = subprocess.run(['docker', 'exec', C, 'php', '-r', f'$d=new PDO("sqlite:{DB}"); $d->exec($argv[1]);', q], capture_output=True, text=True)
    return r.stdout + r.stderr


USER = f'ld{int(time.time())}'
occ('user:add', '--password-from-env', '--display-name=Lockdown Test', USER, env=['OC_PASS=' + PW])
occ('config:app:set', 'rewind', 'mode', '--value=client')
me = Client(USER, PW, ua='Mozilla/5.0 Firefox/130')
F = 'Lock'
me.mkcol(F)
for i in range(3):
    me.put(f'{F}/f{i}.txt', 'file %d' % i)


def ocs(client, method, path, data=None):
    body = urllib.parse.urlencode(data).encode() if data else None
    s, b = client.req(method, '/ocs/v2.php' + path + ('&' if '?' in path else '?') + 'format=json', body, {'Content-Type': 'application/x-www-form-urlencoded'} if body else None)
    try:
        return s, json.loads(b)['ocs']['data']
    except Exception:
        return s, None


# two app passwords and three public links (one with password)
apps = []
for n in range(2):
    s, d = ocs(me, 'GET', '/core/getapppassword')
    apps.append(d['apppassword'] if d else None)
check(all(apps), 'two app passwords created')
tok = Client(USER, apps[0], ua='DAV app')
check(tok.get(f'{F}/f0.txt') is not None, 'app password works before the lockdown')
links = []
for i in range(3):
    s, d = ocs(me, 'POST', '/apps/files_sharing/api/v1/shares', {'path': f'/{F}/f{i}.txt', 'shareType': 3, **({'password': 'Zx9!pass-strong-123'} if i == 2 else {})})
    links.append(d['url'] if d else None)
check(all(links), 'three public links created')
check(urllib.request.urlopen(links[0]).status == 200, 'public link works before the lockdown')

print('--- lockdown')
s, p = me.api('GET', '/api/lockdown')
check(s == 200 and p['appPasswords'] >= 2 and p['links'] == 3, f'dialog preview lists what happens: {p}')
s, r = me.api('POST', '/api/lockdown', {})
check(s == 200 and r['ok'] and r['links'] == 3 and r['tokens'] >= 2, f'lockdown ran: {r}')
check(tok.get(f'{F}/f0.txt') is None, 'the revoked app password no longer works')
try:
    code = urllib.request.urlopen(links[0]).status
except urllib.error.HTTPError as e:
    code = e.code
check(code == 404, f'public link is disabled (HTTP {code})')
check(me.put(f'{F}/new.txt', 'x') == 403, 'writes are frozen')
check(me.get(f'{F}/f1.txt') is not None, 'the owner can still read')
st = me.api('GET', '/api/status')[1]
check(st['lockdown'] is not None and st['frozen'], 'status shows the lockdown')
s, r = me.api('POST', '/api/unfreeze', {})
check(s == 403, 'the account owner cannot unfreeze a lockdown')
check(me.api('POST', '/api/lockdown', {})[0] == 409, 'a second lockdown is refused')
inc = [i for i in st['incidents'] if 'lockdown' in i['reasons']]
check(len(inc) == 1, 'an incident with reason lockdown was opened')
rc, out = occ('rewind:lockdown', USER, '--lift')
check(rc == 0 and 'lifted' in out, 'occ rewind:lockdown --lift: ' + out.strip())
check(me.put(f'{F}/new.txt', 'x') in (201, 204), 'writes work again after the lift')
s, r = me.api('POST', '/api/lockdown/recreate', {})
check(s == 200 and r['created'] == 2 and r['skipped'] == 1, f'links without password re-created, the protected one left to the owner: {r}')

print('--- tamper evident journal')
occ('rewind:verify')
rc, out = occ('rewind:verify')
check(rc == 0 and 'OK' in out, 'verify: intact')
rowid = sql_row = None
rc, jr = occ('rewind:verify', '--json')
seals = json.loads(jr)['seals']
check(seals['checked'] >= 1 and seals['ok'] >= 1, 'journal seals are checked: ' + json.dumps(seals))
first = subprocess.run(['docker', 'exec', C, 'php', '-r', f'$d=new PDO("sqlite:{DB}"); echo $d->query("select min(id) from oc_rw_journal where uid=\'{USER}\'")->fetchColumn();'], capture_output=True, text=True).stdout.strip()
orig = subprocess.run(['docker', 'exec', C, 'php', '-r', f'$d=new PDO("sqlite:{DB}"); echo $d->query("select path from oc_rw_journal where id={first}")->fetchColumn();'], capture_output=True, text=True).stdout
sql(f"update oc_rw_journal set path='/tampered' where id={first}")
rc, out = occ('rewind:verify')
check(rc == 2 and 'BROKEN' in out and 'journal' in out, 'a changed journal row is detected: ' + out.strip().splitlines()[-2][:100])
sql(f"update oc_rw_journal set path='{orig}' where id={first}")
rc, out = occ('rewind:verify')
check(rc == 0, 'putting the row back makes the chain verify again (the test leaves the instance intact)')
# a changed chain record
last = subprocess.run(['docker', 'exec', C, 'php', '-r', f'$d=new PDO("sqlite:{DB}"); echo $d->query("select id from oc_rw_chain where kind=\'lockdown\' order by id desc limit 1")->fetchColumn();'], capture_output=True, text=True).stdout.strip()
sql(f"update oc_rw_chain set uid='someone-else' where id={last}")
rc, out = occ('rewind:verify')
check(rc == 2 and 'hash_mismatch' in out, 'a changed chain record names the first broken link: ' + [l for l in out.splitlines() if 'BROKEN' in l][0])

sql(f"update oc_rw_chain set uid='{USER}' where id={last}")
rc, out = occ('rewind:verify')
check(rc == 0, 'chain intact again after restoring the record')

print('--- attack drill (occ)')
occ('rewind:incidents', '--unfreeze', 'admin')
sql("update oc_rw_incident set status='dismissed' where uid='admin' and status in ('open','frozen')")
rc, out = occ('rewind:drill-attack', 'admin')
check(rc == 0 and 'GOOD' in out and 'Restored 12/12' in out, 'drill: ' + out.strip().splitlines()[-1] if out.strip() else 'drill: no output')
print('FAILED' if fails else 'ALL OK')
sys.exit(1 if fails else 0)
