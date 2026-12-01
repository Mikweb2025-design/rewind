/* Rewind - dashboard widget: shield status, last incident, last rewind. Vanilla JS, no build step. */
(function (root) {
  'use strict';
  var doc = root.document;
  var S = root.RW_I18N || {};
  var lang = doc && doc.documentElement ? ((doc.documentElement.getAttribute('lang') || 'en') + '').slice(0, 2) : 'en';
  var STR = S[lang] || S.en || {};

  function t(k, p) {
    var s = STR[k] !== undefined ? STR[k] : ((S.en || {})[k] !== undefined ? S.en[k] : k);
    return p ? s.replace(/\{(\w+)\}/g, function (m, n) { return p[n] !== undefined ? p[n] : m; }) : s;
  }
  /** same states as the hero of the app page */
  function state(s) {
    if (!s.available || !s.enabled) { return 'off'; }
    if (s.frozen) { return 'frozen'; }
    if (s.incidents && s.incidents.length) { return s.incidents.some(function (i) { return i.status === 'frozen'; }) ? 'frozen' : 'watch'; }
    return 'ok';
  }
  function fmtDate(ts) {
    try { return new Intl.DateTimeFormat(lang, { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' }).format(new Date(ts * 1000)); } catch (e) { return new Date(ts * 1000).toLocaleString(); }
  }
  function h(tag, attrs, kids) {
    var el = doc.createElement(tag);
    Object.keys(attrs || {}).forEach(function (k) { var v = attrs[k]; if (k === 'text') { el.textContent = v; } else if (k === 'class') { el.className = v; } else if (v !== false && v !== null && v !== undefined) { el.setAttribute(k, v); } });
    [].concat(kids || []).forEach(function (c) { if (c) { el.appendChild(typeof c === 'string' ? doc.createTextNode(c) : c); } });
    return el;
  }
  function appUrl(hash) { return (root.OC && root.OC.generateUrl ? root.OC.generateUrl('/apps/rewind/') : '/index.php/apps/rewind/') + (hash || ''); }

  function render(el, s) {
    el.textContent = '';
    var st = state(s), box = h('div', { class: 'rw-w rw-w-' + st });
    box.appendChild(h('a', { class: 'rw-w-shield', href: appUrl() }, [h('span', { class: 'rw-w-dot', 'aria-hidden': 'true' }),
      h('span', {}, [h('b', { text: t('shield_' + (st === 'watch' ? 'watch' : st)) }), h('small', { text: st === 'ok' ? t('shield_ok_sub') : (st === 'off' ? t('shield_off_sub') : '') })])]));
    var inc = (s.recentIncidents || [])[0];
    box.appendChild(h('a', { class: 'rw-w-row', href: inc ? appUrl('#incident/' + inc.id) : appUrl() }, [
      h('span', { class: 'rw-w-label', text: t('w_last_incident') }),
      inc ? h('span', {}, [h('b', { text: fmtDate(inc.started) + ' · ' + inc.score + '/100' }), h('small', { text: (inc.reasons || []).map(function (r) { return t('reason_' + r); }).join(', ') })])
        : h('span', { class: 'rw-w-muted', text: t('w_no_incident') })
    ]));
    var op = (s.operations || [])[0];
    box.appendChild(h('a', { class: 'rw-w-row', href: appUrl() }, [
      h('span', { class: 'rw-w-label', text: t('w_last_rewind') }),
      op ? h('span', {}, [h('b', { text: (op.folder === '/' ? t('all_files') : op.folder) }), h('small', { text: fmtDate(op.created) + ' → ' + fmtDate(op.target) + ' · ' + t('st_' + op.status) })])
        : h('span', { class: 'rw-w-muted', text: t('w_no_rewind') })
    ]));
    var d = s.drill;
    box.appendChild(h('a', { class: 'rw-w-row', href: appUrl('#drill') }, [
      h('span', { class: 'rw-w-label', text: t('w_drill') }),
      d ? h('span', {}, [h('b', { class: 'rw-w-lv-' + d.level, text: (d.score === null ? '–' : d.score + ' %') + ' · ' + t('drill_level_' + d.level) }), h('small', { text: fmtDate(d.ts) + (d.oldest ? ' · ' + t('drill_oldest', { date: fmtDate(d.oldest) }) : '') })])
        : h('span', { class: 'rw-w-muted', text: t('w_no_drill') })
    ]));
    el.appendChild(box);
  }

  function mount(el) {
    el.textContent = '';
    el.appendChild(h('div', { class: 'rw-w-muted', text: t('loading') }));
    var headers = { Accept: 'application/json', 'OCS-APIRequest': 'true', requesttoken: (root.OC && root.OC.requestToken) || '' };
    root.fetch(root.OC && root.OC.generateUrl ? root.OC.generateUrl('/apps/rewind/api/status') : '/index.php/apps/rewind/api/status', { credentials: 'same-origin', headers: headers })
      .then(function (r) { if (!r.ok) { throw new Error('http ' + r.status); } return r.json(); })
      .then(function (s) { render(el, s); })
      .catch(function () { el.textContent = ''; el.appendChild(h('div', { class: 'rw-w-muted', text: t('err') })); });
  }

  root.RW_DASH_TEST = { state: state, render: render };
  if (typeof module !== 'undefined') { module.exports = root.RW_DASH_TEST; return; }
  function register() { root.OCA.Dashboard.register('rewind', mount); }
  if (root.OCA && root.OCA.Dashboard && root.OCA.Dashboard.register) { register(); } else { doc.addEventListener('DOMContentLoaded', function () { if (root.OCA && root.OCA.Dashboard) { register(); } }); }
}(typeof window !== 'undefined' ? window : globalThis));
