/*
 * AI Home — Business Intelligence. When that module is installed and on, its stored findings replace the
 * plain recommendation list. Its own routes decide who may see them: anything but a good answer leaves
 * the list Home already rendered exactly as it was. Whether something can be prepared is the server's
 * answer (action.proposal); nothing is decided or computed here.
 */
(function () {
    'use strict';

    var AIW = window.AIW;
    var mount = document.querySelector('[data-role="ai-home-recommendations"][data-insights-feed]');
    if (!AIW || !AIW.el || !mount) { return; }
    var el = AIW.el;
    var base = mount.getAttribute('data-insights-items');

    function note(text, isError) {
        var line = mount.querySelector('[data-role="aiw-insight-note"]');
        if (!line) {
            line = el('p', { 'data-role': 'aiw-insight-note', role: 'status' });
            mount.appendChild(line);
        }
        line.className = 'aiw-panel__body m-0 ' + (isError ? 'aiw-error' : 'aiw-muted');
        line.textContent = text;
    }

    function figure(label, value) {
        return value ? el('div', {}, [el('dt', { text: label }), el('dd', { text: value })]) : null;
    }

    function button(cls, text, onclick) { return el('button', { type: 'button', class: 'aiw-btn aiw-btn--s ' + cls, onclick: onclick }, [text]); }

    function change(item, verb, body, done, card) {
        var buttons = Array.prototype.slice.call(card.querySelectorAll('button'));
        buttons.forEach(function (b) { b.disabled = true; });
        var failed = function (why) { buttons.forEach(function (b) { b.disabled = false; }); note(why, true); };
        AIW.request(base + '/' + encodeURIComponent(item.id) + '/' + verb, { method: 'POST', body: body || {} }).then(function (res) {
            if (!res.ok) { failed(AIW.serverMessage(res) || 'That could not be changed. Nothing happened.'); return; }
            load(done);
        }, function () { failed("We couldn't reach MotionGrove. Nothing was changed."); });
    }

    /** Prepare through the engine: it builds the preview, checks permission and waits for confirmation. */
    function prepare(proposal, control, slot) {
        control.disabled = true;
        slot.textContent = '';
        slot.appendChild(el('span', { class: 'aiw-muted', role: 'status', text: 'Preparing…' }));
        var failed = function (why) { control.disabled = false; slot.textContent = ''; slot.appendChild(el('p', { class: 'aiw-error', role: 'alert', text: why })); };
        AIW.api.prepare(proposal.tool, proposal.args).then(function (res) {
            var preview = res.body && res.body.proposal;
            if (!res.ok || !preview) { failed(AIW.serverMessage(res) || 'That could not be prepared. Nothing was changed.'); return; }
            slot.textContent = '';
            slot.appendChild(AIW.ui.proposal(preview, AIW.api, proposal));
        }, function () { failed("We couldn't reach MotionGrove. Nothing was changed."); });
    }

    function affected(item, control, slot) {
        control.disabled = true;
        AIW.request(base + '/' + encodeURIComponent(item.id)).then(function (res) {
            var rows = (res.ok && res.body && res.body.affected_records) || [];
            slot.textContent = '';
            if (!rows.length) { slot.appendChild(el('p', { class: 'aiw-muted', text: res.ok ? 'No individual records to list.' : "The records couldn't be loaded." })); return; }
            slot.appendChild(el('ul', { class: 'aiw-records' }, rows.map(function (r) {
                var url = AIW.safeUrl(r.url);
                return el('li', {}, [url ? el('a', { href: url, text: r.label }) : el('span', { text: r.label })]);
            })));
        }, function () { control.disabled = false; });
    }

    function card(item, index) {
        var proposal = item.action && item.action.proposal;
        var open = item.action && AIW.safeUrl(item.action.url);
        var impact = item.impact || {};
        var prepared = el('div', { class: 'aiw-rec__prepared' });
        var who = el('div');
        var days = el('select', { class: 'aiw-field', 'aria-label': 'Snooze for', style: 'width:auto' },
            [[1, '1 day'], [3, '3 days'], [7, '1 week'], [30, '30 days']].map(function (d) { return el('option', { value: d[0], text: d[1] }); }));
        days.value = '7';
        var node;

        var first = null;
        if (proposal && AIW.api && AIW.api.prepare) {
            first = el('button', { type: 'button', class: 'aiw-btn aiw-btn--s aiw-btn--primary', 'data-role': 'aiw-prepare' }, [AIW.icon('spark'), proposal.label]);
            first.addEventListener('click', function () { prepare(proposal, first, prepared); });
        } else if (open) {
            first = el('a', { class: 'aiw-btn aiw-btn--s aiw-btn--primary', href: open, text: item.action.label || 'Open' });
        }
        var whoButton = button('', 'See who’s affected', function () { affected(item, whoButton, who); });

        node = el('li', { class: 'aiw-rec', 'data-role': 'aiw-insight', 'data-severity': item.severity }, [
            el('span', { class: 'aiw-rec__n', text: String(index + 1) }),
            el('div', {}, [
                el('span', { class: 'aiw-rec__meta', text: [item.category_label, item.urgency, item.location, impact.amount].filter(Boolean).join(' · ') }),
                el('span', { class: 'aiw-rec__title', text: item.headline || item.title }),
                el('p', { class: 'aiw-rec__detail', text: item.explanation }),
                el('details', {}, [
                    el('summary', { text: 'Evidence and options' }),
                    el('dl', { class: 'aiw-pairs' }, [
                        figure('Evidence', item.evidence && item.evidence.summary),
                        figure('Period', item.date_range && item.date_range.label),
                        figure(item.baseline ? item.baseline.label : '', item.baseline && item.baseline.value),
                        figure('Estimated value', impact.amount),
                        figure('About that estimate', impact.assumption),
                        figure('What to expect', impact.expected),
                        figure('Confidence', item.confidence)
                    ]),
                    el('div', { class: 'aiw-actions' }, [
                        whoButton,
                        button('', 'Mark as handled', function () { change(item, 'resolve', {}, 'Marked as handled.', node); }),
                        button('', 'Dismiss', function () { change(item, 'dismiss', {}, 'Dismissed.', node); }),
                        days,
                        button('', 'Snooze', function () { change(item, 'snooze', { days: Number(days.value) }, 'Snoozed.', node); })
                    ]),
                    who
                ]),
                el('div', { class: 'aiw-actions' }, [
                    first,
                    el('button', { type: 'button', class: 'aiw-btn aiw-btn--s aiw-btn--quiet', 'data-ask-grove': 'Help me act on this: ' + (item.headline || item.title), text: 'Ask about it' }),
                    button('aiw-btn--quiet', 'Not now', function () { change(item, 'snooze', { days: 1 }, 'Hidden until tomorrow.', node); })
                ]),
                prepared
            ])
        ]);
        return node;
    }

    function load(done) {
        return AIW.request(mount.getAttribute('data-insights-feed') + '?limit=5').then(function (res) {
            if (!res.ok || !res.body || !res.body.insights) { return false; }
            // No findings is not "nothing to do": Home's own list (approvals, attention) stays.
            if (!res.body.insights.length && !done) { return true; }
            var head = mount.firstElementChild;
            mount.textContent = '';
            mount.appendChild(head);
            mount.appendChild(res.body.insights.length
                ? el('ol', { class: 'aiw-list' }, res.body.insights.map(card))
                : el('p', { class: 'aiw-empty' }, [AIW.icon('check'), el('strong', { text: 'You’re all caught up' }), 'Nothing needs your attention right now.']));
            if (done) { note(done); }
            return true;
        }, function () { return false; });
    }

    load().then(function (used) {
        var briefing = document.querySelector('[data-role="ai-home-insight-briefing"]');
        if (!used || !briefing) { return; }
        AIW.request(mount.getAttribute('data-insights-briefing')).then(function (res) {
            var lines = (res.ok && res.body && res.body.lines) || [];
            if (!lines.length) { return; }
            // The server's own sentences, run together; only their figures are emphasised.
            var line = el('p');
            lines.forEach(function (l, i) {
                if (i) { line.appendChild(document.createTextNode(' ')); }
                String(l.text).split(/(\$?\d[\d,.]*)/).forEach(function (part, n) {
                    if (part) { line.appendChild(n % 2 ? el('b', { text: part }) : document.createTextNode(part)); }
                });
            });
            briefing.appendChild(line);
            briefing.hidden = false;
        });
    });
})();
