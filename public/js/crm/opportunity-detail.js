/* CRM opportunity detail: inline saves, stage moves and notes. No dependencies.
   Every request is re-authorised by the server; this script only drives the UI.
   - Saves for one field are sent one at a time, in order; only the newest waiting edit is sent.
   - Every successful save updates the field's stored value (ctx.stored); the input is repainted
     (ctx.done) only when no newer edit is waiting, and a failure restores the latest stored value.
   - On failure the user's input is kept and the field is flagged, never reverted silently. */
(function () {
  'use strict';
  var root = document.getElementById('crm-opportunity');
  if (!root) { return; }
  var cfg = JSON.parse(root.getAttribute('data-config') || '{}');
  var statusEl = root.querySelector('[data-od-saves]');
  var statusText = root.querySelector('[data-od-saves-text]');
  var liveEl = root.querySelector('[data-role="od-status"]');
  var pending = 0, idleTimer = null;
  var saved = {};

  function post(url, data) {
    var body = new URLSearchParams();
    Object.keys(data).forEach(function (k) { if (data[k] !== null && data[k] !== undefined) { body.append(k, data[k]); } });
    return fetch(url, { method: 'POST', credentials: 'same-origin', headers: { 'X-CSRF-TOKEN': cfg.csrf, 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8' }, body: body.toString() })
      .then(function (r) { return r.json().catch(function () { return {}; }).then(function (j) { j.__status = r.status; return j; }); });
  }
  function setState(state, text) {
    clearTimeout(idleTimer);
    statusEl.classList.toggle('is-saving', state === 'saving');
    statusEl.classList.toggle('is-err', state === 'error');
    statusText.textContent = text;
    liveEl.textContent = state === 'error' ? text : '';
    liveEl.classList.toggle('is-err', state === 'error');
    if (state === 'saved') { idleTimer = setTimeout(function () { statusText.textContent = 'Saves as you go'; }, 2200); }
  }
  function begin() { pending++; setState('saving', 'Saving…'); }
  var waiters = [], failed = {};
  function end(ok, msg) {
    pending = Math.max(0, pending - 1);
    if (!ok) { setState('error', msg || 'Could not save — try again'); } else if (pending === 0) { setState('saved', 'Saved'); }
    if (pending === 0) { var w = waiters; waiters = []; w.forEach(function (cb) { setTimeout(cb, 0); }); }
  }
  // Runs cb once no detail save is in flight or queued.
  // Always asynchronous: a form cannot be re-submitted from inside its own submit event.
  function whenSettled(cb) { if (pending === 0) { setTimeout(cb, 0); } else { waiters.push(cb); } }
  function prependActivity(html) {
    if (!html) { return; }
    var list = root.querySelector('[data-role="crm-history"]');
    var tmp = document.createElement('ol'); tmp.innerHTML = html.trim();
    var li = tmp.firstElementChild; if (!li) { return; }
    var key = li.getAttribute('data-key');
    if (key && list.querySelector('[data-key="' + key + '"]')) { return; }
    li.classList.add('is-new'); list.insertBefore(li, list.firstChild);
  }

  /* ---- inline fields ---- */
  // One request per field at a time, so the server applies edits in the order they were made.
  // An edit made while a save is in flight waits; only the newest waiting edit is sent.
  var inflight = {}, queued = {};
  function save(name, value, ctx) {
    if (inflight[name]) { if (!queued[name]) { begin(); } queued[name] = { value: value, ctx: ctx }; return; }
    inflight[name] = true; begin();
    post(cfg.fieldUrl, { field: name, value: value }).then(function (res) {
      var superseded = !!queued[name]; // a newer edit decides what the field shows
      if (res.ok) {
        prependActivity(res.activity);
        delete failed[name]; saved[name] = value; if (ctx.stored) { ctx.stored(res); }
        if (!superseded) { ctx.done(res); }
        end(true);
      } else if (superseded) {
        end(true);
      } else {
        var msg = (res.errors && res.errors.value && res.errors.value[0]) || res.message || (res.__status === 403 || res.__status === 404 ? 'You can no longer edit this.' : 'Could not save — try again');
        if (ctx.keeps) { failed[name] = true; } ctx.fail(msg); end(false, msg);
      }
    }, function () {
      if (queued[name]) { end(true); } else { if (ctx.keeps) { failed[name] = true; } ctx.fail('Network problem — your edit is kept'); end(false, 'Network problem — your edit is kept'); }
    }).then(function () {
      inflight[name] = false;
      var next = queued[name]; queued[name] = null;
      if (next) { pending = Math.max(0, pending - 1); save(name, next.value, next.ctx); }
    });
  }
  function field(name) { return root.querySelector('[data-od-field="' + name + '"]'); }

  var money = field('value');
  if (money) {
    // `sent` is the last value submitted (or confirmed): an edit is compared with it, not with the
    // stored value, so reverting while a save is pending is still saved.
    var mi = money.querySelector('input'); saved.value = mi.value; var sent = mi.value;
    var commit = function () {
      var v = mi.value.trim(); if (v === (sent || '')) { delete failed.value; return; } // back to the stored value: nothing left unsaved
      money.classList.remove('is-err'); sent = v;
      save('value', v, {
        keeps: true,
        stored: function (r) { saved.value = r.value; },
        done: function (r) { if (mi.value.trim() === v) { mi.value = r.value; sent = r.value; } },
        fail: function () { sent = saved.value; money.classList.add('is-err'); }
      });
    };
    mi.addEventListener('blur', commit);
    mi.addEventListener('keydown', function (e) {
      if (e.key === 'Enter') { e.preventDefault(); mi.blur(); }
      else if (e.key === 'Escape' && !inflight.value && !queued.value) { mi.value = saved.value || ''; sent = mi.value; delete failed.value; money.classList.remove('is-err'); mi.blur(); }
    });
  }

  var seg = field('contact_status');
  if (seg) {
    var segOn = seg.querySelector('.on'); saved.contact_status = segOn ? segOn.getAttribute('data-value') : '';
    seg.addEventListener('click', function (e) {
      var b = e.target.closest('button'); if (!b || b.disabled || b.classList.contains('on')) { return; }
      var set = function (btn) { seg.querySelectorAll('button').forEach(function (x) { var on = x === btn; x.classList.toggle('on', on); x.setAttribute('aria-pressed', on ? 'true' : 'false'); }); };
      set(b);
      save('contact_status', b.getAttribute('data-value'), {
        stored: function (r) {
          saved.contact_status = r.contact_status;
          var pill = root.querySelector('[data-od-contact-pill]');
          if (pill) { var inC = r.contact_status === 'in_contact'; pill.textContent = inC ? 'In contact' : 'No contact yet'; pill.classList.toggle('g', inC); pill.classList.toggle('a', !inC); }
        },
        done: function (r) { var cur = seg.querySelector('[data-value="' + r.contact_status + '"]'); if (cur) { set(cur); } },
        fail: function () { var cur = seg.querySelector('[data-value="' + saved.contact_status + '"]'); if (cur) { set(cur); } }
      });
    });
  }

  var date = field('event_date');
  if (date) {
    var di = date.querySelector('input'), dl = date.querySelector('[data-od-date-label]'); saved.event_date = di.value;
    // The empty state is fixed markup: the label on load may be a date that is later cleared.
    var addHtml = '<svg class="od-ic" viewBox="0 0 24 24" width="14" height="14" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg> Add date';
    date.addEventListener('click', function () { if (di.showPicker) { try { di.showPicker(); } catch (x) { /* some browsers only open on a gesture inside the control */ } } });
    di.addEventListener('change', function () {
      var v = di.value;
      save('event_date', v, {
        keeps: true, // a failed date stays typed in the input, so it blocks Send quote until it saves
        stored: function (r) { saved.event_date = r.event_date || ''; if (r.event_date_label) { dl.textContent = r.event_date_label; dl.classList.remove('od-add'); } else { dl.innerHTML = addHtml; dl.classList.add('od-add'); } },
        done: function (r) { di.value = r.event_date || ''; },
        fail: function () { date.classList.add('is-err'); }
      });
      date.classList.remove('is-err');
    });
    di.addEventListener('keydown', function (e) { if (e.key === 'Escape' && !inflight.event_date && !queued.event_date) { di.value = saved.event_date || ''; delete failed.event_date; date.classList.remove('is-err'); di.blur(); } });
  }

  function selectField(name) {
    var wrap = field(name); if (!wrap) { return; }
    var sel = wrap.querySelector('select'), label = wrap.querySelector('[data-od-select-label]'), av = wrap.querySelector('[data-od-owner-av]');
    saved[name] = sel.value;
    var paint = function () {
      var opt = sel.options[sel.selectedIndex];
      var empty = !sel.value;
      label.textContent = empty ? sel.getAttribute('data-empty') : opt.textContent.replace(/\s*\(archived\)$/, '');
      label.classList.toggle('od-add', empty);
      if (av) { av.hidden = empty; if (!empty) { av.textContent = label.textContent.split(/\s+/).filter(Boolean).slice(0, 2).map(function (w, i, a) { return (i === 0 || i === a.length - 1) ? w.charAt(0).toUpperCase() : ''; }).join(''); } }
    };
    sel.addEventListener('change', function () {
      paint(); wrap.classList.remove('is-err');
      save(name, sel.value, { done: function () {}, fail: function () { sel.value = saved[name]; paint(); wrap.classList.add('is-err'); } });
    });
  }
  selectField('package'); selectField('owner');

  /* ---- package search (only offered when the Business has more packages than the picker lists) ---- */
  var pkgSearch = root.querySelector('[data-od-pkg-search]');
  if (pkgSearch) {
    var pkgSel = field('package').querySelector('select'), pkgTimer = null, pkgSeq = 0, pkgErr = false;
    var runPkgSearch = function () {
        var mine = ++pkgSeq;
        fetch(cfg.packagesUrl + '?q=' + encodeURIComponent(pkgSearch.value.trim()), { credentials: 'same-origin', headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' } })
          .then(function (r) { if (!r.ok) { throw new Error('search'); } return r.json(); })
          .then(function (res) {
            if (mine !== pkgSeq || !res.ok) { return; }
            // A package save is still in flight or queued: rebuilding now could drop the option it is about to store. Retry once it settles.
            if (inflight.package || queued.package) { clearTimeout(pkgTimer); pkgTimer = setTimeout(runPkgSearch, 400); return; }
            if (pkgErr && pending === 0) { pkgErr = false; setState('idle', 'Saves as you go'); }
            var chosen = pkgSel.value; // read now: a choice made while the search ran wins
            // Rebuild the options, keeping "No package" and whatever is selected right now (the saved package is always in the answer).
            // Keep the chosen option and the last saved one even when this search does not list them (a failed save must be able to revert).
            var keep = [chosen, saved.package].filter(function (u, n, all) { return u && all.indexOf(u) === n && !res.items.some(function (i) { return i.uid === u; }); })
              .map(function (u) { return pkgSel.querySelector('option[value="' + u + '"]'); }).filter(Boolean);
            while (pkgSel.options.length > 1) { pkgSel.remove(1); }
            keep.forEach(function (o) { pkgSel.appendChild(o); });
            res.items.forEach(function (i) { var o = document.createElement('option'); o.value = i.uid; o.textContent = i.name; o.selected = i.uid === chosen; pkgSel.appendChild(o); });
            pkgSel.value = chosen;
          }).catch(function () { if (mine === pkgSeq) { pkgErr = true; setState('error', 'Package search is unavailable — reload the page.'); } });
    };
    pkgSearch.addEventListener('input', function () { clearTimeout(pkgTimer); pkgTimer = setTimeout(runPkgSearch, 250); });
  }

  /* ---- rename ---- */
  var rb = root.querySelector('[data-od-rename]'), ri = root.querySelector('[data-od-rename-input]'), rt = root.querySelector('[data-od-title-text]');
  if (rb && ri) {
    // `rsent` is the last title submitted (or confirmed): an edit is compared with it, so reverting
    // to the stored title while a rename is pending is still saved.
    var rsaved = ri.value, rsent = ri.value;
    rb.addEventListener('click', function () { rt.hidden = true; rb.hidden = true; ri.hidden = false; ri.focus(); ri.select(); });
    var close = function () { ri.hidden = true; rb.hidden = false; rt.hidden = false; };
    ri.addEventListener('keydown', function (e) {
      if (e.key === 'Enter') { e.preventDefault(); ri.blur(); }
      else if (e.key === 'Escape') { ri.value = rsent; ri.setAttribute('data-cancel', '1'); ri.blur(); }
    });
    ri.addEventListener('blur', function () {
      if (ri.getAttribute('data-cancel')) { ri.removeAttribute('data-cancel'); if (!inflight.title && !queued.title) { delete failed.title; } close(); return; }
      var v = ri.value.trim();
      if (v === rsent || v === '') { ri.value = rsent; delete failed.title; close(); return; }
      rsent = v;
      save('title', v, {
        keeps: true,
        stored: function (r) { rsaved = r.title; rt.textContent = r.title; document.title = r.title; },
        // Text typed while the save was pending is kept, and the editor stays open for it.
        done: function (r) { if (ri.value.trim() === v) { ri.value = r.title; rsent = r.title; close(); } },
        fail: function () { rsent = rsaved; ri.hidden = false; rt.hidden = true; rb.hidden = true; ri.focus(); } });
    });
  }

  /* ---- stage moves ---- */
  var strip = root.querySelector('[data-od-stages]'), moving = false, current = cfg.stage;
  if (strip && cfg.open) {
    strip.addEventListener('click', function (e) {
      var b = e.target.closest('button[data-stage]'); if (!b || b.disabled || moving || b.getAttribute('data-stage') === current) { return; }
      moving = true; strip.classList.add('is-busy'); begin();
      var target = b.getAttribute('data-stage');
      post(cfg.moveUrl, { stage: target, from_stage: current }).then(function (res) {
        if (res.ok || res.code === 'stage_conflict') {
          var uid = res.ok ? res.stage_uid : res.stage_uid;
          if (uid) { paintStage(uid, res.duration); current = uid; }
          if (res.ok) { prependActivity(res.activity); end(true); } else { end(false, res.message || 'This deal was moved by someone else.'); }
        } else { end(false, res.message || 'Could not move this opportunity.'); }
      }).catch(function () { end(false, 'Network problem — nothing was moved'); })
        .then(function () { moving = false; strip.classList.remove('is-busy'); });
    });
  }
  function paintStage(uid, duration) {
    strip.querySelectorAll('button[data-stage]').forEach(function (btn) {
      var on = btn.getAttribute('data-stage') === uid, sm = btn.querySelector('small');
      btn.classList.toggle('on', on);
      if (on) { btn.setAttribute('aria-current', 'step'); } else { btn.removeAttribute('aria-current'); }
      if (!sm) { sm = document.createElement('small'); btn.appendChild(sm); }
      if (on) { sm.textContent = duration || 'just now'; sm.className = ''; sm.setAttribute('data-od-duration', ''); sm.removeAttribute('aria-hidden'); }
      else { sm.textContent = 'Click to move'; sm.className = 'od-move'; sm.removeAttribute('data-od-duration'); sm.setAttribute('aria-hidden', 'true'); }
    });
  }

  /* ---- notes ---- */
  var nf = root.querySelector('[data-od-note]');
  if (nf) {
    var ta = nf.querySelector('textarea'), nb = nf.querySelector('button'), ne = root.querySelector('[data-od-note-error]');
    var token = null;
    var uuid = function () { return (window.crypto && crypto.randomUUID) ? crypto.randomUUID() : 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, function (c) { var r = Math.random() * 16 | 0; return (c === 'x' ? r : (r & 3 | 8)).toString(16); }); };
    nf.addEventListener('submit', function (e) {
      e.preventDefault();
      var body = ta.value.trim(); if (!body || nb.disabled) { return; }
      token = token || uuid(); nb.disabled = true; ne.hidden = true; begin();
      post(cfg.noteUrl, { body: body, token: token }).then(function (res) {
        if (res.ok) { prependActivity(res.html); if (ta.value.trim() === body) { ta.value = ''; fit(); } token = null; end(true); }
        else { var m = res.message || (res.errors && res.errors.body && res.errors.body[0]) || 'Could not save the note.'; ne.textContent = m + ' Your text is kept.'; ne.hidden = false; end(false, m); }
      }).catch(function () { ne.textContent = 'Network problem. Your text is kept — press Save to retry.'; ne.hidden = false; end(false, 'Network problem'); })
        .then(function () { nb.disabled = false; });
    });
    var fit = function () { ta.style.height = 'auto'; ta.style.height = Math.min(ta.scrollHeight + 2, 160) + 'px'; };
    ta.addEventListener('input', function () { token = null; fit(); });
  }

  /* ---- one submit per outcome form ---- */
  // The quote is priced from the stored deal, so it must not be created until every inline edit has persisted.
  root.querySelectorAll('form[data-od-once]').forEach(function (f) {
    var lock = function (on) { f.querySelectorAll('button').forEach(function (b) { b.disabled = on; }); };
    f.addEventListener('submit', function (e) {
      if (f.getAttribute('data-sent')) { e.preventDefault(); return; }
      if (!f.hasAttribute('data-od-await-saves')) { f.setAttribute('data-sent', '1'); lock(true); return; }
      if (f.getAttribute('data-ready')) { f.setAttribute('data-sent', '1'); lock(true); return; }
      e.preventDefault();
      if (f.getAttribute('data-waiting')) { return; }
      f.setAttribute('data-waiting', '1'); lock(true);
      // Edits stay frozen while we wait, so the quote is priced from exactly what was saved.
      var frozen = [].slice.call(root.querySelectorAll('[data-od-input], [data-od-rename], [data-od-rename-input], [data-od-pkg-search], [data-od-field="contact_status"] button')).filter(function (el) { return !el.disabled; });
      frozen.forEach(function (el) { el.disabled = true; });
      whenSettled(function () {
        frozen.forEach(function (el) { el.disabled = false; });
        f.removeAttribute('data-waiting');
        if (Object.keys(failed).length) {
          lock(false);
          setState('error', 'Fix the change that did not save before sending a quote.');
          return;
        }
        f.setAttribute('data-ready', '1');
        f.requestSubmit ? f.requestSubmit() : HTMLFormElement.prototype.submit.call(f);
      });
    });
  });
})();
