/* Rewind - live security radar. Canvas, no dependencies, no build step.
 * window.RWRadar.mount(el, { t, onSelect, reducedMotion }) -> { update, setPaused, seek, destroy }
 * Pure helpers (polarFor, riskColor, riskBand, layoutRings, hitTest, blipSize) are exported for the node tests. */
(function (root, factory) {
  'use strict';
  var api = factory();
  if (typeof module !== 'undefined' && module.exports) { module.exports = api; }
  if (typeof window !== 'undefined') { window.RWRadar = api; }
}(this, function () {
  'use strict';

  var TAU = Math.PI * 2;
  var SWEEP = 0.94;            // share of the circle used by the time window (the rest is the label gap at 12 o'clock)
  var TOP = -Math.PI / 2;
  var BEAM_PERIOD = 8000;      // ms for one beam turn
  var BEAM_TRAIL = 1.25;       // radians of phosphor trail
  var MAX_EVENTS = 2400;       // ring buffer size
  var REPLAY_SECONDS = 14;     // a full replay of the window takes this long
  var PULSE_MS = 1700;
  var FLASH_MS = 7000;
  var KINDS = ['change', 'encrypted', 'ransom_name', 'decoy', 'download', 'share', 'delete'];

  var DARK = { ok: '#2ee6a6', warn: '#ffb547', bad: '#ff4d6d', frozen: '#8892a6', text: '#e9eeff', text2: '#9aa6c8', ring: 'rgba(140,165,235,.20)', lane: 'rgba(120,150,235,.065)', tick: 'rgba(160,180,240,.38)', beam: '90,210,255', accent: '#5ad2ff', dark: true };

  var FALLBACK = { rad_title: 'Live radar of file changes', rad_kbd: 'Arrow keys move between changes, Enter selects.' };
  function defaultT(k, p) {
    var s = FALLBACK[k] !== undefined ? FALLBACK[k] : k;
    return p ? s.replace(/\{(\w+)\}/g, function (m, n) { return p[n] !== undefined ? p[n] : m; }) : s;
  }

  /* ---------- pure helpers ---------- */
  function clamp(v, a, b) { return v < a ? a : (v > b ? b : v); }
  function mod(a, n) { return ((a % n) + n) % n; }

  // deterministic number in [-1, 1] from a string/number id (FNV-1a), so blips keep their spot between frames
  function jitterFor(id) {
    var s = String(id), h = 2166136261;
    for (var i = 0; i < s.length; i++) { h ^= s.charCodeAt(i); h = Math.imul(h, 16777619); }
    return ((h >>> 0) % 20001) / 10000 - 1;
  }

  function riskBand(risk, kind) {
    if (kind === 'encrypted' || kind === 'ransom_name') { return 'bad'; }
    var b = risk >= 70 ? 'bad' : (risk >= 35 ? 'warn' : 'ok');
    if (kind === 'decoy' && b === 'ok') { b = 'warn'; }
    return b;
  }
  function riskColor(risk, kind, palette) {
    var p = palette || DARK;
    return p[riskBand(risk, kind)];
  }
  // dot size in CSS px from byte volume (log scale, 3..9)
  function blipSize(bytes) {
    var b = Math.max(0, +bytes || 0);
    return 3 + 6 * clamp(Math.log(b + 1) / Math.LN10 / 8, 0, 1);
  }

  // one lane per device. Lane i is centred at minR + (i + .5) * step; width is the usable thickness for jitter.
  function layoutRings(devices, maxR, minR) {
    devices = devices || [];
    minR = minR === undefined ? Math.max(18, maxR * 0.14) : minR;
    var n = devices.length, out = [];
    if (!n || maxR <= minR) { return out; }
    var step = (maxR - minR) / n;
    for (var i = 0; i < n; i++) {
      var d = devices[i];
      out.push({ id: d.id, label: d.label, frozen: !!d.frozen, lastSeen: d.lastSeen, index: i, r: minR + (i + 0.5) * step, w: Math.min(step * 0.78, 30), step: step });
    }
    return out;
  }

  // angle + radius (relative to the centre) of an event. Time flows clockwise, "now" sits at 12 o'clock and
  // older changes trail counter clockwise. viewEnd is the time at the dial's top.
  function polarFor(ev, ring, viewEnd, windowSec, cx, cy) {
    var frac = clamp((viewEnd - ev.ts) / windowSec, 0, 1);
    var a = TOP - frac * TAU * SWEEP;
    var r = ring.r + jitterFor(ev.id) * Math.max(0, ring.w / 2 - 3);
    return { angle: a, r: r, x: (cx || 0) + Math.cos(a) * r, y: (cy || 0) + Math.sin(a) * r };
  }
  function angleForAge(age, windowSec) { return TOP - clamp(age / windowSec, 0, 1) * TAU * SWEEP; }

  // nearest blip within tolerance. pts: [{x, y, r, ...}]
  function hitTest(pts, x, y, tol) {
    tol = tol === undefined ? 5 : tol;
    var best = null, bd = Infinity;
    for (var i = 0, n = pts.length; i < n; i++) {
      var p = pts[i], dx = p.x - x, dy = p.y - y, d = Math.sqrt(dx * dx + dy * dy) - p.r;
      if (d <= tol && d < bd) { bd = d; best = p; }
    }
    return best;
  }

  function middleTruncate(s, max) {
    s = String(s || '');
    if (s.length <= max) { return s; }
    var keep = max - 1, head = Math.ceil(keep * 0.6), tail = keep - head;
    return s.slice(0, head) + '…' + (tail > 0 ? s.slice(s.length - tail) : '');
  }

  /* ---------- widget ---------- */
  function mount(el, opts) {
    opts = opts || {};
    var doc = el.ownerDocument, win = doc.defaultView || window;
    var t = opts.t || defaultT;
    var mq = win.matchMedia ? win.matchMedia('(prefers-reduced-motion: reduce)') : null;
    var reduced = opts.reducedMotion !== undefined && opts.reducedMotion !== null ? !!opts.reducedMotion : !!(mq && mq.matches);
    var perfNow = function () { return win.performance.now(); };

    /* DOM */
    el.classList.add('rw-sec-radar');
    el.textContent = '';
    function mk(tag, cls, parent, attrs) {
      var n = doc.createElement(tag); if (cls) { n.className = cls; }
      if (attrs) { Object.keys(attrs).forEach(function (k) { n.setAttribute(k, attrs[k]); }); }
      if (parent) { parent.appendChild(n); } return n;
    }
    var stage = mk('div', 'rw-sec-radar-stage', el);
    var canvas = mk('canvas', 'rw-sec-radar-canvas', stage, { tabindex: '0', role: 'application', 'aria-label': t('rad_title'), 'aria-describedby': '' });
    var kbdId = 'rw-sec-kbd-' + Math.random().toString(36).slice(2, 8);
    var kbd = mk('span', 'rw-sec-sr', stage, { id: kbdId }); kbd.textContent = t('rad_kbd');
    canvas.setAttribute('aria-describedby', kbdId);
    var tip = mk('div', 'rw-sec-tip', stage, { role: 'tooltip', hidden: '' });
    var legend = mk('div', 'rw-sec-legend', stage, { 'aria-hidden': 'true' });
    ['ok', 'warn', 'bad'].forEach(function (b) {
      var i = mk('span', 'rw-sec-legend-i', legend); mk('i', 'rw-sec-dot rw-sec-dot--' + b, i);
      i.appendChild(doc.createTextNode(t('rad_risk_' + b)));
    });
    var live = mk('div', 'rw-sec-sr', stage, { role: 'status', 'aria-live': 'polite' });
    var scrub = mk('div', 'rw-sec-scrub', el);
    var btnPlay = mk('button', 'rw-sec-btn rw-sec-btn--icon', scrub, { type: 'button' });
    var range = mk('input', 'rw-sec-range', scrub, { type: 'range', min: '0', max: '3600', step: '5', value: '3600', 'aria-label': t('rad_scrub') });
    var timeLbl = mk('span', 'rw-sec-time', scrub, { 'aria-hidden': 'true' });
    var btnLive = mk('button', 'rw-sec-btn rw-sec-btn--live', scrub, { type: 'button', 'aria-pressed': 'true' });
    btnLive.textContent = t('rad_live');

    var ctx = canvas.getContext('2d');
    var layer = doc.createElement('canvas'), lctx = layer.getContext('2d'), layer2 = doc.createElement('canvas'), l2ctx = layer2.getContext('2d');
    var beamSprite = null, beamKey = '', halos = {};

    /* state */
    var W = 0, H = 0, dpr = 1, CX = 0, CY = 0, R = 0;
    var pal = DARK;
    var devices = [], rings = [], ringById = {};
    var list = [], byId = {};
    var windowSec = 3600, nowSec = 0, updPerf = 0, hasData = false;
    var paused = false, mode = 'live', frozenEnd = 0, playhead = 0, replaying = false, lastPlayhead = 0;
    var beamA = TOP, lastTs = 0, staticAt = 0, staticDirty = true;
    var sel = null, hov = null, focusMove = false;
    var pulses = [], vis = [], visN = 0, raf = 0, destroyed = false, alertUntil = 0;

    /* ---- palette from CSS variables (theme aware) ---- */
    function readPalette() {
      var cs = win.getComputedStyle(el);
      function v(n, d) { var s = (cs.getPropertyValue(n) || '').trim(); return s || d; }
      pal = { ok: v('--rw-sec-ok', DARK.ok), warn: v('--rw-sec-warn', DARK.warn), bad: v('--rw-sec-bad', DARK.bad), frozen: v('--rw-sec-frozen', DARK.frozen), text: v('--rw-sec-text', DARK.text), text2: v('--rw-sec-text2', DARK.text2), ring: v('--rw-sec-ring', DARK.ring), lane: v('--rw-sec-lane', DARK.lane), tick: v('--rw-sec-tick', DARK.tick), beam: v('--rw-sec-beam', DARK.beam), accent: v('--rw-sec-accent', DARK.accent), dark: v('--rw-sec-dark', '1') !== '0' };
      beamKey = ''; halos = {}; staticDirty = true;
    }

    function haloFor(color) {
      if (halos[color]) { return halos[color]; }
      var c = doc.createElement('canvas'); c.width = c.height = 64;
      var g = c.getContext('2d'), gr = g.createRadialGradient(32, 32, 0, 32, 32, 32);
      gr.addColorStop(0, color); gr.addColorStop(0.35, color); gr.addColorStop(1, 'rgba(0,0,0,0)');
      g.globalAlpha = 0.55; g.fillStyle = gr; g.fillRect(0, 0, 64, 64);
      halos[color] = c; return c;
    }

    function makeBeam() {
      var size = Math.ceil(R * 2 + 4), key = size + pal.beam;
      if (beamSprite && beamKey === key) { return; }
      beamKey = key;
      beamSprite = doc.createElement('canvas'); beamSprite.width = beamSprite.height = size * dpr;
      var g = beamSprite.getContext('2d'); g.scale(dpr, dpr);
      var c = size / 2, rgb = pal.beam;
      // the trail is a conic gradient ending at angle 0 (pointing right); fall back to stepped wedges
      if (g.createConicGradient) {
        var gr = g.createConicGradient(-BEAM_TRAIL, c, c), f = BEAM_TRAIL / TAU;
        gr.addColorStop(0, 'rgba(' + rgb + ',0)');
        gr.addColorStop(f * 0.55, 'rgba(' + rgb + ',.05)');
        gr.addColorStop(f, 'rgba(' + rgb + ',.34)');
        gr.addColorStop(f + 0.0001, 'rgba(' + rgb + ',0)');
        gr.addColorStop(1, 'rgba(' + rgb + ',0)');
        g.fillStyle = gr; g.beginPath(); g.arc(c, c, R, 0, TAU); g.fill();
      } else {
        var steps = 28;
        for (var i = 0; i < steps; i++) {
          g.fillStyle = 'rgba(' + rgb + ',' + (0.30 * Math.pow(1 - i / steps, 2.2)).toFixed(3) + ')';
          g.beginPath(); g.moveTo(c, c); g.arc(c, c, R, -(i + 1) / steps * BEAM_TRAIL, -i / steps * BEAM_TRAIL); g.closePath(); g.fill();
        }
      }
      // leading edge
      var le = g.createLinearGradient(c, c, c + R, c);
      le.addColorStop(0, 'rgba(' + rgb + ',0)'); le.addColorStop(0.5, 'rgba(' + rgb + ',.55)'); le.addColorStop(1, 'rgba(' + rgb + ',.9)');
      g.strokeStyle = le; g.lineWidth = 1.5; g.beginPath(); g.moveTo(c, c); g.lineTo(c + R, c); g.stroke();
    }

    /* ---- geometry ---- */
    function measure() {
      var r = stage.getBoundingClientRect();
      var w = Math.max(160, Math.round(r.width)), h = Math.max(160, Math.round(r.height));
      var d = Math.min(3, win.devicePixelRatio || 1);
      if (w === W && h === H && d === dpr) { return false; }
      W = w; H = h; dpr = d;
      canvas.width = Math.round(W * dpr); canvas.height = Math.round(H * dpr);
      layer.width = layer2.width = canvas.width; layer.height = layer2.height = canvas.height;
      CX = W / 2; CY = H / 2 + 6; R = Math.max(60, Math.min(W / 2 - 14, H / 2 - 22));
      beamKey = ''; staticDirty = true;
      rebuildRings();
      return true;
    }
    function rebuildRings() {
      rings = layoutRings(devices, R);
      ringById = {};
      rings.forEach(function (r) { ringById[r.id] = r; });
    }

    /* ---- static layer: dial, lanes, ticks, labels ---- */
    function ageText(sec) {
      sec = Math.max(0, Math.round(sec));
      if (sec < 90) { return t('rad_t_s', { n: sec }); }
      if (sec < 5400) { return t('rad_t_m', { n: Math.round(sec / 60) }); }
      return t('rad_t_h', { n: Math.round(sec / 3600) });
    }
    function lock(g, x, y, s, color) {
      g.save(); g.strokeStyle = color; g.fillStyle = color; g.lineWidth = 1.5 * s / 9;
      g.beginPath(); g.arc(x, y - s * 0.12, s * 0.30, Math.PI, 0); g.stroke();
      g.beginPath(); if (g.roundRect) { g.roundRect(x - s * 0.42, y - s * 0.12, s * 0.84, s * 0.62, 1.5); } else { g.rect(x - s * 0.42, y - s * 0.12, s * 0.84, s * 0.62); }
      g.fill(); g.restore();
    }
    function renderStatic(end) {
      var g = lctx; g.setTransform(dpr, 0, 0, dpr, 0, 0); g.clearRect(0, 0, W, H); l2ctx.setTransform(dpr, 0, 0, dpr, 0, 0); l2ctx.clearRect(0, 0, W, H);
      staticAt = perfNow(); staticDirty = false;
      // outer dial
      g.lineWidth = 1; g.strokeStyle = pal.ring; g.beginPath(); g.arc(CX, CY, R, 0, TAU); g.stroke();
      // time ticks every 5 minutes, label every 15
      var wmin = windowSec / 60;
      g.font = '10px system-ui, sans-serif'; g.textAlign = 'center'; g.textBaseline = 'middle';
      for (var m = 0; m < wmin; m += 5) {
        var a = angleForAge(m * 60, windowSec), major = m % 15 === 0, r0 = R - (major ? 9 : 5), c = Math.cos(a), s = Math.sin(a);
        g.strokeStyle = major ? pal.tick : pal.ring; g.beginPath(); g.moveTo(CX + c * r0, CY + s * r0); g.lineTo(CX + c * R, CY + s * R); g.stroke();
        if (major && m > 0) { g.fillStyle = pal.text2; g.fillText('−' + m + '′', CX + c * (R + 13), CY + s * (R + 11)); }
      }
      g.fillStyle = pal.text2; g.font = '600 10px system-ui, sans-serif'; g.fillText(t('rad_now'), CX, CY - R - 11);
      // lanes
      rings.forEach(function (rg) {
        var dead = rg.frozen;
        g.lineWidth = rg.w; g.strokeStyle = dead ? 'rgba(136,146,166,.10)' : pal.lane; g.beginPath(); g.arc(CX, CY, rg.r, 0, TAU); g.stroke();
        g.lineWidth = 1; g.strokeStyle = dead ? pal.frozen : pal.ring;
        if (dead) { g.setLineDash([3, 5]); } g.beginPath(); g.arc(CX, CY, rg.r, 0, TAU); g.stroke(); g.setLineDash([]);
        if (dead) { // hatched lane edges
          g.strokeStyle = 'rgba(136,146,166,.22)'; g.lineWidth = 1; g.setLineDash([1, 5]);
          g.beginPath(); g.arc(CX, CY, rg.r - rg.w / 2, 0, TAU); g.stroke(); g.beginPath(); g.arc(CX, CY, rg.r + rg.w / 2, 0, TAU); g.stroke(); g.setLineDash([]);
        }
      });
      // 12 o'clock axis
      g.strokeStyle = pal.ring; g.beginPath(); g.moveTo(CX, CY - 12); g.lineTo(CX, CY - R); g.stroke();
      // labels sit in the gap right of 12 o'clock, on their own layer above the blips
      g = l2ctx; g.textAlign = 'left'; g.textBaseline = 'middle';
      rings.forEach(function (rg) {
        var x = CX + 7, y = CY - rg.r, fs = rg.step < 22 ? 9.5 : 11, name = rg.label || String(rg.id);
        g.font = '600 ' + fs + 'px system-ui, sans-serif';
        var ls = rg.lastSeen ? ageText(end - rg.lastSeen) : '', maxPx = Math.max(60, Math.min(W / 2 - 24, 230));
        var txt = name; while (txt.length > 4 && g.measureText(txt).width > maxPx * 0.62) { txt = txt.slice(0, -2) + '…'; }
        var wName = g.measureText(txt).width, sub = rg.frozen ? t('rad_frozen') : (ls ? t('rad_seen', { t: ls }) : '');
        g.font = fs - 1 + 'px system-ui, sans-serif'; var wSub = sub ? g.measureText(sub).width + 8 : 0;
        var padL = rg.frozen ? 13 : 0, bw = padL + wName + wSub + 10;
        g.fillStyle = pal.dark ? 'rgba(8,12,30,.72)' : 'rgba(255,255,255,.82)';
        g.beginPath(); if (g.roundRect) { g.roundRect(x - 3, y - fs / 2 - 3, bw, fs + 6, 6); } else { g.rect(x - 3, y - fs / 2 - 3, bw, fs + 6); } g.fill();
        if (rg.frozen) { lock(g, x + 5, y, 9, pal.frozen); }
        g.font = '600 ' + fs + 'px system-ui, sans-serif'; g.fillStyle = rg.frozen ? pal.frozen : pal.text; g.fillText(txt, x + padL, y);
        if (sub) { g.font = fs - 1 + 'px system-ui, sans-serif'; g.fillStyle = pal.text2; g.fillText(sub, x + padL + wName + 8, y); }
      });
      // hub
      var hub = g.createRadialGradient(CX, CY, 0, CX, CY, 14);
      hub.addColorStop(0, pal.accent); hub.addColorStop(1, 'rgba(0,0,0,0)'); g.globalAlpha = 0.5; g.fillStyle = hub; g.beginPath(); g.arc(CX, CY, 14, 0, TAU); g.fill(); g.globalAlpha = 1;
      g.fillStyle = pal.accent; g.beginPath(); g.arc(CX, CY, 3, 0, TAU); g.fill();
      if (!rings.length) { g.fillStyle = pal.text2; g.font = '13px system-ui, sans-serif'; g.textAlign = 'center'; g.fillText(t('rad_empty'), CX, CY + R * 0.35); }
    }

    /* ---- time ---- */
    function viewEnd() { return (paused || mode === 'scrub') ? frozenEnd : nowSec + (perfNow() - updPerf) / 1000; }
    function cutoff(end) { return mode === 'scrub' ? playhead : end; }

    /* ---- drawing ---- */
    function draw(ts) {
      if (destroyed || !W) { return; }
      var dt = lastTs ? Math.min(64, ts - lastTs) : 16; lastTs = ts;
      var end = viewEnd();
      if (mode === 'scrub' && replaying) {
        lastPlayhead = playhead; playhead += dt / 1000 * (windowSec / REPLAY_SECONDS);
        if (playhead >= frozenEnd) { goLive(); end = viewEnd(); } else { replayCross(lastPlayhead, playhead); syncRange(); }
      }
      if (staticDirty || ts - staticAt > 15000) { renderStatic(end); }
      var cut = cutoff(end), motion = !reduced;

      // beam
      if (mode === 'scrub') { beamA = angleForAge(end - playhead, windowSec); } else if (motion && !paused) { beamA = mod(beamA + dt / BEAM_PERIOD * TAU + Math.PI, TAU) - Math.PI; }
      ctx.setTransform(dpr, 0, 0, dpr, 0, 0); ctx.clearRect(0, 0, W, H);
      ctx.drawImage(layer, 0, 0, W, H);
      if (motion || mode === 'scrub') {
        makeBeam();
        ctx.save(); ctx.translate(CX, CY); ctx.rotate(beamA); ctx.drawImage(beamSprite, -R - 2, -R - 2, R * 2 + 4, R * 2 + 4); ctx.restore();
      }

      // collect visible blips
      visN = 0;
      var lo = end - windowSec;
      for (var i = 0; i < list.length; i++) {
        var ev = list[i];
        if (ev.ts < lo || ev.ts > cut) { continue; }
        var rg = ringById[ev.deviceId]; if (!rg) { continue; }
        var p = polarFor(ev, rg, end, windowSec, CX, CY), b = vis[visN] || (vis[visN] = {});
        b.x = p.x; b.y = p.y; b.a = p.angle; b.ev = ev; b.band = riskBand(ev.risk, ev.kind); b.base = blipSize(ev.bytes); b.r = b.base; b.rg = rg;
        b.boost = (motion || mode === 'scrub') ? Math.max(0, 1 - mod(beamA - p.angle, TAU) / BEAM_TRAIL) : 0;
        b.flash = b.band === 'bad' && ev.born !== undefined && ts - ev.born < FLASH_MS;
        visN++;
      }
      vis.length = Math.max(vis.length, visN);

      // base pass, one path per colour
      var bands = ['ok', 'warn', 'bad'];
      for (var bi = 0; bi < 3; bi++) {
        var band = bands[bi], any = false;
        ctx.fillStyle = pal[band]; ctx.globalAlpha = pal.dark ? 0.62 : 0.78; ctx.beginPath();
        for (var k = 0; k < visN; k++) { var q = vis[k]; if (q.band !== band || q.rg.frozen || q.boost > 0.04) { continue; } ctx.moveTo(q.x + q.r, q.y); ctx.arc(q.x, q.y, q.r, 0, TAU); any = true; }
        if (any) { ctx.fill(); }
        // frozen lanes: greyed
        ctx.fillStyle = pal.frozen; ctx.globalAlpha = 0.45; ctx.beginPath(); any = false;
        for (var k2 = 0; k2 < visN; k2++) { var q2 = vis[k2]; if (q2.band !== band || !q2.rg.frozen) { continue; } ctx.moveTo(q2.x + q2.r, q2.y); ctx.arc(q2.x, q2.y, q2.r, 0, TAU); any = true; }
        if (any) { ctx.fill(); }
      }
      // highlighted pass: pinged by the beam, flashing, hovered, selected
      for (var j = 0; j < visN; j++) {
        var v = vis[j], col = pal[v.band], hot = v.boost > 0.04 && !v.rg.frozen;
        if (!hot && !v.flash) { continue; }
        var pulse = v.flash && motion ? 0.5 + 0.5 * Math.sin(ts / 85) : 0, rr = v.base * (1 + 0.3 * v.boost + 0.22 * pulse);
        v.r = rr;
        var hs = rr * 4.2; ctx.globalAlpha = (pal.dark ? 1 : 0.4) * clamp(0.25 + 0.75 * Math.max(v.boost, v.flash ? 0.6 + 0.4 * pulse : 0), 0, 1);
        ctx.drawImage(haloFor(col), v.x - hs, v.y - hs, hs * 2, hs * 2);
        ctx.globalAlpha = pal.dark ? 0.8 + 0.2 * v.boost : 0.95; ctx.fillStyle = col; ctx.beginPath(); ctx.arc(v.x, v.y, rr, 0, TAU); ctx.fill();
      }
      ctx.globalAlpha = 1;

      // pulses
      for (var pi = pulses.length - 1; pi >= 0; pi--) {
        var pu = pulses[pi], age = (ts - pu.t0) / PULSE_MS;
        if (age >= 1) { pulses.splice(pi, 1); continue; }
        var rg2 = ringById[pu.ev.deviceId]; if (!rg2) { continue; }
        var pp = polarFor(pu.ev, rg2, end, windowSec, CX, CY);
        for (var ring = 0; ring < (reduced ? 1 : 3); ring++) {
          var a2 = reduced ? 0.5 : age - ring * 0.18; if (a2 <= 0 || a2 >= 1) { continue; }
          var pr = reduced ? 16 : 6 + a2 * 58;
          ctx.globalAlpha = reduced ? 0.7 : Math.pow(1 - a2, 1.6) * 0.85; ctx.strokeStyle = pal.bad; ctx.lineWidth = reduced ? 2 : 2.4 * (1 - a2) + 0.6;
          ctx.beginPath(); ctx.arc(pp.x, pp.y, pr, 0, TAU); ctx.stroke();
        }
      }
      ctx.globalAlpha = 1;

      // selection + hover rings
      function ringAround(ev, col, extra, width) {
        for (var z = 0; z < visN; z++) { if (vis[z].ev === ev) { ctx.strokeStyle = col; ctx.lineWidth = width; ctx.beginPath(); ctx.arc(vis[z].x, vis[z].y, vis[z].base + extra, 0, TAU); ctx.stroke(); return vis[z]; } }
        return null;
      }
      if (hov) { ringAround(hov, pal.text, 3, 1.5); }
      if (sel) {
        var sv = ringAround(sel, pal.text, 4, 2);
        if (sv && (doc.activeElement === canvas) && focusMove) { ringAround(sel, pal.accent, 7.5, 1.5); }
      }

      ctx.drawImage(layer2, 0, 0, W, H);

      // alert state on the panel
      var alert = pulses.length > 0 || vis.slice(0, visN).some(function (q) { return q.flash; });
      if (alert !== el.classList.contains('rw-sec-radar--alert')) { el.classList.toggle('rw-sec-radar--alert', alert); }
      if (!reduced && !paused) { positionTip(); }
    }

    function replayCross(a, b) {
      for (var i = 0; i < list.length; i++) { var ev = list[i]; if (ev.ts > a && ev.ts <= b && riskBand(ev.risk, ev.kind) === 'bad') { addPulse(ev); ev.born = perfNow(); } }
    }
    function addPulse(ev) { pulses.push({ ev: ev, t0: perfNow() }); if (pulses.length > 24) { pulses.shift(); } }

    function loop(ts) { if (destroyed) { return; } raf = win.requestAnimationFrame(loop); draw(ts); }
    function start() {
      if (reduced) { renderOnce(); return; }
      if (!raf && !doc.hidden) { lastTs = 0; raf = win.requestAnimationFrame(loop); }
    }
    function stop() { if (raf) { win.cancelAnimationFrame(raf); raf = 0; } }
    var onceRaf = 0;
    function renderOnce() { if (onceRaf || destroyed) { return; } onceRaf = win.requestAnimationFrame(function (ts) { onceRaf = 0; draw(ts); }); }
    function refresh() { if (reduced) { renderOnce(); } }

    /* ---- data ---- */
    function relink() {
      for (var i = 0; i < list.length; i++) { list[i].dev = ringById[list[i].deviceId]; }
    }
    function update(data) {
      if (!data || destroyed) { return; }
      var first = !hasData; hasData = true;
      windowSec = data.windowSec > 0 ? data.windowSec : 3600;
      nowSec = data.now; updPerf = perfNow();
      range.max = String(windowSec);
      var sig = JSON.stringify((data.devices || []).map(function (d) { return [d.id, d.label, !!d.frozen, d.lastSeen]; }));
      if (sig !== update._sig) {
        update._sig = sig; devices = data.devices || []; rebuildRings(); staticDirty = true;
      }
      var newest = null, newestHigh = null, fresh = 0;
      (data.events || []).forEach(function (e) {
        var old = byId[e.id];
        if (old) { old.risk = e.risk; old.bytes = e.bytes; old.kind = e.kind; old.name = e.name; return; }
        var ev = { id: e.id, ts: e.ts, deviceId: e.deviceId, risk: +e.risk || 0, bytes: e.bytes, kind: e.kind, name: e.name };
        var high = riskBand(ev.risk, ev.kind) === 'bad';
        if (high && (!first || nowSec - ev.ts < 10)) { ev.born = perfNow(); addPulse(ev); }
        byId[ev.id] = ev; list.push(ev); fresh++;
        if (!newest || ev.ts >= newest.ts) { newest = ev; }
        if (high && (!newestHigh || ev.ts >= newestHigh.ts)) { newestHigh = ev; }
      });
      // ring buffer: drop what left the window, then cap the size
      var lo = nowSec - windowSec - 120;
      if (fresh || list.length) {
        var kept = list.filter(function (e) { if (e.ts < lo) { delete byId[e.id]; return false; } return true; });
        list = kept;
        if (list.length > MAX_EVENTS) {
          list.sort(function (a, b) { return a.ts - b.ts; });
          list.splice(0, list.length - MAX_EVENTS).forEach(function (e) { delete byId[e.id]; });
        }
      }
      relink();
      if (newestHigh && !first) { announce(newestHigh); }
      if (sel && !byId[sel.id]) { sel = null; }
      syncRange(); updateButtons(); refresh();
    }
    function announce(ev) {
      var rg = ringById[ev.deviceId];
      live.textContent = t('rad_alert', { kind: t('rad_kind_' + ev.kind), device: rg ? rg.label : ev.deviceId, name: middleTruncate(ev.name, 40) });
    }

    /* ---- transport ---- */
    function fmtOffset() { return mode === 'scrub' ? t('rad_back', { t: ageText(frozenEnd - playhead) }) : t('rad_live'); }
    function syncRange() {
      if (mode === 'scrub') { range.value = String(Math.round(windowSec - (frozenEnd - playhead))); } else { range.value = String(windowSec); }
      timeLbl.textContent = mode === 'scrub' ? fmtOffset() : '';
      range.setAttribute('aria-valuetext', fmtOffset());
    }
    function updateButtons() {
      var running = mode === 'scrub' ? replaying : !paused;
      btnPlay.textContent = '';
      var ic = doc.createElementNS('http://www.w3.org/2000/svg', 'svg'); ic.setAttribute('viewBox', '0 0 16 16'); ic.setAttribute('width', '14'); ic.setAttribute('height', '14'); ic.setAttribute('aria-hidden', 'true');
      var pth = doc.createElementNS('http://www.w3.org/2000/svg', 'path'); pth.setAttribute('d', running ? 'M4 2.5h3v11H4zM9 2.5h3v11H9z' : 'M4 2.2v11.6L13.5 8z'); pth.setAttribute('fill', 'currentColor');
      ic.appendChild(pth); btnPlay.appendChild(ic);
      btnPlay.setAttribute('aria-label', t(running ? 'rad_pause' : 'rad_play'));
      btnPlay.title = t(running ? 'rad_pause' : 'rad_play');
      var isLive = mode === 'live' && !paused;
      btnLive.setAttribute('aria-pressed', isLive ? 'true' : 'false'); btnLive.classList.toggle('is-on', isLive);
      timeLbl.textContent = mode === 'scrub' ? fmtOffset() : '';
    }
    function goLive() { mode = 'live'; paused = false; replaying = false; syncRange(); updateButtons(); start(); refresh(); }
    function setPaused(p) {
      p = !!p;
      if (mode === 'scrub') { replaying = !p; } else if (p && !paused) { frozenEnd = viewEnd(); paused = true; } else if (!p && paused) { paused = false; lastTs = 0; }
      updateButtons(); start(); refresh();
    }
    function seek(secondsAgo) {
      if (secondsAgo === null || secondsAgo === undefined || secondsAgo <= 0) { goLive(); return; }
      if (mode !== 'scrub') { frozenEnd = viewEnd(); }
      mode = 'scrub'; paused = true; replaying = false;
      playhead = frozenEnd - clamp(secondsAgo, 0, windowSec);
      syncRange(); updateButtons(); start(); refresh();
    }

    btnPlay.addEventListener('click', function () {
      if (mode === 'scrub') { if (replaying) { replaying = false; } else { if (playhead >= frozenEnd - 1) { playhead = frozenEnd - windowSec; } replaying = true; } } else { setPaused(!paused); return; }
      updateButtons(); start(); refresh();
    });
    btnLive.addEventListener('click', goLive);
    range.addEventListener('input', function () {
      var v = +range.value; if (v >= windowSec - 2) { goLive(); return; }
      seek(windowSec - v);
    });

    /* ---- pointer + keyboard ---- */
    function localXY(e) { var r = canvas.getBoundingClientRect(); return { x: e.clientX - r.left, y: e.clientY - r.top }; }
    function showTip(b) {
      if (!b) { tip.hidden = true; hov = null; canvas.style.cursor = ''; return; }
      var ev = b.ev, rg = b.rg, band = b.band;
      tip.textContent = '';
      var l1 = mk('div', 'rw-sec-tip-dev', tip); mk('i', 'rw-sec-dot rw-sec-dot--' + band, l1); l1.appendChild(doc.createTextNode(rg ? rg.label : ev.deviceId));
      mk('div', 'rw-sec-tip-name', tip).textContent = middleTruncate(ev.name, 44);
      var meta = mk('div', 'rw-sec-tip-meta', tip);
      meta.textContent = t('rad_tip_risk', { n: Math.round(ev.risk) }) + ' · ' + t('rad_kind_' + ev.kind) + ' · ' + clock(ev.ts) + ' (' + t('rad_ago', { t: ageText(viewEnd() - ev.ts) }) + ')';
      tip.hidden = false; hov = ev; tipFor = b; positionTip();
    }
    var tipFor = null;
    function positionTip() {
      if (tip.hidden || !tipFor) { return; }
      var b = tipFor; for (var i = 0; i < visN; i++) { if (vis[i].ev === tipFor.ev) { b = vis[i]; break; } }
      var tw = tip.offsetWidth, th = tip.offsetHeight, x = b.x + 14, y = b.y - th - 12;
      if (x + tw > W - 4) { x = b.x - tw - 14; } if (x < 4) { x = 4; } if (y < 4) { y = b.y + 14; }
      tip.style.transform = 'translate(' + Math.round(x) + 'px,' + Math.round(y) + 'px)';
    }
    function clock(ts) { try { return new Intl.DateTimeFormat(undefined, { hour: '2-digit', minute: '2-digit', second: '2-digit' }).format(new Date(ts * 1000)); } catch (e) { return ''; } }
    function blipsPublic() { return vis.slice(0, visN); }
    function onMove(e) {
      var p = localXY(e), b = hitTest(blipsPublic(), p.x, p.y, 6);
      if (b) { if (!hov || hov !== b.ev) { showTip(b); } canvas.style.cursor = 'pointer'; } else if (hov) { showTip(null); }
      refresh();
    }
    function select(ev) { sel = ev; if (opts.onSelect && ev) { opts.onSelect(ev); } refresh(); }
    function onClick(e) {
      var p = localXY(e), b = hitTest(blipsPublic(), p.x, p.y, 8);
      focusMove = false; if (b) { showTip(b); select(b.ev); } else { sel = null; refresh(); }
    }
    function ordered() { return list.filter(function (e) { return ringById[e.deviceId] && e.ts >= viewEnd() - windowSec && e.ts <= cutoff(viewEnd()); }).sort(function (a, b) { return a.ts - b.ts || (a.id > b.id ? 1 : -1); }); }
    function moveSel(dir, vertical) {
      var o = ordered(); if (!o.length) { return; }
      var i = sel ? o.indexOf(sel) : -1, next;
      if (vertical && sel) {
        var di = ringById[sel.deviceId].index + dir, rg = rings[clamp(di, 0, rings.length - 1)];
        var cand = o.filter(function (e) { return e.deviceId === rg.id; });
        if (!cand.length) { return; }
        next = cand.reduce(function (best, e) { return Math.abs(e.ts - sel.ts) < Math.abs(best.ts - sel.ts) ? e : best; }, cand[0]);
      } else if (i < 0) { next = dir > 0 ? o[0] : o[o.length - 1]; } else { next = o[clamp(i + dir, 0, o.length - 1)]; }
      sel = next; focusMove = true; refresh();
      for (var z = 0; z < visN; z++) { if (vis[z].ev === next) { showTip(vis[z]); break; } }
      announceSel(next);
    }
    function announceSel(ev) {
      var rg = ringById[ev.deviceId];
      live.textContent = t('rad_sel', { device: rg ? rg.label : ev.deviceId, name: middleTruncate(ev.name, 40), kind: t('rad_kind_' + ev.kind), risk: Math.round(ev.risk) });
    }
    function onKey(e) {
      var k = e.key;
      if (k === 'ArrowRight') { e.preventDefault(); moveSel(1, false); }
      else if (k === 'ArrowLeft') { e.preventDefault(); moveSel(-1, false); }
      else if (k === 'ArrowUp') { e.preventDefault(); moveSel(-1, true); }
      else if (k === 'ArrowDown') { e.preventDefault(); moveSel(1, true); }
      else if (k === 'Home' || k === 'End') { e.preventDefault(); var o = ordered(); if (o.length) { sel = k === 'Home' ? o[0] : o[o.length - 1]; focusMove = true; refresh(); announceSel(sel); } }
      else if ((k === 'Enter' || k === ' ') && sel) { e.preventDefault(); select(sel); }
      else if (k === 'Escape') { sel = null; showTip(null); refresh(); }
    }
    canvas.addEventListener('pointermove', onMove);
    canvas.addEventListener('pointerleave', function () { showTip(null); refresh(); });
    canvas.addEventListener('click', onClick);
    canvas.addEventListener('keydown', onKey);
    canvas.addEventListener('focus', function () { refresh(); });
    canvas.addEventListener('blur', function () { focusMove = false; showTip(null); refresh(); });

    /* ---- lifecycle ---- */
    var ro = null;
    function onResize() { if (measure()) { refresh(); } }
    if (win.ResizeObserver) { ro = new win.ResizeObserver(onResize); ro.observe(stage); } else { win.addEventListener('resize', onResize); }
    function onVis() { if (doc.hidden) { stop(); } else { start(); } }
    doc.addEventListener('visibilitychange', onVis);
    function onMq() { reduced = opts.reducedMotion !== undefined && opts.reducedMotion !== null ? !!opts.reducedMotion : !!mq.matches; if (reduced) { stop(); } start(); refresh(); }
    if (mq && mq.addEventListener) { mq.addEventListener('change', onMq); }
    var scheme = win.matchMedia ? win.matchMedia('(prefers-color-scheme: dark)') : null;
    function onScheme() { readPalette(); refresh(); }
    if (scheme && scheme.addEventListener) { scheme.addEventListener('change', onScheme); }
    var mo = null;
    if (win.MutationObserver) { mo = new win.MutationObserver(onScheme); [doc.documentElement, doc.body].forEach(function (n) { if (n) { mo.observe(n, { attributes: true, attributeFilter: ['class', 'data-theme', 'data-themes', 'data-theme-dark', 'data-theme-light'] }); } }); }

    readPalette(); measure(); updateButtons(); syncRange(); start();
    if (reduced) { renderOnce(); }

    return {
      update: update, setPaused: setPaused, seek: seek,
      destroy: function () {
        destroyed = true; stop();
        if (onceRaf) { win.cancelAnimationFrame(onceRaf); }
        if (ro) { ro.disconnect(); } else { win.removeEventListener('resize', onResize); }
        if (mo) { mo.disconnect(); }
        doc.removeEventListener('visibilitychange', onVis);
        if (mq && mq.removeEventListener) { mq.removeEventListener('change', onMq); }
        if (scheme && scheme.removeEventListener) { scheme.removeEventListener('change', onScheme); }
        el.textContent = ''; el.classList.remove('rw-sec-radar', 'rw-sec-radar--alert');
      },
      // for the harness / perf measurement only
      _draw: function (ts) { draw(ts); },
      _count: function () { return visN; }
    };
  }

  return { mount: mount, polarFor: polarFor, riskColor: riskColor, riskBand: riskBand, layoutRings: layoutRings, hitTest: hitTest, blipSize: blipSize, jitterFor: jitterFor, angleForAge: angleForAge, middleTruncate: middleTruncate, KINDS: KINDS, SWEEP: SWEEP, MAX_EVENTS: MAX_EVENTS };
}));
