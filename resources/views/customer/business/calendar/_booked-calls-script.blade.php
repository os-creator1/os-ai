{{--
    The Booked calls panel's client script, emitted once per full page load by _frame.blade.php (never by a section
    swap, so it never re-runs).

    WHAT IT DOES
    - Tabs, search, call-type / team-member filters and "Show more" ask BookedCallsController for the matching page
      and swap in the HTML it renders (the same partials as the first paint). Search, counts, filters, ordering and the
      remaining count are decided in the database over the whole matching set; this script never filters or slices.
    - A row opens the detail drawer from the JSON the row carries. The drawer offers only the actions that row's `can`
      flags allow, and every action is one POST to the EXISTING appointment route (reschedule / cancel / complete /
      no-show) asked for as JSON, so the booking engine stays the only writer and its refusal is shown as-is.
    - "Show in calendar" is the one intended link into the grid: it navigates the grid to that call's week.
    - After a successful change it refreshes BOTH surfaces: the list (same tab and filters, same number of rows shown)
      and the grid (the current range re-requested through the section router).

    WHY THE GRID CANNOT MOVE THE LIST
    Stepping the grid swaps #calendar-content. The panel is not re-rendered by that swap: the section router calls
    BookedCalls.retain() just before it, which lifts the live panel out of the region, and BookedCalls.restore() right
    after, which puts that same element back in the new section's slot. Its tab, filters, search text, loaded rows,
    cursor and counts therefore survive untouched. Leaving the schedule tab drops it, so coming back reads fresh.

    The script sits in a verbatim block because it is JavaScript and Blade must not read it. Do not write that
    directive's name inside this comment: Blade pairs the first occurrence it finds with the closing one before it
    looks for comments, which swallows this comment's terminator and prints the whole script as page text.
--}}
@verbatim
<script>
    (function () {
        'use strict';

        if (window.BookedCalls) {
            return;
        }

        var retained = null;
        var scrollToGridAfterSwap = false;
        var drawer = null;
        var toastTimer = null;

        function esc(value) {
            return String(value === null || value === undefined ? '' : value)
                .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#39;');
        }

        function reducedMotion() {
            return window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        }

        function csrf() {
            var meta = document.querySelector('meta[name="csrf-token"]');

            return meta ? meta.getAttribute('content') : '';
        }

        function toast(message) {
            var el = document.createElement('div');

            clearTimeout(toastTimer);
            document.querySelectorAll('.bc-toast').forEach(function (old) { old.remove(); });
            el.className = 'bc-toast';
            el.setAttribute('role', 'status');
            el.textContent = message;
            document.body.appendChild(el);
            toastTimer = setTimeout(function () { el.remove(); }, 3600);
        }

        // ---------------------------------------------------------------
        // Panel
        // ---------------------------------------------------------------
        function bind(panel) {
            if (panel.__bc) {
                return panel.__bc;
            }

            var init = {};

            try {
                init = JSON.parse(panel.querySelector('[data-bc-init]').textContent);
            } catch (e) {
                init = {};
            }

            var list = panel.querySelector('[data-bc-list]');
            var footer = panel.querySelector('[data-bc-footer]');
            var state = {
                tab: init.tab || 'upcoming',
                q: '',
                type: 'all',
                staff: 'all',
                cursor: init.cursor || null,
                lastGroup: init.lastGroup || null,
                shown: init.shown || 0,
                counts: init.counts || {},
                staffOptions: init.staff || [],
                timezone: init.timezone || 'UTC',
                tzLabel: init.timezoneLabel || '',
                generation: 0,
                searchTimer: null
            };
            var api = { panel: panel, state: state, list: list, footer: footer };

            function query(extra) {
                var params = new URLSearchParams();

                params.set('tab', state.tab);

                if (state.q) { params.set('q', state.q); }
                if (state.type !== 'all') { params.set('type', state.type); }
                if (state.staff !== 'all') { params.set('staff', state.staff); }

                Object.keys(extra || {}).forEach(function (key) {
                    if (extra[key] !== null && extra[key] !== undefined && extra[key] !== '') {
                        params.set(key, extra[key]);
                    }
                });

                return params.toString();
            }

            function paintCounts() {
                panel.querySelectorAll('[data-bc-count]').forEach(function (el) {
                    var key = el.getAttribute('data-bc-count');

                    if (state.counts[key] !== undefined) {
                        el.textContent = state.counts[key];
                    }
                });

                var needs = panel.querySelector('[data-bc-tab][data-role="booked-calls-needs-outcome"]');

                if (needs) {
                    var n = state.counts.needs_outcome || 0;

                    needs.hidden = n < 1;
                    needs.querySelector('[data-bc-needs-count]').textContent = n;
                    needs.querySelector('[data-bc-needs-label]').textContent = 'past ' + (n === 1 ? 'call needs' : 'calls need') + ' an outcome';
                }

                syncUpcoming();
            }

            function paintTabs() {
                panel.querySelectorAll('.bc-seg [data-bc-tab]').forEach(function (button) {
                    var on = button.getAttribute('data-bc-tab') === state.tab;

                    button.classList.toggle('is-on', on);
                    button.setAttribute('aria-pressed', on ? 'true' : 'false');
                });
            }

            function showError(message, retry) {
                var box = document.createElement('div');

                box.className = 'bc-error';
                box.setAttribute('role', 'alert');
                box.innerHTML = esc(message) + ' <button type="button" class="bc-link" data-bc-retry>Try again</button>';
                list.innerHTML = '';
                list.appendChild(box);
                box.querySelector('[data-bc-retry]').addEventListener('click', retry);
            }

            // append=false replaces the list with the first `limit` matches; append=true continues after the cursor.
            function load(append, limit) {
                var ticket = ++state.generation;
                var extra = { limit: limit || null };

                if (append) {
                    extra.cursor = state.cursor;
                    extra.last_group = state.lastGroup;
                }

                list.classList.add('is-loading');
                list.setAttribute('aria-busy', 'true');

                return fetch(panel.getAttribute('data-endpoint') + '?' + query(extra), {
                    credentials: 'same-origin',
                    cache: 'no-store',
                    headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' }
                }).then(function (response) {
                    if (!response.ok) {
                        throw new Error('bad-status');
                    }

                    return response.json();
                }).then(function (data) {
                    if (ticket !== state.generation) {
                        return;
                    }

                    if (append) {
                        list.insertAdjacentHTML('beforeend', data.rows_html);
                    } else {
                        list.innerHTML = data.rows_html;
                    }

                    footer.innerHTML = data.footer_html;
                    state.cursor = data.next_cursor || null;
                    state.lastGroup = data.last_group || null;
                    state.shown = append ? state.shown + data.shown : data.shown;
                    state.counts = data.counts || state.counts;
                    paintCounts();
                    paintTabs();
                }).catch(function () {
                    if (ticket !== state.generation) {
                        return;
                    }

                    if (append) {
                        toast('Could not load more calls. Try again.');
                    } else {
                        showError('The calls could not be loaded.', function () { load(false, limit); });
                    }
                }).then(function () {
                    if (ticket === state.generation) {
                        list.classList.remove('is-loading');
                        list.removeAttribute('aria-busy');
                    }
                });
            }

            api.reload = function () { return load(false, null); };
            // After a change: the same tab and filters, and at least as many rows as were already on screen.
            api.refresh = function () { return load(false, Math.max(state.shown, 8)); };

            function setTab(tab) {
                state.tab = tab;
                state.cursor = null;
                state.lastGroup = null;
                paintTabs();
                api.reload();
            }

            panel.addEventListener('click', function (event) {
                var target = event.target;
                var tab = target.closest('[data-bc-tab]');

                if (tab) {
                    setTab(tab.getAttribute('data-bc-tab'));

                    return;
                }

                if (target.closest('[data-bc-more]')) {
                    load(true, null);

                    return;
                }

                if (target.closest('[data-bc-clear]')) {
                    state.q = '';
                    state.type = 'all';
                    state.staff = 'all';
                    panel.querySelector('[data-bc-q]').value = '';
                    panel.querySelector('[data-bc-type]').value = 'all';
                    panel.querySelector('[data-bc-staff]').value = 'all';
                    api.reload();

                    return;
                }

                if (target.closest('[data-bc-join]')) {
                    return; // a real link to the meeting
                }

                var row = target.closest('[data-role="booked-call"]');

                if (row) {
                    openDrawer(api, row);
                }
            });

            panel.querySelector('[data-bc-q]').addEventListener('input', function (event) {
                clearTimeout(state.searchTimer);
                state.q = event.target.value.trim();
                state.searchTimer = setTimeout(function () { api.reload(); }, 250);
            });

            panel.querySelector('[data-bc-type]').addEventListener('change', function (event) {
                state.type = event.target.value;
                api.reload();
            });

            panel.querySelector('[data-bc-staff]').addEventListener('change', function (event) {
                state.staff = event.target.value;
                api.reload();
            });

            panel.__bc = api;
            paintCounts();

            return api;
        }

        // The "N upcoming calls" link lives in the grid toolbar (swapped with the grid) but counts the panel's data.
        function syncUpcoming() {
            var panel = document.querySelector('[data-booked-calls]');

            if (!panel || !panel.__bc) {
                return;
            }

            var n = panel.__bc.state.counts.upcoming;

            if (n === undefined) {
                return;
            }

            document.querySelectorAll('[data-bc-upcoming-count]').forEach(function (el) { el.textContent = n; });
            document.querySelectorAll('[data-bc-upcoming-noun]').forEach(function (el) { el.textContent = n === 1 ? 'call' : 'calls'; });
        }

        function initAll() {
            document.querySelectorAll('[data-booked-calls]').forEach(bind);
            syncUpcoming();
        }

        function currentPanel() {
            var panel = document.querySelector('[data-booked-calls]');

            return panel ? bind(panel) : null;
        }

        // ---------------------------------------------------------------
        // Drawer
        // ---------------------------------------------------------------
        var CLOSE_ICON = '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M18 6 6 18M6 6l12 12"/></svg>';

        function focusables(root) {
            return Array.prototype.filter.call(
                root.querySelectorAll('a[href], button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])'),
                function (el) { return el.offsetParent !== null; }
            );
        }

        function closeDrawer() {
            if (!drawer) {
                return;
            }

            var opener = drawer.opener;

            drawer.scrim.remove();
            document.removeEventListener('keydown', drawer.onKey, true);
            document.body.style.overflow = drawer.bodyOverflow;
            drawer = null;

            if (opener && document.body.contains(opener)) {
                opener.focus();
            }
        }

        function openDrawer(api, row) {
            var call;

            try {
                call = JSON.parse(row.getAttribute('data-call'));
            } catch (e) {
                return;
            }

            closeDrawer();

            var scrim = document.createElement('div');

            scrim.className = 'bc-scrim';
            document.body.appendChild(scrim);

            drawer = {
                api: api,
                call: call,
                scrim: scrim,
                mode: 'view',
                busy: false,
                error: '',
                move: { staff: null, date: '', time: '', slots: null, loading: false, token: 0 },
                reason: '',
                opener: row.querySelector('[data-bc-open]') || document.activeElement,
                bodyOverflow: document.body.style.overflow
            };
            document.body.style.overflow = 'hidden';

            drawer.onKey = function (event) {
                if (event.key === 'Escape') {
                    event.preventDefault();
                    event.stopPropagation();
                    closeDrawer();

                    return;
                }

                if (event.key === 'Tab' && drawer) {
                    var items = focusables(drawer.scrim);

                    if (!items.length) {
                        return;
                    }

                    var first = items[0];
                    var last = items[items.length - 1];

                    if (event.shiftKey && document.activeElement === first) {
                        event.preventDefault();
                        last.focus();
                    } else if (!event.shiftKey && document.activeElement === last) {
                        event.preventDefault();
                        first.focus();
                    }
                }
            };
            document.addEventListener('keydown', drawer.onKey, true);

            scrim.addEventListener('mousedown', function (event) {
                if (event.target === scrim) {
                    closeDrawer();
                }
            });

            paintDrawer(true);
        }

        function kv(label, value) {
            return value ? '<dt>' + esc(label) + '</dt><dd>' + value + '</dd>' : '';
        }

        function paintDrawer(focusFirst) {
            var d = drawer;
            var c = d.call;
            var body = '';
            var foot = '';
            var contact = c.contact || {};
            var nameHtml = contact.url ? '<a href="' + esc(contact.url) + '">' + esc(contact.name) + '</a>' : esc(contact.name);

            body += '<div><span class="bc-pill is-' + esc(c.pill.tone) + '">' + esc(c.pill.label) + '</span></div>';

            if (d.error) {
                body += '<div class="bc-note is-danger" aria-live="assertive">' + esc(d.error) + '</div>';
            }

            body += '<dl class="bc-kv">'
                + kv('When', esc(c.date_label + ', ' + c.time + ' – ' + c.end_time + ' (' + c.minutes + ' min)'))
                + kv('Time zone', esc(d.api.state.tzLabel))
                + kv('Call type', esc(c.type.name) + ' · ' + esc(c.where))
                + kv('With', c.staff ? esc(c.staff.name) : '')
                + kv('Customer', nameHtml)
                + kv('Company', contact.company ? esc(contact.company) : '')
                + kv('Email', contact.email ? '<a href="mailto:' + esc(contact.email) + '">' + esc(contact.email) + '</a>' : '')
                + kv('Phone', contact.phone ? esc(contact.phone) : '')
                + kv('Rescheduled', c.reschedules ? esc(c.reschedules + (c.reschedules === 1 ? ' time' : ' times')) : '')
                + kv('Reason', c.status === 'cancelled' && c.reason ? esc(c.reason) : '')
                + '</dl>';

            if (d.mode === 'move') {
                body += moveSection();
                foot = '<div class="bc-right"><button type="button" class="bc-btn is-plain" data-bc-mode="view">Back</button>'
                    + '<button type="button" class="bc-btn" data-bc-save-move ' + (d.move.date && d.move.time && !d.busy ? '' : 'disabled') + '>Save new time</button></div>';
            } else if (d.mode === 'cancel') {
                body += '<div class="bc-note"><span><b>Cancel this call?</b> It moves to the Cancelled tab and can no longer be changed.</span></div>'
                    + '<label class="bc-field">Reason (optional)<input class="bc-inp" type="text" maxlength="255" data-bc-reason value="' + esc(d.reason) + '"></label>';
                foot = '<div class="bc-right"><button type="button" class="bc-btn is-plain" data-bc-mode="view">Keep call</button>'
                    + '<button type="button" class="bc-btn" data-bc-do-cancel ' + (d.busy ? 'disabled' : '') + '>Cancel call</button></div>';
            } else {
                var right = '';

                if (c.can.cancel) { right += '<button type="button" class="bc-btn is-plain" data-bc-mode="cancel">Cancel call</button>'; }
                if (c.can.reschedule) { right += '<button type="button" class="bc-btn is-ghost" data-bc-mode="move">Reschedule</button>'; }
                if (c.join_url) { right += '<a class="bc-btn" href="' + esc(c.join_url) + '" target="_blank" rel="noopener noreferrer">Join call</a>'; }
                if (c.can.outcome) {
                    right += '<button type="button" class="bc-btn is-ghost" data-bc-outcome="no_show" ' + (d.busy ? 'disabled' : '') + '>No-show</button>'
                        + '<button type="button" class="bc-btn" data-bc-outcome="complete" ' + (d.busy ? 'disabled' : '') + '>Completed</button>';
                }
                if (!right) { right = '<button type="button" class="bc-btn is-ghost" data-bc-close>Close</button>'; }

                body += '<p class="bc-sub"><a href="' + esc(c.urls.open) + '">Open the full appointment</a></p>';
                foot = '<button type="button" class="bc-link" data-bc-show>Show in calendar</button><div class="bc-right">' + right + '</div>';
            }

            d.scrim.innerHTML = '<aside class="bc-drawer" role="dialog" aria-modal="true" aria-labelledby="bc-drawer-title">'
                + '<header><div class="bc-grow"><span class="bc-eyebrow">Booked call</span><h2 id="bc-drawer-title" tabindex="-1">' + esc(contact.name) + '</h2></div>'
                + '<button type="button" class="bc-x" data-bc-close aria-label="Close">' + CLOSE_ICON + '</button></header>'
                + '<div class="bc-dc">' + body + '</div><footer>' + foot + '</footer></aside>';

            wireDrawer();

            if (focusFirst) {
                var title = d.scrim.querySelector('#bc-drawer-title');

                if (title) { title.focus(); }
            } else {
                var firstField = d.scrim.querySelector('[data-bc-reason], [data-bc-move-date]');

                if (firstField) { firstField.focus(); }
            }
        }

        function moveSection() {
            var d = drawer;
            var m = d.move;
            var staff = d.api.state.staffOptions;
            var chips = '';

            if (m.loading) {
                chips = '<p class="bc-sub">Finding free times…</p>';
            } else if (m.slots === null) {
                chips = '<p class="bc-sub">Pick a day to see free times.</p>';
            } else if (!m.slots.length) {
                chips = '<p class="bc-sub">No free times that day for this team member. Try another day or team member.</p>';
            } else {
                chips = '<div class="bc-pick" role="group" aria-label="Free times">' + m.slots.map(function (slot) {
                    return '<button type="button" data-bc-time="' + esc(slot.time) + '" aria-pressed="' + (m.time === slot.time ? 'true' : 'false') + '">' + esc(slot.label) + '</button>';
                }).join('') + '</div>';
            }

            return '<div class="bc-sec"><h3>Pick a new day and time</h3>'
                + '<label class="bc-field">Team member<select class="bc-inp" data-bc-move-staff>' + staff.map(function (member) {
                    return '<option value="' + esc(member.id) + '"' + (String(member.id) === String(m.staff) ? ' selected' : '') + '>' + esc(member.name) + '</option>';
                }).join('') + '</select></label>'
                + '<label class="bc-field">Day<input class="bc-inp" type="date" data-bc-move-date min="' + esc(todayLocal()) + '" value="' + esc(m.date) + '"></label>'
                + '<h3>Free times</h3>' + chips + '</div>';
        }

        function todayLocal() {
            try {
                return new Date().toLocaleDateString('en-CA', { timeZone: drawer.api.state.timezone });
            } catch (e) {
                return new Date().toISOString().slice(0, 10);
            }
        }

        function startMove() {
            var d = drawer;
            var staffIds = d.api.state.staffOptions.map(function (member) { return String(member.id); });
            var current = d.call.staff ? String(d.call.staff.id) : '';
            var today = todayLocal();

            d.mode = 'move';
            d.error = '';
            d.move = {
                staff: staffIds.indexOf(current) !== -1 ? current : (staffIds[0] || ''),
                date: d.call.date >= today ? d.call.date : today,
                time: '',
                slots: null,
                loading: false,
                token: 0
            };
            paintDrawer(false);
            loadSlots();
        }

        function loadSlots() {
            var d = drawer;
            var m = d.move;
            var ticket = ++m.token;

            m.time = '';

            if (!m.date || !m.staff) {
                m.slots = null;
                paintDrawer(false);

                return;
            }

            m.loading = true;
            paintDrawer(false);

            var params = new URLSearchParams({ booking_type_uid: d.call.type.uid, staff: m.staff, date: m.date });

            fetch(d.api.panel.getAttribute('data-slots-url') + '?' + params.toString(), {
                credentials: 'same-origin',
                cache: 'no-store',
                headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' }
            }).then(function (response) {
                if (!response.ok) {
                    throw new Error('bad-status');
                }

                return response.json();
            }).then(function (data) {
                if (drawer !== d || ticket !== m.token) { return; }

                m.slots = data.slots || [];
                m.loading = false;
                paintDrawer(false);
            }).catch(function () {
                if (drawer !== d || ticket !== m.token) { return; }

                m.slots = [];
                m.loading = false;
                d.error = 'Free times could not be loaded.';
                paintDrawer(false);
            });
        }

        function failureMessage(result) {
            var json = result.json || {};

            if (result.status === 419) {
                return 'Your session expired. Reload the page and try again.';
            }

            if (json.message && result.status !== 422) {
                return json.message;
            }

            if (json.errors) {
                var first = Object.keys(json.errors)[0];

                if (first && json.errors[first] && json.errors[first][0]) {
                    return json.errors[first][0];
                }
            }

            return json.message || 'The change could not be completed. Nothing was changed.';
        }

        // One POST to the existing appointment route. Success is reported only after the engine confirmed it.
        function act(url, data, afterMode) {
            var d = drawer;

            if (d.busy) {
                return;
            }

            var form = new FormData();

            Object.keys(data || {}).forEach(function (key) { form.append(key, data[key]); });
            form.append('_token', csrf());
            d.busy = true;
            d.error = '';
            paintDrawer(false);

            fetch(url, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf() },
                body: form
            }).then(function (response) {
                return response.json().catch(function () { return {}; }).then(function (json) {
                    return { ok: response.ok, status: response.status, json: json };
                });
            }).then(function (result) {
                if (drawer !== d) { return; }

                d.busy = false;

                if (!result.ok) {
                    d.error = failureMessage(result);
                    d.mode = afterMode || 'view';
                    paintDrawer(false);

                    return;
                }

                var api = d.api;

                closeDrawer();
                toast(result.json.message || 'Saved');
                refreshBoth(api);
            }).catch(function () {
                if (drawer !== d) { return; }

                d.busy = false;
                d.error = 'The change could not be completed. Check your connection — nothing was changed.';
                paintDrawer(false);
            });
        }

        // The list (same tab, filters and rows on screen) and the grid (its current range) both re-read.
        function refreshBoth(api) {
            api.refresh();

            if (window.CalendarSections && document.getElementById('calendar-grid')) {
                window.CalendarSections.navigate(window.location.href, 'replace');
            }
        }

        function showInCalendar() {
            var url = drawer.call.urls.calendar;

            closeDrawer();

            if (window.CalendarSections) {
                scrollToGridAfterSwap = true;
                window.CalendarSections.navigate(url, 'push');
            } else {
                window.location.assign(url);
            }
        }

        function wireDrawer() {
            var d = drawer;
            var root = d.scrim;

            root.querySelectorAll('[data-bc-close]').forEach(function (el) { el.addEventListener('click', closeDrawer); });

            root.querySelectorAll('[data-bc-mode]').forEach(function (el) {
                el.addEventListener('click', function () {
                    var mode = el.getAttribute('data-bc-mode');

                    d.error = '';

                    if (mode === 'move') {
                        startMove();

                        return;
                    }

                    d.mode = mode;
                    paintDrawer(false);
                });
            });

            var show = root.querySelector('[data-bc-show]');

            if (show) { show.addEventListener('click', showInCalendar); }

            var reason = root.querySelector('[data-bc-reason]');

            if (reason) { reason.addEventListener('input', function () { d.reason = reason.value; }); }

            var doCancel = root.querySelector('[data-bc-do-cancel]');

            if (doCancel) {
                doCancel.addEventListener('click', function () {
                    act(d.call.urls.cancel, d.reason ? { reason: d.reason } : {}, 'cancel');
                });
            }

            root.querySelectorAll('[data-bc-outcome]').forEach(function (el) {
                el.addEventListener('click', function () {
                    act(el.getAttribute('data-bc-outcome') === 'complete' ? d.call.urls.complete : d.call.urls.no_show, {}, 'view');
                });
            });

            var staff = root.querySelector('[data-bc-move-staff]');

            if (staff) {
                staff.addEventListener('change', function () { d.move.staff = staff.value; loadSlots(); });
            }

            var date = root.querySelector('[data-bc-move-date]');

            if (date) {
                date.addEventListener('change', function () { d.move.date = date.value; loadSlots(); });
            }

            root.querySelectorAll('[data-bc-time]').forEach(function (el) {
                el.addEventListener('click', function () {
                    d.move.time = el.getAttribute('data-bc-time');
                    paintDrawer(false);

                    var pressed = root.querySelector('[data-bc-time][aria-pressed="true"]');

                    if (pressed) { pressed.focus(); }
                });
            });

            var save = root.querySelector('[data-bc-save-move]');

            if (save) {
                save.addEventListener('click', function () {
                    act(d.call.urls.reschedule, { date: d.move.date, time: d.move.time, staff: d.move.staff }, 'move');
                });
            }
        }

        // ---------------------------------------------------------------
        // Section router seam (called by _scripts.blade.php around a swap)
        // ---------------------------------------------------------------
        window.BookedCalls = {
            // Just before #calendar-content is replaced: lift the live panel out so its element (and every bit of its
            // state) survives, but only when the incoming section is the same Location's schedule.
            retain: function (next) {
                retained = null;

                var live = document.querySelector('#calendar-content [data-booked-calls]');
                var incoming = next && next.querySelector ? next.querySelector('[data-booked-calls]') : null;

                if (!live || !incoming || live.getAttribute('data-location') !== incoming.getAttribute('data-location')) {
                    return;
                }

                retained = live.closest('[data-booked-calls-slot]');

                if (retained && retained.parentNode) {
                    retained.parentNode.removeChild(retained);
                }
            },
            // Right after the swap: put the SAME element back in the new section's slot.
            restore: function () {
                if (retained) {
                    var slot = document.querySelector('#calendar-content [data-booked-calls-slot]');

                    if (slot && slot.parentNode) {
                        slot.parentNode.replaceChild(retained, slot);
                    }

                    retained = null;
                }

                initAll();

                if (scrollToGridAfterSwap) {
                    scrollToGridAfterSwap = false;

                    var grid = document.getElementById('calendar-grid-wrap');

                    if (grid) {
                        grid.scrollIntoView({ block: 'start', behavior: reducedMotion() ? 'auto' : 'smooth' });
                    }
                }
            },
            refresh: function () {
                var api = currentPanel();

                if (api) { api.refresh(); }
            }
        };

        // "N upcoming calls ↓" jumps to the panel (works as a plain #anchor without the script).
        document.addEventListener('click', function (event) {
            var jump = event.target.closest ? event.target.closest('[data-bc-jump]') : null;
            var panel = document.getElementById('booked-calls');

            if (!jump || !panel || event.defaultPrevented) {
                return;
            }

            event.preventDefault();
            panel.scrollIntoView({ block: 'start', behavior: reducedMotion() ? 'auto' : 'smooth' });
            panel.setAttribute('tabindex', '-1');
            panel.focus({ preventScroll: true });
        });

        initAll();
    })();
</script>
@endverbatim
