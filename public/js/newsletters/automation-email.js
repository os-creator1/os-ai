/*
 * Automations → Send email: Plain text / Simple email / Designed email.
 *
 * The workflow builder (a committed bundle) clones the node form into its drawer and saves
 * every [data-field]'s value into the step config. This script watches for that form and
 * wires the hidden `email_json` field: empty = classic plain-text step (unchanged); set =
 * the step's OWN copy of a Simple/Designed email. It never writes anything but that field.
 */
(function () {
    'use strict';
    var tokenMeta = document.querySelector('meta[name="csrf-token"]');
    var csrf = tokenMeta ? tokenMeta.getAttribute('content') : '';
    var base = location.pathname.replace(/\/automations\/.*$/, '/newsletters');
    var assetsCache = null;

    function json(method, url, body) {
        return fetch(url, { method: method, credentials: 'same-origin', headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf }, body: body ? JSON.stringify(body) : undefined })
            .then(function (r) { return r.json(); });
    }

    function init(root) {
        if (root.__eeInit) return; root.__eeInit = true;
        var form = root.closest('form') || root.parentNode;
        var hidden = root.querySelector('[data-field="email_json"]');
        var rich = root.querySelector('[data-role="ee-rich"]');
        var plain = form.querySelector('[data-role="ee-plain"]');
        var mount = root.querySelector('[data-role="ee-mount"]');
        var unsub = root.querySelector('[data-role="ee-unsub"]');
        var designSel = root.querySelector('[data-role="ee-design"]');
        var subject = form.querySelector('[data-field="subject"]');
        var editor = null;

        function write() {
            if (!editor) { hidden.value = ''; } else { var c = JSON.parse(JSON.stringify(editor.getContent())); c.unsubscribe = unsub.checked; hidden.value = JSON.stringify(c); }
            hidden.dispatchEvent(new Event('input', { bubbles: true }));
        }

        function paint(style) {
            [].forEach.call(root.querySelectorAll('[data-ee-style]'), function (b) { b.classList.toggle('active', b.getAttribute('data-ee-style') === style); });
            rich.hidden = style === 'plain'; plain.hidden = style !== 'plain';
        }

        function start(content) {
            return (assetsCache ? Promise.resolve(assetsCache) : json('GET', base + '/assets').then(function (j) { return (assetsCache = j.assets || []); })).then(function (assets) {
                mount.innerHTML = '';
                editor = MGEmailEditor.mount(mount, {
                    content: content, assets: assets, csrf: csrf, renderUrl: base + '/render', convertUrl: base + '/convert', hideModeBar: true,
                    getMeta: function () { return { subject: subject.value, unsubscribe: unsub.checked }; },
                    onChange: write, onModeChange: write
                });
                write();
            });
        }

        [].forEach.call(root.querySelectorAll('[data-ee-style]'), function (btn) {
            btn.addEventListener('click', function () {
                var style = btn.getAttribute('data-ee-style');
                if (style === 'plain') {
                    if (editor && !confirm('Switch to plain text? This step will send the plain text below instead of the designed email.')) return;
                    editor = null; mount.innerHTML = ''; hidden.value = ''; hidden.dispatchEvent(new Event('input', { bubbles: true })); paint('plain'); return;
                }
                paint(style);
                if (editor) { editor.requestMode(style); return; }
                // From plain text: carry the existing words over so nothing is lost.
                var body = (form.querySelector('[data-field="body"]') || {}).value || '';
                var seed = style === 'designed'
                    ? { mode: 'designed', theme: {}, blocks: body.trim() ? [{ id: 't1', type: 'text', props: { text: body, align: 'left' } }] : [] }
                    : { mode: 'simple', body: body };
                start(seed);
            });
        });

        unsub.addEventListener('change', write);

        json('GET', base + '/designs').then(function (j) {
            (j.designs || []).forEach(function (d) { var o = document.createElement('option'); o.value = d.uid; o.textContent = d.name + ' (' + d.mode + ')'; designSel.appendChild(o); });
        });
        designSel.addEventListener('change', function () {
            if (!designSel.value) return;
            json('GET', base + '/designs/' + designSel.value).then(function (d) {
                // COPY the design's content into this step; no reference to it is kept.
                if (d.subject && !subject.value) { subject.value = d.subject; subject.dispatchEvent(new Event('input', { bubbles: true })); }
                paint(d.content.mode); return start(d.content);
            });
        });

        // Reopen: the builder has already filled the hidden field from the saved step.
        var saved = null;
        try { saved = hidden.value ? JSON.parse(hidden.value) : null; } catch (e) { saved = null; }
        if (saved && saved.mode) { unsub.checked = saved.unsubscribe !== false; paint(saved.mode); start(saved); } else { paint('plain'); }
    }

    function scan() { [].forEach.call(document.querySelectorAll('[data-role="ee-automation"]'), init); }
    new MutationObserver(scan).observe(document.body, { childList: true, subtree: true });
    scan();
})();
