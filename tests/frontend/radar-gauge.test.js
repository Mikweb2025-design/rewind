'use strict';
/* node tests/frontend/radar-gauge.test.js : pure helpers of RWRadar and RWGauge, plus string coverage. */
const fs = require('fs'), path = require('path');
const root = path.join(__dirname, '..', '..');
global.window = undefined;
const R = require(path.join(root, 'js/rw-radar.js')), G = require(path.join(root, 'js/rw-gauge.js'));
let failed = 0, n = 0;
const ok = (c, m) => { n++; if (!c) { failed++; console.error('FAIL', m); } };
const near = (a, b, e) => Math.abs(a - b) <= (e || 1e-6);

// risk bands and colours
ok(R.riskBand(0) === 'ok' && R.riskBand(34.9) === 'ok' && R.riskBand(35) === 'warn' && R.riskBand(69) === 'warn' && R.riskBand(70) === 'bad' && R.riskBand(100) === 'bad', 'riskBand thresholds');
ok(R.riskBand(5, 'encrypted') === 'bad' && R.riskBand(5, 'ransom_name') === 'bad' && R.riskBand(5, 'decoy') === 'warn' && R.riskBand(90, 'decoy') === 'bad', 'riskBand by kind');
ok(R.riskColor(5, 'change') === '#2ee6a6' && R.riskColor(50) === '#ffb547' && R.riskColor(99) === '#ff4d6d' && R.riskColor(1, 'x', { ok: 'A', warn: 'B', bad: 'C' }) === 'A', 'riskColor');
ok(R.blipSize(0) === 3 && R.blipSize(1e12) === 9 && R.blipSize(1e6) > R.blipSize(1e3) && R.blipSize(-5) === 3, 'blipSize');

// ring layout
{
  const L = R.layoutRings([{ id: 'a', label: 'A' }, { id: 'b', frozen: true }, { id: 'c' }], 300, 60);
  ok(L.length === 3 && L[0].r < L[1].r && L[1].r < L[2].r, 'rings ordered by index');
  ok(near(L[0].r, 60 + 40) && near(L[2].r, 60 + 200) && L[2].r + L[2].w / 2 <= 300, 'rings inside the dial');
  ok(L[1].frozen === true && L[0].frozen === false && L[0].index === 0, 'ring flags');
  ok(R.layoutRings([], 300).length === 0 && R.layoutRings([{ id: 1 }], 10, 20).length === 0, 'empty / degenerate');
  ok(L.every((r) => r.w > 0 && r.w <= 30), 'lane width');
}
// polar mapping: now = 12 o'clock, older = counter clockwise, deterministic jitter
{
  const ring = { r: 100, w: 20 }, now = 10000, W = 3600;
  const p0 = R.polarFor({ id: 1, ts: now }, ring, now, W, 200, 200);
  ok(near(p0.angle, -Math.PI / 2) && near(p0.x, 200 + Math.cos(p0.angle) * p0.r) && p0.y < 200, 'newest at the top');
  const p1 = R.polarFor({ id: 1, ts: now - 900 }, ring, now, W), p2 = R.polarFor({ id: 1, ts: now - 1800 }, ring, now, W);
  ok(p1.angle < p0.angle && p2.angle < p1.angle, 'older goes counter clockwise');
  ok(near(R.polarFor({ id: 1, ts: now - 99999 }, ring, now, W).angle, R.angleForAge(W, W)) && R.polarFor({ id: 1, ts: now + 50 }, ring, now, W).angle === p0.angle, 'clamped to the window');
  ok(near(p1.r, R.polarFor({ id: 1, ts: now - 5 }, ring, now, W).r) && Math.abs(p1.r - 100) <= 7, 'stable jitter inside lane');
  ok(R.jitterFor('x') === R.jitterFor('x') && Math.abs(R.jitterFor('abc')) <= 1 && R.jitterFor('a') !== R.jitterFor('b'), 'jitterFor');
}
// hit testing
{
  const pts = [{ x: 10, y: 10, r: 4, id: 'a' }, { x: 30, y: 10, r: 8, id: 'b' }, { x: 33, y: 10, r: 3, id: 'c' }];
  ok(R.hitTest(pts, 11, 11, 3).id === 'a', 'hit inside');
  ok(R.hitTest(pts, 18, 10, 3) === null && R.hitTest(pts, 18, 10, 4.5).id === 'a', 'tolerance edge');
  ok(R.hitTest(pts, 100, 100, 5) === null && R.hitTest([], 1, 1) === null, 'miss');
  ok(R.hitTest(pts, 31, 10, 2).id === 'b', 'nearest by edge distance');
}
ok(R.middleTruncate('abcdefghij', 6) === 'abc…ij' && R.middleTruncate('abc', 6) === 'abc' && R.middleTruncate(null, 4) === '', 'middleTruncate');

// gauge maths
ok(G.bandOf(0) === 'bad' && G.bandOf(49.9) === 'bad' && G.bandOf(50) === 'warn' && G.bandOf(79) === 'warn' && G.bandOf(80) === 'ok', 'bandOf');
ok(G.scoreColor(0) === '#ff4d6d' && G.scoreColor(100) === '#2ee6a6' && /^#[0-9a-f]{6}$/.test(G.scoreColor(63)) && G.scoreColor(-5) === G.scoreColor(0) && G.scoreColor(500) === G.scoreColor(100), 'scoreColor');
ok(G.easeOutBack(0) === 0 && near(G.easeOutBack(1), 1) && Math.max(...Array.from({ length: 101 }, (_, i) => G.easeOutBack(i / 100))) > 1.05, 'easeOutBack overshoots then settles');
ok(G.easeOutCubic(0) === 0 && G.easeOutCubic(1) === 1 && G.easeOutCubic(.5) > .5 && G.easeOutCubic(2) === 1, 'easeOutCubic');
ok(G.deltaText(6) === '+6' && G.deltaText(-3) === '−3' && G.deltaText(0) === '±0' && G.deltaText(null) === '' && G.deltaText(2.6) === '+3', 'deltaText');
ok(G.scoreAngle(0) === 150 && G.scoreAngle(100) === 390 && G.scoreAngle(50) === 270, 'scoreAngle');
ok(/^M[\d. -]+A82 82 0 [01] 1 [\d. -]+$/.test(G.arcPath(100, 100, 82, 150, 390)) && G.arcPath(100, 100, 82, 150, 300).indexOf(' 0 0 1 ') > 0 && G.arcPath(100, 100, 82, 150, 390).indexOf(' 0 1 1 ') > 0, 'arcPath flags');
ok(G.gradeFor(96) === 'A+' && G.gradeFor(72) === 'C' && G.gradeFor(10) === 'F', 'gradeFor');
{
  const geo = G.sparkGeometry([40, 55, 50, 70, 90], 300, 80, 6);
  ok(geo.points.length === 5 && geo.line.startsWith('M') && (geo.line.match(/C/g) || []).length === 4, 'spark path has one curve per segment');
  ok(geo.points[0].x === 6 && geo.points[4].x === 294 && geo.points[4].y < geo.points[0].y, 'spark x range and orientation (higher score = higher up)');
  ok(geo.points.every((p) => p.y >= 6 - 1e-9 && p.y <= 74 + 1e-9) && /Z$/.test(geo.area), 'spark stays in the box, area closes');
  ok(G.sparkGeometry([], 10, 10).line === '' && G.sparkGeometry([50], 100, 40).points.length === 1 && G.sparkGeometry([50, 50, 50], 100, 40).points[0].y === G.sparkGeometry([50, 50, 50], 100, 40).points[2].y, 'spark edge cases');
  ok(G.nearestIndex(geo.points, 0) === 0 && G.nearestIndex(geo.points, 1000) === 4 && G.nearestIndex(geo.points, 150) === 2, 'nearestIndex');
  // monotone: no overshoot outside data range on a step
  const pts = [{ x: 0, y: 0 }, { x: 10, y: 0 }, { x: 20, y: 10 }, { x: 30, y: 10 }];
  const nums = G.smoothPath(pts).match(/-?\d+(\.\d+)?/g).map(Number);
  ok(nums.filter((_, i) => i % 2 === 1).every((y) => y >= -1e-9 && y <= 10 + 1e-9), 'smoothPath monotone');
}
{
  const svg = G.checkRingMarkup('bad');
  ok(/rw-sec-ring--bad/.test(svg) && /<svg[\s\S]*<\/svg>$/.test(svg) && G.checkRingMarkup('nope').indexOf('rw-sec-ring--na') > 0 && G.checkRingMarkup('ok').indexOf('M7.2 12.4') > 0 && G.checkRing('ok').indexOf('rw-sec-ring--ok') > 0, 'checkRing statuses (string in node)');
}

// every t('key') the widgets ask for is documented with an English text
{
  const doc = fs.readFileSync(path.join(root, 'docs/dev/security-ui.md'), 'utf8');
  for (const f of ['js/rw-radar.js', 'js/rw-gauge.js']) {
    const src = fs.readFileSync(path.join(root, f), 'utf8');
    for (const m of src.matchAll(/\bt\('([a-z_]+)'(?!\s*\+)/g)) { ok(doc.indexOf('`' + m[1] + '`') >= 0, 'documented key ' + m[1]); }
    for (const m of src.matchAll(/'((?:rad|gauge)_[a-z]+_)' \+/g)) { ok(doc.indexOf('`' + m[1]) >= 0, 'documented key family ' + m[1]); }
  }
  for (const k of R.KINDS) { ok(doc.indexOf('`rad_kind_' + k + '`') >= 0, 'documented kind ' + k); }
  for (const b of ['ok', 'warn', 'bad']) { ok(doc.indexOf('`rad_risk_' + b + '`') >= 0 && doc.indexOf('`gauge_band_' + b + '`') >= 0, 'documented band ' + b); }
}
if (failed) { console.error(failed + ' of ' + n + ' checks failed'); process.exit(1); }
console.log('OK: radar/gauge tests passed (' + n + ' checks)');
