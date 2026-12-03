/* Rewind - security score gauge, history sparkline and check status ring. SVG, no dependencies.
 * window.RWGauge.mount(el, { t, reducedMotion }) -> { set(score, { grade, previous }), destroy }
 * RWGauge.sparkline(el, series, opts) -> { update(series), destroy }
 * RWGauge.checkRing(status) -> SVG element (ok | warn | bad | na) */
(function (root, factory) {
  'use strict';
  var api = factory();
  if (typeof module !== 'undefined' && module.exports) { module.exports = api; }
  if (typeof window !== 'undefined') { window.RWGauge = api; }
}(this, function () {
  'use strict';

  var SVGNS = 'http://www.w3.org/2000/svg';
  var START = 150, SWEEP = 240;           // degrees, clockwise from 3 o'clock; the gap sits at the bottom
  var STOPS = [[0, [255, 77, 109]], [50, [255, 138, 76]], [68, [255, 181, 71]], [100, [46, 230, 166]]];
  var BAND_COLOR = { bad: '#ff4d6d', warn: '#ffb547', ok: '#2ee6a6' };
  var FALLBACK = { gauge_label: 'Security score' };
  function defaultT(k, p) {
    var s = FALLBACK[k] !== undefined ? FALLBACK[k] : k;
    return p ? s.replace(/\{(\w+)\}/g, function (m, n) { return p[n] !== undefined ? p[n] : m; }) : s;
  }

  /* ---------- pure helpers ---------- */
  function clamp(v, a, b) { return v < a ? a : (v > b ? b : v); }
  function easeOutCubic(x) { x = clamp(x, 0, 1); return 1 - Math.pow(1 - x, 3); }
  // overshoots about 8 % before settling
  function easeOutBack(x) { x = clamp(x, 0, 1); var c1 = 1.5, c3 = c1 + 1; return 1 + c3 * Math.pow(x - 1, 3) + c1 * Math.pow(x - 1, 2); }
  function bandOf(score) { return score < 50 ? 'bad' : (score < 80 ? 'warn' : 'ok'); }
  function hex(n) { n = Math.round(clamp(n, 0, 255)); return (n < 16 ? '0' : '') + n.toString(16); }
  // smooth red -> orange -> amber -> green ramp
  function scoreColor(score) {
    score = clamp(+score || 0, 0, 100);
    for (var i = 1; i < STOPS.length; i++) {
      if (score <= STOPS[i][0]) {
        var a = STOPS[i - 1], b = STOPS[i], f = (score - a[0]) / (b[0] - a[0]);
        return '#' + hex(a[1][0] + (b[1][0] - a[1][0]) * f) + hex(a[1][1] + (b[1][1] - a[1][1]) * f) + hex(a[1][2] + (b[1][2] - a[1][2]) * f);
      }
    }
    return BAND_COLOR.ok;
  }
  function polar(cx, cy, r, deg) { var a = deg * Math.PI / 180; return { x: cx + r * Math.cos(a), y: cy + r * Math.sin(a) }; }
  function f2(n) { return Math.round(n * 100) / 100; }
  // SVG arc path from degree a0 to a1 (clockwise, a1 > a0)
  function arcPath(cx, cy, r, a0, a1) {
    var p0 = polar(cx, cy, r, a0), p1 = polar(cx, cy, r, a1), large = (a1 - a0) > 180 ? 1 : 0;
    return 'M' + f2(p0.x) + ' ' + f2(p0.y) + 'A' + r + ' ' + r + ' 0 ' + large + ' 1 ' + f2(p1.x) + ' ' + f2(p1.y);
  }
  function scoreAngle(score) { return START + clamp(score, 0, 100) / 100 * SWEEP; }
  function deltaText(d) {
    if (d === null || d === undefined || isNaN(d)) { return ''; }
    d = Math.round(d); return d > 0 ? '+' + d : (d < 0 ? '−' + Math.abs(d) : '±0');
  }
  function gradeFor(score) { return score >= 95 ? 'A+' : score >= 85 ? 'A' : score >= 75 ? 'B' : score >= 60 ? 'C' : score >= 40 ? 'D' : 'F'; }

  // monotone cubic Hermite (Fritsch-Carlson): smooth but never overshoots the data
  function smoothPath(pts) {
    var n = pts.length;
    if (!n) { return ''; }
    if (n === 1) { return 'M' + f2(pts[0].x) + ' ' + f2(pts[0].y); }
    var d = [], m = [], i;
    for (i = 0; i < n - 1; i++) { d[i] = (pts[i + 1].y - pts[i].y) / ((pts[i + 1].x - pts[i].x) || 1); }
    m[0] = d[0]; m[n - 1] = d[n - 2];
    for (i = 1; i < n - 1; i++) { m[i] = d[i - 1] * d[i] <= 0 ? 0 : (d[i - 1] + d[i]) / 2; }
    for (i = 0; i < n - 1; i++) {
      if (d[i] === 0) { m[i] = 0; m[i + 1] = 0; continue; }
      var a = m[i] / d[i], b = m[i + 1] / d[i], s = a * a + b * b;
      if (s > 9) { var tt = 3 / Math.sqrt(s); m[i] = tt * a * d[i]; m[i + 1] = tt * b * d[i]; }
    }
    var out = 'M' + f2(pts[0].x) + ' ' + f2(pts[0].y);
    for (i = 0; i < n - 1; i++) {
      var dx = (pts[i + 1].x - pts[i].x) / 3;
      out += 'C' + f2(pts[i].x + dx) + ' ' + f2(pts[i].y + m[i] * dx) + ' ' + f2(pts[i + 1].x - dx) + ' ' + f2(pts[i + 1].y - m[i + 1] * dx) + ' ' + f2(pts[i + 1].x) + ' ' + f2(pts[i + 1].y);
    }
    return out;
  }
  // series: [{ts|date, score}] or numbers. Returns points in a w x h box plus line/area paths.
  function sparkGeometry(series, w, h, pad) {
    pad = pad === undefined ? 6 : pad;
    var vals = (series || []).map(function (p, i) { return typeof p === 'number' ? { score: p, i: i } : { score: +p.score, ts: p.ts, date: p.date, i: i }; });
    if (!vals.length) { return { points: [], line: '', area: '', min: 0, max: 100 }; }
    var lo = Math.min.apply(null, vals.map(function (v) { return v.score; })), hi = Math.max.apply(null, vals.map(function (v) { return v.score; }));
    if (hi - lo < 16) { var mid = (hi + lo) / 2; lo = mid - 8; hi = mid + 8; }
    lo = Math.max(0, lo - 4); hi = Math.min(100, hi + 4);
    if (hi - lo < 1) { hi = lo + 1; }
    var n = vals.length, iw = w - pad * 2, ih = h - pad * 2;
    var pts = vals.map(function (v, i) {
      return { x: pad + (n === 1 ? iw / 2 : i / (n - 1) * iw), y: pad + (1 - (v.score - lo) / (hi - lo)) * ih, score: v.score, ts: v.ts, date: v.date, i: i };
    });
    var line = smoothPath(pts);
    var area = line + 'L' + f2(pts[n - 1].x) + ' ' + (h - pad + 2) + 'L' + f2(pts[0].x) + ' ' + (h - pad + 2) + 'Z';
    return { points: pts, line: line, area: area, min: lo, max: hi };
  }
  function nearestIndex(points, x) {
    var best = 0, bd = Infinity;
    for (var i = 0; i < points.length; i++) { var d = Math.abs(points[i].x - x); if (d < bd) { bd = d; best = i; } }
    return best;
  }

  /* ---------- check ring ---------- */
  var RING_ICON = {
    ok: '<path class="rw-sec-ring-ic" d="M7.2 12.4l3.1 3.1 6.5-6.9" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"/>',
    warn: '<path class="rw-sec-ring-ic" d="M12 7.2v5.6" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round"/><circle cx="12" cy="16.6" r="1.35" fill="currentColor"/>',
    bad: '<path class="rw-sec-ring-ic" d="M8.6 8.6l6.8 6.8M15.4 8.6l-6.8 6.8" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"/>',
    na: '<path class="rw-sec-ring-ic" d="M8.5 12h7" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"/>'
  };
  function checkRingMarkup(status) {
    var s = RING_ICON[status] ? status : 'na';
    return '<svg class="rw-sec-ring rw-sec-ring--' + s + '" viewBox="0 0 24 24" width="28" height="28" aria-hidden="true" focusable="false">' +
      '<circle class="rw-sec-ring-bg" cx="12" cy="12" r="10"/>' +
      '<circle class="rw-sec-ring-fg" cx="12" cy="12" r="10" pathLength="100"' + (s === 'na' ? ' stroke-dasharray="3 4"' : '') + ' transform="rotate(-90 12 12)"/>' +
      RING_ICON[s] + '</svg>';
  }
  function checkRing(status) {
    var d = (typeof document !== 'undefined' ? document : null);
    if (!d) { return checkRingMarkup(status); }
    var tpl = d.createElement('div'); tpl.innerHTML = checkRingMarkup(status);
    return tpl.firstChild;
  }

  /* ---------- gauge widget ---------- */
  function svgEl(doc, tag, attrs, parent) {
    var n = doc.createElementNS(SVGNS, tag);
    Object.keys(attrs || {}).forEach(function (k) { n.setAttribute(k, attrs[k]); });
    if (parent) { parent.appendChild(n); } return n;
  }
  function htmlEl(doc, tag, cls, parent, text) {
    var n = doc.createElement(tag); if (cls) { n.className = cls; } if (text !== undefined) { n.textContent = text; } if (parent) { parent.appendChild(n); } return n;
  }
  var uid = 0;

  function mount(el, opts) {
    opts = opts || {};
    var doc = el.ownerDocument, win = doc.defaultView || window, t = opts.t || defaultT;
    var mq = win.matchMedia ? win.matchMedia('(prefers-reduced-motion: reduce)') : null;
    var reduced = opts.reducedMotion !== undefined && opts.reducedMotion !== null ? !!opts.reducedMotion : !!(mq && mq.matches);
    var id = 'rw-sec-g' + (++uid), CX = 100, CY = 100, R = 82, SEGS = 48, GAP = 1.1;

    el.classList.add('rw-sec-gauge'); el.textContent = '';
    el.setAttribute('role', 'meter'); el.setAttribute('aria-label', t('gauge_label')); el.setAttribute('aria-valuemin', '0'); el.setAttribute('aria-valuemax', '100'); el.setAttribute('aria-valuenow', '0');
    var dial = htmlEl(doc, 'div', 'rw-sec-gauge-dial', el);
    var svg = svgEl(doc, 'svg', { viewBox: '0 0 200 152', class: 'rw-sec-gauge-svg', 'aria-hidden': 'true', focusable: 'false' }, dial);
    var defs = svgEl(doc, 'defs', {}, svg);
    var mask = svgEl(doc, 'mask', { id: id + '-m', maskUnits: 'userSpaceOnUse', x: 0, y: 0, width: 200, height: 200 }, defs);
    var mpath = svgEl(doc, 'path', { d: arcPath(CX, CY, R, START, START + SWEEP), fill: 'none', stroke: '#fff', 'stroke-width': 30, pathLength: 100, 'stroke-dasharray': '0 100' }, mask);
    var glowF = svgEl(doc, 'filter', { id: id + '-f', x: '-30%', y: '-30%', width: '160%', height: '160%' }, defs);
    svgEl(doc, 'feGaussianBlur', { stdDeviation: 4 }, glowF);

    var segG = svgEl(doc, 'g', { class: 'rw-sec-gauge-track' }, svg);   // dim full ramp
    var litG = svgEl(doc, 'g', { class: 'rw-sec-gauge-lit', mask: 'url(#' + id + '-m)' }, svg);
    var glowG = svgEl(doc, 'g', { class: 'rw-sec-gauge-glow', mask: 'url(#' + id + '-m)', filter: 'url(#' + id + '-f)' }, svg);
    var per = SWEEP / SEGS;
    for (var i = 0; i < SEGS; i++) {
      var a0 = START + i * per + GAP / 2, a1 = START + (i + 1) * per - GAP / 2, col = scoreColor((i + 0.5) / SEGS * 100), d = arcPath(CX, CY, R, a0, a1);
      svgEl(doc, 'path', { d: d, stroke: col, 'stroke-width': 11, fill: 'none' }, segG);
      svgEl(doc, 'path', { d: d, stroke: col, 'stroke-width': 11, fill: 'none' }, litG);
      svgEl(doc, 'path', { d: d, stroke: col, 'stroke-width': 11, fill: 'none' }, glowG);
    }
    // inner scale ticks
    var ticksG = svgEl(doc, 'g', { class: 'rw-sec-gauge-ticks' }, svg);
    for (var k = 0; k <= 10; k++) { var pa = polar(CX, CY, R - 13, START + k / 10 * SWEEP), pb = polar(CX, CY, R - (k % 5 === 0 ? 19 : 16), START + k / 10 * SWEEP); svgEl(doc, 'line', { x1: f2(pa.x), y1: f2(pa.y), x2: f2(pb.x), y2: f2(pb.y) }, ticksG); }
    var knob = svgEl(doc, 'g', { class: 'rw-sec-gauge-knob' }, svg);
    svgEl(doc, 'circle', { r: 9, class: 'rw-sec-gauge-knob-halo' }, knob);
    svgEl(doc, 'circle', { r: 5.2, class: 'rw-sec-gauge-knob-dot' }, knob);

    var center = htmlEl(doc, 'div', 'rw-sec-gauge-center', dial);
    var valEl = htmlEl(doc, 'div', 'rw-sec-gauge-value', center, '0');
    var lblEl = htmlEl(doc, 'div', 'rw-sec-gauge-label', center, t('gauge_label'));
    var meta = htmlEl(doc, 'div', 'rw-sec-gauge-meta', el);
    var gradeEl = htmlEl(doc, 'span', 'rw-sec-gauge-grade', meta);
    var deltaEl = htmlEl(doc, 'span', 'rw-sec-gauge-delta', meta);
    var bandEl = htmlEl(doc, 'span', 'rw-sec-gauge-band', meta);

    var shown = 0, raf = 0, destroyed = false;
    function paint(v) {
      var c = clamp(v, 0, 100), col = scoreColor(c);
      mpath.setAttribute('stroke-dasharray', f2(c) + ' 100');
      var p = polar(CX, CY, R, scoreAngle(c));
      knob.setAttribute('transform', 'translate(' + f2(p.x) + ' ' + f2(p.y) + ')');
      knob.style.setProperty('--rw-sec-knob', col);
      valEl.textContent = String(Math.round(c));
    }
    function setBand(score) {
      var b = bandOf(score);
      el.setAttribute('data-band', b); el.style.setProperty('--rw-sec-band', scoreColor(score));
      bandEl.textContent = t('gauge_band_' + b);
    }
    function set(score, o) {
      if (destroyed) { return; }
      o = o || {}; score = clamp(+score || 0, 0, 100);
      el.setAttribute('aria-valuenow', String(Math.round(score)));
      el.setAttribute('aria-valuetext', Math.round(score) + ' / 100, ' + t('gauge_band_' + bandOf(score)) + (o.grade ? ', ' + t('gauge_grade', { g: o.grade }) : ''));
      setBand(score);
      var g = o.grade || gradeFor(score);
      gradeEl.textContent = g; gradeEl.setAttribute('aria-label', t('gauge_grade', { g: g }));
      gradeEl.hidden = false;
      var hasPrev = o.previous !== undefined && o.previous !== null;
      deltaEl.hidden = !hasPrev;
      if (hasPrev) {
        var dl = score - o.previous;
        deltaEl.textContent = (dl > 0 ? '▲ ' : dl < 0 ? '▼ ' : '') + deltaText(dl);
        deltaEl.className = 'rw-sec-gauge-delta ' + (dl > 0 ? 'is-up' : dl < 0 ? 'is-down' : 'is-flat');
        deltaEl.title = t('gauge_delta', { d: deltaText(dl) }); deltaEl.setAttribute('aria-label', t('gauge_delta', { d: deltaText(dl) }));
      }
      if (raf) { win.cancelAnimationFrame(raf); raf = 0; }
      if (reduced) { shown = score; paint(score); return; }
      var from = shown, t0 = 0, dur = clamp(700 + Math.abs(score - from) * 14, 900, 1900);
      function step(ts) {
        if (destroyed) { return; }
        if (!t0) { t0 = ts; }
        var p = clamp((ts - t0) / dur, 0, 1), v = from + (score - from) * easeOutBack(p);
        shown = v; paint(v);
        if (p < 1) { raf = win.requestAnimationFrame(step); } else { raf = 0; shown = score; paint(score); }
      }
      raf = win.requestAnimationFrame(step);
    }
    paint(0); setBand(0); gradeEl.hidden = true; deltaEl.hidden = true;
    return { set: set, destroy: function () { destroyed = true; if (raf) { win.cancelAnimationFrame(raf); } el.textContent = ''; el.classList.remove('rw-sec-gauge'); ['role', 'aria-label', 'aria-valuemin', 'aria-valuemax', 'aria-valuenow', 'aria-valuetext', 'data-band'].forEach(function (a) { el.removeAttribute(a); }); } };
  }

  /* ---------- sparkline ---------- */
  function fmtDate(p, locale) {
    var ts = p.ts !== undefined ? p.ts * 1000 : (p.date ? Date.parse(p.date) : NaN);
    if (isNaN(ts)) { return p.i !== undefined ? '#' + (p.i + 1) : ''; }
    try { return new Intl.DateTimeFormat(locale, { weekday: 'short', day: 'numeric', month: 'short' }).format(new Date(ts)); } catch (e) { return new Date(ts).toDateString(); }
  }
  function sparkline(el, series, opts) {
    opts = opts || {};
    var doc = el.ownerDocument, win = doc.defaultView || window, t = opts.t || defaultT;
    var mq = win.matchMedia ? win.matchMedia('(prefers-reduced-motion: reduce)') : null;
    var reduced = opts.reducedMotion !== undefined && opts.reducedMotion !== null ? !!opts.reducedMotion : !!(mq && mq.matches);
    var W = opts.width || 320, H = opts.height || 84, cs = series, animate = true, id = 'rw-sec-s' + (++uid), geo = null, cur = -1, destroyed = false;
    el.classList.add('rw-sec-spark'); el.textContent = '';
    var svg = svgEl(doc, 'svg', { viewBox: '0 0 ' + W + ' ' + H, class: 'rw-sec-spark-svg', 'aria-hidden': 'true', focusable: 'false' }, el);
    var defs = svgEl(doc, 'defs', {}, svg), lg = svgEl(doc, 'linearGradient', { id: id + '-a', x1: 0, y1: 0, x2: 0, y2: 1 }, defs);
    svgEl(doc, 'stop', { offset: '0%', 'stop-color': 'currentColor', 'stop-opacity': 0.32 }, lg); svgEl(doc, 'stop', { offset: '100%', 'stop-color': 'currentColor', 'stop-opacity': 0 }, lg);
    var area = svgEl(doc, 'path', { class: 'rw-sec-spark-area', fill: 'url(#' + id + '-a)' }, svg);
    var guide = svgEl(doc, 'line', { class: 'rw-sec-spark-guide', y1: 0, y2: H }, svg);
    var line = svgEl(doc, 'path', { class: 'rw-sec-spark-line', fill: 'none', 'stroke-width': 2.2, 'stroke-linecap': 'round', 'stroke-linejoin': 'round' }, svg);
    var tip = htmlEl(doc, 'div', 'rw-sec-spark-tip', el); tip.hidden = true; tip.setAttribute('role', 'tooltip');
    var dot = htmlEl(doc, 'i', 'rw-sec-spark-dot', el); dot.hidden = true;
    var last = htmlEl(doc, 'i', 'rw-sec-spark-dot rw-sec-spark-dot--last', el);
    el.setAttribute('tabindex', '0'); el.setAttribute('role', 'img');

    function place(node, p) { node.style.left = (p.x / W * 100) + '%'; node.style.top = (p.y / H * 100) + '%'; }
    function show(i) {
      if (!geo || !geo.points.length) { return; }
      cur = clamp(i, 0, geo.points.length - 1);
      var p = geo.points[cur], band = bandOf(p.score);
      guide.setAttribute('x1', p.x); guide.setAttribute('x2', p.x); guide.style.opacity = 1;
      place(dot, p); dot.hidden = false; dot.setAttribute('data-band', band);
      tip.textContent = ''; htmlEl(doc, 'b', '', tip, String(Math.round(p.score)));
      tip.appendChild(doc.createTextNode(' · ' + (opts.tipFormat ? opts.tipFormat(p) : t('spark_tip', { date: fmtDate(p, opts.locale), score: Math.round(p.score) }))));
      tip.hidden = false;
      var pct = p.x / W * 100; tip.style.left = pct + '%'; tip.style.transform = 'translate(' + (pct > 70 ? '-100%' : (pct < 30 ? '0%' : '-50%')) + ',-130%)'; tip.style.top = (p.y / H * 100) + '%';
    }
    function hide() { cur = -1; tip.hidden = true; dot.hidden = true; guide.style.opacity = 0; }
    function render(s) {
      cs = s; W = Math.max(120, Math.round(el.clientWidth || opts.width || 320)); H = Math.max(40, Math.round(el.clientHeight || opts.height || 84));
      svg.setAttribute('viewBox', '0 0 ' + W + ' ' + H); guide.setAttribute('y2', H);
      geo = sparkGeometry(s, W, H, 7);
      if (!geo.points.length) { line.removeAttribute('d'); area.removeAttribute('d'); last.hidden = true; el.removeAttribute('aria-label'); return; }
      var lp = geo.points[geo.points.length - 1], fp = geo.points[0], col = scoreColor(lp.score);
      el.style.setProperty('--rw-sec-spark-c', col); el.setAttribute('data-band', bandOf(lp.score));
      el.setAttribute('aria-label', t('spark_label', { n: geo.points.length, from: Math.round(fp.score), to: Math.round(lp.score) }));
      line.setAttribute('d', geo.line); area.setAttribute('d', geo.area); place(last, lp); last.hidden = false;
      if (reduced || !animate || !line.getTotalLength) { line.style.strokeDasharray = 'none'; line.style.strokeDashoffset = 0; area.style.opacity = 1; last.style.opacity = 1; return; }
      var len = line.getTotalLength() + 2;
      line.style.transition = 'none'; line.style.strokeDasharray = len + ' ' + len; line.style.strokeDashoffset = len; area.style.transition = 'none'; area.style.opacity = 0; last.style.transition = 'none'; last.style.opacity = 0; last.style.transform = 'translate(-50%,-50%) scale(.2)';
      line.getBoundingClientRect();
      line.style.transition = 'stroke-dashoffset 1.1s cubic-bezier(.22,.8,.2,1)'; line.style.strokeDashoffset = 0;
      area.style.transition = 'opacity .9s ease .35s'; area.style.opacity = 1;
      last.style.transition = 'opacity .3s ease .95s, transform .5s cubic-bezier(.3,1.6,.5,1) .95s'; last.style.opacity = 1; last.style.transform = 'translate(-50%,-50%) scale(1)';
    }
    function onMove(e) { if (!geo) { return; } var r = svg.getBoundingClientRect(); show(nearestIndex(geo.points, (e.clientX - r.left) / r.width * W)); }
    el.addEventListener('pointermove', onMove); el.addEventListener('pointerleave', hide);
    el.addEventListener('keydown', function (e) {
      if (!geo) { return; }
      if (e.key === 'ArrowLeft') { e.preventDefault(); show(cur < 0 ? geo.points.length - 1 : cur - 1); } else if (e.key === 'ArrowRight') { e.preventDefault(); show(cur < 0 ? geo.points.length - 1 : cur + 1); } else if (e.key === 'Escape') { hide(); }
    });
    el.addEventListener('blur', hide);
    render(series); animate = false;
    var ro = win.ResizeObserver ? new win.ResizeObserver(function () { if (!destroyed && Math.abs((el.clientWidth || 0) - W) > 1) { hide(); render(cs); } }) : null;
    if (ro) { ro.observe(el); }
    return { update: function (s) { if (!destroyed) { hide(); animate = true; render(s); animate = false; } }, destroy: function () { destroyed = true; if (ro) { ro.disconnect(); } el.textContent = ''; el.classList.remove('rw-sec-spark'); } };
  }

  return { mount: mount, sparkline: sparkline, checkRing: checkRing, checkRingMarkup: checkRingMarkup, easeOutBack: easeOutBack, easeOutCubic: easeOutCubic, bandOf: bandOf, scoreColor: scoreColor, arcPath: arcPath, scoreAngle: scoreAngle, deltaText: deltaText, gradeFor: gradeFor, smoothPath: smoothPath, sparkGeometry: sparkGeometry, nearestIndex: nearestIndex };
}));
