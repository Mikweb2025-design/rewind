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

// 0.3.0 helpers: sizes, durations, side by side diff rows, entropy words, gauge, days
ok(T.fmtBytes(512) === '512 B' && T.fmtBytes(1536) === '1.5 KB' && T.fmtBytes(5 * 1048576) === '5.0 MB' && T.fmtBytes(null) === '–', 'fmtBytes');
ok(T.fmtDur(41) === '41 s' && T.fmtDur(125).indexOf('2 min') === 0 && T.fmtDur(null) === '–', 'fmtDur');
{
  const rows = [{ t: '=', a: 1, b: 1, text: 'x' }, { t: '-', a: 2, b: null, text: 'old1' }, { t: '-', a: 3, b: null, text: 'old2' }, { t: '+', a: null, b: 2, text: 'new' }, { t: '=', a: 4, b: 3, text: 'y' }, { t: '+', a: null, b: 4, text: 'tail' }];
  const sr = T.sideRows(rows);
  ok(sr.length === 5, 'sideRows pairs removed and added lines');
  ok(sr[1].l.text === 'old1' && sr[1].r.text === 'new' && sr[2].l.text === 'old2' && sr[2].r === null, 'sideRows aligns a block');
  ok(sr[0].l === sr[0].r && sr[4].l === null && sr[4].r.text === 'tail', 'sideRows keeps equal rows and lone additions');
}
ok(T.entropyLabel(7.99, true) === 'ent_random' && T.entropyLabel(7.8, false) === 'ent_dense' && T.entropyLabel(4.2, false) === 'ent_plain' && T.entropyLabel(null) === 'ent_unknown', 'entropy words');
ok(T.gaugeOffset(100, 300) === 0 && T.gaugeOffset(0, 300) === 300 && T.gaugeOffset(50, 300) === 150 && T.gaugeOffset(140, 300) === 0 && T.gaugeOffset(null, 300) === 300, 'gauge offset');
{
  const now = Math.floor(new Date(2026, 11, 1, 15, 0, 0).getTime() / 1000);
  const g = T.groupByDay([{ ts: now - 600 }, { ts: now - 3600 }, { ts: now - 20 * 3600 }, { ts: now - 3 * 86400 }], now);
  ok(g.length === 3 && g[0].day === 'today' && g[0].items.length === 2 && g[1].day === 'yesterday' && typeof g[2].day === 'number', 'groupByDay');
}
// every string the scripts ask for exists (literal keys and the dynamic families)
for (const f of ['rw-app.js', 'rw-admin.js', 'rw-dashboard.js', 'rw-files.js', 'rw-center.js']) {
  const src = fs.readFileSync(path.join(root, 'js', f), 'utf8');
  for (const m of src.matchAll(/\bt\('([a-z0-9_]+)'(?!\s*\+)/g)) { ok(m[1] in S.en, 'string ' + m[1] + ' used in ' + f); }
}
for (const k of ['ok', 'no_history', 'unreadable', 'size_mismatch', 'encrypted']) { ok(('oc_' + k) in S.en, 'oc_' + k); }
for (const k of ['same', 'changed', 'encrypted', 'recovered', 'added', 'removed', 'renamed']) { ok(('v_' + k) in S.en && ('v_' + k + '_sub') in S.en, 'v_' + k); }
for (const k of ['first_change', 'first_suspicious', 'attack_start', 'frozen_device', 'frozen_account', 'unfrozen', 'last_seen', 'rewound']) { ok(('mo_' + k) in S.en, 'mo_' + k); }
for (const k of ['open', 'frozen', 'rewound', 'dismissed']) { ok(('is_' + k) in S.en, 'is_' + k); }
for (const k of ['good', 'warn', 'bad', 'none']) { ok(('drill_level_' + k) in S.en, 'drill_level_' + k); }
for (const k of ['rollback', 'restore', 'trash', 'rename']) { ok(('step_' + k) in S.en, 'step_' + k); }
for (const k of ['missing', 'no_version', 'not_in_trash', 'gone', 'error']) { ok(('why_' + k) in S.en, 'why_' + k); }
for (const k of ['version', 'current', 'trash']) { ok(('kind_' + k) in S.en, 'kind_' + k); }
for (const k of ['ent_plain', 'ent_dense', 'ent_random', 'ent_unknown']) { ok(k in S.en, k); }
// the moments, outcomes and verdicts the PHP side can produce all have strings
{
  const rep = fs.readFileSync(path.join(root, 'lib/Domain/Report.php'), 'utf8'), dr = fs.readFileSync(path.join(root, 'lib/Domain/Drill.php'), 'utf8'), sn = fs.readFileSync(path.join(root, 'lib/Domain/Snapshot.php'), 'utf8');
  for (const m of rep.matchAll(/'what' => (?:\$f\['client'\] === null[^?]*\? )?'([a-z_]+)'(?: : '([a-z_]+)')?/g)) { for (const k of [m[1], m[2]].filter(Boolean)) { ok(('mo_' + k) in S.en, 'moment string mo_' + k); } }
  for (const m of dr.matchAll(/return '([a-z_]+)';/g)) { ok(('oc_' + m[1]) in S.en || ['good', 'warn', 'bad', 'none'].includes(m[1]), 'outcome string ' + m[1]); }
  for (const m of sn.matchAll(/return '(same|changed|encrypted|recovered|added|removed)';/g)) { ok(('v_' + m[1]) in S.en, 'verdict string ' + m[1]); }
}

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
{
  // render the widget into a tiny fake DOM: the drill line shows the score
  const mk = (tag) => ({ tag, kids: [], attrs: {}, set textContent(v) { this.kids = [String(v)]; }, get textContent() { return this.kids.map((k) => typeof k === 'string' ? k : k.textContent).join(''); }, setAttribute(k, v) { this.attrs[k] = v; }, appendChild(c) { this.kids.push(c); return c; } });
  global.document = { createElement: mk, createTextNode: (s) => s, documentElement: { getAttribute: () => 'en' } };
  const el = mk('div');
  delete require.cache[require.resolve(path.join(root, 'js/rw-dashboard.js'))];
  const D2 = require(path.join(root, 'js/rw-dashboard.js'));
  D2.render(el, { available: true, enabled: true, frozen: false, incidents: [], recentIncidents: [], operations: [], drill: { score: 96, level: 'good', ts: 1764400000, oldest: null } });
  ok(/96 %/.test(el.textContent) && el.textContent.indexOf(S.en.w_drill) >= 0, 'widget shows the restore drill');
  delete global.document;
}

// every coverage item and incident reason has a string
const covIds = [...fs.readFileSync(path.join(root, 'lib/Domain/Coverage.php'), 'utf8').matchAll(/\$add\('\w+', '(\w+)'/g)].map((m) => m[1]);
ok(covIds.length >= 13, 'coverage ids found in Coverage.php');
for (const id of covIds) { ok(('cov_' + id) in S.en, 'string cov_' + id); }
for (const r of ['volume', 'ransom_names', 'ransom_note', 'encrypted_content', 'replace_pattern', 'canary', 'canary_touched']) { ok(('reason_' + r) in S.en, 'string reason_' + r); }

// 0.4.0 Security Center: helpers, every family of dynamic strings, the posture keys of the PHP side
{
  const C = require(path.join(root, 'js/rw-center.js'));
  ok(C.fmtSec(1840) === '1.8' && C.fmtSec(null) === '–' && C.fmtSec(0) === '0.0', 'fmtSec');
  ok(C.stageIndex('setup') === 0 && C.stageIndex('restore') === 2 && C.stageIndex('done') === 5, 'stageIndex');
  ok(C.scoreTone(90) === 'ok' && C.scoreTone(60) === 'warn' && C.scoreTone(10) === 'bad', 'scoreTone');
  const chk = (st, fix) => ({ id: 'x', status: st, fix });
  ok(C.fixPlan(chk('ok', { kind: 'setting', key: 'shield_mode' }), {}, true).length === 0, 'no fix for ok checks');
  ok(C.fixPlan(chk('bad', { kind: 'setting', key: 'shield_mode' }), {}, true)[0].type === 'setting' && C.fixPlan(chk('bad', { kind: 'setting', key: 'shield_mode' }), {}, false).length === 0, 'one click setting only for admins');
  ok(C.fixPlan(chk('bad', { kind: 'setting', key: 'alert_email' }), {}, true)[0].type === 'email', 'e-mail fix asks for an address');
  ok(C.fixPlan(chk('warn', { kind: 'link', key: 'twofactor' }), {}, false)[0].to === 'security', 'link fix');
  ok(C.fixPlan({ id: 'app_passwords', status: 'warn', fix: { kind: 'link', key: 'security' } }, { app_passwords: 'stale_tokens' }, false).some((p) => p.type === 'action' && p.id === 'stale_tokens'), 'extra one click action');
  for (const k of ['ok', 'warn', 'bad', 'na']) { ok(('sec_st_' + k) in S.en, 'sec_st_' + k); }
  for (const k of ['good', 'warn', 'bad']) { ok(('ad_level_' + k) in S.en && ('ad_verdict_' + k) in S.en, 'drill level ' + k); }
  for (const k of ['ok', 'broken', 'unknown']) { ok(('ig_state_' + k) in S.en, 'ig_state_' + k); }
  for (const k of ['hash_mismatch', 'prev_mismatch', 'seq_gap', 'missing_anchor', 'journal_changed']) { ok(('ig_why_' + k) in S.en, 'ig_why_' + k); }
  for (const k of ['frozen', 'incident_open', 'running', 'off', 'step']) { ok(('ad_err_' + k) in S.en, 'ad_err_' + k); }
  for (const k of ['warn', 'client', 'revoke']) { ok(('a_ex_mode_' + k) in S.en, 'a_ex_mode_' + k); }
  for (const k of ['frozen', 'all']) { ok(('a_ch_level_' + k) in S.en, 'a_ch_level_' + k); }
  for (const k of ['download', 'share_link', 'share', 'trash_purge', 'ver_delete']) { ok(('act_' + k) in S.en, 'act_' + k); }
  for (const k of ['mass_download', 'bulk_public_links', 'mass_external_share', 'trash_purge', 'version_purge', 'recovery_destruction', 'recovery_purge', 'lockdown', 'attack_drill']) { ok(('reason_' + k) in S.en, 'reason_' + k); }
  for (const k of ['lockdown', 'lockdown_lifted']) { ok(('mo_' + k) in S.en, 'mo_' + k); }
  // what AttackDrill::verdict can say
  const ad = fs.readFileSync(path.join(root, 'lib/Domain/AttackDrill.php'), 'utf8');
  for (const m of ad.matchAll(/\$(?:facts|advice)\[\] = '([a-z_]+)'/g)) { ok(('ad_f_' + m[1]) in S.en || ('ad_a_' + m[1]) in S.en, 'drill text ' + m[1]); }
  // every key of the PHP posture class exists in the three languages
  const po = fs.readFileSync(path.join(root, 'lib/Domain/Posture.php'), 'utf8');
  for (const id of [...po.matchAll(/^\t\t'([a-z_]+)' => \[\d+, \[/gm)].map((m) => m[1])) {
    for (const k of ['title', 'detail.ok', 'detail.warn', 'detail.bad', 'fix']) { ok(('posture.' + id + '.' + k) in S.en, 'posture.' + id + '.' + k); }
  }
  ok('posture.na.detail' in S.en, 'posture.na.detail');
  // Exfil signal kinds are incident reasons
  const ex = fs.readFileSync(path.join(root, 'lib/Domain/Exfil.php'), 'utf8');
  for (const m of ex.matchAll(/public const [A-Z_]+ = '([a-z_]+)';/g)) { if (!['download', 'share_create', 'share_public_create', 'trash_empty', 'version_delete', 'file_delete'].includes(m[1])) { ok(('reason_' + m[1]) in S.en, 'reason_' + m[1]); } }
}

if (failed) { console.error(failed + ' frontend check(s) failed'); process.exit(1); }
console.log('OK: frontend checks passed (' + keys.length + ' strings x 3 languages)');
