/* Email & SMS snippets — shared helpers (no build step; plain browser JS). */
(function (w) {
    'use strict';

    var TOKEN = /\{\{\s*([^{}]{1,80}?)\s*\}\}/g;

    function esc(s) {
        return String(s).replace(/[&<>"']/g, function (c) { return ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c]; });
    }

    function debounce(fn, ms) {
        var t;
        return function () { var a = arguments, c = this; clearTimeout(t); t = setTimeout(function () { fn.apply(c, a); }, ms); };
    }

    function fallbackCopy(text) {
        var area = document.createElement('textarea');
        area.value = text; area.setAttribute('readonly', ''); area.style.cssText = 'position:fixed;opacity:0';
        document.body.appendChild(area); area.select();
        try { document.execCommand('copy'); } catch (e) {}
        document.body.removeChild(area);
    }

    /** Copies EXACTLY `text` (the variable's token). */
    function copy(text) {
        if (navigator.clipboard && navigator.clipboard.writeText) {
            return navigator.clipboard.writeText(text).catch(function () { fallbackCopy(text); });
        }
        fallbackCopy(text);
        return Promise.resolve();
    }

    /** Inserts `text` at the textarea's cursor (replacing a selection), keeping everything else, and fires `input`. */
    function insertAtCursor(el, text) {
        var start = el.selectionStart == null ? el.value.length : el.selectionStart;
        var end = el.selectionEnd == null ? el.value.length : el.selectionEnd;
        el.value = el.value.slice(0, start) + text + el.value.slice(end);
        el.focus();
        el.selectionStart = el.selectionEnd = start + text.length;
        el.dispatchEvent(new Event('input', { bubbles: true }));
    }

    /**
     * Highlights tokens (and, when `values` is given, the filled values) behind a transparent-background textarea.
     * The textarea's value stays plain text: nothing here ever adds markup to what is sent.
     * opts.classify(name) -> 'token' | 'missing' ; opts.values() -> array of strings to mark as filled.
     */
    function highlight(textarea, mirror, opts) {
        opts = opts || {};
        function paint() {
            var text = textarea.value, marks = [], m;
            TOKEN.lastIndex = 0;
            while ((m = TOKEN.exec(text))) {
                marks.push({ s: m.index, e: m.index + m[0].length, cls: opts.tokenClass ? opts.tokenClass(m[1]) : '' });
            }
            (opts.values ? opts.values() : []).forEach(function (v) {
                if (!v) { return; }
                var from = 0, at;
                while ((at = text.indexOf(v, from)) !== -1) {
                    var s = at, e = at + v.length;
                    if (!marks.some(function (k) { return s < k.e && e > k.s; })) { marks.push({ s: s, e: e, cls: 'is-filled' }); }
                    from = e;
                }
            });
            marks.sort(function (a, b) { return a.s - b.s; });
            var html = '', pos = 0;
            marks.forEach(function (k) {
                html += esc(text.slice(pos, k.s)) + '<mark class="' + k.cls + '">' + esc(text.slice(k.s, k.e)) + '</mark>';
                pos = k.e;
            });
            html += esc(text.slice(pos)) + '\n';
            mirror.innerHTML = html;
            mirror.scrollTop = textarea.scrollTop;
        }
        textarea.addEventListener('input', paint);
        textarea.addEventListener('scroll', function () { mirror.scrollTop = textarea.scrollTop; });
        paint();
        return paint;
    }

    /** Renders server segments as safe HTML: values yellow, unresolved amber. */
    function segmentsHtml(segments) {
        return (segments || []).map(function (s) {
            if (s.t === 'value') { return '<span class="is-filled">' + esc(s.v) + '</span>'; }
            if (s.t === 'missing') { return '<span class="is-missing">' + esc(s.v) + '</span>'; }
            return esc(s.v);
        }).join('');
    }

    /** Characters -> SMS parts (GSM-7: 160/153, otherwise UCS-2: 70/67). */
    function smsParts(text) {
        var gsm = /^[A-Za-z0-9 @£$¥èéùìòÇ\r\nØøÅåΔ_ΦΓΛΩΠΨΣΘΞÆæßÉ!"#¤%&'()*+,\-.\/:;<=>?¡ÄÖÑÜ§¿äöñüà^{}\\\[~\]|€]*$/.test(text);
        var len = text.length, single = gsm ? 160 : 70, multi = gsm ? 153 : 67;
        return { length: len, limit: single, parts: len === 0 ? 0 : (len <= single ? 1 : Math.ceil(len / multi)) };
    }

    function toast(msg) {
        var el = document.createElement('div');
        el.setAttribute('role', 'status');
        el.style.cssText = 'position:fixed;bottom:1.2rem;left:50%;transform:translateX(-50%);background:#1f1a17;color:#fff;padding:.5rem .9rem;border-radius:.6rem;font-size:.85rem;z-index:2000';
        el.textContent = msg; document.body.appendChild(el);
        setTimeout(function () { el.remove(); }, 1600);
    }

    w.MGSnippets = { esc: esc, debounce: debounce, copy: copy, insertAtCursor: insertAtCursor, highlight: highlight, segmentsHtml: segmentsHtml, smsParts: smsParts, toast: toast, TOKEN: TOKEN };
})(window);
