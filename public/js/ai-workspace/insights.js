/*
 * AI Home — Business Intelligence. When that module is installed and on, its stored findings replace the
 * plain recommendation list. Its own routes decide who may see them: anything but a good answer leaves
 * the list Home already rendered exactly as it was. Nothing here is computed or generated in the browser.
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
        line.className = isError ? 'aiw-error' : 'aiw-muted';
        line.textContent = text;
    }

    function figure(label, value) {
        return value ? el('div', {}, [el('dt', { text: label }), el('dd', { text: value })]) : null;
    }

    function change(item, verb, body, done, buttons) {
        buttons.forEach(function (b) { b.disabled = true; });
        AIW.request(base + '/' + encodeURIComponent(item.id) + '/' + verb, { method: 'POST', body: body || {} }).then(function (res) {
            if (!res.ok) {
                buttons.forEach(function (b) { b.disabled = false; });
                note(AIW.serverMessage(res) || 'That could not be changed. Nothing happened.', true);
                return;
            }
            load(done);
        }, function () {
            buttons.forEach(function (b) { b.disabled = false; });
            note("We couldn't reach MotionGrove. Nothing was changed.", true);
        });
    }

    function card(item) {
        var buttons = [];
        function button(text, onclick) {
            var b = el('button', { type: 'button', class: 'btn btn-sm btn-link', text: text, onclick: onclick });
            buttons.push(b);
            return b;
        }
        var days = el('select', { class: 'form-select form-select-sm aiw-snooze', 'aria-label': 'Snooze for' },
            [[1, '1 day'], [3, '3 days'], [7, '1 week'], [30, '30 days']].map(function (d) { return el('option', { value: d[0], text: d[1] }); }));
        days.value = '7';
        var open = item.action && AIW.safeUrl(item.action.url);
        var detail = AIW.safeUrl(item.detail_url);
        var impact = item.impact || {};

        return el('li', { class: 'aiw-row aiw-insight', 'data-role': 'aiw-insight', 'data-severity': item.severity }, [
            el('div', { class: 'aiw-row__main' }, [
                el('span', { class: 'aiw-muted', text: [item.category_label, item.urgency, item.location].filter(Boolean).join(' · ') }),
                el('span', { class: 'aiw-row__title', text: item.headline || item.title }),
                el('span', { class: 'aiw-row__detail', text: item.explanation }),
                el('details', {}, [
                    el('summary', { text: 'Why this is suggested' }),
                    el('dl', { class: 'aiw-pairs' }, [
                        figure('Evidence', item.evidence && item.evidence.summary),
                        figure('Period', item.date_range && item.date_range.label),
                        figure('Estimated value', impact.amount),
                        figure('About that estimate', impact.assumption),
                        figure('What to expect', impact.expected),
                        figure('Confidence', item.confidence)
                    ]),
                    detail ? el('a', { href: detail, text: 'See the records' }) : null
                ]),
                el('div', { class: 'aiw-actions' }, [
                    open ? el('a', { class: 'btn btn-sm btn-primary', href: open, text: item.action.label || 'Open' }) : null,
                    el('button', { type: 'button', class: 'btn btn-sm btn-outline-secondary', 'data-ask-grove': 'Help me act on this: ' + (item.headline || item.title), text: 'Ask Grove' }),
                    button('Done', function () { change(item, 'resolve', {}, 'Marked as handled.', buttons); }),
                    button('Dismiss', function () { change(item, 'dismiss', {}, 'Dismissed.', buttons); }),
                    days,
                    button('Snooze', function () { change(item, 'snooze', { days: Number(days.value) }, 'Snoozed.', buttons); })
                ])
            ])
        ]);
    }

    function load(done) {
        return AIW.request(mount.getAttribute('data-insights-feed') + '?limit=5').then(function (res) {
            if (!res.ok || !res.body || !res.body.insights) { return false; }
            var heading = mount.querySelector('h2');
            mount.textContent = '';
            mount.appendChild(heading);
            mount.appendChild(res.body.insights.length
                ? el('ol', { class: 'aiw-list' }, res.body.insights.map(card))
                : el('p', { class: 'aiw-empty', text: 'Nothing needs your attention right now.' }));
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
            briefing.appendChild(el('ul', { class: 'aiw-bullets' }, lines.map(function (l) { return el('li', { text: l.text }); })));
            briefing.hidden = false;
        });
    });
})();

/* Agency AI Home: the question buttons narrow the client table that is already on the page. No request is made. */
(function () {
    'use strict';

    var root = document.querySelector('[data-role="ai-agency-home"]');
    if (!root) { return; }
    root.addEventListener('click', function (e) {
        var chip = e.target.closest ? e.target.closest('[data-client-filter]') : null;
        if (!chip) { return; }
        var key = chip.getAttribute('data-client-filter');
        var shown = 0;
        root.querySelectorAll('[data-client-filter]').forEach(function (b) { b.setAttribute('aria-pressed', b === chip ? 'true' : 'false'); });
        root.querySelectorAll('[data-role="ai-agency-clients"] tbody tr').forEach(function (row) {
            row.hidden = key !== 'all' && row.getAttribute('data-' + key) !== '1';
            if (!row.hidden) { shown++; }
        });
        root.querySelector('[data-role="ai-agency-none"]').hidden = shown > 0;
    });
})();
