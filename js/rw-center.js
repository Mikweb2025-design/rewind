/* Rewind - Security Center (0.4.0): score and advice, live radar tab, attack drill, lockdown, integrity. Vanilla JS, no build step.
 * Needs RW_APP (exported by rw-app.js), RWGauge and RWRadar. */
(function (root) {
  'use strict';

  /* ---------- pure helpers (also used by the node tests) ---------- */
  function fmtSec(ms) { return ms === null || ms === undefined ? '–' : (Math.round(ms / 100) / 10).toFixed(1); }
  /** what the user can do about a check: a list of {type, ...} (setting, link, action, manual) in the order they are shown */
  function fixPlan(check, actions, isAdmin) {
    var out = [], f = check && check.fix;
    if (!f || check.status === 'ok' || check.status === 'na') { return out; }
    if (f.kind === 'setting') {
      if (isAdmin && (f.key === 'shield_mode' || f.key === 'decoys_enabled')) { out.push({ type: 'setting', key: f.key }); }
      else if (isAdmin && f.key === 'alert_email') { out.push({ type: 'email', key: f.key }); }
      else if (f.key === 'webhook_url') { out.push({ type: 'link', to: 'admin' }); }
    } else if (f.kind === 'link') {
      var to = { coverage: 'admin', twofactor: 'security', security: 'security', links: 'links', incidents: 'protect', drill: 'drill', journal: 'integrity' }[f.key];
      if (to) { out.push({ type: 'link', to: to }); }
    }
    var a = actions && actions[check.id];
    if (a) { out.push({ type: 'action', id: a }); }
    return out;
  }
  /** animation stages of the attack drill, derived from the phase the server reports */
  var STAGES = ['setup', 'attack', 'restore', 'verify', 'cleanup'];
  function stageIndex(phase) { var i = STAGES.indexOf(phase); return phase === 'done' ? STAGES.length : (i < 0 ? 0 : i); }
  function scoreTone(score) { return score >= 80 ? 'ok' : (score >= 50 ? 'warn' : 'bad'); }

  var T = { fmtSec: fmtSec, fixPlan: fixPlan, stageIndex: stageIndex, scoreTone: scoreTone, STAGES: STAGES };
  if (typeof module !== 'undefined') { module.exports = T; }
  var A = root.RW_APP;
  if (!A) { return; }
  var h = A.h, t = A.t, api = A.api, clear = A.clear, toast = A.toast, doc = root.document, reduce = A.reduce;
  function gen(path) { return root.OC && root.OC.generateUrl ? root.OC.generateUrl(path) : '/index.php' + path; }
  function appUrl(p) { return gen('/apps/rewind' + p); }
  /** the posture strings use dotted keys with {param} placeholders: the app's t() handles both */
  function pt(key, params) { return t(key, params || {}); }
  function btn(text, cls, fn, attrs) { return h('button', Object.assign({ class: 'rw-btn ' + (cls || ''), type: 'button', text: text, onclick: fn }, attrs || {})); }
  function countUp(el, to, dec, ms) {
    var fin = dec ? to.toFixed(1) : String(to);
    if (reduce || !root.requestAnimationFrame) { el.textContent = fin; return; }
    var t0 = root.performance.now();
    (function tick(now) { var p = Math.min(1, (now - t0) / (ms || 900)); var v = to * (1 - Math.pow(1 - p, 3)); el.textContent = dec ? v.toFixed(1) : String(Math.round(v)); if (p < 1) { root.requestAnimationFrame(tick); } else { el.textContent = fin; } }(t0));
  }

  /* ================= Security tab ================= */
  function buildSecurity(pane, status) {
    var isAdmin = !!status.isAdmin, scope = isAdmin ? 'instance' : 'user', gauge = null, spark = null, destroyed = false;
    var head = h('div', { class: 'rw-center-head' }), checks = h('div', { class: 'rw-chk-grid' }), lock = h('div', { class: 'rw-section rw-lock-card' }), drill = h('div', { class: 'rw-section rw-adrill' }), integ = h('div', { class: 'rw-section rw-integ' });
    clear(pane).appendChild(h('div', { class: 'rw-section rw-center-card' }, [head]));
    pane.appendChild(h('div', { class: 'rw-section' }, [h('h3', { text: t('sec_checks') }), checks]));
    pane.appendChild(lock);
    if (isAdmin) { pane.appendChild(drill); pane.appendChild(integ); }

    function load() {
      return api('GET', '/api/posture?scope=' + scope).then(function (r) { if (!destroyed) { renderScore(r); renderLock(r); } }).catch(function () { clear(head).appendChild(h('p', { class: 'rw-muted', text: t('err') })); });
    }
    function renderScore(r) {
      clear(head);
      var gaugeEl = h('div', { class: 'rw-center-gauge' });
      var tr = r.trend || {}, prev = tr.previous;
      var side = h('div', { class: 'rw-center-side' }, [
        h('h2', { text: t(scope === 'instance' ? 'sec_title_instance' : 'sec_title_user') }),
        h('p', { class: 'rw-muted', text: t(scope === 'instance' ? 'sec_sub_instance' : 'sec_sub_user') })
      ]);
      if (isAdmin) {
        side.appendChild(h('div', { class: 'rw-chips rw-scope' }, ['instance', 'user'].map(function (k) {
          return h('button', { class: 'rw-chip', type: 'button', 'aria-pressed': scope === k ? 'true' : 'false', text: t(k === 'instance' ? 'sec_scope_instance' : 'sec_scope_user'), onclick: function () { scope = k; load(); } });
        })));
      }
      if (r.capped) { side.appendChild(h('p', { class: 'rw-center-cap', text: '⚠ ' + t('sec_capped') })); }
      if (r.confidence < 0.8) { side.appendChild(h('p', { class: 'rw-muted', text: t('sec_partial', { n: Math.round(r.confidence * 100) }) })); }
      var sparkEl = h('div', { class: 'rw-center-spark' });
      side.appendChild(sparkEl);
      head.appendChild(gaugeEl); head.appendChild(side);
      if (root.RWGauge) {
        gauge = root.RWGauge.mount(gaugeEl, { t: t, reducedMotion: reduce });
        gauge.set(r.score, { grade: r.grade, previous: prev === undefined || prev === null ? undefined : prev });
        if ((tr.points || []).length > 1) { spark = root.RWGauge.sparkline(sparkEl, tr.points, { t: t, locale: A.lang }); }
        else { sparkEl.appendChild(h('p', { class: 'rw-muted', text: t('sec_history_new') })); }
      } else { gaugeEl.textContent = r.score; }
      renderChecks(r);
    }
    function msg(el, text, bad) { el.textContent = text; el.className = 'rw-chk-msg' + (bad ? ' rw-bad' : ''); }
    function renderChecks(r) {
      clear(checks);
      var order = { bad: 0, warn: 1, ok: 2, na: 3 };
      r.checks.slice().sort(function (a, b) { return order[a.status] - order[b.status]; }).forEach(function (c) {
        var ring = root.RWGauge && root.RWGauge.checkRing ? root.RWGauge.checkRing(c.status) : h('span', { text: '•' });
        var out = h('span', { class: 'rw-chk-msg', 'aria-live': 'polite' });
        var fixes = fixPlan(c, r.actions, isAdmin).map(function (p) { return fixEl(c, p, out); });
        var card = h('div', { class: 'rw-chk rw-chk-' + c.status }, [
          h('div', { class: 'rw-chk-top' }, [ring, h('div', { class: 'rw-chk-text' }, [
            h('b', { text: pt(c.title) }),
            h('span', { class: 'rw-chk-detail', text: pt(c.detail.key, c.detail.params) })]),
          h('span', { class: 'rw-badge-s rw-st-' + c.status, text: t('sec_st_' + c.status) })]),
          c.fix && c.status !== 'ok' && c.status !== 'na' ? h('p', { class: 'rw-chk-how', text: '→ ' + pt(c.fix.textKey) }) : null,
          fixes.length ? h('div', { class: 'rw-chk-fix' }, fixes.concat([out])) : null
        ]);
        checks.appendChild(card);
      });
    }
    function fixEl(c, p, out) {
      if (p.type === 'setting') {
        return btn(t('sec_fix_apply'), 'rw-btn-sm rw-btn-go', function (e) {
          e.currentTarget.disabled = true;
          api('POST', '/admin/posture/fix', { id: p.key }).then(function () { toast(t('sec_fixed')); load(); }).catch(function () { msg(out, t('err'), true); });
        });
      }
      if (p.type === 'email') {
        var inp = h('input', { type: 'email', class: 'rw-chk-in', placeholder: 'security@example.com', 'aria-label': t('a_email') });
        return h('span', { class: 'rw-chk-form' }, [inp, btn(t('a_save'), 'rw-btn-sm rw-btn-go', function () {
          api('POST', '/admin/posture/fix', { id: 'alert_email', value: inp.value }).then(function () { toast(t('sec_fixed')); load(); }).catch(function () { msg(out, t('sec_bad_email'), true); });
        })]);
      }
      if (p.type === 'link') {
        var map = { admin: gen('/settings/admin/rewind'), security: gen('/settings/user/security'), links: gen('/apps/files/sharinglinks') };
        if (map[p.to]) { return h('a', { class: 'rw-btn rw-btn-sm rw-btn-outline', href: map[p.to], text: t('sec_fix_open') }); }
        if (p.to === 'protect') { return btn(t('sec_fix_open'), 'rw-btn-sm rw-btn-outline', function () { A.tab('protect'); }); }
        return null;
      }
      var labels = { stale_tokens: 'sec_fix_tokens', links_expire: 'sec_fix_links', run_drill: 'sec_fix_drill', verify: 'sec_fix_verify' };
      return btn(t(labels[p.id]), 'rw-btn-sm rw-btn-go', function (e) {
        var b = e.currentTarget; b.disabled = true; msg(out, '…');
        var call = (p.id === 'run_drill' || p.id === 'verify') ? api('POST', '/admin/posture/fix', { id: p.id }) : api('POST', '/api/posture/fix', { id: p.id });
        call.then(function (r) { toast(t('sec_fixed') + (r.revoked !== undefined ? ' (' + r.revoked + ')' : '')); load(); }).catch(function () { b.disabled = false; msg(out, t('err'), true); });
      });
    }

    /* ---- lockdown ---- */
    function renderLock(r) {
      clear(lock);
      lock.appendChild(h('h3', { text: '🚨 ' + t('lk_title') }));
      var ld = r.lockdown, last = r.lastLockdown;
      if (ld) {
        lock.classList.add('rw-lock-on');
        lock.appendChild(h('p', { class: 'rw-lock-state', text: t('lk_active', { date: A.fmtDate(ld.started) }) }));
        lock.appendChild(h('p', { class: 'rw-muted', text: t('lk_active_sub', { n: ld.tokens, m: ld.links.length }) }));
        lock.appendChild(isAdmin ? btn('🔓 ' + t('lk_lift'), 'rw-btn-go', function () { if (root.confirm(t('lk_lift_confirm'))) { api('POST', '/admin/lockdown', { uid: ld.uid, lift: true }).then(function () { A.reload(false); }); } }) : h('p', { class: 'rw-muted', text: t('lk_ask_admin') }));
      } else {
        lock.classList.remove('rw-lock-on');
        lock.appendChild(h('p', { text: t('lk_intro') }));
        lock.appendChild(btn('🚨 ' + t('lk_button'), 'rw-btn-danger', openLockDialog));
      }
      var rec = last && last.lifted && (last.links || []).filter(function (l) { return !l.recreated; });
      if (rec && rec.length) {
        lock.appendChild(h('div', { class: 'rw-lock-links' }, [h('b', { text: t('lk_links_title', { n: rec.length }) }),
          h('ul', {}, rec.slice(0, 8).map(function (l) { return h('li', {}, [h('code', { text: l.path }), l.password ? h('span', { class: 'rw-tag', text: t('lk_had_pw') }) : null]); })),
          btn(t('lk_recreate'), 'rw-btn-sm rw-btn-go', function (e) { e.currentTarget.disabled = true; api('POST', '/api/lockdown/recreate', {}).then(function (x) { toast(t('lk_recreated', { n: x.created })); load(); }); })]));
      }
      if (isAdmin) {
        var inp = h('input', { type: 'text', class: 'rw-chk-in', placeholder: t('lk_other_ph'), 'aria-label': t('lk_other') });
        var out = h('span', { class: 'rw-chk-msg', 'aria-live': 'polite' });
        lock.appendChild(h('div', { class: 'rw-lock-other' }, [h('span', { class: 'rw-muted', text: t('lk_other') }), inp, btn(t('lk_button_short'), 'rw-btn-sm rw-btn-outline', function () {
          if (!inp.value.trim()) { return; }
          if (!root.confirm(t('lk_other_confirm', { u: inp.value.trim() }))) { return; }
          api('POST', '/admin/lockdown', { uid: inp.value.trim() }).then(function (x) { msg(out, '✓ ' + t('lk_done', { n: x.tokens, m: x.links })); }).catch(function (e) { msg(out, e.data && e.data.error === 'already' ? t('lk_already') : t('err'), true); });
        }), out]));
        api('GET', '/admin/lockdown').then(function (x) {
          (x.active || []).filter(function (l) { return !ld || l.uid !== ld.uid; }).forEach(function (l) {
            lock.appendChild(h('div', { class: 'rw-lock-row' }, [h('span', { text: '🔒 ' + l.uid + ' · ' + A.fmtDate(l.started) }), btn(t('lk_lift'), 'rw-btn-sm rw-btn-outline', function () { api('POST', '/admin/lockdown', { uid: l.uid, lift: true }).then(load); })]));
          });
        }).catch(function () {});
      }
    }
    function openLockDialog() {
      var m = A.modal(t('lk_title'), 'rw-m-lock');
      api('GET', '/api/lockdown').then(function (p) {
        clear(m.body);
        var li = function (ic, txt) { return h('li', {}, [h('span', { 'aria-hidden': 'true', text: ic }), h('span', { text: txt })]); };
        m.body.appendChild(h('p', { class: 'rw-lock-lead', text: t('lk_dialog_lead') }));
        m.body.appendChild(h('ul', { class: 'rw-lock-list' }, [
          li('🧊', t('lk_do_freeze')), li('🔑', t('lk_do_tokens', { n: p.appPasswords, m: p.sessions })), li('🔗', t('lk_do_links', { n: p.links })), li('📣', t('lk_do_notify')), li('📄', t('lk_do_incident'))]));
        m.body.appendChild(h('p', { class: 'rw-muted', text: t('lk_dialog_note') }));
        var go = btn('🚨 ' + t('lk_confirm'), 'rw-btn-danger', function () {
          go.disabled = true; go.textContent = '…';
          api('POST', '/api/lockdown', {}).then(function (r) {
            clear(m.body).appendChild(h('div', { class: 'rw-lock-done' }, [h('div', { class: 'rw-lock-icon', text: '🔒' }), h('b', { text: t('lk_done_title') }), h('p', { text: t('lk_done', { n: r.tokens, m: r.links }) }), btn(t('fa_close'), 'rw-btn-go', function () { m.close(); A.reload(false); })]));
          }).catch(function (e) { go.disabled = false; go.textContent = '🚨 ' + t('lk_confirm'); toast(e.data && e.data.error === 'already' ? t('lk_already') : t('err')); });
        });
        m.body.appendChild(h('div', { class: 'rw-m-actions' }, [btn(t('cancel'), 'rw-btn-outline', m.close), go]));
      }).catch(function () { clear(m.body).appendChild(h('p', { text: t('err') })); });
    }

    /* ---- attack drill ---- */
    var drillBusy = false;
    function renderDrill() {
      clear(drill);
      drill.appendChild(h('h3', { text: '🎯 ' + t('ad_title') }));
      drill.appendChild(h('p', { class: 'rw-muted', text: t('ad_intro') }));
      var stage = h('div', { class: 'rw-ad-stage', hidden: 'hidden' }), res = h('div', { class: 'rw-ad-result' }), hist = h('div', { class: 'rw-ad-hist' });
      var go = btn('🎯 ' + t('ad_button'), 'rw-btn-go', function () { runDrill(go, stage, res, hist); });
      drill.appendChild(h('div', { class: 'rw-actions-row' }, [go, h('span', { class: 'rw-muted', text: t('ad_safe') })]));
      drill.appendChild(stage); drill.appendChild(res); drill.appendChild(hist);
      loadHistory(hist, res);
    }
    function loadHistory(hist, res) {
      api('GET', '/admin/attack-drill').then(function (r) {
        clear(hist);
        if (!r.history.length) { return; }
        hist.appendChild(h('h4', { text: t('ad_history') }));
        hist.appendChild(h('div', { class: 'rw-cov-scroll' }, [h('table', { class: 'rw-ad-table' }, r.history.map(function (d) {
          var x = d.result || {}, v = x.verdict || { level: 'bad', headline: {} };
          return h('tr', {}, [h('td', { text: A.fmtDate(d.started) }), h('td', {}, [h('span', { class: 'rw-badge-s rw-dl-' + v.level, text: t('ad_level_' + v.level) })]),
            h('td', { text: t('ad_head_short', { a: x.detectMs === null || x.detectMs === undefined ? '–' : fmtSec(x.detectMs) + ' s', b: x.freezeMs === null || x.freezeMs === undefined ? '–' : fmtSec(x.freezeMs) + ' s', c: v.headline.restored || '–' }) }),
            h('td', {}, [h('a', { href: appUrl('/admin/attack-drill/' + d.id + '/report'), target: '_blank', rel: 'noopener', text: t('ad_report') })]), h('td', {}, [h('a', { href: appUrl('/admin/attack-drill/' + d.id + '/report?format=json'), text: 'JSON' })])]);
        }))]));
      }).catch(function () {});
    }
    function stageEl() {
      var labels = ['ad_s_setup', 'ad_s_attack', 'ad_s_restore', 'ad_s_verify', 'ad_s_cleanup'];
      var steps = labels.map(function (k, i) { return h('li', { class: 'rw-ad-step', 'data-i': i }, [h('span', { class: 'rw-ad-dot', 'aria-hidden': 'true' }), h('span', { text: t(k) })]); });
      var bar = h('div', { class: 'rw-ad-bar', role: 'progressbar', 'aria-valuemin': 0, 'aria-valuemax': 12, 'aria-valuenow': 0 }, [h('i')]);
      var m = { det: h('b', { text: '–' }), frz: h('b', { text: '–' }), fil: h('b', { text: '0/12' }) };
      var el = h('div', {}, [h('ol', { class: 'rw-ad-steps' }, steps), bar,
        h('div', { class: 'rw-ad-meters' }, [
          h('div', {}, [m.det, h('span', { text: t('ad_m_detect') })]), h('div', {}, [m.frz, h('span', { text: t('ad_m_freeze') })]), h('div', {}, [m.fil, h('span', { text: t('ad_m_files') })])])]);
      return { el: el, steps: steps, bar: bar, m: m };
    }
    function paint(st, r) {
      var i = stageIndex(r.phase);
      st.steps.forEach(function (li, k) { li.className = 'rw-ad-step' + (k < i ? ' rw-done' : (k === i ? ' rw-now' : '')); });
      var pct = Math.min(100, Math.round(100 * (r.encrypted || 0) / (r.total || 12)));
      st.bar.firstChild.style.width = pct + '%'; st.bar.setAttribute('aria-valuenow', r.encrypted || 0);
      st.m.fil.textContent = (r.encrypted || 0) + '/' + (r.total || 12);
      if (r.detectMs !== null && r.detectMs !== undefined) { st.m.det.textContent = fmtSec(r.detectMs) + ' s'; st.m.det.className = 'rw-ok'; }
      if (r.freezeMs !== null && r.freezeMs !== undefined) { st.m.frz.textContent = fmtSec(r.freezeMs) + ' s'; st.m.frz.className = 'rw-ok'; }
    }
    function runDrill(go, stageBox, res, hist) {
      if (drillBusy) { return; }
      drillBusy = true; go.disabled = true; clear(res);
      var st = stageEl(); clear(stageBox).appendChild(st.el); stageBox.hidden = false;
      var nonce = null, id = null;
      function fail(code) { drillBusy = false; go.disabled = false; stageBox.hidden = true; clear(res).appendChild(h('p', { class: 'rw-chk-msg rw-bad', text: t('ad_err_' + code) !== 'ad_err_' + code ? t('ad_err_' + code) : t('err') })); }
      api('POST', '/admin/attack-drill', {}).then(function (s) {
        id = s.id; nonce = s.nonce;
        (function next() {
          api('POST', '/admin/attack-drill/' + id + '/step', {}, { 'X-Rewind-Drill': nonce }).then(function (r) {
            paint(st, r);
            if (r.done) { drillBusy = false; go.disabled = false; stageBox.hidden = true; resultEl(res, r.result, id); loadHistory(hist, res); A.refreshHero(); return; }
            root.setTimeout(next, reduce ? 0 : 250);
          }).catch(function () { api('POST', '/admin/attack-drill/' + id + '/abort', {}).catch(function () {}); fail('step'); });
        }());
      }).catch(function (e) { fail(e.data && e.data.error ? e.data.error : 'step'); });
    }
    function resultEl(box, r, id) {
      clear(box);
      var v = r.verdict, hl = v.headline;
      var n1 = h('b', { text: '0' }), n2 = h('b', { text: '0' }), n3 = h('b', { text: '0' });
      var line = h('div', { class: 'rw-ad-headline' }, [
        h('span', {}, [t('ad_h_detect') + ' ', hl.detect === null ? h('b', { text: t('ad_never') }) : h('span', {}, [n1, ' s'])]), ' · ',
        h('span', {}, [t('ad_h_freeze') + ' ', hl.freeze === null ? h('b', { text: t('ad_never') }) : h('span', {}, [n2, ' s'])]), ' · ',
        h('span', {}, [n3, ' ' + t('ad_h_restored')])]);
      var card = h('div', { class: 'rw-ad-card rw-lv-' + v.level }, [
        h('div', { class: 'rw-ad-verdict' }, [h('span', { class: 'rw-ad-seal', 'aria-hidden': 'true', text: { good: '✓', warn: '!', bad: '✕' }[v.level] }), h('b', { text: t('ad_verdict_' + v.level) })]),
        line,
        h('ul', { class: 'rw-ad-facts' }, v.facts.map(function (f) { return h('li', { class: /restore_incomplete|not_detected|leaks|extra/.test(f) ? 'rw-bad' : '', text: t('ad_f_' + f) }); })),
        v.advice.length ? h('div', { class: 'rw-ad-advice' }, [h('b', { text: t('ad_advice') })].concat(v.advice.map(function (a) { return h('p', { text: '→ ' + t('ad_a_' + a) }); }))) : null,
        h('p', { class: 'rw-muted', text: t('ad_mode_note', { mode: t('a_mode_' + r.mode) }) }),
        h('div', { class: 'rw-actions-row' }, [h('a', { class: 'rw-btn rw-btn-sm rw-btn-go', href: appUrl('/admin/attack-drill/' + id + '/report'), target: '_blank', rel: 'noopener', text: '🖨 ' + t('ad_report') }),
          h('a', { class: 'rw-btn rw-btn-sm rw-btn-outline', href: appUrl('/admin/attack-drill/' + id + '/report?format=json'), text: '⬇ JSON' })])]);
      box.appendChild(card);
      if (hl.detect !== null) { countUp(n1, +hl.detect, true); } if (hl.freeze !== null) { countUp(n2, +hl.freeze, true); } countUp(n3, r.restored, false);
      n3.textContent = r.restored; if (!reduce) { n3.textContent = '0'; countUp(n3, r.restored, false); }
      var tot = h('span', { text: '/' + r.restoreTotal }); n3.parentNode.insertBefore(tot, n3.nextSibling);
    }

    /* ---- integrity ---- */
    function renderInteg() {
      clear(integ);
      integ.appendChild(h('h3', { text: '🔗 ' + t('ig_title') }));
      var out = h('div', { class: 'rw-ig-out', 'aria-live': 'polite' });
      integ.appendChild(h('p', { class: 'rw-muted', text: t('ig_intro') }));
      api('GET', '/admin/integrity').then(function (i) {
        out.appendChild(h('p', { class: 'rw-ig-state rw-ig-' + i.state, text: t('ig_state_' + i.state) + (i.checkedAt ? ' · ' + A.fmtDate(i.checkedAt) : '') }));
        if (i.started) { out.appendChild(h('p', { class: 'rw-muted', text: t('ig_since', { date: A.fmtDate(i.started), n: i.legacyRows }) })); }
        if (i.anchor) { out.appendChild(h('p', { class: 'rw-muted' }, [t('ig_anchor') + ' ', h('code', { text: i.anchor.slice(0, 30) + '…' })])); }
      }).catch(function () {});
      integ.appendChild(out);
      integ.appendChild(btn('🔍 ' + t('ig_verify'), 'rw-btn-go', function (e) {
        var b = e.currentTarget; b.disabled = true; clear(out).appendChild(h('p', { text: '…' }));
        api('POST', '/admin/verify', {}).then(function (r) { b.disabled = false; clear(out).appendChild(verdictEl(r)); load(); }).catch(function () { b.disabled = false; clear(out).appendChild(h('p', { class: 'rw-bad', text: t('err') })); });
      }));
    }
    function verdictEl(r) {
      var el = h('div', { class: 'rw-ig-verdict ' + (r.ok ? 'rw-ig-ok' : 'rw-ig-bad') });
      el.appendChild(h('b', { text: r.ok ? '✓ ' + t('ig_ok') : '✕ ' + t('ig_broken', { n: r.firstBroken ? r.firstBroken.seq : '?', why: r.firstBroken ? t('ig_why_' + r.firstBroken.reason) : '' }) }));
      el.appendChild(h('p', { class: 'rw-muted', text: t('ig_counts', { n: r.checked, a: r.anchors, s: r.seals.ok, e: r.seals.expired }) }));
      return el;
    }
    renderDrill(); renderInteg();
    load();
    return { destroy: function () { destroyed = true; if (gauge && gauge.destroy) { gauge.destroy(); } if (spark && spark.destroy) { spark.destroy(); } }, reload: load };
  }

  /* ================= Radar tab ================= */
  function buildRadar(pane, status) {
    var isAdmin = !!status.isAdmin, scope = 'me', radar = null, timer = null, last = 0, alive = true, byId = {}, devs = {}, active = false, boxEl = h('div', { class: 'rw-radar-box' });
    var chips = h('div', { class: 'rw-chips rw-scope' });
    function drawChips() {
      clear(chips);
      if (!isAdmin) { return; }
      ['me', 'all'].forEach(function (k) { chips.appendChild(h('button', { class: 'rw-chip', type: 'button', 'aria-pressed': scope === k ? 'true' : 'false', text: t(k === 'me' ? 'rd_scope_me' : 'rd_scope_all'), onclick: function () { scope = k; last = 0; byId = {}; drawChips(); mountRadar(); poll(); } }));
      });
    }
    function mountRadar() {
      if (radar && radar.destroy) { radar.destroy(); }
      clear(boxEl);
      if (!root.RWRadar) { boxEl.appendChild(h('p', { text: t('err') })); return; }
      radar = root.RWRadar.mount(boxEl, { t: t, reducedMotion: reduce ? true : undefined, onSelect: select });
    }
    function select(ev) {
      var e = byId[ev.id] || {}, d = devs[e.deviceId || ev.deviceId] || {};
      var inc = (A.st.status.incidents || []).filter(function (i) { return i.client === d.client; })[0];
      if (inc && scope === 'me') { A.openIncident(inc); return; }
      if (e.path && scope === 'me') { var dir = e.path.replace(/\/[^\/]*$/, '') || '/'; root.open(gen('/apps/files/files?dir=' + encodeURIComponent(dir)), '_blank', 'noopener'); return; }
      if (scope === 'all' && d.uid) { toast(t('rd_user', { u: d.uid })); }
    }
    function poll() {
      if (!alive || !active || doc.hidden) { return; }
      api('GET', '/api/radar?scope=' + scope + '&after=' + last).then(function (r) {
        r.devices.forEach(function (d) { devs[d.id] = d; });
        r.events.forEach(function (e) { byId[e.id] = e; if (e.id > last) { last = e.id; } });
        if (radar) { radar.update({ now: r.now, windowSec: r.windowSec, devices: r.devices, events: r.events }); }
        var hot = r.incidents.length > 0;
        schedule(hot ? 2000 : 4000);
      }).catch(function () { schedule(8000); });
    }
    function schedule(ms) { root.clearTimeout(timer); timer = root.setTimeout(poll, ms); }
    drawChips();
    pane.appendChild(h('div', { class: 'rw-section rw-radar-card' }, [h('h3', { text: '📡 ' + t('rd_title') }), h('p', { class: 'rw-muted', text: t('rd_intro') }), chips, boxEl]));
    mountRadar();
    doc.addEventListener('visibilitychange', function () { if (!doc.hidden) { poll(); } });
    return {
      show: function () { active = true; last = 0; byId = {}; mountRadar(); poll(); },
      hide: function () { active = false; root.clearTimeout(timer); },
      destroy: function () { alive = false; root.clearTimeout(timer); if (radar && radar.destroy) { radar.destroy(); } }
    };
  }

  root.RW_CENTER = { buildSecurity: buildSecurity, buildRadar: buildRadar };
}(typeof window !== 'undefined' ? window : globalThis));
