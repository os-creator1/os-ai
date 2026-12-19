/* MotionGrove — the one reusable contact-tag picker.
 *
 * Hydrates every [data-mg-tagpicker] on the page (and any added later, e.g. the Conversations panel that is
 * inserted from JSON). One component, three modes, all on the canonical tag system:
 *
 *   live   assigns/removes a tag on ONE contact the moment it is chosen (attach/detach endpoints).
 *   form   collects tags for a form: hidden <input name="…"> per tag, read by the host with picker.uids().
 *   filter like form, but never offers "+ Create" (it only narrows a list).
 *
 * Config (JSON in data-config): mode, searchUrl, createUrl|null, attachUrl|null, detachUrl|null (with __TAG__ / __CONTACT__),
 * contactUid, name, placeholder, canEdit, canCreate, csrf. Initial tags: JSON array in data-tags.
 * Emits `mgtp:change` ({detail:{tags}}) on the root element. Plain JS, no dependencies.
 */
(function () {
  'use strict';
  if (window.MgTagPicker) { return; }

  var seq = 0;

  function el(tag, cls, text) {
    var n = document.createElement(tag);
    if (cls) { n.className = cls; }
    if (text !== undefined) { n.textContent = text; }
    return n;
  }

  function csrfToken(cfg) {
    if (cfg.csrf) { return cfg.csrf; }
    var m = document.querySelector('meta[name="csrf-token"]');
    return m ? m.getAttribute('content') : '';
  }

  function request(method, url, cfg, body) {
    var headers = { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-TOKEN': csrfToken(cfg) };
    var init = { method: method, credentials: 'same-origin', headers: headers };
    if (body !== undefined) { headers['Content-Type'] = 'application/json'; init.body = JSON.stringify(body); }
    return fetch(url, init).then(function (res) {
      return res.json().catch(function () { return {}; }).then(function (json) { return { ok: res.ok, status: res.status, json: json }; });
    });
  }

  function errorText(r, fallback) {
    if (r && r.json) {
      if (r.json.message) { return r.json.message; }
      if (r.json.errors) { var k = Object.keys(r.json.errors)[0]; if (k) { return [].concat(r.json.errors[k])[0]; } }
    }
    if (r && (r.status === 401 || r.status === 403)) { return 'You do not have permission to change tags.'; }
    return fallback;
  }

  function pill(tag, removable, onRemove) {
    var p = el('span', 'mg-tag' + (tag.archived ? ' mg-tag--archived' : ''), tag.name);
    p.style.setProperty('--tag', tag.color || '#6F6D67');
    p.setAttribute('data-role', 'tag-pill');
    p.setAttribute('data-uid', tag.uid);
    if (removable) {
      var b = el('button', 'mg-tagpick-remove', '\u00d7');
      b.type = 'button';
      b.setAttribute('aria-label', 'Remove tag ' + tag.name);
      b.addEventListener('click', function (e) { e.preventDefault(); onRemove(tag); });
      p.appendChild(b);
    }
    return p;
  }

  function mount(root) {
    if (root.__mgtp) { return root.__mgtp; }
    var cfg = {};
    var initial = [];
    try { cfg = JSON.parse(root.getAttribute('data-config') || '{}'); } catch (e) { cfg = {}; }
    try { initial = JSON.parse(root.getAttribute('data-tags') || '[]'); } catch (e) { initial = []; }

    var mode = cfg.mode || 'form';
    var canEdit = cfg.canEdit !== false;
    var canCreate = canEdit && cfg.canCreate !== false && !!cfg.createUrl && mode !== 'filter';
    var id = 'mgtp' + (++seq);
    var tags = initial.slice();
    var matches = [];
    var active = -1;
    var timer = null;
    var token = 0;
    var busy = false;
    var typed = '';
    var exact = false;

    root.textContent = '';
    root.classList.add('mgtp', 'mg-tagpick');
    if (!canEdit) { root.classList.add('mgtp--readonly'); }
    var field = el('div', 'mg-tagpick-field');
    var pills = el('span', 'mgtp-pills');
    pills.setAttribute('data-role', 'tag-pills');
    var input = null;
    var list = null;
    var msg = el('div', 'mg-tagpick-error');
    msg.setAttribute('role', 'alert');
    msg.hidden = true;
    var hidden = el('span');
    hidden.hidden = true;
    field.appendChild(pills);

    if (canEdit) {
      input = el('input', 'mg-tagpick-input');
      input.type = 'text';
      input.setAttribute('role', 'combobox');
      input.setAttribute('aria-expanded', 'false');
      input.setAttribute('aria-controls', id + '-list');
      input.setAttribute('aria-autocomplete', 'list');
      input.setAttribute('aria-label', cfg.label || 'Add a tag');
      input.autocomplete = 'off';
      input.maxLength = 191;
      input.placeholder = cfg.placeholder || (mode === 'filter' ? 'Filter by tag…' : 'Add a tag…');
      field.appendChild(input);
      list = el('ul', 'mg-tagpick-list');
      list.id = id + '-list';
      list.setAttribute('role', 'listbox');
      list.hidden = true;
    }

    root.appendChild(field);
    if (list) { root.appendChild(list); }
    root.appendChild(msg);
    root.appendChild(hidden);

    function selectedUids() { return tags.map(function (t) { return t.uid; }); }
    function has(uid) { return tags.some(function (t) { return t.uid === uid; }); }

    function showError(text) { msg.textContent = text || ''; msg.hidden = !text; }

    function syncHidden() {
      hidden.textContent = '';
      if (mode === 'live' || !cfg.name) { return; }
      tags.forEach(function (t) {
        var i = el('input');
        i.type = 'hidden';
        i.name = cfg.name;
        i.value = t.uid;
        hidden.appendChild(i);
      });
    }

    function render() {
      pills.textContent = '';
      tags.forEach(function (t) { pills.appendChild(pill(t, canEdit, remove)); });
      pills.hidden = tags.length === 0;
      if (!canEdit && tags.length === 0) {
        var none = el('span', 'mgtp-none', cfg.emptyText || 'No tags');
        pills.hidden = false;
        pills.appendChild(none);
      }
      syncHidden();
    }

    function changed() {
      render();
      root.dispatchEvent(new CustomEvent('mgtp:change', { bubbles: true, detail: { tags: tags.slice() } }));
    }

    function announce(text) {
      var live = root.querySelector('[data-mgtp-live]');
      if (!live) { live = el('span', 'visually-hidden'); live.setAttribute('role', 'status'); live.setAttribute('data-mgtp-live', ''); root.appendChild(live); }
      live.textContent = text;
    }

    function add(tag) {
      if (has(tag.uid)) { return Promise.resolve(); }
      showError('');
      if (mode !== 'live') { tags.push(tag); changed(); announce(tag.name + ' added'); return Promise.resolve(); }
      busy = true;
      return request('POST', cfg.attachUrl.replace('__TAG__', encodeURIComponent(tag.uid)), cfg, { contact_uid: cfg.contactUid }).then(function (r) {
        if (!r.ok) { showError(errorText(r, 'The tag could not be added. Nothing was changed.')); return; }
        tags.push(tag);
        changed();
        announce(tag.name + ' added');
      }).catch(function () { showError('We could not reach the server. The tag was not added.'); }).then(function () { busy = false; });
    }

    function remove(tag) {
      showError('');
      if (mode !== 'live') {
        tags = tags.filter(function (t) { return t.uid !== tag.uid; });
        changed();
        announce(tag.name + ' removed');
        return;
      }
      if (busy) { return; }
      busy = true;
      request('DELETE', cfg.detachUrl.replace('__TAG__', encodeURIComponent(tag.uid)).replace('__CONTACT__', encodeURIComponent(cfg.contactUid)), cfg).then(function (r) {
        if (!r.ok) { showError(errorText(r, 'The tag could not be removed. Nothing was changed.')); return; }
        tags = tags.filter(function (t) { return t.uid !== tag.uid; });
        changed();
        announce(tag.name + ' removed');
      }).catch(function () { showError('We could not reach the server. The tag was not removed.'); }).then(function () { busy = false; });
    }

    function createAndAdd(name) {
      showError('');
      busy = true;
      return request('POST', cfg.createUrl, cfg, { name: name }).then(function (r) {
        if (!r.ok || !r.json.tag) { showError(errorText(r, 'The tag could not be created.')); return; }
        closeList();
        input.value = '';
        return add(r.json.tag);
      }).catch(function () { showError('We could not reach the server. The tag was not created.'); }).then(function () { busy = false; });
    }

    function closeList() {
      if (!list) { return; }
      // A search still in flight (or about to start) must not repaint a list the person has just closed or chosen from.
      clearTimeout(timer);
      token += 1;
      list.hidden = true;
      input.setAttribute('aria-expanded', 'false');
      input.removeAttribute('aria-activedescendant');
      active = -1;
    }

    function options() {
      var rows = matches.filter(function (t) { return !has(t.uid); }).map(function (t) { return { kind: 'tag', tag: t }; });
      if (canCreate && typed !== '' && !exact) { rows.push({ kind: 'create', name: typed }); }
      return rows;
    }

    function setActive(n) {
      var nodes = list.querySelectorAll('[role="option"]');
      active = nodes.length ? (n + nodes.length) % nodes.length : -1;
      nodes.forEach(function (node, i) { node.setAttribute('aria-selected', i === active ? 'true' : 'false'); });
      if (active >= 0) { input.setAttribute('aria-activedescendant', nodes[active].id); nodes[active].scrollIntoView({ block: 'nearest' }); }
    }

    function paint() {
      list.textContent = '';
      var rows = options();
      rows.forEach(function (row, i) {
        var li = el('li');
        li.setAttribute('role', 'presentation');
        var b = el('button', 'mg-tagpick-opt' + (row.kind === 'create' ? ' mg-tagpick-opt--create' : ''));
        b.type = 'button';
        b.id = id + '-o' + i;
        b.setAttribute('role', 'option');
        b.setAttribute('aria-selected', 'false');
        if (row.kind === 'create') {
          b.textContent = '+ Create \u201c' + row.name + '\u201d';
          b.setAttribute('data-role', 'tag-create');
        } else {
          b.appendChild(pill(row.tag, false));
          b.setAttribute('data-role', 'tag-option');
        }
        b.addEventListener('mousedown', function (e) { e.preventDefault(); });
        b.addEventListener('click', function () {
          if (row.kind === 'create') { createAndAdd(row.name); } else { add(row.tag).then(function () { input.value = ''; typed = ''; closeList(); input.focus(); }); }
        });
        li.appendChild(b);
        list.appendChild(li);
      });
      if (rows.length === 0) {
        var m = el('li', 'mg-tagpick-msg', typed === '' ? (matches.length ? 'All tags are already added.' : 'No tags yet. Type a name to create one.') : 'No matching tags.');
        m.setAttribute('role', 'presentation');
        list.appendChild(m);
      }
      list.hidden = false;
      input.setAttribute('aria-expanded', 'true');
      active = -1;
    }

    function search(q) {
      var mine = ++token;
      typed = q.replace(/\s+/g, ' ').trim();
      var url = cfg.searchUrl + (cfg.searchUrl.indexOf('?') === -1 ? '?' : '&') + 'q=' + encodeURIComponent(typed);
      request('GET', url, cfg).then(function (r) {
        if (mine !== token) { return; }
        if (!r.ok) { matches = []; exact = false; showError(errorText(r, 'Tags could not be loaded.')); paint(); return; }
        matches = r.json.tags || [];
        exact = !!r.json.exact;
        paint();
      }).catch(function () { if (mine === token) { showError('Tags could not be loaded.'); } });
    }

    if (input) {
      input.addEventListener('focus', function () { search(input.value); });
      input.addEventListener('input', function () { clearTimeout(timer); timer = setTimeout(function () { search(input.value); }, 140); });
      input.addEventListener('keydown', function (e) {
        var open = !list.hidden;
        if (e.key === 'ArrowDown') { e.preventDefault(); if (!open) { search(input.value); } else { setActive(active + 1); } }
        else if (e.key === 'ArrowUp' && open) { e.preventDefault(); setActive(active - 1); }
        else if (e.key === 'Escape' && open) { e.preventDefault(); e.stopPropagation(); closeList(); }
        else if (e.key === 'Enter') {
          e.preventDefault();
          if (!open) { return; }
          var nodes = list.querySelectorAll('[role="option"]');
          if (active >= 0 && nodes[active]) { nodes[active].click(); }
          else if (nodes.length === 1) { nodes[0].click(); }
        } else if (e.key === 'Backspace' && input.value === '' && tags.length && mode !== 'live') {
          remove(tags[tags.length - 1]);
        }
      });
      input.addEventListener('blur', function () { setTimeout(closeList, 120); });
    }

    render();

    var api = {
      tags: function () { return tags.slice(); },
      uids: selectedUids,
      set: function (next) { tags = (next || []).slice(); changed(); },
      clear: function () { tags = []; changed(); showError(''); }
    };
    root.__mgtp = api;
    return api;
  }

  function hydrate(scope) {
    var nodes = (scope || document).querySelectorAll ? (scope || document).querySelectorAll('[data-mg-tagpicker]') : [];
    Array.prototype.forEach.call(nodes, mount);
    if (scope && scope.matches && scope.matches('[data-mg-tagpicker]')) { mount(scope); }
  }

  window.MgTagPicker = { mount: mount, hydrate: hydrate };

  function start() {
    hydrate(document);
    if (typeof MutationObserver === 'function') {
      new MutationObserver(function (records) {
        records.forEach(function (rec) {
          Array.prototype.forEach.call(rec.addedNodes, function (n) { if (n.nodeType === 1) { hydrate(n); } });
        });
      }).observe(document.body, { childList: true, subtree: true });
    }
  }

  if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', start); } else { start(); }
})();
