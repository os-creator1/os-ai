/*
 * AI workspace — the interactive pieces a conversation is made of.
 *
 * Every component renders ONLY what the server sent. There is no sample data, no invented progress and no
 * "done" unless the server says done. Approval, cancellation, undo and editing are offered only when the
 * caller passes a handler for them. The data shapes are documented in docs/ai-workspace/COMPONENTS.md.
 */
(function () {
    'use strict';

    var AIW = window.AIW;
    var el = AIW.el;
    var UI = AIW.ui = {};

    // ── status vocabulary ──────────────────────────────────────────────
    var STATUS = {
        suggested: 'Suggested', drafted: 'Drafted', approval: 'Waiting for approval', authorized: 'Authorized',
        running: 'Running', completed: 'Completed', failed: 'Failed', skipped: 'Skipped', cancelled: 'Cancelled'
    };
    // The server's own proposal and step states, mapped onto the labels the customer sees.
    var FROM_SERVER = {
        suggested: 'suggested', waiting: 'suggested', proposed: 'approval', drafted: 'drafted', handed_off: 'drafted', pending: 'approval', approval: 'approval',
        waiting_approval: 'approval', authorized: 'authorized', queued: 'authorized', executing: 'running', running: 'running',
        completed: 'completed', done: 'completed', failed: 'failed', stale: 'cancelled', declined: 'cancelled',
        expired: 'cancelled', skipped: 'skipped', cancelled: 'cancelled'
    };

    UI.statusKey = function (server) { return FROM_SERVER[server] || null; };

    UI.pill = function (server) {
        var key = UI.statusKey(server);
        return key ? el('span', { class: 'aiw-pill', 'data-status': key, text: STATUS[key] }) : null;
    };

    function card(type, title, children) {
        return el('div', { class: 'aiw-card', 'data-component': type }, [title ? el('p', { class: 'aiw-card__title', text: title }) : null].concat(children || []));
    }

    function pairs(list) {
        return el('dl', { class: 'aiw-pairs' }, (list || []).map(function (p) {
            return el('div', {}, [el('dt', { text: p.label }), el('dd', { text: p.value })]);
        }));
    }

    function bullets(list, cls) {
        return list && list.length ? el('ul', { class: cls || 'aiw-bullets' }, list.map(function (t) { return el('li', { text: t }); })) : null;
    }

    function link(l, cls) {
        var u = l && AIW.safeUrl(l.url);
        return u ? el('a', { href: u, class: cls || '', text: l.label || 'Open' }) : null;
    }

    UI.links = function (list) {
        var items = (list || []).map(function (l) { var a = link(l); return a ? el('li', {}, [a]) : null; }).filter(Boolean);
        return items.length ? el('ul', { class: 'aiw-links' }, items) : null;
    };

    UI.facts = function (list) { return list && list.length ? card('facts', 'Based on', [pairs(list)]) : null; };

    // ── records ────────────────────────────────────────────────────────
    function recordCards(type, title, items, fields) {
        if (!items || !items.length) { return card(type, title, [el('p', { class: 'aiw-muted', text: 'Nothing to show.' })]); }
        return card(type, title, [el('ul', { class: 'aiw-records' }, items.map(function (item) {
            var values = fields(item);
            var name = AIW.safeUrl(item.url) ? el('a', { href: AIW.safeUrl(item.url), text: values[0] }) : el('span', { text: values[0] });
            return el('li', {}, [
                el('div', { class: 'aiw-records__main' }, [name, el('span', { class: 'aiw-muted', text: values.slice(1).filter(Boolean).join(' · ') })]),
                item.status_label ? el('span', { class: 'aiw-pill', text: item.status_label }) : null
            ]);
        }))]);
    }

    // ── table and chart ────────────────────────────────────────────────
    UI.table = function (b) {
        var columns = b.columns || [];
        return card('table', b.title, [el('div', { class: 'aiw-scroll', tabindex: '0', role: 'region', 'aria-label': b.title || 'Table' }, [
            el('table', { class: 'aiw-table' }, [
                el('thead', {}, [el('tr', {}, columns.map(function (c) { return el('th', { scope: 'col', text: c }); }))]),
                el('tbody', {}, (b.rows || []).map(function (r) {
                    return el('tr', {}, r.map(function (v) { return el('td', { text: v === null ? '—' : v }); }));
                }))
            ])
        ]), b.note ? el('p', { class: 'aiw-muted', text: b.note }) : null]);
    };

    // One series of bars, each labelled with its own value, so nothing depends on colour or hover.
    UI.chart = function (b) {
        var points = (b.points || []).filter(function (p) { return typeof p.value === 'number' && isFinite(p.value); });
        if (!points.length) { return card('chart', b.title, [el('p', { class: 'aiw-muted', text: 'No data for this period.' })]); }
        var max = Math.max.apply(null, points.map(function (p) { return Math.abs(p.value); })) || 1;
        return card('chart', b.title, [el('ul', { class: 'aiw-bars' }, points.map(function (p) {
            var bar = el('span', { class: 'aiw-bars__bar', 'aria-hidden': 'true' });
            bar.style.width = Math.round(Math.abs(p.value) / max * 100) + '%';
            return el('li', {}, [
                el('span', { class: 'aiw-bars__label', text: p.label }),
                el('span', { class: 'aiw-bars__track' }, [bar]),
                el('span', { class: 'aiw-bars__value', text: p.display || String(p.value) })
            ]);
        })), b.note ? el('p', { class: 'aiw-muted', text: b.note }) : null]);
    };

    // ── multi-step plan and progress ───────────────────────────────────
    // The engine's own state: a step is marked done only when the server says so; the current one is the first unfinished.
    UI.plan = function (plan, onCancel, onResume) {
        var steps = (plan && plan.steps) || [];
        var over = ['cancelled', 'completed', 'failed'].indexOf(plan.status) !== -1;
        var done = steps.filter(function (s) { return UI.statusKey(s.status) === 'completed'; }).length;
        var skipped = steps.filter(function (s) { return s.status === 'skipped'; }).length;
        var current = -1;
        if (!over) {
            // The first step the server has not marked done; a stale or expired one can still be resumed.
            steps.some(function (s, i) { if (['done', 'completed', 'skipped'].indexOf(s.status) === -1) { current = i; return true; } return false; });
        }
        var box = card('plan', null, [el('div', { class: 'aiw-card__head' }, [
            el('p', { class: 'aiw-card__title', text: plan.title || 'Plan' }),
            el('span', { class: 'aiw-muted', text: done + ' of ' + steps.length + ' done' + (skipped ? ', ' + skipped + ' skipped' : '') }),
            plan.status && plan.status !== 'active' ? UI.pill(plan.status) : null
        ]), el('ol', { class: 'aiw-steps' }, steps.map(function (s, i) {
            var key = UI.statusKey(s.status);
            var mark = el('span', { class: 'aiw-steps__mark', 'aria-hidden': 'true' }, key === 'completed' ? [AIW.icon('check')] : [String(i + 1)]);
            return el('li', { 'data-status': key, 'data-current': i === current ? '1' : null, 'aria-current': i === current ? 'step' : null }, [mark, el('span', { text: s.title || s.label || s.tool }), UI.pill(s.status)]);
        }))]);
        var foot = el('div', { class: 'aiw-card__foot' });
        // Resuming is safe for an open preview too: the engine hands the same one back, or a fresh one if it expired.
        if (!over && current !== -1 && onResume && ['authorized', 'running'].indexOf(UI.statusKey(steps[current].status)) === -1) {
            foot.appendChild(el('button', { type: 'button', class: 'aiw-btn aiw-btn--s', 'data-role': 'aiw-resume', text: 'Resume this step', onclick: onResume }));
        }
        if (!over && current !== -1 && onCancel) {
            foot.appendChild(el('button', { type: 'button', class: 'aiw-btn aiw-btn--s aiw-btn--quiet', text: 'Cancel remaining steps', onclick: onCancel }));
        }
        box.appendChild(foot);
        return box;
    };

    // A figure is shown only when the server counted it; with no count this is a status, not a moving bar.
    UI.progress = function (b) {
        var counted = typeof b.total === 'number' && b.total > 0 && typeof b.done === 'number';
        return card('progress', b.title, [
            UI.pill(b.status || 'running'),
            counted ? el('progress', { max: b.total, value: b.done, 'aria-label': b.title || 'Progress' }) : null,
            counted ? el('p', { class: 'aiw-muted', text: b.done + ' of ' + b.total }) : null
        ]);
    };

    // ── drafts and previews ────────────────────────────────────────────
    // Editable only when the server can turn the edit into a NEW preview: what is approved is always what runs.
    function draft(type, title, b, fields, handlers) {
        var editable = !!(b.tool && handlers && handlers.prepare);
        var held = { card: null, busy: false }; // the latest preview made from this draft
        var inputs = {};
        var box = card(type, title, [UI.pill(b.status || 'drafted')]);
        fields.forEach(function (f) {
            var id = 'aiw-' + AIW.uuid();
            var input = el(f.multiline ? 'textarea' : 'input', { id: id, class: 'form-control', rows: f.multiline ? 5 : null, readonly: !editable });
            input.value = b[f.key] || '';
            inputs[f.key] = input;
            box.appendChild(el('label', { class: 'aiw-label', for: id, text: f.label }));
            box.appendChild(input);
        });
        if (b.recipients && b.recipients.length) { box.appendChild(el('p', {}, ['To: ' + b.recipients.join(', ')])); }
        if (editable) {
            box.appendChild(el('button', { type: 'button', class: 'aiw-btn aiw-btn--s aiw-btn--primary', text: 'Update preview', onclick: function () {
                var args = Object.assign({}, b.args || {});
                // A text reply's draft shows as "body" but its action takes "message".
                Object.keys(inputs).forEach(function (k) { args[k === 'body' && 'message' in args && !('body' in args) ? 'message' : k] = inputs[k].value; });
                handlers.prepare(b.tool, args, held);
            } }));
        }
        var open = link({ url: b.url, label: 'Open to review and send' }, 'aiw-btn aiw-btn--s');
        if (open) { box.appendChild(open); }
        return box;
    }

    UI.emailDraft = function (b, h) { return draft('email-draft', 'Email draft', b, [{ key: 'subject', label: 'Subject' }, { key: 'body', label: 'Message', multiline: true }], h); };
    UI.smsDraft = function (b, h) { return draft('sms-draft', 'Text message draft', b, [{ key: 'body', label: 'Message', multiline: true }], h); };

    UI.workflow = function (b) {
        return card('workflow', b.title || 'Automation preview', [
            UI.pill(b.status || 'drafted'),
            el('ol', { class: 'aiw-flow' }, (b.steps || []).map(function (s) {
                return el('li', {}, [el('strong', { text: s.kind || 'Step' }), el('span', { text: s.label })]);
            })),
            link({ url: b.url, label: 'Open in the builder' }, 'aiw-btn aiw-btn--s')
        ]);
    };

    // An outline and a link to the module's own preview. Customer HTML is never injected or framed here.
    UI.websitePreview = function (b) {
        return card('website-preview', b.title || 'Website page preview', [
            UI.pill(b.status || 'drafted'),
            el('div', { class: 'aiw-page' }, (b.sections || []).map(function (s) {
                return el('section', {}, [el('strong', { text: s.heading }), el('p', { text: s.text })]);
            })),
            link({ url: b.url, label: 'Open preview' }, 'aiw-btn aiw-btn--s')
        ]);
    };

    UI.compare = function (b) {
        return card('profile-compare', b.title || 'Google Business Profile changes', [el('div', { class: 'aiw-scroll' }, [
            el('table', { class: 'aiw-table' }, [
                el('thead', {}, [el('tr', {}, ['Field', 'Now', 'Proposed'].map(function (c) { return el('th', { scope: 'col', text: c }); }))]),
                el('tbody', {}, (b.changes || []).map(function (c) {
                    return el('tr', {}, [el('th', { scope: 'row', text: c.field }), el('td', { text: c.before || 'Not set' }), el('td', { text: c.after || 'Removed' })]);
                }))
            ])
        ])]);
    };

    // ── connections: always the app's own connect page; a password is never asked for here ──
    UI.connect = function (b) {
        var a = link({ url: b.url, label: b.label || 'Connect' }, 'aiw-btn aiw-btn--s aiw-btn--primary');
        return card(b.type === 'auth' ? 'authorization' : 'oauth', b.title || 'Connect your account', [
            b.body ? el('p', { text: b.body }) : null,
            bullets(b.permissions),
            b.connected ? el('span', { class: 'aiw-pill', 'data-status': 'completed', text: 'Connected' }) : a
        ]);
    };

    // ── files ──────────────────────────────────────────────────────────
    UI.attachment = function (b) {
        return card('attachment', null, [el('p', { class: 'mb-0' }, [
            el('strong', { text: b.name }), el('span', { class: 'aiw-muted', text: b.detail ? ' · ' + b.detail : '' })
        ]), link({ url: b.url, label: 'Download' })]);
    };

    /** An uploaded CSV/XLSX (GROVE §6): what was found, how columns map, and a button that only asks for a preview. */
    UI.csvImport = function (file, handlers) {
        var held = { card: null, busy: false }; // one file, one live preview
        var FIELDS = [['', 'Do not import'], ['phone', 'Phone'], ['first_name', 'First name'], ['last_name', 'Last name'], ['full_name', 'Full name'], ['email', 'Email'], ['company', 'Company']];
        var selects = {};
        var mapping = file.suggested_mapping || {};
        var box = card('csv-preview', file.name, [el('p', { class: 'aiw-muted', text: file.rows + ' rows found. Nothing has been imported.' })]);
        var groupId = 'aiw-' + AIW.uuid();
        var group = el('input', { id: groupId, class: 'form-control', type: 'text', maxlength: '120', value: file.group || '' });
        var table = el('tbody');
        var known = FIELDS.map(function (f) { return f[0]; });

        Object.keys(mapping).forEach(function (k) {
            if (known.indexOf(mapping[k]) === -1) { FIELDS.push([mapping[k], mapping[k]]); known.push(mapping[k]); }
        });

        (file.columns || []).forEach(function (column) {
            var select = el('select', { class: 'form-select', 'aria-label': 'Import column ' + column + ' as' }, FIELDS.map(function (f) { return el('option', { value: f[0], text: f[1] }); }));
            select.value = mapping[column] || '';
            selects[column] = select;
            table.appendChild(el('tr', {}, [el('th', { scope: 'row', text: column }), el('td', {}, [select])]));
        });

        box.appendChild(el('div', { class: 'aiw-scroll', 'data-component': 'column-mapping' }, [el('table', { class: 'aiw-table' }, [
            el('thead', {}, [el('tr', {}, [el('th', { scope: 'col', text: 'Column' }), el('th', { scope: 'col', text: 'Import as' })])]), table
        ])]));
        box.appendChild(el('label', { class: 'aiw-label', for: groupId, text: 'Add to contact group' }));
        box.appendChild(group);
        var error = el('p', { class: 'aiw-error', role: 'alert' });
        box.appendChild(error);
        if (handlers && handlers.prepare) {
            box.appendChild(el('button', { type: 'button', class: 'aiw-btn aiw-btn--s aiw-btn--primary', text: 'Preview import', onclick: function () {
                var chosen = {};
                Object.keys(selects).forEach(function (c) { if (selects[c].value) { chosen[c] = selects[c].value; } });
                var phone = Object.keys(chosen).some(function (c) { return chosen[c] === 'phone'; });
                error.textContent = !phone ? 'Choose which column is the phone number.' : (group.value.trim() === '' ? 'Name the contact group.' : '');
                if (error.textContent === '') { handlers.prepare('import_contacts', { file: file.uid, group: group.value.trim(), mapping: chosen }, held); }
            } }));
        }
        return box;
    };

    // ── typed blocks ───────────────────────────────────────────────────
    var BLOCKS = {
        contacts: function (b) { return recordCards('contact-cards', b.title || 'Contacts', b.items, function (i) { return [i.name, i.phone, i.email, i.detail]; }); },
        opportunities: function (b) { return recordCards('opportunity-cards', b.title || 'Opportunities', b.items, function (i) { return [i.title, i.stage, i.value, i.detail]; }); },
        appointments: function (b) { return recordCards('appointment-cards', b.title || 'Appointments', b.items, function (i) { return [i.with, i.when, i.type, i.location]; }); },
        financials: function (b) { return card('financial-summary', b.title || 'Money', [pairs(b.totals), b.items ? recordCards('invoices', null, b.items, function (i) { return [i.name, i.amount, i.due]; }) : null]); },
        table: UI.table, chart: UI.chart, progress: UI.progress, attachment: UI.attachment,
        csv_preview: function (b, h) { return UI.csvImport(b, h); },
        email_draft: UI.emailDraft, sms_draft: UI.smsDraft, workflow: UI.workflow, website_preview: UI.websitePreview,
        profile_compare: UI.compare, auth: UI.connect, oauth: UI.connect
    };

    /** An unknown block type is skipped: the message's own text still says what happened. */
    UI.blocks = function (list, handlers) {
        return (list || []).map(function (b) { return b && BLOCKS[b.type] ? BLOCKS[b.type](b, handlers || {}) : null; }).filter(Boolean);
    };
    UI.blockTypes = Object.keys(BLOCKS);

    // ── approval ───────────────────────────────────────────────────────
    function changes(preview) {
        return [
            pairs(preview.lines),
            preview.recipients && preview.recipients.length
                ? el('p', { 'data-role': 'aiw-recipients' }, [el('strong', { text: 'Who will be contacted (' + preview.recipients.length + '): ' }), preview.recipients.join(', ')])
                : null,
            preview.cost ? el('p', { 'data-role': 'aiw-cost' }, [el('strong', { text: 'Cost: ' }), String(preview.cost)]) : null,
            bullets(preview.effects)
        ];
    }

    /** A second look before anything that contacts people, costs money or the server rates high risk. */
    UI.confirmDialog = function (preview, onYes) {
        var d = AIW.dialog(preview.title, 'aiw-confirm');
        var yes = el('button', { type: 'button', class: 'aiw-btn aiw-btn--primary', text: preview.confirmLabel || 'Confirm', onclick: function () { d.close(); onYes(); } });
        d.appendChild(el('h2', { class: 'aiw-h2', text: preview.title }));
        changes(preview).forEach(function (c) { if (c) { d.appendChild(c); } });
        d.appendChild(el('div', { class: 'aiw-actions' }, [el('button', { type: 'button', class: 'aiw-btn', autofocus: true, text: 'Go back', onclick: function () { d.close(); } }), yes]));
        d.showModal();
        return d;
    };

    var STATE_TEXT = {
        completed: 'Done.', handed_off: 'Prepared for your review. Nothing has been sent.', declined: 'Cancelled — nothing was done.',
        expired: 'This expired before it was confirmed. Nothing was done.', stale: 'Something changed since this preview, so nothing was done. Ask again for a fresh one.',
        failed: 'That did not go through. Nothing was changed.', executing: 'Running…'
    };

    /**
     * @param p        the server's preview object (GROVE §5.2; today's assistant sends the same shape without risk/undo)
     * @param actions  {confirm(p), cancel(p), undo(p)} — each returns a promise of {proposal} or {error}
     */
    var WORDING = { message: 'Message', body: 'Message', subject: 'Subject' };

    /** @param spec optional {tool, args}: the prepared wording can be edited, which makes a NEW preview and cancels this one. */
    UI.proposal = function (p, actions, spec) {
        var box = card('action', p.preview.title, []);
        // (kept current so an edited draft can retire the preview it replaces)
        box.setAttribute('data-proposal', p.uid);

        function draw(current, note, isError) {
            box.textContent = '';
            box.setAttribute('data-status', UI.statusKey(current.status) || '');
            var preview = current.preview;
            box.appendChild(el('div', { class: 'aiw-card__head' }, [
                el('p', { class: 'aiw-card__title', text: preview.title }),
                preview.cost ? el('span', { class: 'aiw-pill aiw-pill--warn', 'data-role': 'aiw-cost' }, [AIW.icon('dollar'), String(preview.cost)]) : null,
                UI.pill(current.status)
            ]));
            changes(Object.assign({}, preview, { cost: null })).forEach(function (c) { if (c) { box.appendChild(c); } });

            var message = note || current.resultMessage || STATE_TEXT[current.status] || '';
            var result = el('p', { class: isError || current.status === 'failed' ? 'aiw-error' : (current.status === 'completed' ? 'aiw-ok' : 'aiw-muted'), role: 'status', text: message });
            if (message) { box.appendChild(result); }

            var row = el('div', { class: 'aiw-card__foot' });
            if (current.canConfirm) {
                var ok = el('button', { type: 'button', class: 'aiw-btn aiw-btn--primary', 'data-role': 'aiw-confirm' }, [AIW.icon('check'), current.retry ? 'Try again' : (preview.confirmLabel || 'Confirm')]);
                var no = el('button', { type: 'button', class: 'aiw-btn', 'data-role': 'aiw-cancel', text: 'Cancel' });
                var password = current.requires_password
                    ? el('input', { type: 'password', class: 'aiw-field', autocomplete: 'current-password', placeholder: 'Your password, to confirm this', 'aria-label': 'Your password' }) : null;
                if (password) { box.appendChild(password); }
                var careful = current.risk === 'high' || !!preview.cost || !!(preview.recipients && preview.recipients.length);
                var run = function (verb) {
                    ok.disabled = true; no.disabled = true;
                    result.className = 'aiw-muted';
                    result.textContent = verb === 'confirm' ? 'Sending your approval…' : 'Cancelling…';
                    if (!result.parentNode) { box.insertBefore(result, row); }
                    actions[verb](current, password ? password.value : undefined).then(function (outcome) {
                        draw(outcome.proposal || current, outcome.error || outcome.note, !!outcome.error);
                        // The next step of a plan arrives with the confirmation itself.
                        if (outcome.followUp && box.aiwFollowUp) { box.aiwFollowUp(outcome.followUp); }
                        if (outcome.proposal && box.aiwSettled) { box.aiwSettled(outcome.proposal); }
                    });
                };
                ok.addEventListener('click', function () {
                    if (careful) { UI.confirmDialog(preview, function () { run('confirm'); }); } else { run('confirm'); }
                });
                no.addEventListener('click', function () { run('cancel'); });
                row.appendChild(no);
                var wording = spec ? Object.keys(WORDING).filter(function (k) { return typeof spec.args[k] === 'string'; }) : [];
                if (wording.length && actions.prepare) {
                    row.appendChild(el('button', { type: 'button', class: 'aiw-btn', 'data-role': 'aiw-edit', onclick: function () { edit(current, wording); } }, [AIW.icon('edit'), 'Edit message']));
                }
                row.appendChild(el('span', { class: 'aiw-sp' }));
                row.appendChild(ok);
            }
            var view = link({ url: current.resultUrl, label: current.status === 'handed_off' ? 'Review it' : 'View it' }, 'aiw-btn aiw-btn--s');
            if (view && (current.status === 'completed' || current.status === 'handed_off')) { row.appendChild(view); }
            if (current.canUndo && actions.undo) {
                var undo = el('button', { type: 'button', class: 'aiw-btn aiw-btn--s', 'data-role': 'aiw-undo', text: 'Undo', onclick: function () {
                    undo.disabled = true;
                    actions.undo(current).then(function (outcome) {
                        if (outcome.error) { draw(current, outcome.error, true); return; }
                        // Undoing is a new action with its own preview and confirmation.
                        box.parentNode.insertBefore(UI.proposal(outcome.proposal, actions), box.nextSibling);
                    });
                } });
                row.appendChild(undo);
            }
            box.appendChild(row);
        }

        function edit(current, wording) {
            var fields = {};
            var form = el('form', { 'data-role': 'aiw-editor' }, wording.map(function (k) {
                var id = 'aiw-' + AIW.uuid();
                fields[k] = el(k === 'subject' ? 'input' : 'textarea', { id: id, class: 'aiw-field', rows: k === 'subject' ? null : 5 });
                fields[k].value = spec.args[k];
                return el('div', {}, [el('label', { class: 'aiw-label', for: id, text: WORDING[k] }), fields[k]]);
            }));
            var why = el('p', { class: 'aiw-error', role: 'alert' });
            var save = el('button', { type: 'submit', class: 'aiw-btn aiw-btn--s aiw-btn--primary', text: 'Update preview' });
            form.appendChild(why);
            form.appendChild(el('div', { class: 'aiw-actions' }, [save, el('button', { type: 'button', class: 'aiw-btn aiw-btn--s', text: 'Keep as it was', onclick: function () { draw(current); } })]));
            form.addEventListener('submit', function (e) {
                e.preventDefault();
                save.disabled = true;
                var args = Object.assign({}, spec.args);
                wording.forEach(function (k) { args[k] = fields[k].value; });
                actions.prepare(spec.tool, args).then(function (res) {
                    var next = res.body && res.body.proposal;
                    if (!res.ok || !next) { save.disabled = false; why.textContent = AIW.serverMessage(res) || 'That could not be prepared. Nothing was changed.'; return; }
                    // The replaced preview is cancelled first, so it can never also run.
                    actions.cancel(current).then(function (outcome) {
                        spec = { tool: spec.tool, args: args };
                        box.aiwProposal = next;
                        current = next;
                        draw(next, outcome.proposal ? null : 'The earlier preview could not be cancelled; do not confirm it elsewhere.', !outcome.proposal);
                    });
                }, function () { save.disabled = false; why.textContent = "We couldn't reach MotionGrove. Nothing was changed."; });
            });
            box.querySelector('.aiw-card__foot').replaceWith(form);
            fields[wording[0]].focus();
        }

        draw(p);
        box.aiwProposal = p;
        box.aiwDraw = function (current, note) { box.aiwProposal = current; draw(current, note); };
        return box;
    };

    UI.failure = function (title, body, onRetry) {
        var box = card('failure', title, [el('p', { text: body })]);
        box.setAttribute('role', 'alert');
        if (onRetry) {
            var b = el('button', { type: 'button', class: 'aiw-btn aiw-btn--s', 'data-role': 'aiw-retry', text: 'Try again', onclick: function () { b.disabled = true; onRetry(); } });
            box.appendChild(b);
        }
        return box;
    };
})();
