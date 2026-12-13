/* Automations → Send SMS / Send email: "Write new" or "Use a snippet".
   The builder is a compiled bundle that clones a node form into its drawer and saves every [data-field]
   value. This script only sets the five hidden fields declared in partials/snippet-mode.blade.php; it
   never touches any other field. A step left on "Write new" with no {{variable}} saves `source` empty,
   i.e. it stays exactly the classic step. */
(function () {
    'use strict';
    var S = window.MGSnippets;
    if (!S) { return; }

    var catalog = [], loaded = null, ready_ = false;
    // Fetched once, the first time a Send step is opened (not at builder load).
    function loadCatalog() {
        if (loaded) { return loaded; }
        var url = '';
        try { url = JSON.parse(document.getElementById('wf-builder-data').textContent).basePath + '/snippets'; } catch (e) { url = ''; }
        loaded = !url ? Promise.resolve() : fetch(url, { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
            .then(function (r) { return r.json(); })
            .then(function (j) { catalog = (j && j.snippets) || []; ready_ = true; })
            .catch(function () { loaded = null; });
        return loaded;
    }
    function byUid(uid) { for (var i = 0; i < catalog.length; i++) { if (catalog[i].uid === uid) { return catalog[i]; } } return null; }

    function preview(text) {
        return S.esc(text).replace(/\{\{\s*([a-z][a-z0-9_.]*)\s*\}\}/gi, function (m) { return '<span class="is-token">' + m + '</span>'; });
    }

    function init(root) {
        root.setAttribute('data-mgs-init', '1');
        var channel = root.getAttribute('data-mgs-kind');
        var form = root.parentNode;
        var f = {};
        ['source', 'snippet_uid', 'snippet_sync', 'snippet_snapshot', 'first_name_fallback'].forEach(function (k) { f[k] = root.querySelector('[data-field="' + k + '"]'); });
        var panel = root.querySelector('[data-mgs-snippet]'), select = root.querySelector('[data-mgs-select]'),
            alertEl = root.querySelector('[data-mgs-alert]'), prev = root.querySelector('[data-mgs-preview]'),
            sync = root.querySelector('[data-mgs-sync]'), syncHelp = root.querySelector('[data-mgs-sync-help]'),
            fb = root.querySelector('[data-mgs-fallback]'), fbHelp = root.querySelector('[data-mgs-fallback-help]'),
            empty = root.querySelector('[data-mgs-empty]'), modeBtns = root.querySelectorAll('[data-mgs-mode]');
        var writeEls = form.querySelectorAll('[data-mgs-write], [data-mgs-write-plain]');
        var bodyEl = form.querySelector('[data-field="body"]'), subjectEl = form.querySelector('[data-field="subject"]');
        var mode = f.source.value === 'snippet' ? 'snippet' : 'write';

        function put(el, v) { if (el.value !== v) { el.value = v; el.dispatchEvent(new Event('input', { bubbles: true })); } }
        function ready(entry) { return !!(entry && entry[channel]); }

        function fillSelect() {
            var current = f.snippet_uid.value;
            select.innerHTML = '';
            var ph = document.createElement('option'); ph.value = ''; ph.textContent = 'Choose a snippet…'; select.appendChild(ph);
            var shown = 0;
            catalog.forEach(function (c) {
                if (!ready(c)) { return; }
                var o = document.createElement('option'); o.value = c.uid; o.textContent = c.name + '  /' + c.shortcut; select.appendChild(o); shown++;
            });
            if (current && !byUid(current) || (current && byUid(current) && !ready(byUid(current)))) {
                var gone = document.createElement('option'); gone.value = current; gone.textContent = byUid(current) ? '(no ' + channel + ' content)' : '(deleted snippet)'; select.appendChild(gone);
            }
            select.value = current;
            empty.hidden = shown > 0;
        }

        function writtenHasToken() {
            return /\{\{[^{}]*\}\}/.test((bodyEl ? bodyEl.value : '') + ' ' + (subjectEl ? subjectEl.value : ''));
        }

        function snapshotOf(entry) { return { name: entry.name, shortcut: entry.shortcut, version: entry.version, first_name_fallback: entry.first_name_fallback, sms: entry.sms, email: entry.email }; }

        function paint() {
            modeBtns.forEach(function (b) { var on = b.getAttribute('data-mgs-mode') === mode; b.classList.toggle('is-active', on); b.setAttribute('aria-selected', on ? 'true' : 'false'); });
            panel.hidden = mode !== 'snippet';
            writeEls.forEach(function (el) { el.style.display = mode === 'snippet' ? 'none' : ''; });
            var uid = f.snippet_uid.value, entry = byUid(uid), synced = f.snippet_sync.value !== '0';
            var saved = null; try { saved = f.snippet_snapshot.value ? JSON.parse(f.snippet_snapshot.value) : null; } catch (e) { saved = null; }

            if (mode === 'write') {
                put(f.source, writtenHasToken() ? 'write' : '');
                fb.disabled = false; fbHelp.hidden = true;
                fb.value = f.first_name_fallback.value;
                return;
            }

            put(f.source, 'snippet');
            sync.checked = synced;
            syncHelp.textContent = synced ? 'Uses the latest version of the snippet every time this step runs.' : 'Keeps a copy of the snippet as it is now. Later edits to the snippet will not change this step.';

            var text = null, fallback = null, note = '';
            if (!ready_) { note = ''; text = null; }
            else if (synced) {
                if (!uid) { note = ''; }
                else if (!entry) { note = 'This snippet was deleted. Choose another snippet before publishing — this step will not send until you do.'; }
                else if (!ready(entry)) { note = 'This snippet has no ' + (channel === 'sms' ? 'text' : 'email') + ' content any more. Choose another snippet before publishing.'; }
                else { text = entry[channel]; fallback = entry.first_name_fallback; }
            } else {
                if (saved && saved[channel]) { text = saved[channel]; fallback = saved.first_name_fallback; if (uid && !entry) { note = 'The original snippet was deleted. This step keeps using its saved copy.'; } }
                else { note = 'This step has no saved copy for this channel. Choose the snippet again or turn on Stay synced.'; }
            }

            alertEl.hidden = !note; alertEl.textContent = note;
            if (text) {
                prev.innerHTML = (channel === 'email' ? '<div class="mgs-step__subject">' + preview(text.subject || '') + '</div>' : '') + '<div>' + preview(channel === 'email' ? text.body : text.body) + '</div>';
            } else { prev.innerHTML = ''; }
            fb.disabled = true; fb.value = fallback || ''; fbHelp.hidden = false;
        }

        function select_(uid) {
            put(f.snippet_uid, uid);
            var entry = byUid(uid);
            if (f.snippet_sync.value === '0') { put(f.snippet_snapshot, entry && ready(entry) ? JSON.stringify(snapshotOf(entry)) : ''); }
            paint();
        }

        modeBtns.forEach(function (b) { b.addEventListener('click', function () { mode = b.getAttribute('data-mgs-mode'); paint(); }); });
        select.addEventListener('change', function () { select_(select.value); });
        sync.addEventListener('change', function () {
            put(f.snippet_sync, sync.checked ? '1' : '0');
            var entry = byUid(f.snippet_uid.value);
            put(f.snippet_snapshot, !sync.checked && entry && ready(entry) ? JSON.stringify(snapshotOf(entry)) : (sync.checked ? '' : f.snippet_snapshot.value));
            paint();
        });
        fb.addEventListener('input', function () { if (mode === 'write') { put(f.first_name_fallback, fb.value.trim()); } });
        [bodyEl, subjectEl].forEach(function (el) { if (el) { el.addEventListener('input', function () { if (mode === 'write') { put(f.source, writtenHasToken() ? 'write' : ''); } }); } });

        if (f.snippet_sync.value === '') { f.snippet_sync.value = '1'; }
        paint();
        loadCatalog().then(function () { fillSelect(); paint(); });
    }

    function scan() { [].forEach.call(document.querySelectorAll('[data-mgs-step]:not([data-mgs-init])'), init); }
    new MutationObserver(scan).observe(document.body, { childList: true, subtree: true });
    document.addEventListener('DOMContentLoaded', scan);
})();
