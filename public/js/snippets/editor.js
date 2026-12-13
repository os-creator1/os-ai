/* Settings → New / Edit snippet. Plain browser JS. */
document.addEventListener('DOMContentLoaded', function () {
    'use strict';
    var root = document.querySelector('[data-role="snippet-editor"]');
    if (!root) { return; }

    var S = window.MGSnippets, state = JSON.parse(root.getAttribute('data-state')), groups = JSON.parse(root.getAttribute('data-groups'));
    var field = function (n) { return root.querySelector('[data-field="' + n + '"]'); };
    var panel = function (n) { return root.querySelector('[data-panel="' + n + '"]'); };
    var known = {}; groups.forEach(function (g) { g.fields.forEach(function (f) { known[f.key] = f; }); });
    var tab = 'sms', last = null, contactUid = '', bookingUid = '';

    // ---- load state
    ['name', 'shortcut', 'sms_body', 'email_subject', 'email_body', 'first_name_fallback'].forEach(function (n) { field(n).value = state[n] || ''; });
    field('sms_enabled').checked = !!state.sms_enabled; field('email_enabled').checked = !!state.email_enabled;

    // ---- highlight tokens inside the text areas
    var tokenClass = function (name) { return known[name] ? '' : 'is-missing'; };
    var paint = {};
    ['sms_body', 'email_body'].forEach(function (n) {
        var ta = field(n);
        paint[n] = S.highlight(ta, ta.parentNode.querySelector('.mgs-mirror'), { tokenClass: tokenClass });
    });

    // ---- channels + tabs
    function syncChannels() {
        ['sms', 'email'].forEach(function (c) {
            var on = field(c + '_enabled').checked;
            root.querySelector('[data-pill="' + c + '"]').classList.toggle('is-on', on);
            root.querySelector('[data-ctab="' + c + '"]').hidden = !on;
        });
        if (root.querySelector('[data-ctab="' + tab + '"]').hidden) { setTab(field('sms_enabled').checked ? 'sms' : 'email'); }
    }
    function setTab(t) {
        tab = t;
        root.querySelectorAll('[data-ctab]').forEach(function (b) { b.setAttribute('aria-selected', b.getAttribute('data-ctab') === t ? 'true' : 'false'); });
        panel('sms').hidden = t !== 'sms'; panel('email').hidden = t !== 'email';
        renderPreview();
    }
    root.querySelectorAll('[data-ctab]').forEach(function (b) { b.addEventListener('click', function () { setTab(b.getAttribute('data-ctab')); }); });
    ['sms_enabled', 'email_enabled'].forEach(function (n) { field(n).addEventListener('change', syncChannels); });
    syncChannels();

    // ---- variable popover: search, arrows, Enter inserts at the cursor, Esc closes
    var pop = root.querySelector('[data-role="var-pop"]'), psearch = root.querySelector('[data-role="var-search"]'), plist = root.querySelector('[data-role="var-list"]');
    var items = [], active = 0, target = null;
    function activeTarget() { return tab === 'sms' ? field('sms_body') : (document.activeElement === field('email_subject') ? field('email_subject') : field('email_body')); }
    function renderList() {
        var q = psearch.value.trim().toLowerCase().replace(/[{}]/g, ''), html = '';
        items = [];
        groups.forEach(function (g) {
            var fs = g.fields.filter(function (f) { return !q || f.label.toLowerCase().indexOf(q) !== -1 || f.key.indexOf(q) !== -1 || g.title.toLowerCase().indexOf(q) !== -1; });
            if (!fs.length) { return; }
            html += '<div class="mgs-pop-g">' + S.esc(g.title) + '</div>';
            fs.forEach(function (f) { html += '<button type="button" class="mgs-pop-i" role="option" data-i="' + items.length + '"><span>' + S.esc(f.label) + '</span><code>' + S.esc(f.key) + '</code></button>'; items.push(f); });
        });
        plist.innerHTML = html || '<div class="mgs-pop-g">No match</div>';
        active = Math.min(active, Math.max(items.length - 1, 0)); markActive();
    }
    function markActive() { plist.querySelectorAll('.mgs-pop-i').forEach(function (b, i) { b.classList.toggle('is-active', i === active); }); }
    function openPop(opener) { target = activeTarget(); pop.hidden = false; psearch.value = ''; active = 0; renderList(); psearch.focus(); pop.dataset.opener = opener ? '1' : ''; }
    function closePop() { pop.hidden = true; if (target) { target.focus(); } }
    function choose(i) { var f = items[i]; if (!f) { return; } closePop(); S.insertAtCursor(target, f.token); }
    root.querySelectorAll('[data-role="var-open"]').forEach(function (b) { b.addEventListener('click', function () { if (pop.hidden) { target = activeTarget(); openPop(true); } else { closePop(); } }); });
    psearch.addEventListener('input', function () { active = 0; renderList(); });
    psearch.addEventListener('keydown', function (e) {
        if (e.key === 'ArrowDown') { e.preventDefault(); active = Math.min(active + 1, items.length - 1); markActive(); }
        else if (e.key === 'ArrowUp') { e.preventDefault(); active = Math.max(active - 1, 0); markActive(); }
        else if (e.key === 'Enter') { e.preventDefault(); choose(active); }
        else if (e.key === 'Escape') { e.preventDefault(); closePop(); }
    });
    plist.addEventListener('mousedown', function (e) { var b = e.target.closest('.mgs-pop-i'); if (b) { e.preventDefault(); choose(+b.getAttribute('data-i')); } });
    field('email_subject').addEventListener('focus', function () { target = field('email_subject'); });

    // ---- preview (server-rendered with the same engine that sends)
    var meta = root.querySelector('[data-role="preview-meta"]'), bubble = root.querySelector('[data-role="preview-bubble"]'), legend = root.querySelector('[data-role="preview-legend"]');
    var csrf = root.getAttribute('data-csrf');
    function post(url, body) {
        return fetch(url, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf, 'X-Requested-With': 'XMLHttpRequest' }, body: JSON.stringify(body) })
            .then(function (r) { return r.json().then(function (j) { return { ok: r.ok, json: j }; }); });
    }
    var fetchPreview = S.debounce(function () {
        post(root.getAttribute('data-preview-url'), {
            sms_body: field('sms_body').value, email_subject: field('email_subject').value, email_body: field('email_body').value,
            first_name_fallback: field('first_name_fallback').value, contact_uid: contactUid, booking_uid: bookingUid
        }).then(function (res) { if (res.ok) { last = res.json; renderPreview(); } });
    }, 250);
    function unresolvedText(p) { return p.unresolved.map(function (u) { return u.label; }).join(', '); }
    function renderPreview() {
        var p = last && (tab === 'sms' ? last.sms : last.email);
        var count = root.querySelector('[data-role="sms-count"]');
        var raw = field('sms_body').value;
        var shown = p && p.text ? p.text : raw, info = S.smsParts(shown);
        count.textContent = '~' + info.length + ' / ' + info.limit + ' · ' + info.parts + ' text' + (info.parts === 1 ? '' : 's');
        if (!p) { bubble.textContent = ''; return; }
        meta.textContent = tab === 'sms' ? 'Text' : 'Email';
        var html = '';
        if (tab === 'email' && last.subject) { html += '<strong>' + S.segmentsHtml(last.subject.segments) + '</strong>'; }
        html += S.segmentsHtml(p.segments);
        bubble.className = tab === 'sms' ? 'mgs-bubble' : 'mgs-emailpv';
        bubble.innerHTML = html;
        var names = unresolvedText(p);
        legend.textContent = !contactUid ? 'Pick a contact to see real values.' : (p.complete ? 'Filled in from this contact and their booking.' : 'Still missing for this contact: ' + names + '.');
        var sel = root.querySelector('[data-role="preview-booking"]'), list = root.querySelector('[data-role="preview-booking-select"]');
        var bookings = (last.sms && last.sms.bookings) || [];
        sel.hidden = bookings.length < 2;
        if (!sel.hidden) {
            list.innerHTML = '<option value="">Choose a booking…</option>' + bookings.map(function (b) { return '<option value="' + S.esc(b.uid) + '"' + (b.uid === bookingUid ? ' selected' : '') + '>' + S.esc(b.label) + '</option>'; }).join('');
        }
    }
    root.querySelector('[data-role="preview-booking-select"]').addEventListener('change', function (e) { bookingUid = e.target.value; fetchPreview(); });
    ['sms_body', 'email_subject', 'email_body', 'first_name_fallback'].forEach(function (n) { field(n).addEventListener('input', fetchPreview); });

    // ---- contact picker: only contacts the actor may reach in this business
    var csel = root.querySelector('[data-role="preview-contact"]'), csearch = root.querySelector('[data-role="preview-search"]');
    var loadContacts = S.debounce(function () {
        fetch(root.getAttribute('data-contacts-url') + '?q=' + encodeURIComponent(csearch.value), { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
            .then(function (r) { return r.json(); }).then(function (j) {
                var cur = contactUid;
                csel.innerHTML = '<option value="">No contact (values stay empty)</option>' + (j.contacts || []).map(function (c) { return '<option value="' + S.esc(c.uid) + '"' + (c.uid === cur ? ' selected' : '') + '>' + S.esc(c.name) + '</option>'; }).join('');
            });
    }, 250);
    csearch.addEventListener('input', loadContacts);
    csel.addEventListener('change', function () { contactUid = csel.value; bookingUid = ''; fetchPreview(); });
    loadContacts();

    // ---- save
    var saving = false;
    root.querySelector('[data-role="snippet-save"]').addEventListener('click', function () {
        if (saving) { return; }
        saving = true;
        root.querySelectorAll('[data-error]').forEach(function (e) { e.textContent = ''; });
        post(root.getAttribute('data-save-url'), {
            name: field('name').value, shortcut: field('shortcut').value, sms_enabled: field('sms_enabled').checked, email_enabled: field('email_enabled').checked,
            sms_body: field('sms_body').value, email_subject: field('email_subject').value, email_body: field('email_body').value, first_name_fallback: field('first_name_fallback').value
        }).then(function (res) {
            saving = false;
            if (res.ok && res.json.redirect) { window.location.href = res.json.redirect; return; }
            var errs = res.json.errors || {};
            Object.keys(errs).forEach(function (k) { var el = root.querySelector('[data-error="' + k + '"]'); if (el) { el.textContent = errs[k][0]; } });
            if (errs.email_subject || errs.email_body) { setTab('email'); } else if (errs.sms_body) { setTab('sms'); }
            if (!Object.keys(errs).length) { S.toast(res.json.message || 'Could not save.'); }
        }).catch(function () { saving = false; S.toast('Could not save. Try again.'); });
    });

    fetchPreview();
});
