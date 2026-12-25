/*
 * AI workspace — the command bar (Ctrl+K / Cmd+K).
 *
 * Its list is the server's (only what this person may open here). Going somewhere, creating, switching
 * and searching never call a model; only choosing "Ask Grove" does.
 */
(function () {
    'use strict';

    var AIW = window.AIW;
    if (!AIW.config) { return; }
    var el = AIW.el;
    var cfg = AIW.config;
    var MAX_RECENT = 6;
    var mac = /Mac|iPhone|iPad/.test(navigator.platform || '');

    var data = null;
    var loading = null;
    var dialog = null;
    var parts = null;

    function load() {
        if (data) { return Promise.resolve(data); }
        if (!loading) {
            loading = AIW.request(cfg.commandsUrl).then(function (res) {
                if (!res.ok || !res.body) { throw new Error('commands'); }
                data = res.body;
                return AIW.capabilities ? AIW.capabilities() : [];
            }).then(function (capabilities) {
                // Registered actions that need no typing are prepared directly; the rest are started as a request.
                (capabilities || []).filter(function (c) { return c.kind === 'action'; }).forEach(function (c) {
                    data.commands.push({ id: 'action:' + c.key, group: 'Actions', label: c.title, words: c.description || '', ask: c.title });
                });
                return data;
            }).catch(function (e) { loading = null; throw e; });
        }
        return loading;
    }

    // ── recent: ids only, per person and per Business, in this browser. No record names are stored. ──
    function recentIds() {
        try { return JSON.parse(window.localStorage.getItem('aiw-recent:' + data.scope) || '[]'); } catch (e) { return []; }
    }
    function remember(id) {
        try {
            var list = [id].concat(recentIds().filter(function (x) { return x !== id; })).slice(0, MAX_RECENT);
            window.localStorage.setItem('aiw-recent:' + data.scope, JSON.stringify(list));
        } catch (e) { /* storage is optional */ }
    }

    function score(command, words) {
        var label = command.label.toLowerCase();
        var haystack = label + ' ' + command.group.toLowerCase() + ' ' + String(command.words || '').toLowerCase();
        var total = 0;
        for (var i = 0; i < words.length; i++) {
            if (haystack.indexOf(words[i]) === -1) { return 0; }
            total += label.indexOf(words[i]) === 0 ? 3 : (label.indexOf(words[i]) !== -1 ? 2 : 1);
        }
        return total;
    }

    // Records opened lately, in this browser only, per person and per Business: the title they could already see, and its own page.
    function opened() {
        try { return JSON.parse(window.localStorage.getItem('aiw-opened:' + cfg.scope) || '[]'); } catch (e) { return []; }
    }
    function rememberRecord(label, url, hint) {
        var safe = AIW.safeUrl(url);
        if (!safe || !label) { return; }
        try {
            var list = [{ label: String(label).slice(0, 80), url: safe, hint: hint || '' }].concat(opened().filter(function (r) { return r.url !== safe; })).slice(0, MAX_RECENT);
            window.localStorage.setItem('aiw-opened:' + cfg.scope, JSON.stringify(list));
        } catch (e) { /* storage is optional */ }
    }
    if (cfg.page && cfg.page.uid && cfg.page.label) { rememberRecord(cfg.page.label, window.location.pathname, cfg.page.type.replace('_', ' ')); }

    var conversations = [];
    function loadConversations() {
        if (!AIW.api) { return; }
        AIW.api.history().then(function (res) {
            conversations = ((res.ok && res.body && res.body.conversations) || []).slice(0, 4).map(function (c) { return { label: c.title, conversation: c.uid }; });
            if (dialog && data) { draw(); }
        }, function () { /* the rest of the list still works */ });
    }

    var ICONS = [[/inbox|conversation|message|repl/, 'msg'], [/calendar|appointment|booking/, 'cal'], [/pipeline|opportunit/, 'opp'], [/contact|client|people|team/, 'users'], [/automation|workflow/, 'auto'], [/website|page/, 'web'], [/seo|google|analytics|report|ads/, 'seo'], [/setting/, 'gear'], [/pay|invoice|contract|revenue|package|product/, 'dollar'], [/import|file|form|document/, 'file'], [/home/, 'home']];
    function iconFor(item, section) {
        if (section === 'Ask Grove' || section === 'On this page') { return 'spark'; }
        if (item.conversation) { return 'msg'; }
        if (section === 'Create') { return 'plus'; }
        var t = item.label.toLowerCase();
        for (var i = 0; i < ICONS.length; i++) { if (ICONS[i][0].test(t)) { return ICONS[i][1]; } }
        return 'right';
    }

    function run(item) {
        if (item.id) { remember(item.id); }
        if (item.record) { rememberRecord(item.label, item.url, item.hint); }
        dialog.close();
        if (item.conversation) { AIW.openConversation(item.conversation); return; }
        if (item.ask !== undefined) { AIW.ask(item.ask, { send: !!item.send, context: cfg.page }); return; }
        if (item.post) { AIW.post(item.post.url, item.post.fields); return; }
        var url = AIW.safeUrl(item.url);
        if (url) { window.location.assign(url); }
    }

    function build() {
        dialog = AIW.dialog('Search and commands', 'aiw-palette');
        var input = el('input', { type: 'search', class: 'aiw-palette__input', role: 'combobox', 'aria-expanded': 'true', 'aria-controls': 'aiw-palette-list', 'aria-autocomplete': 'list', 'aria-label': 'Search pages, people, settings and actions', placeholder: cfg.assistant ? 'Search, jump to a page, or ask Grove to do something' : 'Search or jump to a page', autocomplete: 'off', autofocus: true });
        var list = el('div', { id: 'aiw-palette-list', class: 'aiw-palette__list', role: 'listbox', 'aria-label': 'Results' });
        var status = el('p', { class: 'aiw-muted aiw-palette__status', role: 'status' });
        dialog.appendChild(input);
        dialog.appendChild(list);
        dialog.appendChild(status);
        dialog.appendChild(el('p', { class: 'aiw-palette__keys' }, [el('span', { text: '↑↓ to move · Enter to run · Esc to close' }), cfg.assistant ? el('span', { text: 'Type a request to ask the assistant' }) : null]));

        parts = { input: input, list: list, status: status, items: [], active: 0, records: [], timer: null, controller: null };

        input.addEventListener('input', function () { parts.records = []; draw(); search(); });
        input.addEventListener('keydown', function (e) {
            if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
                e.preventDefault();
                move(e.key === 'ArrowDown' ? 1 : -1);
            } else if (e.key === 'Enter' && !e.isComposing) {
                e.preventDefault();
                if (parts.items[parts.active]) { run(parts.items[parts.active]); }
            }
        });
        dialog.addEventListener('close', function () {
            if (parts.controller) { parts.controller.abort(); }
            window.clearTimeout(parts.timer);
            dialog = null;
        });
    }

    function move(step) {
        if (!parts.items.length) { return; }
        parts.active = (parts.active + step + parts.items.length) % parts.items.length;
        highlight();
    }

    function highlight() {
        var options = parts.list.querySelectorAll('[role="option"]');
        for (var i = 0; i < options.length; i++) {
            options[i].setAttribute('aria-selected', i === parts.active ? 'true' : 'false');
        }
        if (options[parts.active]) {
            parts.input.setAttribute('aria-activedescendant', options[parts.active].id);
            options[parts.active].scrollIntoView({ block: 'nearest' });
        } else {
            parts.input.removeAttribute('aria-activedescendant');
        }
    }

    function sections() {
        var q = parts.input.value.trim();
        if (!data) { return []; }
        if (q === '') {
            var byId = {};
            data.commands.forEach(function (c) { byId[c.id] = c; });
            var recent = recentIds().map(function (id) { return byId[id]; }).filter(Boolean);
            var out = [];
            if (cfg.assistant && cfg.page) { out.push(['On this page', cfg.page.prompts.map(function (p) { return { label: p, ask: p }; })]); }
            if (recent.length) { out.push(['Recently used', recent]); }
            var records = opened().map(function (r) { return { label: r.label, hint: r.hint, url: r.url }; });
            if (records.length) { out.push(['Recently opened', records]); }
            if (conversations.length) { out.push(['Recent conversations', conversations]); }
            var create = data.commands.filter(function (c) { return c.group === 'Create'; });
            var pages = data.commands.filter(function (c) { return c.group === 'Go to'; });
            var switches = data.commands.filter(function (c) { return c.group === 'Switch'; });
            if (create.length) { out.push(['Create', create]); }
            if (pages.length) { out.push(['Go to', pages]); }
            if (switches.length) { out.push(['Switch', switches.slice(0, 8)]); }
            return out;
        }

        var words = q.toLowerCase().split(/\s+/);
        var matched = data.commands.map(function (c) { return [score(c, words), c]; })
            .filter(function (m) { return m[0] > 0; })
            .sort(function (a, b) { return b[0] - a[0]; })
            .slice(0, 12).map(function (m) { return m[1]; });
        var result = [];
        var ask = data.assistant ? ['Ask Grove', [{ label: q, group: 'Ask Grove', ask: q, send: true }]] : null;
        // A sentence is a request; a word or two is usually a place or a person, so Ask goes last.
        if (ask && words.length > 3) { result.push(ask); ask = null; }
        if (matched.length) { result.push(['Commands', matched]); }
        var talks = conversations.filter(function (c) { return c.label.toLowerCase().indexOf(q.toLowerCase()) !== -1; });
        if (talks.length) { result.push(['Recent conversations', talks]); }
        parts.records.forEach(function (group) { result.push(group); });
        if (ask) { result.push(ask); }
        return result;
    }

    function draw() {
        parts.list.textContent = '';
        parts.items = [];
        sections().forEach(function (section) {
            var group = el('div', { role: 'group', 'aria-label': section[0] }, [el('p', { class: 'aiw-palette__group', 'aria-hidden': 'true', text: section[0] })]);
            section[1].forEach(function (item) {
                var index = parts.items.length;
                parts.items.push(item);
                group.appendChild(el('div', {
                    role: 'option', id: 'aiw-option-' + index, class: 'aiw-palette__item', 'aria-selected': 'false',
                    onclick: function () { run(item); },
                    onmousemove: function () { if (parts.active !== index) { parts.active = index; highlight(); } }
                }, [AIW.icon(iconFor(item, section[0])), el('span', { text: item.label }), el('small', { text: item.hint || (section[0] === 'Commands' || section[0] === 'Recently used' ? item.group || '' : '') })]));
            });
            parts.list.appendChild(group);
        });
        parts.active = 0;
        highlight();
    }

    var RECORD_GROUPS = { contacts: 'Contacts', opportunities: 'Opportunities', conversations: 'Conversations', documents: 'Payments & Contracts' };

    function search() {
        window.clearTimeout(parts.timer);
        if (parts.controller) { parts.controller.abort(); parts.controller = null; }
        var q = parts.input.value.trim();
        parts.status.textContent = '';
        if (!data || !data.search || q.length < 2) { return; }
        parts.timer = window.setTimeout(function () {
            var controller = parts.controller = new AbortController();
            parts.status.textContent = 'Searching…';
            AIW.request(data.search + '?q=' + encodeURIComponent(q), { signal: controller.signal }).then(function (res) {
                if (!dialog || parts.input.value.trim() !== q) { return; }
                parts.status.textContent = res.ok ? '' : 'Records could not be searched.';
                var results = (res.ok && res.body && res.body.results) || {};
                parts.records = Object.keys(RECORD_GROUPS).filter(function (k) { return results[k] && results[k].length; }).map(function (k) {
                    return [RECORD_GROUPS[k], results[k].map(function (r) { return { label: r.title, hint: r.subtitle, url: r.url, record: true }; })];
                });
                draw();
            }, function (e) {
                if (e && e.name !== 'AbortError' && dialog) { parts.status.textContent = 'Records could not be searched.'; }
            });
        }, 250);
    }

    function open(prefill) {
        if (dialog) { return; }
        build();
        dialog.showModal();
        parts.input.value = typeof prefill === 'string' ? prefill : '';
        loadConversations();
        parts.input.focus();
        parts.status.textContent = data ? '' : 'Loading…';
        draw();
        load().then(function () {
            if (!dialog) { return; }
            parts.status.textContent = '';
            draw();
            search();
        }, function () {
            if (!dialog) { return; }
            parts.status.textContent = "Commands couldn't be loaded. Close this and try again.";
        });
    }

    AIW.commandBar = { open: open };

    document.addEventListener('keydown', function (e) {
        // An editor that already uses Ctrl/Cmd+K (to insert a link) keeps it.
        if (e.defaultPrevented || e.altKey || e.shiftKey || !(e.ctrlKey || e.metaKey) || String(e.key).toLowerCase() !== 'k') { return; }
        if (e.target && e.target.isContentEditable) { return; }
        e.preventDefault();
        if (dialog) { dialog.close(); } else { open(); }
    });

    // The workspace frame's own controls (the design's sidebar, phone header and tabs).
    function menu(force) {
        var side = document.getElementById('aiw-side');
        if (!side) { return; }
        var on = typeof force === 'boolean' ? force : !side.classList.contains('is-open');
        side.classList.toggle('is-open', on);
        var scrim = document.querySelector('.aiw-scrim');
        if (scrim) { scrim.hidden = !on; }
        var toggle = document.querySelector('.aiw-mtop [data-aiw-menu]');
        if (toggle) { toggle.setAttribute('aria-expanded', on ? 'true' : 'false'); }
        if (on) { side.querySelector('a, button').focus(); }
    }

    document.addEventListener('click', function (e) {
        if (!e.target.closest) { return; }
        if (e.target.closest('[data-command-bar-open], [data-aiw-palette]')) { open(); }
        if (e.target.closest('[data-aiw-switch]')) { menu(false); open('switch'); }
        if (e.target.closest('[data-aiw-menu]')) { menu(); }
        if (e.target.closest('[data-aiw-new]')) { menu(false); if (AIW.newChat) { AIW.newChat(); } }
        if (e.target.closest('.aiw-side [data-open-conversation]')) { menu(false); }
    });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape') { menu(false); } });

    if (mac) {
        var kbd = document.querySelector('[data-role="aiw-kbd"]');
        if (kbd) { kbd.textContent = '⌘K'; }
    }
})();
