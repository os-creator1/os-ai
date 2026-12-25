/*
 * Recommendation buttons on the Today screen. The AI engine does the work:
 * POST /actions returns a preview, and nothing happens until the person
 * presses its confirm button. All text is set with textContent.
 */
(function () {
    'use strict';

    var base = window.biActionsUrl;
    var token = document.querySelector('meta[name="csrf-token"]');

    function send(url, body) {
        return fetch(url, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': token ? token.content : '' },
            body: JSON.stringify(body || {})
        }).then(function (response) {
            return response.json().catch(function () { return {}; }).then(function (data) {
                return { ok: response.ok, status: response.status, data: data };
            });
        }, function () {
            // No connection: resolve like any other failure so no button is left waiting.
            return { ok: false, status: 0, data: { message: 'Could not reach the server. Check Payments, Messages or Marketing before trying again.' } };
        });
    }

    function node(tag, text, className) {
        var el = document.createElement(tag);
        if (text) { el.textContent = text; }
        if (className) { el.className = className; }
        return el;
    }

    function problem(result) {
        if (result.status === 404) { return 'This action is not available to you.'; }
        return (result.data.error && result.data.error.message) || result.data.message || 'That did not work. Nothing was changed.';
    }

    function sameOrigin(url) {
        try { return new URL(url, window.location.origin).origin === window.location.origin; } catch (e) { return false; }
    }

    function show(box, proposal) {
        var preview = proposal.preview || {};
        box.textContent = '';
        box.appendChild(node('strong', preview.title || 'Preview'));
        (preview.lines || []).forEach(function (line) { box.appendChild(node('div', line.label + ': ' + line.value)); });
        (preview.effects || []).forEach(function (effect) { box.appendChild(node('div', effect, 'bi-muted')); });
        if (preview.cost) { box.appendChild(node('div', 'Cost: ' + preview.cost)); }

        var actions = node('div', '', 'bi-actions');
        var confirm = node('button', preview.confirmLabel || 'Confirm', 'btn btn-sm btn-primary');
        var cancel = node('button', 'Cancel', 'btn btn-sm btn-outline-secondary');
        confirm.type = 'button';
        cancel.type = 'button';
        actions.appendChild(confirm);
        actions.appendChild(cancel);
        box.appendChild(actions);

        var url = base + '/' + encodeURIComponent(proposal.uid);

        confirm.addEventListener('click', function () {
            confirm.disabled = cancel.disabled = true;
            send(url + '/confirm', { confirmation_token: proposal.confirmation_token }).then(function (result) {
                box.textContent = '';
                if (!result.ok || result.data.state === 'failed' || result.data.state === 'stale') {
                    box.appendChild(node('div', result.data.message || problem(result)));
                    return;
                }
                box.appendChild(node('div', result.data.message || 'Done.'));
                if (result.data.url && sameOrigin(result.data.url)) {
                    var link = node('a', 'Open');
                    link.href = result.data.url;
                    box.appendChild(link);
                }
            });
        });

        cancel.addEventListener('click', function () {
            confirm.disabled = cancel.disabled = true;
            send(url + '/cancel').then(function () { box.hidden = true; box.textContent = ''; });
        });
    }

    function prepare(box, tool, args) {
        box.hidden = false;
        box.textContent = 'Preparing a preview…';

        return send(base, { tool: tool, args: args, client_request_id: window.crypto.randomUUID() }).then(function (result) {
            if (result.ok && result.data.proposal) {
                show(box, result.data.proposal);
            } else {
                box.textContent = problem(result);
            }
        });
    }

    // The wording a person may change before anything is prepared.
    var EDITABLE = ['subject', 'message', 'body', 'seo_title', 'meta_description'];
    var LABELS = { subject: 'Subject', message: 'Message', body: 'Message', seo_title: 'SEO title', meta_description: 'Search description' };

    function actionForm(action) {
        var wrap = node('div', '', 'bi-plan-action');
        var fields = {};
        EDITABLE.forEach(function (name) {
            if (typeof action.args[name] !== 'string') { return; }
            var label = node('label', LABELS[name], 'bi-muted');
            var input = document.createElement(name === 'message' || name === 'body' || name === 'meta_description' ? 'textarea' : 'input');
            input.className = 'form-control form-control-sm';
            input.value = action.args[name];
            label.appendChild(input);
            wrap.appendChild(label);
            fields[name] = input;
        });
        wrap.args = function () {
            var args = {};
            Object.keys(action.args).forEach(function (key) { args[key] = fields[key] ? fields[key].value : action.args[key]; });
            return args;
        };
        return wrap;
    }

    function planItem(item, selectable) {
        var el = node('div', '', 'bi-plan-item');
        el.setAttribute('data-role', 'plan-item');
        var head = node('label', '', 'bi-plan-head');
        var tick = null;
        var usable = item.eligible && item.actions.some(function (a) { return a.available; });

        if (selectable) {
            tick = document.createElement('input');
            tick.type = 'checkbox';
            tick.className = 'form-check-input';
            tick.disabled = !usable || !base;
            tick.setAttribute('aria-label', 'Select ' + item.title);
            head.appendChild(tick);
        }
        head.appendChild(node('strong', item.title));
        el.appendChild(head);
        item.detail.forEach(function (line) { el.appendChild(node('div', line.label + ': ' + line.value, 'bi-muted')); });

        if (item.history.length) {
            var history = document.createElement('details');
            history.appendChild(node('summary', 'Conversation'));
            item.history.forEach(function (m) { history.appendChild(node('div', m.from + ' (' + m.at + '): ' + m.text)); });
            el.appendChild(history);
        }
        if (item.reason) { el.appendChild(node('div', item.reason, 'bi-muted')); }

        var chosen = null;
        var forms = item.actions.map(function (action) {
            var form = actionForm(action);
            var preview = node('div', '', 'bi-proposal');
            preview.hidden = true;
            var button = node('button', action.label, 'btn btn-sm btn-outline-primary');
            button.type = 'button';
            button.disabled = !action.available || !base;
            form.appendChild(button);
            form.appendChild(node('div', action.available ? action.effect : action.disabled_reason, 'bi-muted'));
            form.appendChild(preview);
            el.appendChild(form);

            var run = function () {
                button.disabled = true;
                return prepare(preview, action.tool, form.args()).then(function () { button.disabled = false; });
            };
            button.addEventListener('click', run);
            if (!chosen && action.available) { chosen = run; }
            return form;
        });

        el.selected = function () { return tick && tick.checked ? chosen : null; };
        return el;
    }

    function showPlan(box, plan) {
        box.textContent = '';
        var items = plan.items.map(function (item) { return planItem(item, plan.selectable); });

        if (plan.selectable && base) {
            var all = node('button', 'Prepare selected', 'btn btn-sm btn-primary');
            all.type = 'button';
            all.addEventListener('click', function () {
                var queue = items.map(function (item) { return item.selected(); }).filter(Boolean);
                if (!queue.length) { return; }
                all.disabled = true;
                // One at a time: each gets its own preview and its own confirmation.
                queue.reduce(function (before, run) { return before.then(run); }, Promise.resolve()).then(function () { all.disabled = false; });
            });
            box.appendChild(all);
        }

        items.forEach(function (item) { box.appendChild(item); });
        if (!items.length) { box.appendChild(node('div', 'Nothing here can be prepared for you right now.', 'bi-muted')); }
        plan.notes.forEach(function (note) { box.appendChild(node('div', note, 'bi-muted')); });
        if (!base) { box.appendChild(node('div', 'The AI action engine is not switched on, so nothing can be prepared here.', 'bi-muted')); }
    }

    document.querySelectorAll('[data-bi-plan]').forEach(function (button) {
        button.addEventListener('click', function () {
            var box = button.closest('[data-role="insight"]').querySelector('[data-bi-plan-box]');
            box.hidden = false;
            box.textContent = 'Loading…';

            fetch(button.getAttribute('data-bi-plan'), { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
                .then(function (response) { return response.ok ? response.json() : null; })
                .catch(function () { return null; })
                .then(function (plan) {
                    if (plan) { showPlan(box, plan); } else { box.textContent = 'This recommendation is no longer open.'; }
                });
        });
    });

    document.querySelectorAll('[data-bi-prepare]').forEach(function (button) {
        button.addEventListener('click', function () {
            var wanted = JSON.parse(button.getAttribute('data-bi-prepare'));
            var box = button.closest('[data-role="insight"]').querySelector('[data-bi-proposal]');
            button.disabled = true;
            box.hidden = false;
            box.textContent = 'Preparing a preview…';

            send(base, { tool: wanted.tool, args: wanted.args, client_request_id: window.crypto.randomUUID() }).then(function (result) {
                button.disabled = false;
                if (result.ok && result.data.proposal) {
                    show(box, result.data.proposal);
                } else {
                    box.textContent = problem(result);
                }
            });
        });
    });
}());
