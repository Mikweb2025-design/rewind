'use strict';
/* Frontend checks without a browser: string parity, pure helpers, syntax of every script. */
const fs = require('fs'), path = require('path'), vm = require('vm');
const root = path.join(__dirname, '..', '..');
let failed = 0;
const ok = (c, m) => { if (!c) { failed++; console.error('FAIL', m); } };

const S = require(path.join(root, 'js/rw-i18n.js'));
const keys = Object.keys(S.en);
for (const l of ['de', 'it']) {
  ok(keys.every((k) => k in S[l]), l + ' misses keys: ' + keys.filter((k) => !(k in S[l])).join(','));
  ok(Object.keys(S[l]).every((k) => k in S.en), l + ' has extra keys');
  for (const k of keys) { const a = (S.en[k].match(/\{\w+\}/g) || []).sort().join(), b = ((S[l][k] || '').match(/\{\w+\}/g) || []).sort().join(); ok(a === b, 'placeholders differ for ' + k + ' in ' + l); }
}
for (const f of fs.readdirSync(path.join(root, 'js'))) { try { new vm.Script(fs.readFileSync(path.join(root, 'js', f), 'utf8'), { filename: f }); } catch (e) { ok(false, 'syntax ' + f + ': ' + e.message); } }

global.window = undefined;
const T = require(path.join(root, 'js/rw-app.js'));
ok(T.ago(30) === '30 s' && T.ago(600) === '10 min' && T.ago(7200) === '2 h' && T.ago(3 * 86400) === '3 d', 'ago');
ok(T.deviceName('Mozilla/5.0 (Mac) mirall/3.13') === 'Nextcloud Desktop', 'device desktop');
ok(T.deviceName('Mozilla/5.0 (Linux; Android 14)') === 'Android', 'device android');
ok(T.deviceName('Python-urllib/3.13') === 'Python-urllib', 'device other');
ok(T.clamp(5, 0, 3) === 3, 'clamp');
ok(/\{n\}/.test(S.en.files_n) && T.t('files_n', { n: 4 }) === '4 files', 't() params');

// "Rewind to…" in the Files app
const F = require(path.join(root, 'js/rw-files.js'));
const node = (o) => Object.assign({ path: '/Docs/a.txt', basename: 'a.txt', owner: 'alice', permissions: 31, root: '/files/alice', type: 'file' }, o);
const view = { id: 'files' };
ok(F.ctx([[node()], view]).nodes.length === 1 && F.ctx([[node()], view]).view === view, 'ctx files 3 (nodes, view)');
ok(F.ctx([{ nodes: [node()], view: view, folder: {} }]).nodes[0].path === '/Docs/a.txt', 'ctx files 4 ({ nodes, view })');
ok(F.ctx([node(), view, '/Docs']).nodes[0].basename === 'a.txt', 'ctx exec(node, view, dir)');
ok(F.usable([node()], view, 'alice') === true, 'own writable file');
ok(F.usable([node({ type: 'folder', path: '/Docs' })], view, 'alice') === true, 'own folder');
ok(F.usable([node(), node()], view, 'alice') === false, 'one node only');
ok(F.usable([node({ owner: 'bob' })], view, 'alice') === false, 'not a file shared with me');
ok(F.usable([node({ permissions: 1 })], view, 'alice') === false, 'read only');
ok(F.usable([node()], { id: 'trashbin' }, 'alice') === false, 'not in the trash bin');
ok(F.usable([node({ root: '/trashbin/alice' })], view, 'alice') === false, 'only the files tree');
ok(F.usable([node()], view, null) === false, 'needs a logged in user');
ok(F.usable([node({ path: undefined, dirname: '/Docs', basename: 'b.txt' })], view, 'alice') === true && F.nodePath({ dirname: '/', basename: 'x' }) === '/x', 'path from dirname/basename');
ok(F.moment('1h', 100000) === 96400 && F.moment('1d', 100000) === 13600 && F.moment('1w', 1000000) === 395200, 'presets');
ok(F.moment('custom', 0, F.localInput(1764400000)) === 1764400000 - (1764400000 % 60), 'custom moment round trip (minutes)');
ok(F.moment('custom', 0, 'nonsense') === null && F.moment('custom', 0, '') === null && F.moment('x', 0) === null, 'invalid moments');
ok(typeof F.action.displayName === 'function' && typeof F.action.iconSvgInline === 'function' && typeof F.action.exec === 'function' && typeof F.action.enabled === 'function' && F.action.id === 'rewind-to', 'action shape accepted by @nextcloud/files');
ok(/^<svg/.test(F.action.iconSvgInline()) && F.action.displayName([node()], view) === S.en.fa_action, 'icon and label');
// registries: files 3 (array) and files 4 (Nextcloud 33+: Map in _nc_files_scope.v4_0, event on its registry), sidebar actions
{
  const w = { CustomEvent: function (n, o) { this.type = n; this.detail = o.detail; } }; F.register(w, F.action, F.sidebarAction);
  ok(w._nc_fileactions.length === 1 && w._nc_files_scope.v4_0.fileActions.get('rewind-to') === F.action, 'registered in files 3 and files 4 registries');
  ok(w._nc_files_scope.v4_0.filesSidebarActions.get('rewind-to') === F.sidebarAction, 'registered as sidebar action');
  const seen = []; const w2 = { CustomEvent: w.CustomEvent, _nc_fileactions: [F.action], _nc_files_scope: { v4_0: { fileActions: new Map([['x', {}]]), registry: { dispatchTypedEvent: (n, e) => seen.push(n + ':' + e.detail.id) } } } };
  F.register(w2, F.action, F.sidebarAction); F.register(w2, F.action, F.sidebarAction);
  ok(w2._nc_fileactions.length === 1 && w2._nc_files_scope.v4_0.fileActions.size === 2 && seen.join() === 'register:action:rewind-to', 'existing registries kept, no duplicates, mounted list notified once');
  ok(F.ctx([{ node: node(), folder: {}, view: view }]).nodes[0].basename === 'a.txt' && F.sidebarAction.enabled({ node: node(), view: view }) === false, 'sidebar context { node } (no user in node -> disabled)');
  for (const k of ['id', 'displayName', 'iconSvgInline', 'enabled', 'onClick']) { ok(k in F.sidebarAction, 'sidebar action has ' + k); }
}

// dashboard widget
const D = require(path.join(root, 'js/rw-dashboard.js'));
ok(D.state({ available: true, enabled: true, frozen: false, incidents: [] }) === 'ok', 'widget ok');
ok(D.state({ available: true, enabled: false, frozen: false, incidents: [] }) === 'off', 'widget off');
ok(D.state({ available: true, enabled: true, frozen: true, incidents: [] }) === 'frozen', 'widget frozen');
ok(D.state({ available: true, enabled: true, frozen: false, incidents: [{ status: 'open' }] }) === 'watch', 'widget watch');

// every coverage item and incident reason has a string
const covIds = [...fs.readFileSync(path.join(root, 'lib/Domain/Coverage.php'), 'utf8').matchAll(/\$add\('\w+', '(\w+)'/g)].map((m) => m[1]);
ok(covIds.length >= 13, 'coverage ids found in Coverage.php');
for (const id of covIds) { ok(('cov_' + id) in S.en, 'string cov_' + id); }
for (const r of ['volume', 'ransom_names', 'ransom_note', 'encrypted_content', 'replace_pattern', 'canary', 'canary_touched']) { ok(('reason_' + r) in S.en, 'string reason_' + r); }

if (failed) { console.error(failed + ' frontend check(s) failed'); process.exit(1); }
console.log('OK: frontend checks passed (' + keys.length + ' strings x 3 languages)');
