/* Rewind - app page. Vanilla JS, no build step. */
(function (root) {
  'use strict';
  var doc = root.document;
  var S = root.RW_I18N || {};
  var lang = doc && doc.documentElement ? ((doc.documentElement.getAttribute('lang') || 'en') + '').slice(0, 2) : 'en';
  var STR = S[lang] || S.en || {};
  var SVGNS = 'http://www.w3.org/2000/svg';
  var reduce = root.matchMedia && root.matchMedia('(prefers-reduced-motion: reduce)').matches;

  function t(k, p) {
    var s = STR[k] !== undefined ? STR[k] : ((S.en || {})[k] !== undefined ? S.en[k] : k);
    return p ? s.replace(/\{(\w+)\}/g, function (m, n) { return p[n] !== undefined ? p[n] : m; }) : s;
  }

  function h(tag, attrs, kids) {
    var el = doc.createElement(tag);
    Object.keys(attrs || {}).forEach(function (k) {
      var v = attrs[k];
      if (k === 'text') { el.textContent = v; } else if (k === 'class') { el.className = v; } else if (k.indexOf('on') === 0) { el.addEventListener(k.slice(2), v); } else if (v !== false && v !== null && v !== undefined) { el.setAttribute(k, v); }
    });
    [].concat(kids || []).forEach(function (c) { if (c !== null && c !== undefined && c !== false) { el.appendChild(typeof c === 'string' ? doc.createTextNode(c) : c); } });
    return el;
  }
  function svg(tag, attrs, kids) {
    var el = doc.createElementNS(SVGNS, tag);
    Object.keys(attrs || {}).forEach(function (k) { el.setAttribute(k, attrs[k]); });
    [].concat(kids || []).forEach(function (c) { if (c) { el.appendChild(c); } });
    return el;
  }
  function clear(el) { while (el.firstChild) { el.removeChild(el.firstChild); } return el; }

  /* ---------- helpers (also exported for tests) ---------- */
  function ago(sec) {
    sec = Math.max(0, Math.round(sec));
    if (sec < 90) { return sec + ' s'; }
    if (sec < 5400) { return Math.round(sec / 60) + ' min'; }
    if (sec < 172800) { return Math.round(sec / 3600) + ' h'; }
    return Math.round(sec / 86400) + ' d';
  }
  function deviceName(ua) {
    ua = ua || '';
    if (/mirall|nextcloud-desktop/i.test(ua)) { return 'Nextcloud Desktop'; }
    if (/android/i.test(ua)) { return 'Android'; }
    if (/ios|iphone|ipad/i.test(ua)) { return 'iPhone / iPad'; }
    if (/mozilla|safari|chrome|firefox/i.test(ua)) { return 'Browser'; }
    return ua.split('/')[0].slice(0, 28) || '?';
  }
  function fmtDate(ts) {
    try { return new Intl.DateTimeFormat(lang, { weekday: 'short', day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' }).format(new Date(ts * 1000)); } catch (e) { return new Date(ts * 1000).toLocaleString(); }
  }
  function fmtTime(ts) {
    try { return new Intl.DateTimeFormat(lang, { hour: '2-digit', minute: '2-digit' }).format(new Date(ts * 1000)); } catch (e) { return ''; }
  }
  function fmtClock(ts) {
    try { return new Intl.DateTimeFormat(lang, { hour: '2-digit', minute: '2-digit', second: '2-digit' }).format(new Date(ts * 1000)); } catch (e) { return ''; }
  }
  function fmtDay(ts) {
    try { return new Intl.DateTimeFormat(lang, { weekday: 'long', day: 'numeric', month: 'long' }).format(new Date(ts * 1000)); } catch (e) { return new Date(ts * 1000).toDateString(); }
  }
  function clamp(v, a, b) { return Math.max(a, Math.min(b, v)); }
  function pad(n) { return (n < 10 ? '0' : '') + n; }
  function fmtBytes(n) {
    if (n === null || n === undefined) { return '–'; }
    var u = ['B', 'KB', 'MB', 'GB', 'TB'], i = 0; n = +n;
    while (n >= 1024 && i < u.length - 1) { n /= 1024; i++; }
    return (i === 0 ? n : n.toFixed(n < 10 ? 1 : 0)) + ' ' + u[i];
  }
  function fmtDur(sec) {
    if (sec === null || sec === undefined) { return '–'; }
    sec = Math.max(0, Math.round(sec));
    if (sec < 60) { return sec + ' s'; }
    if (sec < 3600) { return Math.floor(sec / 60) + ' min ' + (sec % 60 ? (sec % 60) + ' s' : ''); }
    return Math.floor(sec / 3600) + ' h ' + Math.round((sec % 3600) / 60) + ' min';
  }
  /** unified diff hunks -> side by side rows: removed lines on the left, added ones on the right, paired up */
  function sideRows(rows) {
    var out = [], i = 0;
    while (i < rows.length) {
      var r = rows[i];
      if (r.t === '=') { out.push({ l: r, r: r }); i++; continue; }
      var del = [], add = [];
      while (i < rows.length && rows[i].t === '-') { del.push(rows[i++]); }
      while (i < rows.length && rows[i].t === '+') { add.push(rows[i++]); }
      for (var k = 0; k < Math.max(del.length, add.length); k++) { out.push({ l: del[k] || null, r: add[k] || null }); }
    }
    return out;
  }
  /** 0..8 bits per byte -> plain words */
  function entropyLabel(e, encrypted) {
    if (e === null || e === undefined) { return 'ent_unknown'; }
    if (e >= 7.5 && !encrypted) { return 'ent_dense'; }
    return e >= 7.5 ? 'ent_random' : (e >= 6 ? 'ent_dense' : 'ent_plain');
  }
  /** stroke offset of a gauge ring (circumference c) for a score 0..100 */
  function gaugeOffset(score, c) { return c * (1 - clamp(score || 0, 0, 100) / 100); }
  /** activity items grouped per calendar day (newest first): [{ day: 'today'|'yesterday'|ts, items }] */
  function groupByDay(items, now) {
    var d0 = new Date(now * 1000); d0.setHours(0, 0, 0, 0);
    var today = d0.getTime() / 1000, groups = [], cur = null;
    items.forEach(function (i) {
      var d = new Date(i.ts * 1000); d.setHours(0, 0, 0, 0);
      var k = d.getTime() / 1000, label = k >= today ? 'today' : (k >= today - 86400 ? 'yesterday' : k);
      if (!cur || cur.key !== k) { cur = { key: k, day: label, items: [] }; groups.push(cur); }
      cur.items.push(i);
    });
    return groups;
  }

  /* ---------- api ---------- */
  function token() { return doc.head.getAttribute('data-requesttoken') || (root.OC && root.OC.requestToken) || ''; }
  function url(path) { return root.OC && root.OC.generateUrl ? root.OC.generateUrl('/apps/rewind' + path) : '/index.php/apps/rewind' + path; }
  function api(method, path, body, extra) {
    var init = { method: method, credentials: 'same-origin', headers: { Accept: 'application/json', requesttoken: token(), 'OCS-APIRequest': 'true' } };
    if (extra) { Object.keys(extra).forEach(function (k) { init.headers[k] = extra[k]; }); }
    if (body !== undefined) { init.headers['Content-Type'] = 'application/json'; init.body = JSON.stringify(body); }
    return root.fetch(url(path), init).then(function (r) { return r.json().then(function (j) { if (!r.ok) { var e = new Error('http ' + r.status); e.data = j; throw e; } return j; }); });
  }
  function toast(msg) {
    var el = h('div', { class: 'rw-toast', role: 'status', text: msg });
    doc.body.appendChild(el);
    root.setTimeout(function () { if (el.parentNode) { el.parentNode.removeChild(el); } }, 3500);
  }

  /* ---------- state ---------- */
  var RANGES = { '6h': 6, '24h': 24, '7d': 168, '30d': 720 };
  var st = { tab: 'protect', status: null, folder: '/', range: '24h', ts: null, hist: null, preview: null, incident: null, busy: false, picker: null, last: null, drill: null };
  var ui = {};

  /* ---------- hero ---------- */
  function shieldState(s) {
    if (!s.available || !s.enabled) { return 'off'; }
    if (s.frozen) { return 'frozen'; }
    if (s.incidents.length) { return s.incidents.some(function (i) { return i.status === 'frozen'; }) ? 'frozen' : 'watch'; }
    return 'ok';
  }
  function shieldSvg() {
    var hex = 'M75 12 L128 34 V78 C128 108 106 130 75 142 C44 130 22 108 22 78 V34 Z';
    return svg('svg', { viewBox: '0 0 150 150', 'aria-hidden': 'true' }, [
      svg('circle', { class: 'rw-ring-a', cx: 75, cy: 75, r: 70, fill: 'none', stroke: 'currentColor', 'stroke-width': 1.5, 'stroke-dasharray': '3 9', opacity: .55 }),
      svg('circle', { class: 'rw-ring-b', cx: 75, cy: 75, r: 62, fill: 'none', stroke: 'currentColor', 'stroke-width': 1, 'stroke-dasharray': '40 14', opacity: .3 }),
      svg('g', { class: 'rw-core' }, [
        svg('path', { d: hex, fill: 'currentColor', opacity: .14 }),
        svg('path', { d: hex, fill: 'none', stroke: 'currentColor', 'stroke-width': 3, 'stroke-linejoin': 'round' }),
        svg('circle', { cx: 75, cy: 78, r: 22, fill: 'none', stroke: 'currentColor', 'stroke-width': 3 }),
        svg('path', { d: 'M75 64 V78 L66 84', fill: 'none', stroke: 'currentColor', 'stroke-width': 3.5, 'stroke-linecap': 'round', 'stroke-linejoin': 'round' }),
        svg('path', { d: 'M56 64 L52 56 L61 55', fill: 'none', stroke: 'currentColor', 'stroke-width': 3, 'stroke-linecap': 'round', 'stroke-linejoin': 'round' })
      ])
    ]);
  }
  function stat(icon, value, label, cls, num) {
    var v = h('b', { class: 'rw-stat-v', text: num !== undefined && !reduce ? '0' : value });
    if (num !== undefined && !reduce) { root.setTimeout(function () { countUp(v, num, value); }, 120); }
    return h('div', { class: 'rw-stat ' + (cls || '') }, [h('span', { class: 'rw-stat-i', 'aria-hidden': 'true', text: icon }), h('div', {}, [v, h('span', { class: 'rw-stat-l', text: label })])]);
  }
  function heroEl(s) {
    var state = shieldState(s);
    var titles = { ok: 'shield_ok', watch: 'shield_watch', frozen: 'shield_frozen', alert: 'shield_alert', off: 'shield_off' };
    var sub = !s.available ? t('unavailable') : (!s.enabled ? t('shield_off_sub') : t('shield_ok_sub'));
    var from = s.journalFrom;
    var chips = [];
    if (s.available) {
      chips.push(h('span', { class: 'rw-pill', text: from ? t('back_to', { date: fmtDate(from) }) : t('history_new') }));
    }
    if (s.frozen) {
      chips.push(h('button', { class: 'rw-btn rw-btn-light', type: 'button', text: '🔓 ' + t('unfreeze'), onclick: function () { if (root.confirm(t('unfreeze_confirm'))) { api('POST', '/api/unfreeze', {}).then(function () { reload(false); }); } } }));
    }
    if (s.lockdown) {
      chips.push(h('span', { class: 'rw-pill rw-pill-lock', text: '🔒 ' + t('lk_pill') }));
    } else if (s.available && s.enabled) {
      chips.push(h('button', { class: 'rw-btn rw-btn-ghost rw-btn-sm', type: 'button', text: '🚨 ' + t('lk_button_short'), onclick: function () { showTab('security'); } }));
    }
    var stats = null;
    if (s.available && s.enabled) {
      var days = from ? Math.max(0, Math.floor((s.now - from) / 86400)) : 0, d = s.drill;
      stats = h('div', { class: 'rw-stats' }, [
        stat('⏱', t('stat_days', { n: days }), t('stat_reach'), '', days),
        stat('⚡', String(ui.events24 === undefined ? '–' : ui.events24), t('stat_changes'), '', ui.events24),
        stat('🧪', d && d.score !== null ? d.score + ' %' : '–', t('stat_proof'), d ? 'rw-lv-' + d.level : '', d && d.score !== null ? d.score : undefined),
        stat('🪤', s.canary ? t('stat_on') : t('stat_off'), t('stat_decoys'), s.canary ? 'rw-lv-good' : '')
      ]);
    }
    var wrap = h('section', { class: 'rw-hero rw-state-' + state, 'aria-live': 'polite' }, [
      h('div', { class: 'rw-aurora', 'aria-hidden': 'true' }, [h('i'), h('i'), h('i')]),
      h('div', { class: 'rw-hero-main' }, [
        h('div', { class: 'rw-shield', style: 'color: var(--rw-accent)' }, [shieldSvg()]),
        h('div', { class: 'rw-hero-text' }, [h('h2', null, [h('span', { class: 'rw-dot' }), t(titles[state])]), h('p', { text: sub }), h('div', { class: 'rw-chips' }, chips)])
      ]),
      stats
    ]);
    return wrap;
  }

  /* ---------- section nav ---------- */
  function navEl(items) {
    var nav = h('nav', { class: 'rw-nav', 'aria-label': t('nav_label') });
    items.forEach(function (it) {
      nav.appendChild(h('a', { href: '#' + it[0], class: 'rw-nav-a', 'data-target': it[0], onclick: function (e) {
        e.preventDefault(); var el = doc.getElementById(it[0]); if (el) { el.scrollIntoView({ behavior: reduce ? 'auto' : 'smooth', block: 'start' }); }
      } }, [h('span', { 'aria-hidden': 'true', text: it[1] }), t(it[2])]));
    });
    if (root.IntersectionObserver) {
      var io = new root.IntersectionObserver(function (es) {
        es.forEach(function (e) { if (e.isIntersecting) { [].forEach.call(nav.children, function (a) { a.classList.toggle('rw-on', a.getAttribute('data-target') === e.target.id); }); } });
      }, { rootMargin: '-35% 0px -60% 0px' });
      root.setTimeout(function () { items.forEach(function (it) { var el = doc.getElementById(it[0]); if (el) { io.observe(el); } }); }, 0);
    }
    return nav;
  }

  /* ---------- empty states ---------- */
  function emptyEl(kind, text) {
    var art = {
      quiet: [svg('circle', { cx: 60, cy: 60, r: 44, fill: 'none', stroke: 'currentColor', 'stroke-width': 2, 'stroke-dasharray': '4 7', class: 'rw-e-spin' }),
        svg('path', { d: 'M60 30 L84 40 V60 C84 76 74 86 60 92 C46 86 36 76 36 60 V40 Z', fill: 'currentColor', opacity: .15 }),
        svg('path', { d: 'M48 61 L57 70 L74 52', fill: 'none', stroke: 'currentColor', 'stroke-width': 4, 'stroke-linecap': 'round', 'stroke-linejoin': 'round', class: 'rw-e-draw' })],
      clock: [svg('circle', { cx: 60, cy: 60, r: 34, fill: 'currentColor', opacity: .12 }), svg('circle', { cx: 60, cy: 60, r: 34, fill: 'none', stroke: 'currentColor', 'stroke-width': 3 }),
        svg('path', { d: 'M60 40 V60 L74 68', fill: 'none', stroke: 'currentColor', 'stroke-width': 4, 'stroke-linecap': 'round', class: 'rw-e-hand' }),
        svg('circle', { cx: 98, cy: 28, r: 3, fill: 'currentColor', class: 'rw-e-tw' }), svg('circle', { cx: 22, cy: 90, r: 2.5, fill: 'currentColor', class: 'rw-e-tw2' }), svg('circle', { cx: 100, cy: 92, r: 2, fill: 'currentColor', class: 'rw-e-tw' })],
      flask: [svg('path', { d: 'M50 24 H70 M54 24 V50 L36 86 C34 92 38 96 44 96 H76 C82 96 86 92 84 86 L66 50 V24', fill: 'none', stroke: 'currentColor', 'stroke-width': 3, 'stroke-linejoin': 'round' }),
        svg('path', { d: 'M43 76 H77 L83 88 C84 92 81 94 77 94 H43 C39 94 36 92 37 88 Z', fill: 'currentColor', opacity: .25, class: 'rw-e-fill' }),
        svg('circle', { cx: 56, cy: 84, r: 3, fill: 'currentColor', class: 'rw-e-bub' }), svg('circle', { cx: 66, cy: 80, r: 2, fill: 'currentColor', class: 'rw-e-bub2' })]
    };
    return h('div', { class: 'rw-empty rw-empty-art' }, [svg('svg', { viewBox: '0 0 120 120', 'aria-hidden': 'true' }, art[kind] || art.clock), h('p', { text: text })]);
  }
  function skeleton() {
    return h('div', { class: 'rw-skel', 'aria-busy': 'true', 'aria-label': t('loading') }, [h('div', { class: 'rw-sk rw-sk-hero' }), h('div', { class: 'rw-sk rw-sk-nav' }), h('div', { class: 'rw-sk rw-sk-machine' }), h('div', { class: 'rw-sk rw-sk-row' }), h('div', { class: 'rw-sk rw-sk-row' })]);
  }

  /* ---------- incidents ---------- */
  function reasonList(r) { return h('div', { class: 'rw-reasons' }, (r || []).map(function (x) { return h('span', { text: t('reason_' + x) }); })); }
  function incidentEl(i) {
    var frozen = i.status === 'frozen';
    var now = st.status.now;
    return h('section', { class: 'rw-incident' + (frozen ? '' : ' rw-watching'), role: 'alert' }, [
      h('span', { class: 'rw-i-siren', 'aria-hidden': 'true' }),
      h('div', { class: 'rw-i-text' }, [
        h('strong', { text: t('incident_title') + ' · ' + (frozen ? t('incident_frozen') : t('incident_watch')) }),
        h('span', { text: t('incident_text', { n: i.files, device: deviceName(i.ua) || i.ip, score: i.score }) + ' · ' + t('incident_when', { when: t('ago', { x: ago(now - i.started) }) }) }),
        reasonList(i.reasons)
      ]),
      h('div', { class: 'rw-i-actions' }, [
        h('button', { class: 'rw-btn rw-btn-light', type: 'button', text: t('rewind_before'), onclick: function () { chooseIncident(i); } }),
        frozen ? h('button', { class: 'rw-btn rw-btn-ghost', type: 'button', text: t('unfreeze'), onclick: function () { if (root.confirm(t('unfreeze_confirm'))) { api('POST', '/api/unfreeze', {}).then(reload); } } }) : null,
        h('button', { class: 'rw-btn rw-btn-ghost', type: 'button', text: '📄 ' + t('report'), onclick: function () { openReport(i.id); } }),
        h('button', { class: 'rw-btn rw-btn-ghost', type: 'button', text: t('false_alarm'), onclick: function () { api('POST', '/api/incident/' + i.id + '/dismiss', {}).then(reload); } })
      ])
    ]);
  }
  function chooseIncident(i) {
    st.incident = i; st.folder = '/'; st.range = i.started < st.status.now - 24 * 3600 ? '7d' : (i.started < st.status.now - 3600 ? '24h' : '6h');
    st.ts = i.started - 1; st.preview = null;
    refreshMachine().then(function () { ui.machine.scrollIntoView({ behavior: reduce ? 'auto' : 'smooth', block: 'start' }); doPreview(); });
  }

  /* ---------- dial ---------- */
  function buildDial() {
    var g = [];
    g.push(svg('circle', { cx: 125, cy: 125, r: 118, fill: 'rgba(255,255,255,.03)', stroke: 'rgba(255,255,255,.12)', 'stroke-width': 1.5 }));
    g.push(svg('circle', { cx: 125, cy: 125, r: 104, fill: 'none', stroke: 'rgba(255,255,255,.08)', 'stroke-width': 10 }));
    ui.arc = svg('circle', { class: 'rw-arc', cx: 125, cy: 125, r: 104, fill: 'none', stroke: 'url(#rw-grad)', 'stroke-width': 10, 'stroke-linecap': 'round', 'stroke-dasharray': '653.45', 'stroke-dashoffset': '653.45', transform: 'rotate(-90 125 125) scale(1 -1) translate(0 -250)' });
    g.push(ui.arc);
    for (var i = 0; i < 60; i++) {
      var a = i * 6 * Math.PI / 180, big = i % 5 === 0, r1 = big ? 86 : 91, r2 = 95;
      g.push(svg('line', { x1: 125 + Math.sin(a) * r1, y1: 125 - Math.cos(a) * r1, x2: 125 + Math.sin(a) * r2, y2: 125 - Math.cos(a) * r2, stroke: big ? 'rgba(255,255,255,.55)' : 'rgba(255,255,255,.2)', 'stroke-width': big ? 2 : 1 }));
    }
    ui.handH = svg('line', { class: 'rw-hand rw-hand-h', x1: 125, y1: 135, x2: 125, y2: 82, stroke: '#e9eeff', 'stroke-width': 5, 'stroke-linecap': 'round' });
    ui.handM = svg('line', { class: 'rw-hand rw-hand-m', x1: 125, y1: 138, x2: 125, y2: 58, stroke: '#5ad2ff', 'stroke-width': 3, 'stroke-linecap': 'round' });
    g.push(ui.handH, ui.handM, svg('circle', { cx: 125, cy: 125, r: 6, fill: '#8b7bff' }));
    var defs = svg('defs', null, [svg('linearGradient', { id: 'rw-grad', x1: 0, y1: 0, x2: 1, y2: 1 }, [svg('stop', { offset: '0', 'stop-color': '#5ad2ff' }), svg('stop', { offset: '1', 'stop-color': '#8b7bff' })])]);
    ui.dialTime = h('b', { text: '--:--' }); ui.dialSub = h('small', { text: '' });
    return h('div', { class: 'rw-dial' }, [svg('svg', { viewBox: '0 0 250 250', 'aria-hidden': 'true' }, [defs].concat(g)), h('div', { class: 'rw-dial-center' }, [ui.dialTime, ui.dialSub])]);
  }
  function updateDial() {
    if (!ui.handH || st.ts === null) { return; }
    var d = new Date(st.ts * 1000);
    ui.handH.style.transform = 'rotate(' + (((d.getHours() % 12) + d.getMinutes() / 60) * 30) + 'deg)';
    ui.handM.style.transform = 'rotate(' + (d.getMinutes() * 6 + d.getSeconds() * .1) + 'deg)';
    var span = Math.max(1, st.status.now - (st.hist ? st.hist.from : st.status.now - RANGES[st.range] * 3600));
    var frac = clamp((st.status.now - st.ts) / span, 0, 1);
    ui.arc.setAttribute('stroke-dashoffset', String(653.45 * (1 - frac)));
    ui.dialTime.textContent = pad(d.getHours()) + ':' + pad(d.getMinutes());
    ui.dialSub.textContent = '−' + ago(st.status.now - st.ts);
  }

  /* ---------- timeline ---------- */
  function drawTimeline() {
    var cv = ui.canvas; if (!cv) { return; }
    var w = cv.clientWidth, hgt = cv.clientHeight, dpr = root.devicePixelRatio || 1;
    if (cv.width !== Math.round(w * dpr)) { cv.width = Math.round(w * dpr); cv.height = Math.round(hgt * dpr); }
    var c = cv.getContext('2d'); c.setTransform(dpr, 0, 0, dpr, 0, 0); c.clearRect(0, 0, w, hgt);
    var H = st.hist; if (!H) { return; }
    var from = H.from, to = H.to, span = Math.max(1, to - from), plotH = hgt - 26;
    var max = 1; H.buckets.forEach(function (b) { if (b[1] > max) { max = b[1]; } });
    // grid
    c.strokeStyle = 'rgba(255,255,255,.07)'; c.lineWidth = 1;
    for (var g = 1; g < 4; g++) { var gy = Math.round(plotH * g / 4) + .5; c.beginPath(); c.moveTo(0, gy); c.lineTo(w, gy); c.stroke(); }
    var bw = Math.max(2, (w / H.buckets.length) - 1.5);
    H.buckets.forEach(function (b) {
      if (b[1] === 0) { return; }
      var x = (b[0] - from) / span * w, bh = Math.max(3, Math.sqrt(b[1] / max) * (plotH - 8));
      var bad = b[2] > 0;
      var grad = c.createLinearGradient(0, plotH - bh, 0, plotH);
      grad.addColorStop(0, bad ? '#ff4d6d' : '#8b7bff'); grad.addColorStop(1, bad ? 'rgba(255,77,109,.35)' : 'rgba(90,210,255,.45)');
      c.fillStyle = grad; c.beginPath();
      if (c.roundRect) { c.roundRect(x, plotH - bh, bw, bh, 2); } else { c.rect(x, plotH - bh, bw, bh); }
      c.fill();
    });
    // labels
    c.fillStyle = 'rgba(233,238,255,.55)'; c.font = '11px system-ui, sans-serif'; c.textBaseline = 'alphabetic';
    [[0, 'left'], [.5, 'center'], [1, 'right']].forEach(function (p) {
      c.textAlign = p[1]; var ts = from + span * p[0]; c.fillText(RANGES[st.range] > 30 ? fmtDate(ts).replace(/,.*$/, '') + ' ' + fmtTime(ts) : fmtTime(ts), clamp(p[0] * w, 4, w - 4), hgt - 8);
    });
    // cursor
    if (st.ts !== null) {
      var cx = clamp((st.ts - from) / span * w, 0, w);
      var sh = c.createLinearGradient(cx - 18, 0, cx + 18, 0);
      sh.addColorStop(0, 'rgba(90,210,255,0)'); sh.addColorStop(.5, 'rgba(90,210,255,.22)'); sh.addColorStop(1, 'rgba(90,210,255,0)');
      c.fillStyle = sh; c.fillRect(cx - 18, 0, 36, plotH);
      c.strokeStyle = '#5ad2ff'; c.lineWidth = 2; c.shadowColor = '#5ad2ff'; c.shadowBlur = 12; c.beginPath(); c.moveTo(cx, 0); c.lineTo(cx, plotH); c.stroke(); c.shadowBlur = 0;
      c.fillStyle = '#fff'; c.beginPath(); c.arc(cx, plotH / 2, 7, 0, Math.PI * 2); c.fill(); c.strokeStyle = '#5ad2ff'; c.lineWidth = 3; c.stroke();
      // dim the part that will be undone (after the cursor)
      c.fillStyle = 'rgba(255,77,109,.06)'; c.fillRect(cx, 0, w - cx, plotH);
    }
  }
  function tsFromEvent(ev) {
    var r = ui.canvas.getBoundingClientRect(), f = clamp((ev.clientX - r.left) / r.width, 0, 1);
    return Math.round(st.hist.from + f * (st.hist.to - st.hist.from));
  }
  function setTs(ts, keepPreview) {
    st.ts = clamp(ts, st.hist ? st.hist.from : ts, st.status.now - 1);
    if (!keepPreview) { st.preview = null; renderPreview(); }
    updateReadout(); updateDial(); drawTimeline();
  }
  function bindTimeline() {
    var drag = false;
    ui.canvas.addEventListener('pointerdown', function (e) { if (!st.hist) { return; } drag = true; ui.canvas.setPointerCapture(e.pointerId); setTs(tsFromEvent(e)); });
    ui.canvas.addEventListener('pointermove', function (e) {
      if (!st.hist) { return; }
      var ts = tsFromEvent(e);
      if (drag) { setTs(ts); }
      var r = ui.canvas.getBoundingClientRect(); ui.tip.style.left = clamp(e.clientX - r.left, 40, r.width - 40) + 'px'; ui.tip.textContent = fmtDate(ts); ui.tip.style.opacity = 1;
    });
    ui.canvas.addEventListener('pointerleave', function () { ui.tip.style.opacity = 0; });
    ui.canvas.addEventListener('pointerup', function () { drag = false; });
    ui.canvas.addEventListener('keydown', function (e) {
      var step = st.hist ? st.hist.bucket : 600;
      if (e.key === 'ArrowLeft') { setTs(st.ts - step); e.preventDefault(); } else if (e.key === 'ArrowRight') { setTs(st.ts + step); e.preventDefault(); } else if (e.key === 'Enter') { doPreview(); }
    });
    root.addEventListener('resize', drawTimeline);
  }
  function updateReadout() {
    if (!ui.readout || st.ts === null) { return; }
    clear(ui.readout).appendChild(h('span', { text: t('go_to') }));
    ui.readout.appendChild(h('b', { text: fmtDate(st.ts) }));
    ui.readout.appendChild(h('span', { text: t('ago', { x: ago(st.status.now - st.ts) }) }));
  }

  /* ---------- machine card ---------- */
  function folderLabel() { return st.folder === '/' ? t('all_files') : st.folder; }
  function buildMachine() {
    ui.folderBtn = h('button', { class: 'rw-folder', type: 'button', 'aria-label': t('folder'), onclick: togglePicker });
    ui.pickerBox = h('div', {});
    ui.readout = h('div', { class: 'rw-readout' });
    ui.canvas = h('canvas', { class: 'rw-canvas', tabindex: '0', role: 'slider', 'aria-label': t('machine_title'), 'aria-valuetext': '' });
    ui.tip = h('div', { class: 'rw-tip' });
    ui.rangeRow = h('div', { class: 'rw-bar' });
    ui.quickRow = h('div', { class: 'rw-row' });
    ui.previewBox = h('div', {});
    ui.dial = buildDial();
    ui.machine = h('section', { class: 'rw-machine', id: 'rw-machine' }, [
      h('h3', { text: t('machine_title') }), h('p', { class: 'rw-sub', text: t('machine_sub') }),
      h('div', { class: 'rw-bar' }, [h('span', { class: 'rw-muted', style: 'color: var(--rw-ink2)', text: t('folder') + ':' }), ui.folderBtn, h('span', { class: 'rw-spacer' }), ui.rangeRow]),
      ui.pickerBox,
      h('div', { class: 'rw-grid' }, [ui.dial, h('div', {}, [ui.readout, h('div', { class: 'rw-canvas-wrap' }, [ui.canvas, ui.tip]), h('p', { class: 'rw-hint', text: t('activity_hint') }), ui.quickRow])]),
      ui.previewBox
    ]);
    bindTimeline();
    return ui.machine;
  }
  function renderRange() {
    clear(ui.rangeRow);
    Object.keys(RANGES).forEach(function (k) {
      ui.rangeRow.appendChild(h('button', { class: 'rw-chip', type: 'button', 'aria-pressed': st.range === k ? 'true' : 'false', text: t('range_' + k), onclick: function () { st.range = k; st.preview = null; refreshMachine(); } }));
    });
  }
  function renderQuick() {
    clear(ui.quickRow);
    var now = st.status.now, items = [];
    if (st.incident) { items.push(['quick_attack', st.incident.started - 1]); }
    var d = new Date(now * 1000); d.setHours(0, 0, 0, 0);
    items.push(['quick_hour', now - 3600], ['quick_yesterday', Math.round(d.getTime() / 1000) - 12 * 3600], ['quick_week', now - 7 * 86400]);
    items.forEach(function (it) {
      ui.quickRow.appendChild(h('button', { class: 'rw-chip', type: 'button', text: t(it[0]), onclick: function () {
        var need = Math.ceil((now - it[1]) / 3600) + 1;
        if (need > RANGES[st.range]) { st.range = need <= 24 ? '24h' : (need <= 168 ? '7d' : '30d'); st.ts = it[1]; refreshMachine(); } else { setTs(it[1]); }
      } }));
    });
  }
  function refreshMachine() {
    ui.folderBtn.textContent = '📁 ' + folderLabel();
    renderRange(); renderQuick();
    var qs = '?folder=' + encodeURIComponent(st.folder) + '&hours=' + RANGES[st.range];
    return api('GET', '/api/histogram' + qs).then(function (hist) {
      st.hist = hist;
      var def = st.ts === null ? st.status.now - 3600 : st.ts;
      st.ts = clamp(def, hist.from, st.status.now - 1);
      var any = hist.buckets.some(function (b) { return b[1] > 0; });
      ui.canvas.setAttribute('aria-valuetext', fmtDate(st.ts));
      updateReadout(); updateDial(); drawTimeline(); renderPreview();
      ui.canvas.parentNode.title = any ? '' : t('no_activity');
      loadActivity();
    }).catch(function () { toast(t('err')); });
  }

  /* ---------- folder picker ---------- */
  function togglePicker() { if (ui.pickerBox.firstChild) { clear(ui.pickerBox); return; } loadPicker('/'); }
  function loadPicker(path) {
    api('GET', '/api/folders?path=' + encodeURIComponent(path)).then(function (r) {
      var parent = r.path.replace(/\/[^/]+$/, '') || '/';
      clear(ui.pickerBox).appendChild(h('div', { class: 'rw-picker' }, [
        h('div', { class: 'rw-bar', style: 'margin:0' }, [
          r.path !== '/' ? h('button', { class: 'rw-chip', type: 'button', text: '↑ ' + t('up'), onclick: function () { loadPicker(parent); } }) : null,
          h('strong', { text: r.path === '/' ? t('all_files') : r.path }), h('span', { class: 'rw-spacer' }),
          h('button', { class: 'rw-btn rw-btn-light', type: 'button', text: t('use_folder'), onclick: function () { st.folder = r.path; st.preview = null; clear(ui.pickerBox); refreshMachine(); } })
        ]),
        h('ul', {}, r.folders.map(function (f) { return h('li', {}, [h('button', { type: 'button', text: '📁 ' + f.name, onclick: function () { loadPicker(f.path); } })]); }))
      ]));
    });
  }

  /* ---------- preview ---------- */
  function countUp(el, to, fin) {
    var end = function () { el.textContent = fin !== undefined ? fin : to; };
    if (reduce || !to) { end(); return; }
    var t0 = root.performance.now(), dur = 800;
    (function tick(now) { var p = clamp((now - t0) / dur, 0, 1); el.textContent = Math.round(to * (1 - Math.pow(1 - p, 3))); if (p < 1) { root.requestAnimationFrame(tick); } else { end(); } }(t0));
  }
  var TILE = { rollback: ['p_rollback', '#5ad2ff', '#8b7bff'], restore: ['p_restore', '#2ee6a6', '#5ad2ff'], trash: ['p_trash', '#ffb547', '#ff4d6d'], rename: ['p_rename', '#8b7bff', '#ff7ad9'] };
  var ICON = { rollback: '↶', restore: '♻', trash: '🗑', rename: '✎' };
  function doPreview() {
    if (st.busy) { return; }
    clear(ui.previewBox).appendChild(h('p', { class: 'rw-hint', text: t('previewing') }));
    api('POST', '/api/rewind/preview', { folder: st.folder, ts: st.ts }).then(function (p) { st.preview = p; renderPreview(); }).catch(function () { toast(t('err')); renderPreview(); });
  }
  function renderPreview() {
    clear(ui.previewBox);
    var p = st.preview;
    if (!p) {
      ui.previewBox.appendChild(h('div', { class: 'rw-go-row' }, [h('button', { class: 'rw-btn rw-btn-go', type: 'button', text: t('preview'), onclick: doPreview })]));
      return;
    }
    if (p.total === 0) { ui.previewBox.appendChild(h('div', { class: 'rw-preview rw-preview-empty' }, [emptyEl('quiet', t('nothing'))])); return; }
    var tiles = h('div', { class: 'rw-tiles' }), nums = [];
    Object.keys(TILE).forEach(function (k) {
      if (!p.counts[k]) { return; }
      var n = h('b', { text: '0' }); nums.push([n, p.counts[k]]);
      tiles.appendChild(h('div', { class: 'rw-tile', style: '--c1:' + TILE[k][1] + ';--c2:' + TILE[k][2] }, [n, h('span', { text: t(TILE[k][0]) })]));
    });
    var steps = h('ul', { class: 'rw-steps' }, p.steps.slice(0, 60).map(function (s, n) {
      return h('li', { style: '--i:' + Math.min(n, 20) }, [h('span', { class: 'rw-tag rw-tag-' + s.type, text: ICON[s.type] + ' ' + t('step_' + s.type) }), h('code', { text: s.path || (s.from + ' → ' + s.to) }),
        s.status !== 'ok' ? h('span', { class: 'rw-tag rw-tag-bad', text: t('why_' + s.status) }) : null,
        h('button', { class: 'rw-cmp-btn', type: 'button', title: t('compare'), 'aria-label': t('compare') + ': ' + (s.path || s.from), onclick: function () { openCompare(s, p.from); } }, [h('span', { 'aria-hidden': 'true', text: '◐' }), h('span', { class: 'rw-cmp-l', text: t('compare_short') })])]);
    }));
    var box = h('div', { class: 'rw-preview' }, [tiles, p.problems ? h('div', { class: 'rw-warn', text: '⚠ ' + t('problems', { n: p.problems }) }) : null,
      h('p', { class: 'rw-cmp-hint', text: '◐ ' + t('compare_hint') }), steps,
      h('div', { class: 'rw-go-row' }, [h('button', { class: 'rw-btn rw-btn-go', type: 'button', text: '⏪ ' + t('rewind_now'), onclick: doRewind }), h('button', { class: 'rw-btn rw-btn-ghost', type: 'button', style: 'color:var(--rw-ink)', text: t('cancel'), onclick: function () { st.preview = null; renderPreview(); } })])]);
    ui.previewBox.appendChild(box);
    nums.forEach(function (x) { countUp(x[0], x[1]); });
  }

  /* ---------- rewind animation ---------- */
  function startFx(msg, onClose) {
    var cv = h('canvas', {}), title = h('h3', { text: msg }), sub = h('p', { text: fmtDate(st.ts) });
    var clock = svg('svg', { class: 'rw-bigclock', viewBox: '0 0 120 120', 'aria-hidden': 'true' }, [
      svg('circle', { cx: 60, cy: 60, r: 54, fill: 'none', stroke: '#5ad2ff', 'stroke-width': 3, 'stroke-dasharray': '6 8' }),
      svg('line', { class: 'rw-hand-m', x1: 60, y1: 60, x2: 60, y2: 18, stroke: '#5ad2ff', 'stroke-width': 4, 'stroke-linecap': 'round', style: 'transform-origin:60px 60px;animation:rw-spin .8s linear infinite reverse' }),
      svg('line', { x1: 60, y1: 60, x2: 60, y2: 34, stroke: '#fff', 'stroke-width': 5, 'stroke-linecap': 'round', style: 'transform-origin:60px 60px;animation:rw-spin 9.6s linear infinite reverse' })
    ]);
    var ov = h('div', { class: 'rw-overlay', role: 'status' }, [cv, clock, title, sub]);
    ui.machine.appendChild(ov); ui.dial.classList.add('rw-spinning');
    var c = cv.getContext('2d'), W, H, parts = [], alive = true, mode = 'rewind', burst = [];
    function size() { W = cv.width = ov.clientWidth; H = cv.height = ov.clientHeight; }
    size();
    for (var i = 0; i < 70; i++) { parts.push({ x: Math.random() * W, y: Math.random() * H, v: 6 + Math.random() * 16, s: 3 + Math.random() * 7, a: .25 + Math.random() * .6, hue: Math.random() < .5 ? 190 : 255 }); }
    (function frame() {
      if (!alive) { return; }
      c.clearRect(0, 0, W, H);
      if (mode === 'rewind') {
        parts.forEach(function (p) {
          p.x -= p.v; if (p.x < -40) { p.x = W + 20; p.y = Math.random() * H; }
          var g = c.createLinearGradient(p.x, 0, p.x + p.v * 5, 0); g.addColorStop(0, 'hsla(' + p.hue + ',90%,65%,' + p.a + ')'); g.addColorStop(1, 'hsla(' + p.hue + ',90%,65%,0)');
          c.fillStyle = g; c.fillRect(p.x, p.y, p.v * 5, p.s * .5); c.fillStyle = 'hsla(' + p.hue + ',90%,75%,' + p.a + ')'; c.fillRect(p.x, p.y - p.s / 2, p.s, p.s);
        });
      } else {
        burst.forEach(function (b) { b.x += b.vx; b.y += b.vy; b.vy += .12; b.life -= .016; c.globalAlpha = Math.max(0, b.life); c.fillStyle = 'hsl(' + b.h + ',90%,65%)'; c.fillRect(b.x, b.y, b.s, b.s * .6); });
        c.globalAlpha = 1;
      }
      root.requestAnimationFrame(frame);
    }());
    return {
      done: function (ok, text, detail, undoFn) {
        mode = 'done'; ui.dial.classList.remove('rw-spinning');
        for (var k = 0; k < 90; k++) { var a = Math.random() * Math.PI * 2, sp = 3 + Math.random() * 8; burst.push({ x: W / 2, y: H / 2 - 20, vx: Math.cos(a) * sp, vy: Math.sin(a) * sp - 4, s: 5 + Math.random() * 7, life: 1.4, h: ok ? 140 + Math.random() * 110 : 20 }); }
        clear(ov).appendChild(cv);
        ov.appendChild(svg('svg', { class: 'rw-success-ring', viewBox: '0 0 120 120', 'aria-hidden': 'true' }, [svg('circle', { cx: 60, cy: 60, r: 54, fill: 'none', stroke: ok ? '#2ee6a6' : '#ffb547', 'stroke-width': 5, 'stroke-linecap': 'round', transform: 'rotate(-90 60 60)' }), svg('path', { d: 'M36 62 L54 80 L86 42', fill: 'none', stroke: '#fff', 'stroke-width': 7, 'stroke-linecap': 'round', 'stroke-linejoin': 'round' })]));
        ov.appendChild(h('h3', { text: text })); ov.appendChild(h('p', { text: detail }));
        ov.appendChild(h('div', { class: 'rw-go-row', style: 'justify-content:center' }, [
          undoFn ? h('button', { class: 'rw-btn rw-btn-ghost', type: 'button', text: '↩ ' + t('undo'), onclick: function () { stop(); undoFn(); } }) : null,
          h('button', { class: 'rw-btn rw-btn-light', type: 'button', text: 'OK', onclick: stop })
        ]));
        root.setTimeout(function () { burst = []; }, 2200);
      },
      stop: stop
    };
    function stop() { var wasDone = mode === 'done'; alive = false; ui.dial.classList.remove('rw-spinning'); if (ov.parentNode) { ov.parentNode.removeChild(ov); } if (wasDone && onClose) { var f = onClose; onClose = null; f(); } }
  }
  function doRewind() {
    if (st.busy) { return; }
    st.busy = true;
    var fx = startFx(t('rewind_running'), function () { st.preview = null; reload(true); }), t0 = Date.now(), inc = st.incident ? st.incident.id : null;
    var body = { folder: st.folder, ts: st.ts }; if (inc) { body.incident = inc; }
    api('POST', '/api/rewind', body).then(function (r) {
      var wait = Math.max(0, 2400 - (Date.now() - t0));
      root.setTimeout(function () {
        var failed = (r.failed || []).length;
        fx.done(failed === 0, t('done_title'), failed ? t('done_partial', { n: r.done, m: failed }) : t('done_text', { n: r.done }), function () { doUndo(r.op); });
        st.busy = false; st.incident = null;
      }, wait);
    }).catch(function () { fx.stop(); st.busy = false; toast(t('err')); });
  }
  function doUndo(op) {
    st.busy = true;
    var fx = startFx(t('rewind_running'), function () { reload(true); });
    api('POST', '/api/rewind/undo', { op: op }).then(function (r) { root.setTimeout(function () { fx.done(true, t('undone'), t('done_text', { n: r.done }), null); st.busy = false; }, 1500); }).catch(function () { fx.stop(); st.busy = false; toast(t('err')); });
  }

  /* ---------- activity ---------- */
  var ACT = { create: ['+', '#2e9f6b'], write: ['✎', '#5a6fd6'], rename: ['⇄', '#8b7bff'], delete: ['✕', '#d6584f'], copy: ['⧉', '#3aa0c9'] };
  function loadActivity() {
    return api('GET', '/api/activity?folder=' + encodeURIComponent(st.folder) + '&days=3').then(function (r) {
      var items = r.items.slice(0, 40), now = st.status.now;
      var before = ui.events24;
      ui.events24 = r.items.reduce(function (a, i) { return a + (now - i.ts < 86400 ? i.count : 0); }, 0);
      var list;
      if (!items.length) { list = emptyEl('clock', t('no_activity')); } else {
        list = h('div', { class: 'rw-days' }, groupByDay(items, now).map(function (g) {
          return h('div', { class: 'rw-day' }, [h('div', { class: 'rw-day-h', text: g.day === 'today' ? t('today_cap') : (g.day === 'yesterday' ? t('yesterday_cap') : fmtDay(g.day)) }),
            h('ul', { class: 'rw-feed' }, g.items.map(function (i, n) {
              var a = ACT[i.action] || ['•', '#5a6a90'];
              return h('li', { class: (i.flagged ? 'rw-flag ' : '') + (i.rewind ? 'rw-rewindrow' : ''), style: '--i:' + Math.min(n, 12) }, [
                h('span', { class: 'rw-ico', style: '--ic:' + a[1], text: a[0], 'aria-hidden': 'true' }),
                h('div', { class: 'rw-main' }, [h('b', { text: t('files_n', { n: i.count }) + ' ' + t('act_' + i.action) + (i.flagged ? ' · ⚠ ' + t('flagged') : '') + (i.rewind ? ' · ⏪ ' + t('rewinding_tag') : '') }), h('div', { class: 'rw-path', text: (i.rewind ? 'Rewind' : deviceName(i.ua)) + ' · ' + i.sample[0] })]),
                h('span', { class: 'rw-when', text: fmtTime(i.ts) })]);
            }))]);
        }));
      }
      clear(ui.activityBox).appendChild(list);
      if (before !== ui.events24) { var heroNew = heroEl(st.status); if (ui.hero && ui.hero.parentNode) { ui.hero.parentNode.replaceChild(heroNew, ui.hero); ui.hero = heroNew; } }
    });
  }
  function historyEl(ops) {
    if (!ops.length) { return null; }
    return h('div', { class: 'rw-section', id: 'rw-sec-history' }, [h('h3', { text: t('history_title') }), h('div', { class: 'rw-history' }, ops.slice(0, 6).map(function (o) {
      var n = Object.keys(o.counts).reduce(function (a, k) { return a + o.counts[k]; }, 0), max = Math.max(1, n);
      return h('div', { class: 'rw-hcard rw-st-' + o.status }, [
        h('div', { class: 'rw-hcard-top' }, [h('b', { text: (o.folder === '/' ? t('all_files') : o.folder) }), h('span', { class: 'rw-badge rw-b-' + o.status, text: t('st_' + o.status) })]),
        h('span', { class: 'rw-muted', text: fmtDate(o.created) + ' → ' + fmtDate(o.target) }),
        h('div', { class: 'rw-mini', 'aria-hidden': 'true' }, Object.keys(TILE).filter(function (k) { return o.counts[k]; }).map(function (k) { return h('i', { style: 'flex:' + (o.counts[k] / max) + ';--c1:' + TILE[k][1] + ';--c2:' + TILE[k][2] }); })),
        h('span', { class: 'rw-muted', text: t('files_n', { n: n }) })]);
    }))]);
  }

  /* ---------- modal ---------- */
  function modal(title, cls) {
    var prev = doc.activeElement;
    var body = h('div', { class: 'rw-m-body' });
    var tools = h('div', { class: 'rw-m-tools' });
    var close = function () { doc.removeEventListener('keydown', onKey); back.classList.add('rw-m-out'); root.setTimeout(function () { if (back.parentNode) { back.parentNode.removeChild(back); } if (prev && prev.focus) { prev.focus(); } }, reduce ? 0 : 180); };
    var x = h('button', { class: 'rw-m-x', type: 'button', 'aria-label': t('fa_close'), text: '✕', onclick: close });
    var titleEl = h('h2', { id: 'rw-m-title', text: title });
    var box = h('div', { class: 'rw-m-box ' + (cls || ''), role: 'dialog', 'aria-modal': 'true', 'aria-labelledby': 'rw-m-title' }, [h('div', { class: 'rw-m-head' }, [titleEl, tools, x]), body]);
    var back = h('div', { class: 'rw-m', onclick: function (e) { if (e.target === back) { close(); } } }, [box]);
    function onKey(e) { if (e.key === 'Escape') { close(); } }
    doc.addEventListener('keydown', onKey);
    doc.body.appendChild(back);
    x.focus();
    body.appendChild(h('div', { class: 'rw-m-loading' }, [h('span', { class: 'rw-spinner', 'aria-hidden': 'true' }), t('loading')]));
    return { body: body, tools: tools, title: titleEl, close: close, box: box };
  }

  /* ---------- then vs now ---------- */
  function byteMap(hex, w) {
    var cv = h('canvas', { class: 'rw-bytemap', width: 16, height: 16, 'aria-hidden': 'true' });
    var c = cv.getContext && cv.getContext('2d'); if (!c || !hex) { return cv; }
    for (var i = 0; i < 256; i++) {
      var v = i * 2 < hex.length ? parseInt(hex.substr(i * 2, 2), 16) : -1;
      c.fillStyle = v < 0 ? 'rgba(127,127,127,.12)' : 'hsl(' + Math.round(190 + v / 255 * 140) + ',85%,' + Math.round(18 + v / 255 * 52) + '%)';
      c.fillRect(i % 16, Math.floor(i / 16), 1, 1);
    }
    cv.style.width = (w || 128) + 'px';
    return cv;
  }
  function sideEl(side, label, when, which) {
    if (!side) {
      return h('div', { class: 'rw-side rw-side-none rw-side-' + which }, [h('div', { class: 'rw-side-h' }, [h('b', { text: label }), when ? h('span', { text: when }) : null]),
        h('div', { class: 'rw-side-void' }, [h('span', { 'aria-hidden': 'true', text: which === 'then' ? '∅' : '🗑' }), h('p', { text: t(which === 'then' ? 'cmp_did_not_exist' : 'cmp_gone_now') })])]);
    }
    var ent = side.entropy, lab = entropyLabel(ent, side.encrypted);
    var meter = h('div', { class: 'rw-ent rw-' + lab, title: t('cmp_entropy_hint') }, [
      h('div', { class: 'rw-ent-bar' }, [h('i', { style: '--w:' + (ent === null ? 0 : clamp(ent / 8 * 100, 0, 100)).toFixed(1) + '%' })]),
      h('span', { text: (ent === null ? '–' : ent.toFixed(2)) + ' / 8 · ' + t(lab) })]);
    var facts = h('dl', { class: 'rw-facts' }, [
      h('dt', { text: t('cmp_size') }), h('dd', { text: fmtBytes(side.size) }),
      h('dt', { text: t('cmp_signature') }), h('dd', { class: side.magic === false ? 'rw-bad' : '', text: side.magic === null ? t('cmp_sig_na') : (side.magic ? '✓ ' + t('cmp_sig_ok') : '✕ ' + t('cmp_sig_bad')) }),
      h('dt', { text: t('cmp_content') }), h('dd', { class: side.encrypted ? 'rw-bad' : 'rw-good', text: side.encrypted ? '🔒 ' + t('cmp_encrypted') : '✓ ' + t('cmp_readable') })]);
    var vis = side.image ? h('div', { class: 'rw-side-img' }, [h('img', { src: side.image, alt: side.name, loading: 'lazy' })])
      : (side.kind === 'binary' ? h('div', { class: 'rw-side-bytes' }, [byteMap(side.head, 144), h('small', { text: t('cmp_bytes') })]) : null);
    return h('div', { class: 'rw-side rw-side-' + which + (side.encrypted ? ' rw-side-enc' : '') }, [
      h('div', { class: 'rw-side-h' }, [h('b', { text: label }), when ? h('span', { text: when }) : null]),
      h('code', { class: 'rw-side-name', text: side.name }), vis, meter, facts]);
  }
  function diffEl(diff) {
    if (!diff) { return null; }
    if (!diff.hunks.length) { return h('p', { class: 'rw-cmp-same', text: '＝ ' + t('cmp_text_same') }); }
    var tbl = h('div', { class: 'rw-diff', role: 'table', 'aria-label': t('cmp_diff') });
    diff.hunks.forEach(function (hk, n) {
      if (n > 0) { tbl.appendChild(h('div', { class: 'rw-diff-gap', role: 'row', text: '⋯' })); }
      sideRows(hk.rows).forEach(function (r) {
        var cell = function (x, side) {
          var kind = !x ? 'rw-d-empty' : (x.t === '=' ? 'rw-d-same' : (side === 'l' ? 'rw-d-del' : 'rw-d-add'));
          return [h('span', { class: 'rw-d-no ' + kind, text: x ? String(side === 'l' ? x.a : x.b) : '' }), h('span', { class: 'rw-d-tx ' + kind, role: 'cell', text: x ? x.text : '' })];
        };
        tbl.appendChild(h('div', { class: 'rw-diff-row', role: 'row' }, cell(r.l, 'l').concat(cell(r.r, 'r'))));
      });
    });
    return h('div', {}, [h('div', { class: 'rw-diff-sum' }, [h('span', { class: 'rw-d-add-c', text: '+' + diff.added }), h('span', { class: 'rw-d-del-c', text: '−' + diff.removed }), h('span', { class: 'rw-muted', text: t('cmp_lines') })]), tbl,
      diff.truncated ? h('p', { class: 'rw-muted', text: t('cmp_truncated') }) : null]);
  }
  function openCompare(step, ts) {
    var path = step.path || step.from, name = path.split('/').pop();
    var m = modal(t('cmp_title', { name: name }), 'rw-m-wide');
    var q = '?path=' + encodeURIComponent(path) + '&ts=' + ts + '&type=' + encodeURIComponent(step.type || '') + (step.file_id ? '&fileId=' + step.file_id : '') + (step.deleted ? '&deleted=' + step.deleted : '') + (step.to ? '&to=' + encodeURIComponent(step.to) : '');
    api('GET', '/api/compare' + q).then(function (r) {
      clear(m.body);
      var v = r.verdict;
      m.body.appendChild(h('div', { class: 'rw-verdict rw-v-' + v }, [h('span', { class: 'rw-v-ico', 'aria-hidden': 'true', text: { same: '＝', changed: '✎', encrypted: '🔒', recovered: '✓', added: '+', removed: '−', renamed: '⇄' }[v] || '•' }),
        h('div', {}, [h('b', { text: t('v_' + v) }), h('span', { text: t('v_' + v + '_sub') })])]));
      m.body.appendChild(h('div', { class: 'rw-sides' }, [sideEl(r.then, t('cmp_then'), fmtDate(ts), 'then'), h('div', { class: 'rw-sides-arrow', 'aria-hidden': 'true', text: '→' }), sideEl(r.now, t('cmp_now'), t('cmp_now_sub'), 'now')]));
      var d = diffEl(r.diff); if (d) { m.body.appendChild(h('h3', { class: 'rw-m-h3', text: t('cmp_diff') })); m.body.appendChild(d); }
      m.body.appendChild(h('p', { class: 'rw-m-note', text: t('cmp_note') }));
    }).catch(function () { clear(m.body).appendChild(emptyEl('clock', t('cmp_unavailable'))); });
  }

  /* ---------- restore drill ---------- */
  var GAUGE_C = 2 * Math.PI * 52;
  function gaugeEl(d) {
    var score = d && d.score !== null ? d.score : null, lv = d ? d.level : 'none';
    var arc = svg('circle', { class: 'rw-g-arc', cx: 60, cy: 60, r: 52, fill: 'none', 'stroke-width': 10, 'stroke-linecap': 'round', 'stroke-dasharray': GAUGE_C.toFixed(2), 'stroke-dashoffset': GAUGE_C.toFixed(2), transform: 'rotate(-90 60 60)' });
    var num = h('b', { text: score === null ? '–' : '0' });
    root.setTimeout(function () { arc.setAttribute('stroke-dashoffset', gaugeOffset(score, GAUGE_C).toFixed(2)); if (score !== null) { countUp(num, score, String(score)); } }, 60);
    return h('div', { class: 'rw-gauge rw-lv-' + lv }, [svg('svg', { viewBox: '0 0 120 120', 'aria-hidden': 'true' }, [
      svg('circle', { cx: 60, cy: 60, r: 52, fill: 'none', stroke: 'rgba(255,255,255,.08)', 'stroke-width': 10 }), arc]),
      h('div', { class: 'rw-g-c' }, [num, h('small', { text: score === null ? t('drill_none_short') : '%' })])]);
  }
  function drillEl() {
    ui.drillBox = h('div', { class: 'rw-drill-in' });
    var sec = h('section', { class: 'rw-panel rw-drill', id: 'rw-sec-drill' }, [h('div', { class: 'rw-panel-h' }, [h('div', {}, [h('h3', { text: t('drill_title') }), h('p', { class: 'rw-sub', text: t('drill_sub') })]),
      ui.drillBtn = h('button', { class: 'rw-btn rw-btn-go rw-btn-sm', type: 'button', text: '🧪 ' + t('drill_run'), onclick: runDrill })]), ui.drillBox]);
    renderDrill();
    return sec;
  }
  function renderDrill() {
    if (!ui.drillBox) { return; }
    var d = st.drill ? st.drill.latest : st.status.drill, hist = st.drill ? st.drill.history : [];
    clear(ui.drillBox);
    if (!d) { ui.drillBox.appendChild(h('div', { class: 'rw-drill-grid' }, [gaugeEl(null), h('div', { class: 'rw-drill-text' }, [h('b', { class: 'rw-drill-big', text: t('drill_none') }), h('p', { text: t('drill_explain') })])])); return; }
    var by = d.byOutcome || {};
    var chips = ['ok', 'no_history', 'unreadable', 'size_mismatch', 'encrypted'].filter(function (k) { return by[k]; }).map(function (k) { return h('span', { class: 'rw-oc rw-oc-' + k, text: by[k] + ' ' + t('oc_' + k) }); });
    var spark = hist.length > 1 ? h('div', { class: 'rw-spark', title: t('drill_history') }, hist.slice().reverse().map(function (x) { return h('i', { class: 'rw-lv-' + x.level, style: 'height:' + (x.score === null ? 8 : Math.max(10, Math.round((x.score - 50) * 2))) + '%', title: fmtDate(x.ts) + ' · ' + (x.score === null ? '–' : x.score + ' %') }); })) : null;
    ui.drillBox.appendChild(h('div', { class: 'rw-drill-grid' }, [gaugeEl(d), h('div', { class: 'rw-drill-text' }, [
      h('b', { class: 'rw-drill-big', text: t('drill_level_' + d.level) }),
      h('p', { text: t('drill_result', { ok: d.ok, n: d.ok + d.bad, when: t('ago', { x: ago(Math.max(st.status.now, Math.floor(Date.now() / 1000)) - d.ts) }) }) }),
      d.oldest ? h('p', { class: 'rw-drill-oldest' }, [h('span', { 'aria-hidden': 'true', text: '⏮ ' }), t('drill_oldest', { date: fmtDate(d.oldest) })]) : null,
      h('div', { class: 'rw-ocs' }, chips), spark])]));
    if (d.files && d.files.length) {
      ui.drillBox.appendChild(h('details', { class: 'rw-drill-files' }, [h('summary', { text: t('drill_files', { n: d.files.length }) }), h('ul', {}, d.files.map(function (f) {
        return h('li', { class: 'rw-oc-' + f.outcome }, [h('span', { class: 'rw-oc-dot', 'aria-hidden': 'true' }), h('code', { text: f.path }), h('span', { class: 'rw-muted', text: t('kind_' + f.kind) + (f.ts ? ' · ' + fmtDate(f.ts) : '') }), h('span', { class: 'rw-oc rw-oc-' + f.outcome, text: t('oc_' + f.outcome) })]);
      }))]));
    }
  }
  function loadDrill() { return api('GET', '/api/drill').then(function (r) { st.drill = r; renderDrill(); }).catch(function () {}); }
  function runDrill() {
    if (ui.drillBtn.disabled) { return; }
    ui.drillBtn.disabled = true;
    var scan = h('div', { class: 'rw-scan', role: 'status' }, [h('div', { class: 'rw-scan-radar', 'aria-hidden': 'true' }, [h('i')]), h('b', { text: t('drill_running') }), h('p', { text: t('drill_running_sub') })]);
    ui.drillBox.appendChild(scan);
    var t0 = Date.now();
    api('POST', '/api/drill', {}).then(function (r) {
      root.setTimeout(function () { st.drill = r; st.status.drill = r.latest; renderDrill(); ui.drillBtn.disabled = false; toast(r.throttled ? t('drill_throttled') : '✓ ' + t('drill_done')); }, Math.max(0, 1600 - (Date.now() - t0)));
    }).catch(function () { if (scan.parentNode) { scan.parentNode.removeChild(scan); } ui.drillBtn.disabled = false; toast(t('err')); });
  }

  /* ---------- incident report ---------- */
  function incidentsEl(list) {
    var box = h('div', { class: 'rw-inc-list' });
    if (!list.length) { box.appendChild(emptyEl('quiet', t('inc_none'))); } else {
      list.forEach(function (i) {
        box.appendChild(h('div', { class: 'rw-inc-row rw-is-' + i.status }, [
          h('span', { class: 'rw-inc-score', style: '--s:' + i.score, text: String(i.score) }),
          h('div', { class: 'rw-main' }, [h('b', { text: fmtDate(i.started) + ' · ' + deviceName(i.ua) }), h('div', { class: 'rw-path', text: (i.reasons || []).map(function (r) { return t('reason_' + r); }).join(' · ') })]),
          h('span', { class: 'rw-badge rw-b-' + i.status, text: t('is_' + i.status) }),
          h('button', { class: 'rw-btn rw-btn-sm rw-btn-outline', type: 'button', text: '📄 ' + t('report'), onclick: function () { openReport(i.id); } })]));
      });
    }
    return h('div', { class: 'rw-section', id: 'rw-sec-incidents' }, [h('h3', { text: t('inc_title') }), box]);
  }
  function chartEl(tl) {
    var W = 640, H = 120, n = tl.length, max = 1;
    tl.forEach(function (b) { max = Math.max(max, b.total + b.rewind); });
    var bw = W / Math.max(1, n), kids = [];
    for (var g = 1; g < 4; g++) { kids.push(svg('line', { x1: 0, x2: W, y1: H * g / 4, y2: H * g / 4, class: 'rw-ch-grid' })); }
    tl.forEach(function (b, k) {
      var x = k * bw, hh = b.total / max * (H - 6), hf = b.flagged / max * (H - 6), hr = b.rewind / max * (H - 6);
      if (b.total) { kids.push(svg('rect', { x: x + 1, y: H - hh, width: Math.max(1, bw - 2), height: hh, rx: 2, class: 'rw-ch-all' })); }
      if (b.flagged) { kids.push(svg('rect', { x: x + 1, y: H - hf, width: Math.max(1, bw - 2), height: hf, rx: 2, class: 'rw-ch-bad' })); }
      if (b.rewind) { kids.push(svg('rect', { x: x + 1, y: H - hh - hr, width: Math.max(1, bw - 2), height: hr, rx: 2, class: 'rw-ch-rw' })); }
    });
    return h('div', { class: 'rw-chart' }, [svg('svg', { viewBox: '0 0 ' + W + ' ' + H, preserveAspectRatio: 'none', role: 'img', 'aria-label': t('rep_chart') }, kids),
      h('div', { class: 'rw-chart-x' }, [h('span', { text: n ? fmtTime(tl[0].ts) : '' }), h('span', { text: n ? fmtTime(tl[n - 1].ts) : '' })]),
      h('div', { class: 'rw-legend' }, [h('span', { class: 'rw-lg-all', text: t('rep_lg_all') }), h('span', { class: 'rw-lg-bad', text: t('rep_lg_bad') }), h('span', { class: 'rw-lg-rw', text: t('rep_lg_rw') })])]);
  }
  function openReport(id) {
    var m = modal(t('rep_title', { id: id }), 'rw-m-wide rw-m-report');
    api('GET', '/api/incident/' + id + '/report').then(function (r) {
      var i = r.incident, sx = r.stats, op = r.operation;
      clear(m.body);
      m.tools.appendChild(h('button', { class: 'rw-btn rw-btn-sm rw-btn-outline', type: 'button', text: '🖨 ' + t('rep_print'), onclick: function () { doc.body.classList.add('rw-printing'); root.print(); root.setTimeout(function () { doc.body.classList.remove('rw-printing'); }, 500); } }));
      m.tools.appendChild(h('button', { class: 'rw-btn rw-btn-sm rw-btn-outline', type: 'button', text: '⬇ JSON', onclick: function () {
        var a = h('a', { href: 'data:application/json;charset=utf-8,' + encodeURIComponent(JSON.stringify(r, null, 2)), download: 'rewind-incident-' + id + '.json' }); doc.body.appendChild(a); a.click(); doc.body.removeChild(a);
      } }));
      m.tools.appendChild(h('a', { class: 'rw-btn rw-btn-sm rw-btn-outline', href: url('/api/incident/' + id + '/export?format=html'), target: '_blank', rel: 'noopener', text: '🧾 ' + t('rep_signed') }));
      m.tools.appendChild(h('a', { class: 'rw-btn rw-btn-sm rw-btn-outline', href: url('/api/incident/' + id + '/export?format=json'), text: '⬇ ' + t('rep_signed_json') }));
      var kpi = function (v, l, cls) { return h('div', { class: 'rw-kpi ' + (cls ? 'rw-kpi-' + cls.replace('rw-', '') : '') }, [h('b', { text: v }), h('span', { text: l })]); };
      m.body.appendChild(h('div', { class: 'rw-rep-head rw-is-' + i.status }, [
        h('div', { class: 'rw-rep-badge', 'aria-hidden': 'true' }, [shieldSvg()]),
        h('div', {}, [h('b', { text: t('is_' + i.status) + ' · ' + t('rep_score', { n: i.score }) }), h('p', { text: t('rep_lead', { user: i.uid, device: deviceName(i.ua), ip: i.ip || '–', date: fmtDate(i.started) }) }),
          h('div', { class: 'rw-reasons' }, (i.reasons || []).map(function (x) { return h('span', { text: t('reason_' + x) }); }))])]));
      m.body.appendChild(h('div', { class: 'rw-kpis' }, [
        kpi(fmtDur(sx.timeToContain), t('rep_contain'), sx.timeToContain !== null && sx.timeToContain < 120 ? 'rw-good' : ''),
        kpi(String(r.affectedTotal), t('rep_files')), kpi(String(sx.flagged), t('rep_flagged'), sx.flagged ? 'rw-bad' : ''),
        kpi(String(r.decoysHit), t('rep_decoys')), kpi(fmtDur(sx.duration), t('rep_duration')),
        kpi(op ? t('files_n', { n: Object.keys(op.counts).reduce(function (a, k) { return a + op.counts[k]; }, 0) }) : '–', t('rep_rewound'), op ? 'rw-good' : '')]));
      m.body.appendChild(h('h3', { class: 'rw-m-h3', text: t('rep_timeline') }));
      m.body.appendChild(chartEl(r.timeline));
      m.body.appendChild(h('h3', { class: 'rw-m-h3', text: t('rep_moments') }));
      m.body.appendChild(h('ol', { class: 'rw-moments' }, r.moments.map(function (x) {
        return h('li', { class: 'rw-mo-' + x.what }, [h('span', { class: 'rw-mo-t', text: fmtClock(x.ts) }), h('span', { text: t('mo_' + x.what, { n: x.n || 0 }) })]);
      })));
      var ba = sx.byAction;
      m.body.appendChild(h('h3', { class: 'rw-m-h3', text: t('rep_actions') }));
      m.body.appendChild(h('div', { class: 'rw-ocs' }, Object.keys(ba).filter(function (k) { return ba[k]; }).map(function (k) { return h('span', { class: 'rw-oc', text: ba[k] + ' ' + t('act_' + k) }); })));
      m.body.appendChild(h('h3', { class: 'rw-m-h3', text: t('rep_affected', { n: r.affectedTotal }) }));
      m.body.appendChild(h('div', { class: 'rw-rep-files' }, [h('table', {}, [h('thead', {}, [h('tr', {}, [h('th', { text: t('rep_col_file') }), h('th', { text: t('rep_col_action') }), h('th', { text: t('rep_col_time') }), h('th', { text: t('rep_col_signals') })])]),
        h('tbody', {}, r.affected.slice(0, 150).map(function (f) {
          return h('tr', { class: f.signals.length ? 'rw-bad-row' : '' }, [h('td', {}, [h('code', { text: f.path })]), h('td', { text: t('act_' + f.action) }), h('td', { text: fmtClock(f.ts) }),
            h('td', {}, f.signals.map(function (sg) { return h('span', { class: 'rw-tag rw-tag-bad', text: t('reason_' + sg) }); }))]);
        }))])]));
      if (r.affected.length > 150) { m.body.appendChild(h('p', { class: 'rw-muted', text: t('rep_more', { n: r.affected.length - 150 }) })); }
      var ig = r.integrity || {};
      m.body.appendChild(h('h3', { class: 'rw-m-h3', text: t('rep_integrity') }));
      m.body.appendChild(h('div', { class: 'rw-rep-integrity rw-ig-' + (ig.state || 'unknown') }, [h('b', { text: t('ig_state_' + (ig.state || 'unknown')) + (ig.checkedAt ? ' · ' + fmtDate(ig.checkedAt) : '') }),
        h('p', { class: 'rw-muted', text: ig.started ? t('ig_since', { date: fmtDate(ig.started), n: ig.legacyRows || 0 }) : t('ig_none') }), ig.anchor ? h('p', { class: 'rw-muted' }, [t('ig_anchor') + ' ', h('code', { text: ig.anchor })]) : null,
        h('p', { class: 'rw-muted', text: t('rep_integrity_hint') })]));
      m.body.appendChild(h('p', { class: 'rw-m-note', text: t('rep_generated', { date: fmtDate(r.generated) }) }));
    }).catch(function () { clear(m.body).appendChild(emptyEl('clock', t('err'))); });
  }

  /* ---------- page ---------- */
  var TABS = [['protect', '⏪', 'tab_protect'], ['security', '🛡', 'tab_security'], ['radar', '📡', 'tab_radar']];
  function tabsEl() {
    var bar = h('div', { class: 'rw-tabs', role: 'tablist' }, TABS.map(function (x) {
      return h('button', { class: 'rw-tab', type: 'button', role: 'tab', id: 'rw-tab-' + x[0], 'aria-controls': 'rw-pane-' + x[0], 'aria-selected': x[0] === st.tab ? 'true' : 'false', onclick: function () { showTab(x[0]); } }, [h('span', { 'aria-hidden': 'true', text: x[1] }), h('span', { text: t(x[2]) })]);
    }));
    bar.addEventListener('keydown', function (e) {
      var k = TABS.map(function (x) { return x[0]; }), i = k.indexOf(st.tab);
      if (e.key === 'ArrowRight' || e.key === 'ArrowLeft') { var n = k[(i + (e.key === 'ArrowRight' ? 1 : k.length - 1)) % k.length]; showTab(n); var b = doc.getElementById('rw-tab-' + n); if (b) { b.focus(); } e.preventDefault(); }
    });
    return bar;
  }
  function showTab(name) {
    if (!ui.panes || !ui.panes[name]) { return; }
    st.tab = name;
    TABS.forEach(function (x) {
      var p = ui.panes[x[0]], b = doc.getElementById('rw-tab-' + x[0]);
      if (b) { b.setAttribute('aria-selected', x[0] === name ? 'true' : 'false'); b.tabIndex = x[0] === name ? 0 : -1; }
      if (x[0] === name) { p.removeAttribute('hidden'); } else { p.setAttribute('hidden', 'hidden'); }
    });
    var C = root.RW_CENTER;
    if (name === 'security' && C && !ui.sec) { ui.sec = C.buildSecurity(ui.panes.security, st.status); }
    if (C && name === 'radar') { if (!ui.rad) { ui.rad = C.buildRadar(ui.panes.radar, st.status); } ui.rad.show(); } else if (ui.rad) { ui.rad.hide(); }
    if (root.history && root.history.replaceState && name !== 'protect') { root.history.replaceState(null, '', '#' + name); }
  }
  function render() {
    var s = st.status, page = clear(ui.root), ok = s.available && s.enabled;
    if (ui.rad) { ui.rad.destroy(); } if (ui.sec) { ui.sec.destroy(); }
    ui.rad = null; ui.sec = null;
    ui.hero = heroEl(s); page.appendChild(ui.hero);
    var protect = h('div', { class: 'rw-pane', id: 'rw-pane-protect', role: 'tabpanel', 'aria-labelledby': 'rw-tab-protect' });
    if (ok) {
      page.appendChild(tabsEl());
      protect.appendChild(navEl([['rw-machine', '⏪', 'nav_machine'], ['rw-sec-activity', '⚡', 'nav_activity'], ['rw-sec-drill', '🧪', 'nav_drill'], ['rw-sec-incidents', '🛡', 'nav_incidents']]));
    }
    s.incidents.forEach(function (i) { protect.appendChild(incidentEl(i)); });
    if (ok) {
      protect.appendChild(buildMachine());
      ui.activityBox = h('div', {}, [h('div', { class: 'rw-sk rw-sk-row' }), h('div', { class: 'rw-sk rw-sk-row' })]);
      protect.appendChild(h('div', { class: 'rw-section', id: 'rw-sec-activity' }, [h('h3', { text: t('activity_title') }), ui.activityBox]));
      protect.appendChild(drillEl());
      protect.appendChild(incidentsEl(s.recentIncidents || []));
      var hi = historyEl(s.operations); if (hi) { protect.appendChild(hi); }
      loadDrill();
    }
    page.appendChild(protect);
    ui.panes = { protect: protect };
    if (ok) {
      ui.panes.security = h('div', { class: 'rw-pane', id: 'rw-pane-security', role: 'tabpanel', 'aria-labelledby': 'rw-tab-security', hidden: 'hidden' });
      ui.panes.radar = h('div', { class: 'rw-pane', id: 'rw-pane-radar', role: 'tabpanel', 'aria-labelledby': 'rw-tab-radar', hidden: 'hidden' });
      page.appendChild(ui.panes.security); page.appendChild(ui.panes.radar);
      showTab(st.tab || 'protect');
    }
    page.appendChild(h('p', { class: 'rw-foot', text: t('footer') }));
  }
  /** only the hero (e.g. after a lockdown or a drill): the tab content stays as it is */
  function refreshHero() {
    return api('GET', '/api/status').then(function (s) { st.status = s; if (ui.hero && ui.hero.parentNode) { var n = heroEl(s); ui.hero.parentNode.replaceChild(n, ui.hero); ui.hero = n; } });
  }
  function reload(soft) {
    return api('GET', '/api/status').then(function (s) {
      st.status = s;
      if (soft && ui.machine && ui.machine.parentNode) {
        var keep = { ts: st.ts, range: st.range, folder: st.folder };
        render(); st.ts = keep.ts; refreshMachine();
      } else { st.ts = null; render(); if (s.available && s.enabled) { refreshMachine(); handleHash(); } }
    }).catch(function () { clear(ui.root).appendChild(h('div', { class: 'rw-empty', text: t('err') })); });
  }
  function handleHash() {
    var tb = /^#(security|radar)/.exec(root.location.hash || '');
    if (tb) { root.setTimeout(function () { showTab(tb[1]); }, 0); return; }
    if (/^#drill/.test(root.location.hash || '')) { root.setTimeout(function () { var d = doc.getElementById('rw-sec-drill'); if (d) { d.scrollIntoView({ block: 'start' }); } }, 300); return; }
    var m = /^#incident\/(\d+)/.exec(root.location.hash || '');
    if (!m) { return; }
    api('GET', '/api/incident/' + m[1]).then(function (i) { if (i.status === 'open' || i.status === 'frozen') { chooseIncident(i); } else { openReport(i.id); } }).catch(function () {});
  }
  function init() {
    var el = doc.getElementById('rw-root'); if (!el) { return; }
    ui.root = el; clear(el).appendChild(skeleton());
    reload(false);
  }

  root.RW_APP = { h: h, svg: svg, clear: clear, t: t, api: api, toast: toast, modal: modal, fmtDate: fmtDate, fmtClock: fmtClock, fmtDur: fmtDur, fmtBytes: fmtBytes, reduce: reduce, lang: lang, st: st,
    reload: function (soft) { return reload(soft); }, refreshHero: refreshHero, tab: showTab, openIncident: function (i) { showTab('protect'); chooseIncident(i); }, openReport: function (id) { openReport(id); } };
  root.RW_TEST = { ago: ago, deviceName: deviceName, t: t, clamp: clamp, fmtBytes: fmtBytes, fmtDur: fmtDur, sideRows: sideRows, entropyLabel: entropyLabel, gaugeOffset: gaugeOffset, groupByDay: groupByDay };
  if (typeof module !== 'undefined') { module.exports = root.RW_TEST; }
  // after every deferred script (rw-center, rw-gauge, rw-radar) has run
  if (doc && doc.readyState !== undefined && typeof module === 'undefined') {
    var started = false, go = function () { if (!started) { started = true; init(); } };
    if (doc.readyState === 'complete') { go(); } else { doc.addEventListener('DOMContentLoaded', go); root.addEventListener('load', go); }
  }
}(typeof window !== 'undefined' ? window : globalThis));
