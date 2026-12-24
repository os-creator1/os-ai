/*
 * AI workspace — "Ask Grove": one conversation component, shown inline on AI Home and as a side
 * panel everywhere else. It owns no AI: it talks to the existing Ask MotionGrove routes, or to the
 * Grove API (docs/ai/GROVE-AI-CONTRACT.md §5) when the page says that is installed and on.
 */
(function () {
    'use strict';

    var AIW = window.AIW;
    if (!AIW.config) { return; }
    var el = AIW.el;
    var UI = AIW.ui;
    var cfg = AIW.config;
    var assistant = cfg.assistant;

    var LOST = 'You no longer have access to this. Nothing was changed.';
    var UNREACHED = "We couldn't reach MotionGrove. Nothing was confirmed — check the conversation before trying again.";

    // ── transport ──────────────────────────────────────────────────────
    function transport() {
        var g = assistant.grove;
        var enc = encodeURIComponent;

        function outcome(res) {
            // A preview that is still waiting after an answer needs that answer said, or nothing seems to happen.
            if (res.body && res.body.proposal) { return { proposal: res.body.proposal, note: res.body.proposal.status === 'pending' ? res.body.message : null }; }
            if (res.status === 409) { return { error: res.body && res.body.state === 'token_mismatch' ? 'This preview changed. Reload the conversation to see the current one.' : 'This is already being handled — check again in a moment.' }; }
            if (res.status === 401 || res.status === 403 || res.status === 404) { return { error: LOST }; }
            if (res.status === 429) { return { error: 'Too many requests. Wait a moment and try again.' }; }
            return { error: (res.status === 422 && AIW.serverMessage(res)) || UNREACHED };
        }

        function act(url, body) {
            return AIW.request(url, { method: 'POST', body: body || {} }).then(outcome, function () { return { error: UNREACHED }; });
        }

        return {
            grove: !!g,
            load: function (uid, before) {
                var q = [];
                if (uid) { q.push('conversation=' + enc(uid)); }
                if (before) { q.push('before=' + enc(before)); }
                return AIW.request((g ? g + '/conversation' : assistant.show) + (q.length ? '?' + q.join('&') : ''));
            },
            history: function (after) {
                return AIW.request((g ? g + '/conversations' : assistant.conversations) + (after ? '?after=' + enc(after) : ''));
            },
            send: function (payload) {
                return AIW.request(g ? g + '/messages' : assistant.message, { method: 'POST', body: payload });
            },
            remove: function (uid) {
                return g ? AIW.request(g + '/conversations/' + enc(uid), { method: 'DELETE' })
                    : AIW.request(assistant['delete'].replace('__UID__', enc(uid)), { method: 'POST', body: {} });
            },
            confirm: function (p) {
                return g ? act(g + '/actions/' + enc(p.uid) + '/confirm', { confirmation_token: p.confirmation_token })
                    : act(assistant.approve.replace('__UID__', enc(p.uid)));
            },
            cancel: function (p) {
                return act(g ? g + '/actions/' + enc(p.uid) + '/cancel' : assistant.decline.replace('__UID__', enc(p.uid)));
            },
            search: function (q) { return AIW.request(assistant.search + '?q=' + enc(q)); },
            rename: function (uid, title) { return AIW.request(assistant.rename.replace('__UID__', enc(uid)), { method: 'POST', body: { title: title } }); },
            // The following exist only on the Grove API.
            undo: g ? function (p) { return act(g + '/actions/' + enc(p.uid) + '/undo'); } : null,
            prepare: g ? function (tool, args) { return AIW.request(g + '/actions', { method: 'POST', body: { tool: tool, args: args, client_request_id: AIW.uuid() } }); } : null,
            capabilities: g ? function () { return AIW.request(g + '/capabilities'); } : null,
            upload: g ? function (file) { var f = new FormData(); f.append('file', file); return AIW.request(g + '/files', { method: 'POST', body: f }); } : null,
            plan: g ? function (uid) { return AIW.request(g + '/plans/' + enc(uid)); } : null,
            cancelPlan: g ? function (uid) { return AIW.request(g + '/plans/' + enc(uid) + '/cancel', { method: 'POST', body: {} }); } : null
        };
    }

    var api = assistant ? transport() : null;
    var capabilities = null;

    AIW.capabilities = function () {
        if (!api || !api.capabilities) { return Promise.resolve([]); }
        if (!capabilities) {
            capabilities = api.capabilities().then(function (res) { return res.ok && res.body ? res.body.capabilities || [] : []; }, function () { capabilities = null; return []; });
        }
        return capabilities;
    };

    // ── the component ──────────────────────────────────────────────────
    function Chat(root, options) {
        var state = { uid: null, before: null, hasMore: false, busy: false, epoch: 0, context: null, shown: {} };
        var variant = options.variant;
        var suggestions = options.suggestions || [];
        var id = 'aiw-input-' + variant;

        var thread = el('div', { class: 'aiw-thread', role: 'log', 'aria-live': 'polite', 'aria-label': 'Conversation with Grove', tabindex: '0' });
        var working = el('p', { class: 'aiw-working aiw-muted', role: 'status', hidden: true, text: 'Grove is working on your question…' });
        var banner = el('p', { class: 'aiw-banner', role: 'status', hidden: true });
        var chips = el('ul', { class: 'aiw-chips', 'aria-label': 'Suggested requests' });
        var input = el('textarea', { id: id, class: 'aiw-input', rows: variant === 'home' ? 2 : 1, maxlength: cfg.maxChars, placeholder: 'Ask Grove to do something, or ask about your business…' });
        var submit = el('button', { type: 'submit', class: 'btn btn-primary', text: 'Ask' });
        var file = el('input', { type: 'file', accept: '.csv,.tsv,.txt,.xlsx,.xls', multiple: true, class: 'visually-hidden', tabindex: '-1', 'aria-hidden': 'true' });
        var attach = el('button', { type: 'button', class: 'btn btn-outline-secondary', hidden: true, text: 'Attach file', onclick: function () { file.click(); } });
        var form = el('form', { class: 'aiw-composer' }, [el('label', { class: 'visually-hidden', for: id, text: 'Ask Grove' }), input, el('div', { class: 'aiw-composer__actions' }, [file, attach, submit])]);
        var historyList = el('div', { class: 'aiw-history', hidden: true });
        var historyBtn = el('button', { type: 'button', class: 'btn btn-sm btn-outline-secondary', 'aria-expanded': 'false', text: 'History', onclick: toggleHistory });
        var deleteBtn = el('button', { type: 'button', class: 'btn btn-sm btn-link', hidden: true, text: 'Delete', onclick: removeCurrent });
        var head = el('div', { class: 'aiw-chat__head' }, [
            el('strong', { text: 'Ask Grove' }),
            el('div', { class: 'aiw-actions' }, [historyBtn, el('button', { type: 'button', class: 'btn btn-sm btn-outline-secondary', text: 'New chat', onclick: fresh }), deleteBtn]
                .concat(options.onClose ? [el('button', { type: 'button', class: 'btn btn-sm btn-outline-secondary', text: 'Close', onclick: options.onClose })] : []))
        ]);

        root.classList.add('aiw-chat', 'aiw-chat--' + variant);
        [head, banner, historyList, thread, working, chips, form].forEach(function (n) { root.appendChild(n); });

        function say(text) { banner.textContent = text || ''; banner.hidden = !text; }

        function drawChips() {
            chips.textContent = '';
            chips.hidden = !suggestions.length || thread.querySelector('[data-role="aiw-message"]') !== null;
            suggestions.forEach(function (text) {
                chips.appendChild(el('li', {}, [el('button', { type: 'button', class: 'aiw-chip', text: text, onclick: function () { send(text); } })]));
            });
        }

        function setBusy(on) { state.busy = on; working.hidden = !on; submit.disabled = on; }

        function toEnd() { thread.scrollTop = thread.scrollHeight; }

        var handlers = {};
        if (api.prepare) {
            // An edited draft replaces the preview it came from: the old one is cancelled so it can never also run.
            var retire = function (old) {
                if (!old || !old.aiwProposal.canConfirm) { return; }
                api.cancel(old.aiwProposal).then(function (outcome) {
                    if (outcome.proposal) { old.aiwDraw(outcome.proposal, 'Replaced by the new preview below. This one will not run.'); return; }
                    say('The earlier preview could not be cancelled. Cancel it before confirming the new one.');
                });
            };
            handlers.prepare = function (tool, args, old) {
                say('');
                api.prepare(tool, args).then(function (res) {
                    var proposal = res.body && (res.body.proposal || (res.body.preview ? res.body : null));
                    if (res.ok && proposal) { retire(old); thread.appendChild(wrap('assistant', [UI.proposal(proposal, api)])); toEnd(); return; }
                    var errors = res.body && res.body.errors;
                    say(errors ? Object.keys(errors).map(function (k) { return errors[k][0]; }).join(' ') : (AIW.serverMessage(res) || 'That could not be prepared. Nothing was changed.'));
                }, function () { say(UNREACHED); });
            };
        }

        function wrap(role, children, uid) {
            return el('div', { class: 'aiw-msg', 'data-role': 'aiw-message', 'data-from': role, 'data-uid': uid }, [el('div', { class: 'aiw-bubble' }, children)]);
        }

        function paragraphs(text) {
            return String(text || '').split(/\n/).map(function (line) { return el('p', { text: line }); });
        }

        function render(m, asked) {
            if (m.kind === 'outcome') { return null; } // it lives on its action card
            var p = m.payload || {};
            if (m.role === 'user') { return wrap('user', paragraphs(m.body), m.uid); }

            // The first-use AI-data notice stays available without filling the thread.
            if (m.kind === 'notice') {
                return wrap('assistant', [el('details', { class: 'aiw-muted' }, [el('summary', { text: p.title || 'How this assistant uses AI' }), el('p', { text: m.body })])], m.uid);
            }

            var parts = [];
            if (m.kind === 'error') {
                parts.push(UI.failure(p.title || "I couldn't complete that", m.body, p.retryable && asked ? function () { send(asked); } : null));
            } else {
                if (p.title) { parts.push(el('p', { class: 'aiw-card__title', text: p.title })); }
                parts = parts.concat(paragraphs(m.body));
            }
            if (m.kind === 'limit' && p.upgrade && AIW.safeUrl(p.upgrade.url)) {
                parts.push(el('a', { class: 'btn btn-sm btn-primary', href: AIW.safeUrl(p.upgrade.url), text: p.upgrade.label || 'Upgrade plan' }));
            }
            var facts = UI.facts(p.facts);
            if (facts) { parts.push(facts); }
            if (p.limitations && p.limitations.length) {
                parts.push(el('ul', { class: 'aiw-bullets aiw-muted', 'aria-label': 'Worth knowing' }, p.limitations.map(function (t) { return el('li', { text: t }); })));
            }
            var action = m.proposal ? UI.proposal(m.proposal, api) : null;
            parts = parts.concat(UI.blocks(p.blocks, handlers.prepare ? {
                prepare: function (tool, args) { handlers.prepare(tool, args, action); }
            } : handlers));
            var links = UI.links(p.links);
            if (links) { parts.push(links); }
            if (p.plan) { parts.push(planCard(p.plan)); }
            if (action) { parts.push(action); }
            var next = [].concat(p.options || [], p.suggestions || []);
            if (next.length) {
                parts.push(el('ul', { class: 'aiw-chips' }, next.map(function (t) {
                    return el('li', {}, [el('button', { type: 'button', class: 'aiw-chip', text: t, onclick: function () { send(t); } })]);
                })));
            }
            return wrap('assistant', parts, m.uid);
        }

        // Progress is polled from the server's plan, never animated here. Polling stops when nothing is moving.
        function planCard(plan) {
            var holder = el('div');
            var epoch = state.epoch;
            var polls = 0;
            function draw(current) {
                holder.textContent = '';
                holder.appendChild(UI.plan(current, api.cancelPlan ? function () {
                    api.cancelPlan(current.uid).then(function () { return api.plan(current.uid); }).then(function (res) { if (res.ok) { draw(res.body.plan || res.body); } });
                } : null));
                var moving = (current.steps || []).some(function (s) { return ['authorized', 'running'].indexOf(UI.statusKey(s.status)) !== -1; });
                if (moving && api.plan && polls++ < 100) {
                    window.setTimeout(function () {
                        if (epoch !== state.epoch || !document.contains(holder)) { return; }
                        api.plan(current.uid).then(function (res) { if (res.ok && res.body) { draw(res.body.plan || res.body); } });
                    }, 3000);
                }
            }
            draw(plan);
            return holder;
        }

        function paint(data, mode) {
            var messages = data.messages || [];
            var asked = null;
            var nodes = [];
            if (mode === 'replace') { thread.textContent = ''; state.shown = {}; }
            messages.forEach(function (m) {
                if (m.role === 'user') { asked = m.body; }
                if (m.uid && state.shown[m.uid]) { return; }
                var n = render(m, asked);
                if (!n) { return; }
                if (m.uid) { state.shown[m.uid] = true; }
                nodes.push(n);
            });
            var anchor = mode === 'prepend' ? thread.firstChild : null;
            nodes.forEach(function (n) { thread.insertBefore(n, anchor); });
            state.uid = data.uid || state.uid;
            if (mode !== 'append') {
                state.hasMore = !!(data.page && data.page.has_more);
                state.before = data.page ? data.page.before : null;
                older.hidden = !state.hasMore;
                thread.insertBefore(older, thread.firstChild);
            }
            deleteBtn.hidden = !state.uid;
            if (data.allowance && data.allowance.blocked) {
                say(data.allowance.blocked.title || 'Your AI allowance is used up. Navigation and saved actions still work.');
            }
            if (!messages.length && data.notice) {
                thread.appendChild(el('div', { class: 'aiw-notice' }, [el('p', { class: 'aiw-card__title', text: data.notice.title }), el('p', { class: 'aiw-muted', text: data.notice.body })]));
            }
            drawChips();
            if (mode !== 'prepend') { toEnd(); }
        }

        var older = el('button', { type: 'button', class: 'btn btn-sm btn-link', hidden: true, text: 'Show earlier messages', onclick: function () {
            var epoch = state.epoch;
            older.disabled = true;
            api.load(state.uid, state.before).then(function (res) {
                older.disabled = false;
                if (epoch === state.epoch && res.ok && res.body) { paint(res.body, 'prepend'); }
            }, function () { older.disabled = false; say("Earlier messages couldn't be loaded."); });
        } });

        function reset() {
            state.epoch++;
            state.uid = null;
            state.shown = {};
            thread.textContent = '';
            deleteBtn.hidden = true;
            setBusy(false);
            say('');
            drawChips();
            return state.epoch;
        }

        function fresh() { reset(); state.startNew = true; historyList.hidden = true; historyBtn.setAttribute('aria-expanded', 'false'); input.focus(); }

        function open(uid) {
            var epoch = reset();
            state.startNew = false;
            historyList.hidden = true;
            historyBtn.setAttribute('aria-expanded', 'false');
            thread.appendChild(el('p', { class: 'aiw-muted', role: 'status', text: 'Loading…' }));
            return api.load(uid).then(function (res) {
                if (epoch !== state.epoch) { return; }
                thread.textContent = '';
                if (res.ok && res.body) { paint(res.body, 'replace'); return; }
                thread.appendChild(UI.failure("That conversation couldn't be opened", res.status === 404 ? 'It no longer exists.' : 'Please try again.', function () { open(uid); }));
            }, function () {
                if (epoch !== state.epoch) { return; }
                thread.textContent = '';
                thread.appendChild(UI.failure("Your conversation couldn't be loaded", 'Check your connection.', function () { open(uid); }));
            });
        }

        function send(text, attempt) {
            text = String(text || '').trim();
            if (!text || state.busy) { return; }
            var epoch = state.epoch;
            // A retry reuses the SAME message id, so a request the server already handled is replayed, never run twice.
            var payload = attempt || { q: text.slice(0, cfg.maxChars), client_message_id: AIW.uuid() };
            if (!attempt) {
                if (state.uid) { payload.conversation = state.uid; } else if (state.startNew) { payload['new'] = true; }
                if (api.grove && state.context && state.context.uid) { payload.context = { type: state.context.type, uid: state.context.uid }; }
            }
            var mine = wrap('user', paragraphs(payload.q));
            thread.appendChild(mine);
            input.value = '';
            chips.hidden = true;
            say('');
            setBusy(true);
            toEnd();

            var failed = function (title, body, canRetry) {
                mine.appendChild(UI.failure(title, body, canRetry ? function () { mine.remove(); send(payload.q, payload); } : null));
                if (!input.value) { input.value = payload.q; }
                toEnd();
            };

            api.send(payload).then(function (res) {
                if (epoch !== state.epoch) { return; }
                setBusy(false);
                if (res.status === 409) { failed('Still working on your last message', 'Try again in a moment.', true); return; }
                if (res.status === 429) { failed('Too many requests', 'Wait a minute, then try again.', true); return; }
                if (res.status === 422) { failed("That message couldn't be sent", (res.body && res.body.message) || 'Please shorten or rephrase it.', false); return; }
                if (!res.ok || !res.body || !res.body.messages) { failed("I couldn't complete that", res.status === 403 || res.status === 404 ? LOST : 'Nothing was changed. Please try again.', res.status >= 500); return; }
                mine.remove();
                state.startNew = false;
                state.context = null;
                paint(res.body, 'append');
            }, function () {
                if (epoch !== state.epoch) { return; }
                setBusy(false);
                failed("We couldn't reach MotionGrove", 'Your message may not have arrived.', true);
            });
        }

        function toggleHistory() {
            var showing = historyList.hidden;
            historyList.hidden = !showing;
            historyBtn.setAttribute('aria-expanded', showing ? 'true' : 'false');
            if (showing) { openHistory(); }
        }

        var results = null;

        function openHistory() {
            historyList.textContent = '';
            var search = el('input', { type: 'search', class: 'form-control form-control-sm', maxlength: '100', placeholder: 'Search conversations', 'aria-label': 'Search conversations' });
            var found = el('div', { hidden: true });
            var timer = null;
            results = el('div');
            search.addEventListener('input', function () {
                var q = search.value.trim();
                window.clearTimeout(timer);
                found.hidden = q.length < 2;
                results.hidden = q.length >= 2;
                found.textContent = '';
                if (q.length < 2) { return; }
                timer = window.setTimeout(function () {
                    api.search(q).then(function (res) {
                        if (search.value.trim() !== q) { return; }
                        found.textContent = '';
                        if (!res.ok || !res.body) { found.appendChild(el('p', { class: 'aiw-error', text: 'Search is unavailable just now.' })); return; }
                        if (!res.body.conversations.length) { found.appendChild(el('p', { class: 'aiw-muted', text: 'No conversations match.' })); return; }
                        res.body.conversations.forEach(function (c) { found.appendChild(row(c)); });
                    }, function () { found.textContent = ''; found.appendChild(el('p', { class: 'aiw-error', text: 'Search is unavailable just now.' })); });
                }, 250);
            });
            [search, found, results].forEach(function (n) { historyList.appendChild(n); });
            loadHistory(null);
        }

        function row(c) {
            var title = el('span', { class: 'aiw-row__title', text: c.title });
            var openButton = el('button', { type: 'button', class: 'aiw-row__button', onclick: function () { open(c.uid); } }, [title, el('span', { class: 'aiw-row__detail', text: c.preview })]);
            var holder = el('div', { class: 'aiw-history__row' });
            var rename = el('button', { type: 'button', class: 'btn btn-sm btn-link', text: 'Rename', 'aria-label': 'Rename ' + c.title, onclick: function () {
                var field = el('input', { class: 'form-control form-control-sm', maxlength: '120', value: title.textContent, 'aria-label': 'New name' });
                var form = el('form', { class: 'aiw-actions' }, [field, el('button', { type: 'submit', class: 'btn btn-sm btn-primary', text: 'Save' })]);
                var done = function () { form.remove(); openButton.hidden = false; rename.hidden = false; rename.focus(); };
                field.addEventListener('keydown', function (e) { if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); done(); } });
                form.addEventListener('submit', function (e) {
                    e.preventDefault();
                    api.rename(c.uid, field.value.trim()).then(function (res) {
                        if (res.ok && res.body) { title.textContent = res.body.title; done(); return; }
                        say(AIW.serverMessage(res) || 'It could not be renamed.');
                    }, function () { say(UNREACHED); });
                });
                openButton.hidden = true;
                rename.hidden = true;
                holder.appendChild(form);
                field.focus();
            } });
            holder.appendChild(openButton);
            holder.appendChild(rename);
            return holder;
        }

        function loadHistory(after) {
            var into = results;
            var status = el('p', { class: 'aiw-muted', role: 'status', text: 'Loading…' });
            into.appendChild(status);
            api.history(after).then(function (res) {
                status.remove();
                if (!res.ok || !res.body) { into.appendChild(el('p', { class: 'aiw-error', text: "History couldn't be loaded." })); return; }
                var list = res.body.conversations || [];
                if (!list.length && !after) { into.appendChild(el('p', { class: 'aiw-muted', text: 'No conversations yet.' })); return; }
                list.forEach(function (c) { into.appendChild(row(c)); });
                if (res.body.has_more) {
                    var more = el('button', { type: 'button', class: 'btn btn-sm btn-link', text: 'Older conversations', onclick: function () { more.remove(); loadHistory(res.body.next); } });
                    into.appendChild(more);
                }
            }, function () { status.textContent = "History couldn't be loaded."; });
        }

        function removeCurrent() {
            if (!state.uid) { return; }
            var uid = state.uid;
            UI.confirmDialog({ title: 'Delete this conversation?', lines: [], recipients: [], cost: null, effects: ['Its messages are removed. Anything already done stays done.'], confirmLabel: 'Delete' }, function () {
                api.remove(uid).then(function (res) {
                    if (res.ok) { fresh(); return; }
                    say(AIW.serverMessage(res) || 'It could not be deleted. Nothing was removed.');
                }, function () { say(UNREACHED); });
            });
        }

        form.addEventListener('submit', function (e) { e.preventDefault(); send(input.value); });
        input.addEventListener('keydown', function (e) {
            if (e.key === 'Enter' && !e.shiftKey && !e.isComposing) { e.preventDefault(); send(input.value); }
        });

        // File import exists only where the server offers that action to this person.
        AIW.capabilities().then(function (list) {
            attach.hidden = !list.some(function (c) { return c.key === 'import_contacts'; });
        });
        // One at a time, in order, so each file gets its own answer and one bad file never hides the others.
        var uploads = Promise.resolve();
        function upload(f) {
            var holder = wrap('user', [UI.blocks([{ type: 'attachment', name: f.name, detail: 'Waiting to upload…' }])[0]]);
            thread.appendChild(holder);
            toEnd();
            uploads = uploads.then(function () {
                holder.querySelector('.aiw-muted').textContent = ' · Uploading…';
                var failed = function (why) {
                    holder.remove();
                    thread.appendChild(wrap('assistant', [UI.failure(f.name + " wasn't read", why, function () { upload(f); })]));
                    toEnd();
                };
                return api.upload(f).then(function (res) {
                    if (!res.ok || !res.body) {
                        failed(res.status === 429 ? 'Too many uploads. Wait a minute, then try again.' : (AIW.serverMessage(res) || 'Use a .csv or .xlsx file.'));
                        return;
                    }
                    holder.remove();
                    thread.appendChild(wrap('assistant', [UI.csvImport(res.body, handlers)]));
                    toEnd();
                }, function () { failed(UNREACHED); });
            });
        }
        file.addEventListener('change', function () {
            var chosen = Array.prototype.slice.call(file.files || []);
            file.value = '';
            chosen.forEach(upload);
        });

        // Dropping files works only where attaching does.
        function carriesFiles(e) { return !attach.hidden && e.dataTransfer && Array.prototype.indexOf.call(e.dataTransfer.types, 'Files') !== -1; }
        root.addEventListener('dragover', function (e) {
            if (!carriesFiles(e)) { return; }
            e.preventDefault();
            root.classList.add('aiw-chat--dropping');
        });
        root.addEventListener('dragleave', function (e) { if (!root.contains(e.relatedTarget)) { root.classList.remove('aiw-chat--dropping'); } });
        root.addEventListener('drop', function (e) {
            if (!carriesFiles(e)) { return; }
            e.preventDefault();
            root.classList.remove('aiw-chat--dropping');
            Array.prototype.slice.call(e.dataTransfer.files).forEach(upload);
        });

        drawChips();

        return {
            send: send,
            open: open,
            focus: function () { input.focus(); },
            prefill: function (text) { input.value = text; input.focus(); },
            about: function (context) { state.context = context; },
            latest: function () { return state.uid ? Promise.resolve() : open(null); }
        };
    }

    // ── mounting: inline on AI Home, otherwise a side panel opened on demand ──
    var inline = null;
    var panel = null;
    var panelDialog = null;

    function drawer() {
        if (!panelDialog) {
            panelDialog = el('dialog', { class: 'aiw-drawer', 'aria-label': 'Ask Grove' });
            var box = el('div');
            panelDialog.appendChild(box);
            document.body.appendChild(panelDialog);
            panel = Chat(box, { variant: 'panel', suggestions: cfg.page ? [cfg.page.prompt] : [], onClose: function () { panelDialog.close(); } });
            panel.latest();
        }
        if (!panelDialog.open) { panelDialog.showModal(); }
        return panel;
    }

    /** Opens the conversation where it lives on this page. `send` asks at once; otherwise the text waits for the person to send it. */
    AIW.ask = function (text, options) {
        options = options || {};
        if (!api) { return false; }
        var chat = inline || drawer();
        if (options.context) { chat.about(options.context); }
        if (inline) { document.querySelector('[data-role="grove-chat"]').scrollIntoView({ block: 'nearest' }); }
        if (text && options.send) { chat.send(text); } else if (text) { chat.prefill(text); } else { chat.focus(); }
        return true;
    };

    var mount = document.querySelector('[data-role="grove-chat"]');
    if (mount && api) {
        var list = [];
        try { list = JSON.parse(mount.getAttribute('data-suggestions') || '[]'); } catch (e) { list = []; }
        inline = Chat(mount, { variant: mount.getAttribute('data-variant') || 'home', suggestions: list });
    } else if (api) {
        // The consistent "Ask Grove" button on every screen inside a Business; on a record it knows which one.
        var page = cfg.page;
        document.body.appendChild(el('button', {
            type: 'button', class: 'aiw-fab', 'data-role': 'ask-grove', 'aria-haspopup': 'dialog',
            text: page ? 'Ask Grove about ' + page.button : 'Ask Grove',
            onclick: function () { AIW.ask(page ? page.prompt : '', { context: page }); }
        }));
    }

    document.addEventListener('click', function (e) {
        var ask = e.target.closest ? e.target.closest('[data-ask-grove]') : null;
        var conversation = e.target.closest ? e.target.closest('[data-open-conversation]') : null;
        if (ask) { AIW.ask(ask.getAttribute('data-ask-grove')); }
        if (conversation && inline) { inline.open(conversation.getAttribute('data-open-conversation')); AIW.ask(''); }
    });
})();
