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
