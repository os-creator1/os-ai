/*
 * AI Home for an Agency. The client table is filtered here; every cross-client question and action goes to
 * the Grove agency API, which decides eligibility and cost, asks for confirmation and runs it. When only some
 * clients are selected, each gets its own engine preview and confirmation — nothing is executed by this file.
 */
(function () {
    'use strict';

    var AIW = window.AIW;
    var root = document.querySelector('[data-role="ai-agency-home"]');
    if (!AIW || !AIW.el || !root) { return; }
    var el = AIW.el;
    var base = root.getAttribute('data-grove');
    var table = root.querySelector('[data-role="ai-agency-clients"]');
    var rows = table ? Array.prototype.slice.call(table.querySelectorAll('tbody tr')) : [];
    var UNREACHED = "We couldn't reach MotionGrove. Nothing was confirmed.";

    function filter(key) {
        var shown = 0;
        root.querySelectorAll('[data-client-filter]').forEach(function (b) { b.setAttribute('aria-pressed', b.getAttribute('data-client-filter') === key ? 'true' : 'false'); });
        rows.forEach(function (row) {
            row.hidden = key !== 'all' && row.getAttribute('data-' + key) !== '1';
            if (!row.hidden) { shown++; }
        });
        var none = root.querySelector('[data-role="ai-agency-none"]');
        if (none) { none.hidden = shown > 0; }
    }
    root.addEventListener('click', function (e) {
        var chip = e.target.closest('[data-client-filter]');
        if (chip) { filter(chip.getAttribute('data-client-filter')); }
    });

    // ── selection ──
    var picks = rows.map(function (r) { return r.querySelector('[data-role="ai-agency-pick"]'); }).filter(function (p) { return p && !p.disabled; });
    var all = root.querySelector('[data-role="ai-agency-all"]');
    var tally = root.querySelector('[data-role="ai-agency-selected"]');
    function selected() { return picks.filter(function (p) { return p.checked; }).map(function (p) { return p.value; }); }
    function count() {
        var n = selected().length;
        if (tally) { tally.textContent = n ? n + ' of ' + picks.length + ' selected' : ''; }
        if (all) { all.checked = n > 0 && n === picks.length; all.indeterminate = n > 0 && n < picks.length; }
    }
    if (all) {
        all.addEventListener('change', function () { picks.forEach(function (p) { p.checked = all.checked; }); count(); });
        picks.forEach(function (p) { p.addEventListener('change', count); });
    }
    function nameOf(uid) {
        var row = rows.filter(function (r) { return r.getAttribute('data-client') === uid; })[0];
        return row ? row.getAttribute('data-name') : 'Client';
    }

    var mount = root.querySelector('[data-role="ai-agency-console"]');
    if (!base || !mount) { return; }

    // ── the console ──
    var output = el('div', { class: 'aiw-thread', role: 'log', 'aria-live': 'polite', 'aria-label': 'Grove across your clients' });
    var input = el('textarea', { class: 'aiw-input', rows: 2, maxlength: '1000', 'aria-label': 'Ask Grove about your clients', placeholder: 'Ask about your clients, or tell Grove what to prepare' });
    var submit = el('button', { type: 'submit', class: 'aiw-send', 'aria-label': 'Send', disabled: true }, [AIW.icon('up')]);
    var form = el('form', { class: 'aiw-composer' }, [input, el('div', { class: 'aiw-composer__tools' }, [el('span', { class: 'aiw-sp' }), el('span', { class: 'aiw-composer__hint', text: 'Typed requests cover every eligible client, or the one you name' }), submit])]);
    var actions = el('ul', { class: 'aiw-chips', 'aria-label': 'What Grove can do across clients' });
    mount.appendChild(el('div', { class: 'aiw-chat' }, [form, actions, output]));

    input.addEventListener('input', function () { submit.disabled = !input.value.trim(); });
    input.addEventListener('keydown', function (e) { if (e.key === 'Enter' && !e.shiftKey && !e.isComposing) { e.preventDefault(); form.requestSubmit(); } });

    function say(node) { output.insertBefore(node, output.firstChild); return node; }
    function note(text, isError) { return say(el('p', { class: isError ? 'aiw-banner' : 'aiw-muted', role: 'status', text: text })); }
    function failure(res) {
        if (res.status === 429) { return 'Too many requests. Wait a moment and try again.'; }
        if (res.status === 403 || (res.status === 404 && !AIW.serverMessage(res))) { return 'You no longer have access to this. Nothing was changed.'; }
        return AIW.serverMessage(res) || 'That could not be done. Nothing was changed.';
    }
    function post(path, body) { return AIW.request(base + path, { method: 'POST', body: body || {} }); }

    function answer(question, data, only) {
        var list = (data.clients || []).filter(function (c) { return !only.length || only.indexOf(c.client) !== -1; });
        var blocks = data.blocks || [];
        var nodes = [el('p', { class: 'aiw-card__title', text: question }), el('p', { text: data.message || '' })];
        if (only.length) {
            var names = list.map(function (c) { return c.name || nameOf(c.client); });
            nodes.push(el('p', { class: 'aiw-muted', text: 'Showing your ' + only.length + ' selected ' + (only.length === 1 ? 'client' : 'clients') + (names.length ? ': ' + names.join(', ') : ': none of them has anything here') + '.' }));
            // Built from every row the server returned, not the table block, which is capped before we could filter it.
            var keys = list.length ? Object.keys(list[0]).filter(function (k) { return k !== 'client'; }) : [];
            blocks = blocks.map(function (b) {
                if (b.type !== 'table') { return b; }
                return { type: 'table', title: b.title, columns: b.columns.length === keys.length ? b.columns : keys, rows: list.map(function (c) { return keys.map(function (k) { return c[k]; }); }) };
            });
            nodes[1] = el('p', { text: list.length + ' of your selected ' + (only.length === 1 ? 'client has' : 'clients have') + ' something here.' });
        }
        say(el('div', { class: 'aiw-card', 'data-role': 'aiw-agency-answer' }, nodes.concat(AIW.ui.blocks(blocks))));
    }

    var RESULT = { done: ['Done', 'aiw-pill--good'], not_done: ['Not done', 'aiw-pill--warn'], skipped: ['Skipped', ''], failed: ['Failed', 'aiw-pill--bad'] };
    var STATUS = { pending: 'approval', running: 'running', completed: 'completed', partial: 'Partly done', failed: 'failed', declined: 'cancelled', expired: 'cancelled' };

    /** One card for one request: one engine proposal for everyone, or one per selected client. */
    function previewCard(request, proposals, refused) {
        var card = el('div', { class: 'aiw-card', 'data-role': 'aiw-agency-preview', tabindex: '-1' });
        say(card);
        function collect(key) { return proposals.reduce(function (out, p) { return out.concat((p.preview && p.preview[key]) || []); }, []); }

        function draw(problem) {
            card.textContent = '';
            var pending = proposals.filter(function (p) { return p.status === 'pending' && p.canConfirm; });
            var running = proposals.filter(function (p) { return p.status === 'running'; });
            var results = proposals.reduce(function (out, p) { return out.concat(p.results || []); }, []);
            var included = collect('clients');
            var excluded = collect('excluded').concat(refused);
            var statuses = proposals.map(function (p) { return p.status; }).filter(function (v, i, a) { return a.indexOf(v) === i; });
            var overall = statuses.length === 1 ? statuses[0] : (pending.length ? 'pending' : 'partial');
            var costs = proposals.map(function (p) { return p.preview && p.preview.cost; }).filter(Boolean);

            var pill = STATUS[overall] === 'Partly done' ? el('span', { class: 'aiw-pill aiw-pill--warn', text: 'Partly done' }) : AIW.ui.pill(STATUS[overall] || overall);
            card.appendChild(el('div', { class: 'aiw-card__head' }, [
                el('p', { class: 'aiw-card__title', text: proposals.length === 1 ? proposals[0].preview.title : request.title + ' for ' + included.length + ' selected ' + (included.length === 1 ? 'client' : 'clients') }),
                el('span', { class: 'aiw-pill aiw-pill--warn', 'data-role': 'aiw-cost', text: costs.length ? costs.join(' · ') : 'No AI cost' }),
                pill
            ]));
            if (problem) { card.appendChild(el('p', { class: 'aiw-error', role: 'alert', text: problem })); }

            if (results.length) {
                card.appendChild(el('div', { class: 'aiw-scroll' }, [el('table', { class: 'aiw-table' }, [
                    el('thead', {}, [el('tr', {}, ['Client', 'Result', 'Detail'].map(function (h) { return el('th', { scope: 'col', text: h }); }))]),
                    el('tbody', {}, results.map(function (r) {
                        var look = RESULT[r.status] || [r.status, ''];
                        return el('tr', {}, [el('th', { scope: 'row', text: r.name }), el('td', {}, [el('span', { class: 'aiw-pill ' + look[1], text: look[0] })]), el('td', { text: r.note || '' })]);
                    }))
                ])]));
            } else {
                card.appendChild(el('ul', { class: 'aiw-records', 'data-role': 'aiw-included' }, included.map(function (c) {
                    return el('li', {}, [el('span', { class: 'aiw-records__main' }, [el('span', { text: c.name }), el('span', { class: 'aiw-muted', text: c.line })]), el('span', { class: 'aiw-pill aiw-pill--info', text: 'Eligible' })]);
                })));
            }
            if (excluded.length) {
                card.appendChild(el('p', { class: 'aiw-label', text: 'Left out (' + excluded.length + ')' }));
                card.appendChild(el('ul', { class: 'aiw-records', 'data-role': 'aiw-excluded' }, excluded.map(function (c) {
                    return el('li', {}, [el('span', { text: c.name }), el('span', { class: 'aiw-muted', text: c.reason })]);
                })));
            }
            var effects = collect('effects').filter(function (v, i, a) { return a.indexOf(v) === i; });
            if (effects.length) { card.appendChild(el('ul', { class: 'aiw-bullets' }, effects.map(function (t) { return el('li', { text: t }); }))); }

            var foot = el('div', { class: 'aiw-card__foot' });
            function busy() { foot.querySelectorAll('button').forEach(function (b) { b.disabled = true; }); }
            /** One after another, so a failure for one client never stops or repeats another. */
            function each(list, verb, done) {
                var trouble = [];
                list.reduce(function (chain, p) {
                    return chain.then(function () {
                        return post('/actions/' + encodeURIComponent(p.uid) + '/' + verb, verb === 'confirm' ? { confirmation_token: p.confirmation_token } : {}).then(function (res) {
                            if (res.ok && res.body && res.body.proposal) { proposals[proposals.indexOf(p)] = res.body.proposal; return; }
                            trouble.push(failure(res));
                        }, function () { trouble.push(UNREACHED); });
                    });
                }, Promise.resolve()).then(function () { draw(trouble.join(' ')); if (done) { done(); } });
            }
            if (pending.length) {
                foot.appendChild(el('button', { type: 'button', class: 'aiw-btn', 'data-role': 'aiw-cancel', text: 'Cancel', onclick: function () { busy(); each(pending, 'cancel'); } }));
                foot.appendChild(el('span', { class: 'aiw-sp' }));
                var due = function (key) { return pending.reduce(function (out, p) { return out.concat((p.preview && p.preview[key]) || []); }, []); };
                var dueClients = due('clients');
                var dueCosts = pending.map(function (p) { return p.preview && p.preview.cost; }).filter(Boolean);
                var label = 'Confirm for ' + dueClients.length + ' ' + (dueClients.length === 1 ? 'client' : 'clients');
                foot.appendChild(el('button', { type: 'button', class: 'aiw-btn aiw-btn--primary', 'data-role': 'aiw-confirm', onclick: function () {
                    AIW.ui.confirmDialog({ title: request.title + '?', lines: dueClients.map(function (c) { return { label: c.name, value: c.line }; }), recipients: [], cost: dueCosts.join(' · ') || null, effects: effects, confirmLabel: label }, function () { busy(); each(pending, 'confirm'); });
                } }, [AIW.icon('check'), label]));
            }
            if (running.length) {
                foot.appendChild(el('button', { type: 'button', class: 'aiw-btn', text: 'Check progress', onclick: function () {
                    busy();
                    Promise.all(running.map(function (p) {
                        return AIW.request(base + '/actions/' + encodeURIComponent(p.uid)).then(function (res) { if (res.ok && res.body) { proposals[proposals.indexOf(p)] = res.body.proposal; } });
                    })).then(function () { draw(); }, function () { draw(UNREACHED); });
                } }));
                // An interrupted batch is resumed by confirming again: finished clients are not repeated.
                foot.appendChild(el('button', { type: 'button', class: 'aiw-btn', text: 'Resume', onclick: function () { busy(); each(running.filter(function (p) { return p.confirmation_token; }), 'confirm'); } }));
            }
            var again = results.filter(function (r) { return r.status === 'failed' || r.status === 'not_done'; });
            if (!pending.length && !running.length && again.length) {
                foot.appendChild(el('button', { type: 'button', class: 'aiw-btn', 'data-role': 'aiw-retry', text: 'Retry the ' + again.length + ' that did not go through', onclick: function () {
                    var failed = again.map(function (r) { return r.client; });
                    // A preview that came from a typed sentence does not carry its arguments: ask for them again.
                    if (!request.known && operations[request.key]) {
                        picks.forEach(function (p) { p.checked = failed.indexOf(p.value) !== -1; });
                        count();
                        if (selected().length !== failed.length) { draw('Some of those clients are not in the table any more. Reload the page, then select them.'); return; }
                        ask(operations[request.key]);
                        return;
                    }
                    busy();
                    run(request, failed);
                } }));
            }
            card.appendChild(foot);
        }
        draw();
        card.focus({ preventScroll: true });
    }

    /** `clients` empty = the engine's own "everyone eligible". */
    function run(request, clients) {
        var targets = clients.length ? clients : [null];
        var proposals = [];
        var refused = [];
        var working = note('Checking who is eligible…');
        targets.reduce(function (chain, uid) {
            return chain.then(function () {
                var args = Object.assign({}, request.args, uid ? { client: uid } : {});
                return post('/actions', { operation: request.key, args: args, client_request_id: AIW.uuid() }).then(function (res) {
                    if (res.ok && res.body && res.body.proposal) { proposals.push(res.body.proposal); return; }
                    refused.push({ name: uid ? nameOf(uid) : 'All clients', reason: failure(res) });
                }, function () { refused.push({ name: uid ? nameOf(uid) : 'All clients', reason: UNREACHED }); });
            });
        }, Promise.resolve()).then(function () {
            working.remove();
            if (proposals.length) { previewCard(request, proposals, refused); return; }
            note(refused.map(function (r) { return r.name + ': ' + r.reason; }).join(' '), true);
        });
    }

    var DAYS = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];

    /** A form made from the operation's own input schema. */
    function ask(operation) {
        var schema = operation.input_schema || {};
        var properties = Object.assign({}, schema.properties || {});
        var needsClient = (schema.required || []).indexOf('client') !== -1;
        delete properties.client;
        var chosen = selected();
        if (needsClient && !chosen.length) { note('Select the client (or clients) first: ' + operation.title + ' is prepared one client at a time.', true); return; }
        var fields = Object.keys(properties);
        if (!fields.length) { run({ key: operation.key, title: operation.title, args: {}, known: true }, chosen.length === picks.length && !needsClient ? [] : chosen); return; }

        var d = AIW.dialog(operation.title);
        var readers = {};
        var f = el('form', {}, [el('h2', { class: 'aiw-h2', text: operation.title }), el('p', { class: 'aiw-muted', text: operation.description })]);
        fields.forEach(function (name) {
            var p = properties[name];
            var required = (schema.required || []).indexOf(name) !== -1;
            var id = 'aiw-' + AIW.uuid();
            var label = name.charAt(0).toUpperCase() + name.slice(1).replace(/_/g, ' ');
            if (name === 'days') {
                var boxes = DAYS.map(function (day) { return el('input', { type: 'checkbox', class: 'aiw-check', value: day }); });
                f.appendChild(el('fieldset', {}, [el('legend', { class: 'aiw-label', text: label })].concat(boxes.map(function (b) { return el('label', { class: 'aiw-actions' }, [b, b.value.charAt(0).toUpperCase() + b.value.slice(1)]); }))));
                readers[name] = function () { return boxes.filter(function (b) { return b.checked; }).map(function (b) { return b.value; }); };
                return;
            }
            var type = p.format === 'date' ? 'date' : (p.format === 'H:i' ? 'time' : (p.type === 'integer' || p.type === 'number' ? 'number' : 'text'));
            var input = p['enum']
                ? el('select', { id: id, class: 'aiw-field', required: required }, p['enum'].map(function (v) { return el('option', { value: v, text: v }); }))
                : el('input', { id: id, class: 'aiw-field', type: type, required: required, maxlength: p.maxLength });
            f.appendChild(el('label', { class: 'aiw-label', for: id, text: label + (required ? '' : ' (optional)') }));
            f.appendChild(input);
            readers[name] = function () { return input.value; };
        });
        f.appendChild(el('div', { class: 'aiw-actions', style: 'justify-content:flex-end;margin-top:14px' }, [
            el('button', { type: 'button', class: 'aiw-btn', text: 'Go back', onclick: function () { d.close(); } }),
            el('button', { type: 'submit', class: 'aiw-btn aiw-btn--primary', text: 'Preview' })
        ]));
        f.addEventListener('submit', function (e) {
            e.preventDefault();
            var args = {};
            Object.keys(readers).forEach(function (k) { var v = readers[k](); if (v !== '' && !(Array.isArray(v) && !v.length)) { args[k] = v; } });
            d.close();
            run({ key: operation.key, title: operation.title, args: args, known: true }, chosen.length === picks.length && !needsClient ? [] : chosen);
        });
        d.appendChild(f);
        d.showModal();
    }

    var operations = {};
    function read(operation, question) {
        var chosen = selected();
        var working = note('Looking…');
        post('/reads/' + encodeURIComponent(operation.key), { args: chosen.length === 1 ? { client: chosen[0] } : {} }).then(function (res) {
            working.remove();
            if (res.ok && res.body) { answer(question || operation.title, res.body, chosen.length === picks.length ? [] : chosen); return; }
            note(failure(res), true);
        }, function () { working.remove(); note(UNREACHED, true); });
    }

    function send(text) {
        // Setup state is already on this page and the engine has no operation for it.
        if (/^\s*(which|who|what|show|list)\b/i.test(text) && /incomplete|unfinished|onboarding|finish(ed)? (their )?set ?up/i.test(text)) {
            filter('incomplete');
            var names = rows.filter(function (r) { return r.getAttribute('data-incomplete') === '1'; }).map(function (r) { return r.getAttribute('data-name'); });
            say(el('div', { class: 'aiw-card' }, [el('p', { class: 'aiw-card__title', text: text }), el('p', { text: names.length ? 'Setup is incomplete for: ' + names.join(', ') + '. The table below is filtered to them.' : 'Every client has finished setup.' })]));
            return;
        }
        // A phrasing the engine's free router misses; the engine's own read still answers it, without a model call.
        if (/clients?.*need(s|ing)? (my |your )attention/i.test(text) && operations.agency_client_overview) { read(operations.agency_client_overview, text); return; }
        var working = note('Grove is working on your request…');
        post('/messages', { q: text, client_message_id: AIW.uuid() }).then(function (res) {
            working.remove();
            var b = res.body || {};
            // The engine needs a date the sentence did not give: ask for it, using the operation's own form.
            if (res.status === 422 && /date field is required/i.test(AIW.serverMessage(res) || '') && operations.agency_prepare_google_posts) {
                // Keep a client the sentence named: without this the form would cover everyone.
                var named = rows.filter(function (r) { return text.toLowerCase().indexOf((r.getAttribute('data-name') || '').toLowerCase()) !== -1; })
                    .map(function (r) { return r.getAttribute('data-client'); });
                if (named.length) {
                    picks.forEach(function (p) { p.checked = named.indexOf(p.value) !== -1; });
                    count();
                    if (!selected().length) { note('That client is not active, so nothing was prepared.', true); return; }
                }
                ask(operations.agency_prepare_google_posts);
                return;
            }
            if (!res.ok) { note(failure(res), true); return; }
            if (b.kind === 'answer') { answer(text, b, []); return; }
            if (b.kind === 'preview' && b.proposal) { previewCard({ key: b.proposal.operation, title: b.proposal.preview.title, args: {} }, [b.proposal], []); return; }
            note(b.message || 'That is not something Grove can do across your clients yet. Nothing was done.', true);
        }, function () { working.remove(); note(UNREACHED, true); });
    }

    form.addEventListener('submit', function (e) {
        e.preventDefault();
        var text = input.value.trim();
        if (!text) { return; }
        input.value = '';
        submit.disabled = true;
        send(text);
    });

    AIW.request(base + '/operations').then(function (res) {
        var list = (res.ok && res.body && res.body.operations) || [];
        list.forEach(function (op) {
            operations[op.key] = op;
            actions.appendChild(el('li', {}, [el('button', { type: 'button', class: 'aiw-chip', title: op.description, 'data-operation': op.key, onclick: function () { if (op.kind === 'read') { read(op); } else { ask(op); } } }, [AIW.icon(op.kind === 'read' ? 'search' : 'spark'), op.title])]));
        });
        if (!list.length) { note(res.ok ? 'Grove has no agency actions switched on for this account yet.' : failure(res)); }
    }, function () { note(UNREACHED, true); });
})();
