/* Rewind - "Rewind to…" action in the Files app. Vanilla JS, no build step.
 * Registers into window._nc_fileactions, the registry that @nextcloud/files (Nextcloud 28+) reads; works with both action
 * signatures: (nodes, view) / (node, view, dir) of @nextcloud/files 3 and ({ nodes, view, folder }) of version 4. */
(function (root) {
  'use strict';
  var doc = root.document;
  var S = root.RW_I18N || {};
  var lang = doc && doc.documentElement ? ((doc.documentElement.getAttribute('lang') || 'en') + '').slice(0, 2) : 'en';
  var STR = S[lang] || S.en || {};
  var ICON = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="24" height="24"><path fill="currentColor" d="M12.5 3a9 9 0 0 0-8.95 8H1l3.5 4 3.5-4H5.56A7 7 0 1 1 12.5 19a6.96 6.96 0 0 1-4.95-2.05l-1.41 1.41A9 9 0 1 0 12.5 3Zm-1 4.5v5.41l4.3 2.58.77-1.28-3.57-2.12V7.5Z"/></svg>';
  var PRESETS = { '1h': 3600, '1d': 86400, '1w': 604800 };

  function t(k, p) {
    var s = STR[k] !== undefined ? STR[k] : ((S.en || {})[k] !== undefined ? S.en[k] : k);
    return p ? s.replace(/\{(\w+)\}/g, function (m, n) { return p[n] !== undefined ? p[n] : m; }) : s;
  }

  /* ---------- pure helpers (exported for tests) ---------- */
  /** arguments of an action callback -> { nodes, view } for @nextcloud/files 3 and 4 */
  function ctx(args) {
    var a = args[0];
    if (Array.isArray(a)) { return { nodes: a, view: args[1] }; }
    if (a && Array.isArray(a.nodes)) { return { nodes: a.nodes, view: a.view }; }
    if (a && a.node && typeof a.node === 'object') { return { nodes: [a.node], view: a.view }; }
    if (a && typeof a === 'object') { return { nodes: [a], view: args[1] }; }
    return { nodes: [], view: args[1] };
  }
  function nodePath(n) {
    if (!n) { return null; }
    if (typeof n.path === 'string' && n.path !== '') { return n.path; }
    if (n.dirname !== undefined && n.basename !== undefined) { return (n.dirname === '/' ? '' : n.dirname) + '/' + n.basename; }
    return null;
  }
  /** one own, writable file or folder in the normal files tree */
  function usable(nodes, view, uid) {
    if (!uid || !nodes || nodes.length !== 1) { return false; }
    var n = nodes[0], vid = view && view.id ? String(view.id) : '';
    if (/trashbin|^public|files\.public/.test(vid)) { return false; }
    if (typeof n.root === 'string' && n.root.indexOf('/files/') !== 0) { return false; }
    if (n.owner && n.owner !== uid) { return false; }
    if (typeof n.permissions === 'number' && (n.permissions & 2) === 0) { return false; }
    var p = nodePath(n);
    return !!p && p !== '/';
  }
  /** unix time of a preset or of the value of a datetime-local input */
  function moment(preset, now, custom) {
    if (PRESETS[preset]) { return now - PRESETS[preset]; }
    if (preset === 'custom' && custom) { var d = new Date(custom); return isNaN(d.getTime()) ? null : Math.floor(d.getTime() / 1000); }
    return null;
  }
  function localInput(ts) {
    var d = new Date(ts * 1000), z = function (n) { return (n < 10 ? '0' : '') + n; };
    return d.getFullYear() + '-' + z(d.getMonth() + 1) + '-' + z(d.getDate()) + 'T' + z(d.getHours()) + ':' + z(d.getMinutes());
  }
  function fmtDate(ts) {
    try { return new Intl.DateTimeFormat(lang, { weekday: 'short', day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' }).format(new Date(ts * 1000)); } catch (e) { return new Date(ts * 1000).toLocaleString(); }
  }

  /* ---------- dom + api ---------- */
  function h(tag, attrs, kids) {
    var el = doc.createElement(tag);
    Object.keys(attrs || {}).forEach(function (k) {
      var v = attrs[k];
      if (k === 'text') { el.textContent = v; } else if (k === 'class') { el.className = v; } else if (k.indexOf('on') === 0) { el.addEventListener(k.slice(2), v); } else if (v !== false && v !== null && v !== undefined) { el.setAttribute(k, v); }
    });
    [].concat(kids || []).forEach(function (c) { if (c) { el.appendChild(typeof c === 'string' ? doc.createTextNode(c) : c); } });
    return el;
  }
  function token() { return doc.head.getAttribute('data-requesttoken') || (root.OC && root.OC.requestToken) || ''; }
  function url(p) { return root.OC && root.OC.generateUrl ? root.OC.generateUrl('/apps/rewind' + p) : '/index.php/apps/rewind' + p; }
  function api(m, p, body) {
    var init = { method: m, credentials: 'same-origin', headers: { Accept: 'application/json', requesttoken: token(), 'OCS-APIRequest': 'true' } };
    if (body !== undefined) { init.headers['Content-Type'] = 'application/json'; init.body = JSON.stringify(body); }
    return root.fetch(url(p), init).then(function (r) { return r.json().then(function (j) { if (!r.ok) { var e = new Error('http ' + r.status); e.data = j; throw e; } return j; }); });
  }
  function uid() { try { return root.OC && root.OC.getCurrentUser ? root.OC.getCurrentUser().uid : null; } catch (e) { return null; } }

  /* ---------- dialog ---------- */
  function open(node) {
    var path = nodePath(node), name = node.basename || path.split('/').pop(), folder = node.type === 'folder';
    var st = { preset: '1h', ts: null, seq: 0, busy: false, changed: false };
    var prev = doc.activeElement;
    var body = h('div', { class: 'rw-fa-body' });
    var when = h('p', { class: 'rw-fa-when' });
    var custom = h('input', { type: 'datetime-local', class: 'rw-fa-custom', 'aria-label': t('fa_custom'), max: localInput(Math.floor(Date.now() / 1000)), onchange: function () { pick('custom'); } });
    custom.value = localInput(Math.floor(Date.now() / 1000) - 3600);
    custom.hidden = true;
    var presets = h('div', { class: 'rw-fa-presets', role: 'group', 'aria-label': t('fa_when') }, [['1h', 'quick_hour'], ['1d', 'fa_1d'], ['1w', 'fa_1w'], ['custom', 'fa_custom']].map(function (p) {
      return h('button', { type: 'button', 'data-p': p[0], 'aria-pressed': 'false', text: t(p[1]), onclick: function () { pick(p[0]); } });
    }));
    var actions = h('div', { class: 'rw-fa-actions' });
    var link = h('a', { class: 'rw-fa-link', href: root.OC && root.OC.generateUrl ? root.OC.generateUrl('/apps/rewind/') : '/index.php/apps/rewind/', text: t('fa_open_app') + ' →' });
    var dlg = h('div', { class: 'rw-fa-dialog', role: 'dialog', 'aria-modal': 'true', 'aria-labelledby': 'rw-fa-title' }, [
      h('div', { class: 'rw-fa-head' }, [h('span', { class: 'rw-fa-icon', 'aria-hidden': 'true' }), h('h2', { id: 'rw-fa-title', text: t('fa_title', { name: name }) })]),
      presets, custom, when, body, actions, link
    ]);
    dlg.querySelector('.rw-fa-icon').innerHTML = ICON;
    var back = h('div', { class: 'rw-fa-backdrop', onclick: function (e) { if (e.target === back && !st.busy) { close(); } } }, [dlg]);
    function key(e) { if (e.key === 'Escape' && !st.busy) { close(); } }
    function close() {
      doc.removeEventListener('keydown', key, true);
      if (back.parentNode) { back.parentNode.removeChild(back); }
      if (st.changed) { root.location.reload(); return; }
      if (prev && prev.focus) { prev.focus(); }
    }
    function buttons(list) { actions.textContent = ''; list.forEach(function (b) { actions.appendChild(b); }); }
    function pick(p) {
      st.preset = p;
      [].forEach.call(presets.children, function (b) { b.setAttribute('aria-pressed', String(b.getAttribute('data-p') === p)); });
      custom.hidden = p !== 'custom';
      var now = Math.floor(Date.now() / 1000), ts = moment(p, now, custom.value);
      if (ts === null || ts >= now) { st.ts = null; when.textContent = t('fa_future'); body.textContent = ''; buttons([h('button', { type: 'button', text: t('cancel'), onclick: close })]); return; }
      st.ts = ts;
      when.textContent = t('go_to') + ' ' + fmtDate(ts);
      preview();
    }
    function preview() {
      var my = ++st.seq;
      body.textContent = '';
      body.appendChild(h('p', { class: 'rw-fa-muted', text: t('previewing') }));
      buttons([h('button', { type: 'button', text: t('cancel'), onclick: close })]);
      api('POST', '/api/rewind/preview', { folder: path, ts: st.ts }).then(function (p) {
        if (my !== st.seq) { return; }
        body.textContent = '';
        if (!p.total) { body.appendChild(h('p', { class: 'rw-fa-nothing', text: t('nothing') })); buttons([h('button', { type: 'button', text: t('fa_close'), onclick: close })]); return; }
        var ul = h('ul', { class: 'rw-fa-counts' });
        ['rollback', 'restore', 'trash', 'rename'].forEach(function (k) { if (p.counts[k]) { ul.appendChild(h('li', { class: 'rw-fa-' + k }, [h('b', { text: String(p.counts[k]) }), ' ' + t('p_' + k)])); } });
        body.appendChild(ul);
        if (p.problems) { body.appendChild(h('p', { class: 'rw-fa-warn', text: t('problems', { n: p.problems }) })); }
        var go = h('button', { type: 'button', class: 'primary rw-fa-go', text: t('rewind_now'), onclick: run });
        buttons([h('button', { type: 'button', text: t('cancel'), onclick: close }), go]);
        go.focus();
      }).catch(function () { if (my === st.seq) { body.textContent = ''; body.appendChild(h('p', { class: 'rw-fa-warn', text: t('err') })); } });
    }
    function run() {
      st.busy = true;
      buttons([h('button', { type: 'button', class: 'primary', disabled: 'disabled', text: t('rewind_running') })]);
      [].forEach.call(presets.children, function (b) { b.disabled = true; });
      api('POST', '/api/rewind', { folder: path, ts: st.ts }).then(function (r) {
        st.busy = false; st.changed = true;
        var n = r.done, m = (r.failed || []).length;
        body.textContent = '';
        body.appendChild(h('p', { class: 'rw-fa-done', text: '✓ ' + (m ? t('done_partial', { n: n, m: m }) : t('done_text', { n: n })) }));
        var undo = h('button', { type: 'button', text: t('undo'), onclick: function () {
          undo.disabled = true;
          api('POST', '/api/rewind/undo', { op: r.op }).then(function () { body.appendChild(h('p', { class: 'rw-fa-muted', text: t('undone') })); undo.parentNode && undo.parentNode.removeChild(undo); })
            .catch(function () { undo.disabled = false; body.appendChild(h('p', { class: 'rw-fa-warn', text: t('err') })); });
        } });
        var cl = h('button', { type: 'button', class: 'primary', text: t('fa_reload'), onclick: close });
        buttons([undo, cl]);
        cl.focus();
      }).catch(function () { st.busy = false; body.appendChild(h('p', { class: 'rw-fa-warn', text: t('err') })); buttons([h('button', { type: 'button', text: t('fa_close'), onclick: close })]); });
    }
    if (folder) { dlg.classList.add('rw-fa-folder'); }
    doc.body.appendChild(back);
    doc.addEventListener('keydown', key, true);
    pick('1h');
    presets.children[0].focus();
  }

  var action = {
    id: 'rewind-to',
    order: 65,
    displayName: function () { return t('fa_action'); },
    title: function () { return t('fa_open_app'); },
    iconSvgInline: function () { return ICON; },
    enabled: function () { var c = ctx(arguments); return usable(c.nodes, c.view, uid()); },
    exec: function () { var c = ctx(arguments); if (c.nodes[0]) { open(c.nodes[0]); } return Promise.resolve(null); },
  };

  /**
   * Put the action into every registry the Files app may read (what registerFileAction() of @nextcloud/files does, without a bundler):
   * - @nextcloud/files 3 (Nextcloud 28-32): the array window._nc_fileactions
   * - @nextcloud/files 4 (Nextcloud 33+): the Map window._nc_files_scope.v4_0.fileActions, plus a "register:action" event on the
   *   scope registry so an already mounted file list picks it up; the sidebar action goes into .filesSidebarActions
   */
  function register(w, a, sb) {
    w._nc_fileactions = w._nc_fileactions || [];
    if (!w._nc_fileactions.some(function (x) { return x && x.id === a.id; })) { w._nc_fileactions.push(a); }
    var scope = w._nc_files_scope = w._nc_files_scope || {};
    scope.v4_0 = scope.v4_0 || {};
    Object.keys(scope).forEach(function (k) {
      var s = scope[k];
      if (!/^v\d+_\d+$/.test(k) || !s || typeof s !== 'object' || /^v[0-3]_/.test(k)) { return; }
      if (sb) {
        if (!(s.filesSidebarActions instanceof Map)) { s.filesSidebarActions = new Map(); }
        if (!s.filesSidebarActions.has(sb.id)) { s.filesSidebarActions.set(sb.id, sb); }
      }
      if (!(s.fileActions instanceof Map)) { s.fileActions = new Map(); }
      if (s.fileActions.has(a.id)) { return; }
      s.fileActions.set(a.id, a);
      var r = s.registry;
      try {
        if (r && typeof w.CustomEvent === 'function') {
          var ev = new w.CustomEvent('register:action', { detail: a });
          if (typeof r.dispatchTypedEvent === 'function') { r.dispatchTypedEvent('register:action', ev); } else if (typeof r.dispatchEvent === 'function') { r.dispatchEvent(ev); }
        }
      } catch (e) { /* the list reads the Map when it mounts */ }
    });
  }

  /** the same action in the "Actions" menu of the sidebar (Nextcloud 33+: context { node, folder, view }) */
  var sidebarAction = {
    id: 'rewind-to',
    order: 65,
    displayName: function () { return t('fa_action'); },
    iconSvgInline: function () { return ICON; },
    enabled: function () { var c = ctx(arguments); return usable(c.nodes, c.view, uid()); },
    onClick: function () { var c = ctx(arguments); if (c.nodes[0]) { open(c.nodes[0]); } },
  };

  root.RW_FILES_TEST = { ctx: ctx, nodePath: nodePath, usable: usable, moment: moment, localInput: localInput, action: action, sidebarAction: sidebarAction, register: register };
  if (typeof module !== 'undefined') { module.exports = root.RW_FILES_TEST; return; }
  register(root, action, sidebarAction);
}(typeof window !== 'undefined' ? window : globalThis));
