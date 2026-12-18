/* Manage pipelines — loads the dialog's content, switches between the list and one pipeline's panel, and submits the forms. */
(function () {
    var openButton = document.querySelector('[data-role="crm-manage-pipelines"]');
    var dialog = document.getElementById('crm-manage-pipelines-dialog');
    if (!openButton || !dialog) { return; }

    var body = dialog.querySelector('[data-role="pm-body"]');
    var title = dialog.querySelector('.modal-title');
    var url = openButton.getAttribute('data-url');
    var changed = false;
    var notice = '';

    function csrf() { var m = document.querySelector('meta[name="csrf-token"]'); return m ? m.getAttribute('content') : ''; }
    function $(sel, ctx) { return (ctx || body).querySelector(sel); }
    function $$(sel, ctx) { return Array.prototype.slice.call((ctx || body).querySelectorAll(sel)); }
    function show(el) { if (el) { el.hidden = false; } }
    function modal() { return window.bootstrap.Modal.getOrCreateInstance(dialog); }

    function placeholder(text, cls) {
        body.innerHTML = '';
        var p = document.createElement('p');
        p.className = cls;
        p.textContent = text;
        if (cls === 'pm-failed') {
            var retry = document.createElement('button');
            retry.type = 'button'; retry.className = 'btn btn-outline-secondary btn-sm ms-1'; retry.textContent = 'Try again';
            retry.addEventListener('click', load);
            p.appendChild(document.createTextNode(' '));
            p.appendChild(retry);
        }
        body.appendChild(p);
    }

    function load() {
        placeholder('Loading pipelines…', 'pm-loading');
        fetch(url, { credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest', Accept: 'text/html' } })
            .then(function (response) { if (!response.ok) { throw new Error('failed'); } return response.text(); })
            .then(function (html) {
                body.innerHTML = html;
                if (notice) {
                    var ok = document.createElement('div');
                    ok.className = 'pm-success'; ok.setAttribute('role', 'status'); ok.textContent = notice;
                    body.insertBefore(ok, body.firstChild);
                    notice = '';
                }
                list();
            })
            .catch(function () { placeholder('The pipelines could not be loaded.', 'pm-failed'); });
    }

    function list() {
        title.textContent = 'Manage pipelines';
        $$('[data-role="pm-panel"]').forEach(function (p) { p.hidden = true; });
        show($('[data-role="pm-list"]'));
        $('[data-role="pm-list"]').hidden = false;
    }

    function panel(name, uid) {
        $('[data-role="pm-list"]').hidden = true;
        $$('[data-role="pm-panel"]').forEach(function (p) {
            p.hidden = !(p.getAttribute('data-panel') === name && p.getAttribute('data-pipeline') === uid);
        });
        var current = $('[data-role="pm-panel"]:not([hidden])');
        var heading = current && $('.pm-panel-title', current);
        if (heading) { title.textContent = heading.textContent; heading.hidden = true; }
        var input = current && $('input:not([type=hidden]):not([type=radio])', current);
        if (input) { input.focus(); }
    }

    function post(action, data) {
        return fetch(action, {
            method: 'POST', credentials: 'same-origin',
            headers: { 'X-CSRF-TOKEN': csrf(), 'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json' },
            body: data
        }).then(function (response) {
            return response.json().catch(function () { return {}; }).then(function (json) {
                if (!response.ok && !json.message) {
                    json.message = response.status === 422 && json.errors ? Object.keys(json.errors).map(function (k) { return json.errors[k][0]; }).join(' ') : 'That could not be saved. Try again.';
                }
                json.ok = response.ok && json.ok !== false;
                return json;
            });
        }, function () { return { ok: false, message: 'Check your connection and try again.' }; });
    }

    function done(json) { changed = true; notice = json.message || ''; load(); }

    function showError(container, json) {
        var box = $('[data-role="pm-error"]', container);
        if (!box) { return; }
        box.textContent = json.message || 'That could not be saved.';
        if (json.blocking && json.blocking.length) {
            var ul = document.createElement('ul');
            json.blocking.forEach(function (use) {
                var li = document.createElement('li');
                if (use.url) { var a = document.createElement('a'); a.href = use.url; a.textContent = use.name; li.appendChild(document.createTextNode(use.kind + ': ')); li.appendChild(a); }
                else { li.textContent = use.kind + ': ' + use.name; }
                ul.appendChild(li);
            });
            box.appendChild(ul);
        }
        box.hidden = false;
    }

    /* ---- delete panel: destination, mapping and mode ---- */
    function syncDelete(form) {
        var mode = (form.querySelector('input[name="mode"]:checked') || {}).value;
        var dest = form.querySelector('[data-role="pm-destination"]');
        var moveBody = form.querySelector('[data-role="pm-move-body"]');
        var deleteBody = form.querySelector('[data-role="pm-delete-body"]');
        var confirm = form.querySelector('[data-role="pm-confirm"]');
        var typed = form.querySelector('[data-role="pm-confirm-name"]');

        if (moveBody) { moveBody.hidden = mode !== 'move'; }
        if (deleteBody) { deleteBody.hidden = mode !== 'delete'; }

        if (dest) {
            Array.prototype.forEach.call(form.querySelectorAll('[data-role="pm-map"]'), function (map) {
                var on = map.getAttribute('data-dest') === dest.value && mode === 'move';
                map.hidden = !on;
                Array.prototype.forEach.call(map.querySelectorAll('select'), function (s) { s.disabled = !on; });
            });
            // Keep the "new default" and "point these at" choices on the destination unless the owner changed them.
            ['pm-new-default', 'pm-repoint-select'].forEach(function (role) {
                var sel = form.querySelector('[data-role="' + role + '"]');
                if (sel && !sel.getAttribute('data-touched')) { sel.value = dest.value; }
            });
        }

        if (confirm) {
            var label = { move: 'Move and delete pipeline', archive: 'Archive pipeline', delete: 'Delete pipeline and opportunities' }[mode];
            if (label) { confirm.textContent = label; }
            confirm.className = 'btn ' + (mode === 'archive' ? 'btn-primary' : 'btn-danger');
            var blocked = form.querySelector('[data-role="pm-blockers"]');
            var needsName = mode === 'delete' && typed && typed.value.trim().toLowerCase() !== form.getAttribute('data-name').trim().toLowerCase();
            var lastActive = !!form.querySelector('[data-role="pm-last-active"]');
            confirm.disabled = !!blocked || needsName || lastActive;
        }
    }

    dialog.addEventListener('change', function (event) {
        var form = event.target.closest('[data-delete-form]');
        if (event.target.matches('[data-role="pm-new-default"],[data-role="pm-repoint-select"]')) { event.target.setAttribute('data-touched', '1'); }
        if (form) { syncDelete(form); }
    });
    dialog.addEventListener('input', function (event) {
        var form = event.target.closest('[data-delete-form]');
        if (form && event.target.matches('[data-role="pm-confirm-name"]')) { syncDelete(form); }
    });

    dialog.addEventListener('click', function (event) {
        var t = event.target;
        var row = t.closest('[data-role="pm-pipeline"]');
        var openPanel = t.closest('[data-role="pm-open"]');
        var move = t.closest('[data-role="pm-move"]');
        var direct = t.closest('[data-role="pm-set-default"],[data-role="pm-restore"]');

        if (openPanel && row) {
            panel(openPanel.getAttribute('data-panel'), row.getAttribute('data-uid'));
            var f = $('[data-role="pm-panel"]:not([hidden]) [data-delete-form]');
            if (f) { syncDelete(f); }
        } else if (t.closest('[data-role="pm-back"]')) {
            list();
        } else if (move) {
            var data = new FormData(); data.append('direction', move.getAttribute('data-direction'));
            move.disabled = true;
            post(move.getAttribute('data-url'), data).then(function (json) { json.ok ? done(json) : (move.disabled = false, notice = json.message, load()); });
        } else if (direct) {
            direct.disabled = true;
            post(direct.getAttribute('data-url'), new FormData()).then(function (json) { json.ok ? done(json) : (notice = json.message, load()); });
        }
    });

    dialog.addEventListener('submit', function (event) {
        var form = event.target.closest('[data-role="pm-form"]');
        if (!form) { return; }
        event.preventDefault();

        var data = new FormData(form);
        var action = form.getAttribute('action');
        var confirm = form.querySelector('[data-role="pm-confirm"]');
        var mode = data.get('mode');

        if (mode === 'archive' && confirm) { action = confirm.getAttribute('data-archive-url'); }
        if (mode === 'archive') { data.delete('mode'); }

        var submit = form.querySelector('button[type="submit"]');
        var label = submit ? submit.textContent : '';
        if (submit) { submit.disabled = true; submit.textContent = 'Working…'; }
        var err = form.querySelector('[data-role="pm-error"]'); if (err) { err.hidden = true; }

        post(action, data).then(function (json) {
            if (json.ok) { done(json); return; }
            if (submit) { submit.disabled = false; submit.textContent = label; }
            showError(form, json);
        });
    });

    function open() {
        changed = false;
        modal().show();
        load();
    }

    openButton.addEventListener('click', open);
    // The board and its selector are rendered by the server: refresh them once the dialog closes after a change.
    dialog.addEventListener('hidden.bs.modal', function () {
        if (changed) { window.location.href = openButton.getAttribute('data-board-url'); }
    });
})();
