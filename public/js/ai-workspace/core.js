/*
 * AI workspace — shared helpers. Everything on screen is built from DOM nodes and textContent,
 * never HTML strings: nothing a model, a record or a customer wrote can become markup.
 */
(function () {
    'use strict';

    var AIW = window.AIW = window.AIW || {};
    var node = document.getElementById('aiw-config');
    AIW.config = node ? JSON.parse(node.textContent) : null;

    AIW.el = function (tag, attrs, children) {
        var n = document.createElement(tag);
        Object.keys(attrs || {}).forEach(function (k) {
            var v = attrs[k];
            if (v === null || v === undefined || v === false) { return; }
            if (k === 'text') { n.textContent = String(v); }
            else if (k === 'class') { n.className = v; }
            else if (k.indexOf('on') === 0) { n.addEventListener(k.slice(2), v); }
            else { n.setAttribute(k, v === true ? '' : String(v)); }
        });
        (children || []).forEach(function (c) {
            if (c === null || c === undefined || c === false) { return; }
            n.appendChild(typeof c === 'string' ? document.createTextNode(c) : c);
        });
        return n;
    };

    // Only this site's own pages. An OAuth button uses it too: the provider is reached through our own connect route.
    AIW.safeUrl = function (u) {
        if (typeof u !== 'string' || u === '') { return null; }
        try {
            var parsed = new URL(u, window.location.origin);
            var path = parsed.pathname + parsed.search + parsed.hash;
            // "/.//host" passes the origin check but would be read as another site.
            return parsed.origin === window.location.origin && path.indexOf('//') !== 0 ? path : null;
        } catch (e) { return null; }
    };

    AIW.csrf = function () {
        var m = document.querySelector('meta[name="csrf-token"]');
        return m ? m.getAttribute('content') : '';
    };

    /** Resolves {ok, status, body}; rejects only when the server could not be reached. */
    AIW.request = function (url, opts) {
        opts = opts || {};
        var headers = { 'Accept': 'application/json', 'X-CSRF-TOKEN': AIW.csrf(), 'X-Requested-With': 'XMLHttpRequest' };
        var body = opts.body;
        if (body && !(body instanceof FormData)) {
            headers['Content-Type'] = 'application/json';
            body = JSON.stringify(body);
        }
        return fetch(url, { method: opts.method || 'GET', credentials: 'same-origin', headers: headers, body: body, signal: opts.signal })
            .then(function (r) {
                return r.json().catch(function () { return null; }).then(function (json) {
                    return { ok: r.ok, status: r.status, body: json };
                });
            });
    };

    /** The server's own explanation, from either shape it uses: {error:{message}} or {message}. */
    AIW.serverMessage = function (res) {
        var b = (res && res.body) || {};
        return (b.error && b.error.message) || b.message || null;
    };

    AIW.uuid = function () {
        if (window.crypto && window.crypto.randomUUID) { return window.crypto.randomUUID(); }
        return 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, function (c) {
            var r = Math.random() * 16 | 0;
            return (c === 'x' ? r : (r & 0x3 | 0x8)).toString(16);
        });
    };

    /** A submit to one of the app's own CSRF-protected actions (switching Business). */
    AIW.post = function (url, fields) {
        var target = AIW.safeUrl(url);
        if (!target) { return; }
        var form = AIW.el('form', { method: 'POST', action: target });
        form.appendChild(AIW.el('input', { type: 'hidden', name: '_token', value: AIW.csrf() }));
        Object.keys(fields || {}).forEach(function (k) {
            form.appendChild(AIW.el('input', { type: 'hidden', name: k, value: fields[k] }));
        });
        document.body.appendChild(form);
        form.submit();
    };

    /** A modal built on <dialog>: focus is trapped and returned, Escape closes. */
    AIW.dialog = function (label, cls) {
        var d = AIW.el('dialog', { class: 'aiw-dialog ' + (cls || ''), 'aria-label': label });
        var opener = document.activeElement;
        document.body.appendChild(d);
        d.addEventListener('close', function () {
            d.remove();
            if (opener && document.contains(opener) && opener.focus) { opener.focus(); }
        });
        d.addEventListener('click', function (e) { if (e.target === d) { d.close(); } });
        return d;
    };
})();

/* One icon set, defined once in the page (ai-workspace/_icons.blade.php). Only fixed names are ever passed. */
window.AIW.icon = function (name) {
    'use strict';
    var ns = 'http://www.w3.org/2000/svg';
    var svg = document.createElementNS(ns, 'svg');
    var use = document.createElementNS(ns, 'use');
    svg.setAttribute('class', 'aiw-i');
    svg.setAttribute('aria-hidden', 'true');
    svg.setAttribute('focusable', 'false');
    use.setAttribute('href', '#aiw-i-' + name);
    svg.appendChild(use);
    return svg;
};
