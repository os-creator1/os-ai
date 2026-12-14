/* Conversations → web SMS composer: Snippets button, "/" shortcut search, insert at cursor, resolve unfilled values.
   Plain text only: nothing here ever changes what is POSTED except the textarea's own plain text. */
(function () {
    'use strict';
    var S = window.MGSnippets, cfg = window.MG_SNIPPETS;
    if (!S || !cfg) { return; }

    var ta, form, bar, picker, menu, mirror, paint, picked = null, list = [], menuList = [], menuIdx = 0, menuRange = null;
    var state = { conv: '', snippetUid: '', snippetName: '', values: [], labels: {}, bookings: [], booking: '' };
    var ANY = /\{\{[^{}]*\}\}/;

    function convId() { var el = document.querySelector('.chat_id'); return el ? String(el.value || '') : ''; }
    function url(tpl, snippet) { return tpl.replace('__UID__', encodeURIComponent(convId())).replace('__SNIPPET__', encodeURIComponent(snippet || '')); }
    function isSms() { return !form.classList.contains('is-email-channel'); }
    function get(u) { return fetch(u, { credentials: 'same-origin', headers: { 'Accept': 'application/json' } }).then(function (r) { return r.json(); }); }
    function post(u, body) {
        return fetch(u, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': cfg.csrf, 'X-Requested-With': 'XMLHttpRequest' }, body: JSON.stringify(body) })
            .then(function (r) { return r.json().then(function (j) { j._status = r.status; return j; }); });
    }
    // Every async result is bound to the conversation AND the draft box that asked for it. Opening another chat
    // replaces the textarea and changes .chat_id, so either difference means the answer belongs to someone else.
    function ticket() { bind(); return { conv: convId(), ta: ta, booking: bookingSeq, load: loadSeq }; }
    function live(t) { bind(); return t.conv === convId() && t.ta === ta && ta.isConnected; }
    var bookingSeq = 0, loadSeq = 0;
    function wipeConversation() {
        state = { conv: '', snippetUid: '', snippetName: '', values: [], labels: {}, bookings: [], booking: '' };
        bookingSeq++; loadSeq++; list = []; picked = null; menuList = [];
        if (picker) { picker.hidden = true; picker.querySelector('[data-role="pk-list"]').innerHTML = ''; picker.querySelector('[data-role="pk-detail"]').innerHTML = ''; }
        if (menu) { menu.hidden = true; }
        if (bar) { bar.hidden = true; bar.innerHTML = ''; }
    }
    function resetIfOtherConversation() { if (state.conv && state.conv !== convId()) { wipeConversation(); } }

    function unresolvedTokens() {
        var out = [], m, re = /\{\{\s*([^{}]*?)\s*\}\}/g;
        while ((m = re.exec(ta.value))) { if (out.indexOf(m[1]) === -1) { out.push(m[1]); } }
        return out;
    }
    // The one-line box grows with an inserted snippet (up to ~6 lines) so the whole text can be read and edited.
    function grow() {
        if (!ta) { return; }
        ta.style.height = '';
        if (ta.scrollHeight > ta.clientHeight + 2) { ta.style.height = Math.min(ta.scrollHeight + 2, 168) + 'px'; }
        if (mirror) { mirror.scrollTop = ta.scrollTop; }
    }
    function bind() {
        var cur = document.getElementById('message');
        if (!cur || (cur === ta && ta.isConnected)) { return; }
        var switched = !!ta && cur !== ta;
        ta = cur;
        if (switched) { wipeConversation(); }
        installMirror();
        if (!ta.__mgsBound) { ta.__mgsBound = true; attach(ta); }
        syncSend();
    }
    function canSend() { bind(); return !ANY.test(ta.value); }
    function syncSend() {
        if (!form) { return; }
        var btn = form.querySelector('.send'); if (!btn) { return; }
        var blocked = !canSend();
        btn.toggleAttribute('disabled', blocked); btn.setAttribute('aria-disabled', blocked ? 'true' : 'false');
        btn.title = blocked ? 'Fill in the highlighted values before sending.' : '';
    }

    // ---- highlight layer (a copy of the text behind the transparent textarea; the textarea stays plain text)
    function installMirror() {
        var wrap = ta.parentNode.classList.contains('mgs-composer-hl') ? ta.parentNode : null;
        if (wrap) { [].forEach.call(wrap.querySelectorAll('.mgs-mirror'), function (m) { m.remove(); }); }
        else { wrap = document.createElement('div'); wrap.className = 'mgs-composer-hl'; ta.parentNode.insertBefore(wrap, ta); }
        mirror = document.createElement('div'); mirror.className = 'mgs-mirror'; mirror.setAttribute('aria-hidden', 'true');
        wrap.insertBefore(mirror, wrap.firstChild); wrap.appendChild(ta);
        function copyStyle() {
            var cs = getComputedStyle(ta);
            ['fontFamily', 'fontSize', 'fontWeight', 'lineHeight', 'letterSpacing', 'paddingTop', 'paddingRight', 'paddingBottom', 'paddingLeft', 'borderTopWidth', 'borderLeftWidth', 'textIndent'].forEach(function (p) { mirror.style[p] = cs[p]; });
        }
        copyStyle();
        paint = S.highlight(ta, mirror, { tokenClass: function () { return 'is-missing'; }, values: function () { return state.values; } });
        var inner = paint;
        paint = function () { copyStyle(); inner(); grow(); };
    }

    // ---- insertion
    function applyRender(res, range, rangeText, t) {
        // A "/shortcut" range is only trusted while that exact text is still there; otherwise insert at the cursor.
        if (range && ta.value.slice(range[0], range[1]) !== rangeText) { range = null; }
        var text = res.text || '', start = range ? range[0] : ta.selectionStart, end = range ? range[1] : ta.selectionEnd;
        if (start == null) { start = end = ta.value.length; }
        ta.value = ta.value.slice(0, start) + text + ta.value.slice(end); // existing text is kept
        ta.focus(); ta.selectionStart = ta.selectionEnd = start + text.length;
        state.conv = convId(); state.snippetUid = res.snippet.uid; state.snippetName = res.snippet.name;
        state.values = state.values.concat(Object.keys(res.filled || {}).map(function (k) { return res.filled[k]; }));
        (res.unresolved || []).forEach(function (u) { state.labels[u.token] = u.label; });
        state.bookings = res.bookings || []; if (res.booking && t.booking === bookingSeq) { state.booking = res.booking.uid; }
        ta.dispatchEvent(new Event('input', { bubbles: true }));
        render();
    }
    function insert(uid, range) {
        resetIfOtherConversation();
        var t = ticket(), rangeText = range ? ta.value.slice(range[0], range[1]) : '';
        return post(url(cfg.render, uid), { booking: state.booking }).then(function (res) {
            if (!live(t)) { return; } // the operator moved to another chat: this answer is not theirs
            if (res.status !== 'success') { S.toast(res.message || 'That snippet is not available.'); return; }
            applyRender(res, range, rangeText, t); closeAll();
        });
    }

    // ---- the resolve bar: supply a value, pick the booking, or fix the record and refresh
    function setValue(token, value) {
        bind();
        value = String(value || '').trim(); if (!value) { return; }
        var re = new RegExp('\\{\\{\\s*' + token.replace(/[.*+?^${}()|[\]\\]/g, '\\$&') + '\\s*\\}\\}', 'g');
        ta.value = ta.value.replace(re, function () { return value; });
        state.values.push(value); ta.dispatchEvent(new Event('input', { bubbles: true }));
    }
    function refresh() {
        bind();
        if (!state.snippetUid) { return; }
        var t = ticket();
        post(url(cfg.render, state.snippetUid), { booking: state.booking }).then(function (res) {
            // Wrong chat, or the operator picked a different booking since: an older answer never overwrites a newer choice.
            if (!live(t) || t.booking !== bookingSeq) { return; }
            if (res.status !== 'success') { S.toast(res.message || 'That snippet is no longer available.'); return; }
            // Only values that are STILL unfilled in the draft are replaced; everything the operator typed stays.
            var left = unresolvedTokens(), filled = res.filled || {}, n = 0;
            left.forEach(function (t) { if (filled[t] != null) { setValue(t, filled[t]); n++; } });
            (res.unresolved || []).forEach(function (u) { state.labels[u.token] = u.label; });
            state.bookings = res.bookings || []; render();
            S.toast(n ? 'Refreshed: ' + n + ' value' + (n === 1 ? '' : 's') + ' filled.' : 'Still missing in the contact’s record.');
        });
    }
    function render() {
        bind(); grow();
        syncSend();
        var tokens = unresolvedTokens();
        if (!tokens.length) { bar.hidden = true; bar.innerHTML = ''; note(); return; }
        var profile = document.querySelector('[data-role="contact-panel-profile"]');
        var html = '';
        if (state.bookings.length > 1) {
            html += '<div class="mgs-resolve" data-role="mgs-booking"><span><b>Which booking?</b> This contact has several.</span><select aria-label="Booking">' +
                '<option value="">Choose a booking…</option>' + state.bookings.map(function (b) { return '<option value="' + S.esc(b.uid) + '"' + (b.uid === state.booking ? ' selected' : '') + '>' + S.esc(b.label) + '</option>'; }).join('') + '</select></div>';
        }
        tokens.forEach(function (t) {
            html += '<div class="mgs-resolve" data-token="' + S.esc(t) + '"><span>Missing: <b>' + S.esc((state.labels[t] || t).toLowerCase()) + '</b></span>' +
                '<input type="text" placeholder="Type the value" aria-label="Value for ' + S.esc(t) + '" maxlength="200">' +
                '<button type="button" class="link" data-act="apply">Use value</button>' +
                (profile ? '<a href="' + S.esc(profile.href) + '" target="_blank" rel="noopener">Open contact</a>' : '') +
                (state.snippetUid ? '<button type="button" class="link" data-act="refresh">Refresh</button>' : '') + '</div>';
        });
        bar.innerHTML = html; bar.hidden = false; note();
    }
    function note() {
        var el = form.querySelector('.mgs-from');
        if (state.snippetUid && ta.value.trim() !== '') {
            if (!el) { el = document.createElement('div'); el.className = 'mgs-from'; el.style.gridColumn = '1 / -1'; form.appendChild(el); }
            el.textContent = 'From snippet ' + state.snippetName + ' · edits here only change this message';
        } else if (el) { el.remove(); }
    }

    // ---- picker (Snippets button)
    function openPicker() {
        bind();
        resetIfOtherConversation(); closeMenu(); picker.hidden = false;
        var q = picker.querySelector('input'); q.value = ''; q.focus(); load('');
    }
    function closeAll() { picker.hidden = true; closeMenu(); }
    function load(q) {
        loadSeq++; var t = ticket();
        get(url(cfg.list) + '?q=' + encodeURIComponent(q) + (state.booking ? '&booking=' + encodeURIComponent(state.booking) : '')).then(function (res) {
            if (!live(t) || t.load !== loadSeq) { return; } // another chat, or a newer search, owns the picker now
            list = res.snippets || []; picked = list[0] || null; drawPicker(res.manageUrl);
        });
    }
    function detailHtml(s) {
        var p = s.preview, ok = p.complete, names = (p.unresolved || []).map(function (u) { return u.label; });
        var status = ok ? '<div class="mgs-pk-status is-ok">✓ All values filled for this contact</div>' : '<div class="mgs-pk-status is-warn">Needs: ' + S.esc(names.join(', ')) + '. You can fill it after inserting.</div>';
        return '<h4>' + S.esc(s.name) + '</h4><div class="mgs-pk-msg">' + S.segmentsHtml(p.segments) + '</div>' + status +
            '<button type="button" class="btn btn-primary mt-auto" data-act="insert">Insert</button>';
    }
    function drawPicker(manage) {
        var box = picker.querySelector('[data-role="pk-list"]'), det = picker.querySelector('[data-role="pk-detail"]');
        if (!list.length) { box.innerHTML = '<div class="mgs-pk-empty">No SMS snippets' + (picker.querySelector('input').value ? ' match.' : ' yet.') + '</div>'; det.innerHTML = ''; }
        else {
            box.innerHTML = list.map(function (s, i) { return '<button type="button" class="mgs-pk-item' + (s === picked ? ' is-active' : '') + '" data-i="' + i + '"><b>' + S.esc(s.name) + '</b><small><code>/' + S.esc(s.shortcut) + '</code> · ' + S.esc(s.preview.text || '') + '</small></button>'; }).join('');
            det.innerHTML = picked ? detailHtml(picked) : '';
        }
        picker.querySelector('[data-role="pk-manage"]').href = manage || '#';
    }

    // ---- "/" shortcut menu
    function slashContext() {
        var pos = ta.selectionStart, before = ta.value.slice(0, pos), m = /(^|\s)\/([a-z0-9_-]*)$/i.exec(before);
        return m ? { q: m[2], range: [pos - m[2].length - 1, pos] } : null;
    }
    var searchSlash = S.debounce(function () {
        var c = slashContext(); if (!c || !isSms()) { closeMenu(); return; }
        menuRange = c.range;
        loadSeq++; var t = ticket();
        get(url(cfg.list) + '?q=' + encodeURIComponent(c.q)).then(function (res) {
            if (!live(t) || t.load !== loadSeq || !slashContext()) { return; }
            menuList = res.snippets || []; menuIdx = 0; drawMenu();
        });
    }, 120);
    function drawMenu() {
        if (!menuList.length) { menu.hidden = true; return; }
        menu.hidden = false;
        menu.innerHTML = menuList.map(function (s, i) { return '<button type="button" class="mgs-pk-item' + (i === menuIdx ? ' is-active' : '') + '" data-i="' + i + '"><b>' + S.esc(s.name) + '</b><small><code>/' + S.esc(s.shortcut) + '</code> · ' + S.esc(s.preview.text || '') + '</small></button>'; }).join('');
    }
    function closeMenu() { menu.hidden = true; menuList = []; }
    function chooseMenu(i) { var s = menuList[i]; if (!s) { return; } var r = menuRange; closeMenu(); insert(s.uid, r); }

    function attach(el) {
        el.addEventListener('input', function () { searchSlash(); syncSend(); render(); grow(); });
        el.addEventListener('keydown', function (e) {
            if (menu.hidden) { return; }
            if (e.key === 'ArrowDown') { e.preventDefault(); e.stopPropagation(); menuIdx = Math.min(menuIdx + 1, menuList.length - 1); drawMenu(); }
            else if (e.key === 'ArrowUp') { e.preventDefault(); e.stopPropagation(); menuIdx = Math.max(menuIdx - 1, 0); drawMenu(); }
            else if (e.key === 'Enter' || e.key === 'Tab') { e.preventDefault(); e.stopPropagation(); e.stopImmediatePropagation(); chooseMenu(menuIdx); }
            else if (e.key === 'Escape') { e.preventDefault(); closeMenu(); }
        }, true);
    }

    function build() {
        ta = document.getElementById('message'); if (!ta) { return; }
        form = ta.closest('form'); if (!form) { return; }
        form.style.position = 'relative';

        picker = document.createElement('div'); picker.className = 'mgs mgs-picker'; picker.hidden = true;
        picker.innerHTML = '<div class="mgs-pk-top"><input type="search" class="form-control" placeholder="Search snippets" aria-label="Search snippets" autocomplete="off"><span class="mgs-chip is-sms">SMS</span><button type="button" class="btn-close" data-act="close" aria-label="Close"></button></div>' +
            '<div class="mgs-pk-body"><div class="mgs-pk-list" data-role="pk-list"></div><div class="mgs-pk-detail" data-role="pk-detail"></div></div>' +
            '<div class="mgs-pk-foot"><span>Or type <kbd>/</kbd> in the message box</span><a href="#" data-role="pk-manage">Manage snippets</a></div>';
        menu = document.createElement('div'); menu.className = 'mgs mgs-slash-menu'; menu.hidden = true; menu.setAttribute('role', 'listbox');
        bar = document.createElement('div'); bar.hidden = true; bar.className = 'mgs'; bar.style.gridColumn = '1 / -1';
        form.appendChild(picker); form.appendChild(menu); form.insertBefore(bar, form.firstChild); // the resolve bar sits ABOVE the box so it never falls off the bottom of the screen

        var trigger = form.querySelector('.input-group-text');
        var btn = document.createElement('button'); btn.type = 'button'; btn.className = 'mgs mgs-snbtn'; btn.setAttribute('data-role', 'snippets-open');
        btn.innerHTML = 'Snippets'; btn.setAttribute('aria-haspopup', 'dialog');
        if (trigger) { trigger.insertBefore(btn, trigger.firstChild); }
        btn.addEventListener('click', function () { if (!isSms()) { return; } picker.hidden ? openPicker() : closeAll(); });
        new MutationObserver(function () { btn.hidden = !isSms(); if (!isSms()) { closeAll(); } }).observe(form, { attributes: true, attributeFilter: ['class'] });

        installMirror();
        attach(ta); ta.__mgsBound = true;
        menu.addEventListener('mousedown', function (e) { var b = e.target.closest('.mgs-pk-item'); if (b) { e.preventDefault(); chooseMenu(+b.getAttribute('data-i')); } });

        picker.addEventListener('click', function (e) {
            var it = e.target.closest('.mgs-pk-item'), act = e.target.closest('[data-act]');
            if (it) { picked = list[+it.getAttribute('data-i')]; drawPicker(picker.querySelector('[data-role="pk-manage"]').href); }
            else if (act && act.getAttribute('data-act') === 'insert' && picked) { insert(picked.uid, null); }
            else if (act && act.getAttribute('data-act') === 'close') { closeAll(); ta.focus(); }
        });
        picker.querySelector('input').addEventListener('input', S.debounce(function (e) { load(e.target.value); }, 150));
        picker.addEventListener('keydown', function (e) {
            if (e.key === 'Escape') { closeAll(); ta.focus(); }
            else if (e.key === 'Enter' && picked) { e.preventDefault(); insert(picked.uid, null); }
            else if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
                e.preventDefault(); var i = Math.max(0, list.indexOf(picked)) + (e.key === 'ArrowDown' ? 1 : -1);
                picked = list[Math.max(0, Math.min(i, list.length - 1))]; drawPicker(picker.querySelector('[data-role="pk-manage"]').href);
            }
        });

        bar.addEventListener('click', function (e) {
            var a = e.target.closest('[data-act]'); if (!a) { return; }
            var row = a.closest('[data-token]');
            if (a.getAttribute('data-act') === 'apply' && row) { setValue(row.getAttribute('data-token'), row.querySelector('input').value); }
            else if (a.getAttribute('data-act') === 'refresh') { refresh(); }
        });
        bar.addEventListener('keydown', function (e) {
            if (e.key === 'Enter' && e.target.tagName === 'INPUT') { e.preventDefault(); var row = e.target.closest('[data-token]'); if (row) { setValue(row.getAttribute('data-token'), e.target.value); } }
        });
        bar.addEventListener('change', function (e) {
            if (e.target.tagName === 'SELECT') { bookingSeq++; state.booking = e.target.value; if (state.booking) { refresh(); } }
        });
        // A click that re-drew the picker (choosing a snippet) leaves its target detached: that is not an outside click.
        document.addEventListener('click', function (e) { if (!picker.hidden && e.target.isConnected && !picker.contains(e.target) && !e.target.closest('[data-role="snippets-open"]')) { closeAll(); } });
        if (window.jQuery) { window.jQuery(document).ajaxComplete(function () { setTimeout(function () { bind(); paint(); if (!ta.value) { state.values = []; state.snippetUid = ''; } render(); }, 0); }); }
        new MutationObserver(function () { bind(); }).observe(form, { childList: true, subtree: true });
        syncSend();
    }

    window.MGSnippetsComposer = { canSend: canSend, openPicker: function () { openPicker(); }, sync: function () { bind(); paint && paint(); render(); } };
    if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', build); } else { build(); }
})();
