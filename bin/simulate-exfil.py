#!/usr/bin/env python3
"""Data theft guard on a TEST account (WebDAV + OCS): (A) mass download from one device, (B) bulk public links, (C) wiping trash and versions.
Checks that the guard warns / freezes the thief's device (reads blocked, other devices keep working) / revokes the new links, and that
normal reading (a few downloads, a sync client reading many files) raises nothing.
Usage: simulate-exfil.py   (env NC_URL, NC_CONTAINER, NC_PASS)"""
import json, os, subprocess, sys, time, urllib.request, urllib.parse
sys.path.insert(0, os.path.dirname(__file__))
from lib_nc import Client, BASE

PW = os.environ.get('NC_PASS', 'alice-test-pw-123')
CONTAINER = os.environ.get('NC_CONTAINER', 'nc-rewind')
fails = 0
# a fresh account for every run: the guard learns what an account normally does, an earlier run must not raise the thresholds
USER = f'xf{int(time.time())}'
subprocess.run(['docker', 'exec', '-e', 'OC_PASS=' + PW, '-u', 'www-data', CONTAINER, 'php', 'occ', 'user:add', '--password-from-env', '--display-name=Exfil Test', USER], capture_output=True)
me = Client(USER, PW, ua='Mozilla/5.0 (X11) Firefox/130')            # the owner's browser
thief = Client(USER, PW, ua='python-requests/2.31 exfil-test')          # a stolen app password on another device
sync = Client(USER, PW, ua='Mozilla/5.0 (Mac) mirall/3.13.0')         # the desktop client reading everything is normal


def occ(*a):
    return subprocess.run(['docker', 'exec', '-u', 'www-data', CONTAINER, 'php', 'occ', *a], capture_output=True, text=True).stdout


def check(ok, msg):
    global fails
    print(('PASS ' if ok else 'FAIL ') + msg)
    fails += 0 if ok else 1


def incidents():
    return me.api('GET', '/api/status')[1]


def reset(mode, files='100'):
    for k, v in [('exfil', '1'), ('exfil_mode', mode), ('exfil_download_files', files), ('exfil_download_mb', '10'), ('exfil_links', '10'), ('exfil_trash', '10'), ('exfil_versions', '500'), ('mode', 'client')]:
        occ('config:app:set', 'rewind', k, '--value=' + v)
    me.api('POST', '/api/unfreeze', {})
    for i in incidents()['incidents']:
        me.api('POST', f'/api/incident/{i["id"]}/dismiss', {})
    time.sleep(1)


def share_link(path):
    data = urllib.parse.urlencode({'path': path, 'shareType': 3}).encode()
    s, b = me.req('POST', '/ocs/v2.php/apps/files_sharing/api/v1/shares?format=json', data, {'Content-Type': 'application/x-www-form-urlencoded'})
    return s, b


F = f'Exfil-{int(time.time())}'
me.mkcol(F)
for i in range(130):
    me.put(f'{F}/doc-{i}.txt', f'document {i} ' + 'x' * 20000)
time.sleep(2)

print('--- normal use: nothing may happen')
reset('client')
for i in range(8):
    me.get(f'{F}/doc-{i}.txt')
for i in range(130):
    sync.get(f'{F}/doc-{i}.txt')           # sync client: ignored
time.sleep(1)
check(incidents()['incidents'] == [] and not incidents()['frozen'], 'a few downloads and a sync client reading everything: no incident')

print('--- A: mass download, mode warn')
reset('warn')
t0 = time.time()
for i in range(130):
    thief.get(f'{F}/doc-{i}.txt')
time.sleep(1)
st = incidents()
inc = [i for i in st['incidents'] if 'mass_download' in i['reasons']]
check(len(inc) == 1, 'mass download raised an incident: ' + str([i['reasons'] for i in st['incidents']]))
check(not st['frozen'] and thief.get(f'{F}/doc-1.txt') is not None, 'warn mode: nothing blocked')

print('--- A2: mass download, mode freeze device')
reset('client', '10')
blocked_at = None
for i in range(130):
    if thief.get(f'{F}/doc-{i}.txt') is None:
        blocked_at = i
        break
print(f'   blocked after {blocked_at} downloads, {time.time() - t0:.1f}s')
check(blocked_at is not None and blocked_at < 129, 'the thief device was blocked while downloading')
check(me.get(f'{F}/doc-2.txt') is not None, 'the owner\'s browser can still read')
check(me.put(f'{F}/mine.txt', 'still writable') in (201, 204), 'the owner can still write (other device)')
s, _ = thief.req('PUT', thief.dav(f'{F}/evil.txt'), b'x')
check(s == 403, f'the frozen device cannot write either (HTTP {s})')

print('--- B: bulk public links, mode revoke')
reset('revoke')
codes = [share_link(f'/{F}/doc-{i}.txt')[0] for i in range(14)]
time.sleep(1)
left = subprocess.run(['docker', 'exec', CONTAINER, 'sh', '-c', "cd /var/www/html && php -r '$d=new PDO(\"sqlite:/var/www/html/data/nc.db\"); echo $d->query(\"select count(*) from oc_share where share_type=3 and uid_initiator=\\\"" + USER + "\\\"\")->fetchColumn();'"], capture_output=True, text=True).stdout.strip()
st = incidents()
check(any('bulk_public_links' in i['reasons'] for i in st['incidents']), 'bulk link creation raised an incident')
check(left.isdigit() and int(left) < 14, f'new public links were revoked (links left: {left})')

print('--- C: wiping the trash bin and versions')
reset('warn')
for i in range(40):
    me.delete(f'{F}/doc-{i}.txt')
s, _ = me.req('DELETE', f'/remote.php/dav/trashbin/{USER}/trash')   # "empty trash"
time.sleep(1)
st = incidents()
print('   incidents:', [i['reasons'] for i in st['incidents']])
check(any(set(i['reasons']) & {'trash_purge', 'recovery_destruction'} for i in st['incidents']), 'emptying the trash after mass deletion raised a warning')

reset('warn')
occ('config:app:set', 'rewind', 'exfil_mode', '--value=warn')
print('FAILED' if fails else 'ALL OK')
sys.exit(1 if fails else 0)
