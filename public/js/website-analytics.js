/*
 * MotionGrove native website analytics (published pages only). First-party, no Google Analytics account needed.
 *
 * Reads the inert JSON block #mg-analytics-config (built server-side; never emitted for a preview/draft/editor render) and
 * reports four anonymous funnel events to MotionGrove's own collection endpoint:
 *   pageview       when the page is actually VISIBLE to a person (a prerender, prefetch or link-preview fetch never runs this)
 *   calendar_open  when the booking calendar is actually DISPLAYED (embedded on the page, or the standalone calendar page)
 *   form_open      when the embedded lead form is actually DISPLAYED
 *   form_inquiry   when the Forms thank-you page has announced a STORED submission (same verified, origin-checked signal the
 *                  conversion tracking uses); the server re-checks that the submission exists for this site's Business
 * A confirmed BOOKING is never reported from here: the server counts it after the appointment is stored. This script only
 * hands the booking form the anonymous context (mg_pk, mg_v, mg_s, mg_c) so the server can attribute it.
 *
 * Privacy: nothing is sent until consent allows (when the site's Tracking setting requires consent), never with Global Privacy
 * Control or Do Not Track, and never after the visitor declined. Only a random visitor id, a random visit id, the page path (no
 * query string), the referring HOST and an opaque campaign value are sent: no phone number, e-mail, name or IP is read.
 *
 * Attribution carried across routes/tabs by URL parameters on links to the booking calendar: mgp (site key), mgv, mgs, mgc.
 *
 * A photo booth domain's link to the platform's /book-demo carries NONE of those: only `mgt`, an opaque single-use token the
 * server minted for this visit (short-lived, scoped to /book-demo). The booking page redeems it once, only if it may collect
 * itself, and continues the visit under its own origin's storage. No visitor id, visit id or personal data is in any URL.
 */
(function () {
    'use strict';

    var CONSENT_KEY = 'mg_tracking_consent';
    var VISITOR_KEY = 'mg_vid';
    var SESSION_KEY = 'mg_sid';
    var SESSION_AT_KEY = 'mg_sid_at';
    var HANDOFF_KEY = 'mg_hs';
    var CAMPAIGN_KEY = 'mg_cid';
    var IDLE_MS = 30 * 60 * 1000;
    var HEX32 = /^[a-f0-9]{32}$/;
    var UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i;
    var BOOK_PATH = /\/book\/([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})(?:$|[\/?#])/i;

    var node = document.getElementById('mg-analytics-config');
    if (!node) { return; }
    var config;
    try { config = JSON.parse(node.textContent || ''); } catch (e) { return; }
    if (!config || typeof config !== 'object' || !config.key || !config.endpoint) { return; }

    // ---- never when the visitor opted out of tracking
    if (navigator.globalPrivacyControl === true || navigator.doNotTrack === '1' || window.doNotTrack === '1') { return; }

    var started = false;
    var pendingSteps = [];

    // Page-engagement steps (scroll depth, sections seen, time on page, form steps): a page calls
    // window.mgAnalytics.step('name'); the server accepts only names on its fixed list, once per visit. Steps asked for
    // before collection starts wait, and are dropped (never sent) if the visitor has not allowed collection.
    function step(name) {
        if (typeof name !== 'string' || !/^[a-z0-9_]{1,19}$/.test(name)) { return; }
        if (!started) { if (pendingSteps.indexOf(name) === -1) { pendingSteps.push(name); } return; }
        send('step', { n: name });
    }
    window.mgAnalytics = window.mgAnalytics || {};
    window.mgAnalytics.step = step;
    (window.mgPendingSteps || []).forEach(function (n) { step(n); });
    window.mgPendingSteps = [];
    var mem = {};

    function store(kind, key, value) {
        try {
            var area = kind === 'local' ? window.localStorage : window.sessionStorage;
            if (value === undefined) { return area.getItem(key); }
            area.setItem(key, value);
            return value;
        } catch (e) { /* storage blocked: memory only */ }
        if (value === undefined) { return mem[kind + key] || null; }
        mem[kind + key] = value;
        return value;
    }

    function randomHex() {
        var bytes = new Uint8Array(16);
        (window.crypto || window.msCrypto).getRandomValues(bytes);
        return Array.prototype.map.call(bytes, function (b) { return ('0' + b.toString(16)).slice(-2); }).join('');
    }

    function consent() { return store('local', CONSENT_KEY); }
    function allowed() {
        if (consent() === 'denied') { return false; }
        return !config.require_consent || consent() === 'granted';
    }

    // ---- URL handoff (another route or a new tab)
    var params;
    try { params = new URLSearchParams(window.location.search); } catch (e) { params = { get: function () { return null; } }; }
    function param(name, pattern) { var v = params.get(name); return v && pattern.test(v) ? v : null; }

    function visitorId() {
        // A validated handoff (from the originating site's own link) wins over whatever this origin already stored, so the
        // calendar page continues the SAME browser instead of counting a second one.
        var handed = param('mgv', HEX32);
        var v = store('local', VISITOR_KEY);
        if (handed) { v = handed; store('local', VISITOR_KEY, v); }
        else if (!HEX32.test(v || '')) { v = randomHex(); store('local', VISITOR_KEY, v); }
        return v;
    }

    function sessionId() {
        var s = store('session', SESSION_KEY);
        var at = parseInt(store('session', SESSION_AT_KEY) || '0', 10);
        var now = Date.now();
        var handed = param('mgs', HEX32);
        var fresh = false;
        // Arriving with a DIFFERENT campaign than the one this visit already carries is a new visit, so one visit never mixes two campaigns.
        var incoming = param('mgc', /^c[a-z0-9]{9}$/);
        var kept = store('session', CAMPAIGN_KEY);
        var switched = !!(incoming && incoming !== kept); // a campaign this visit does not already carry (different, or none until now) starts a new visit
        if (handed && store('session', HANDOFF_KEY) !== handed) {
            // First time this handoff is seen in this tab: it wins over unrelated storage. Reusing the SAME handoff URL later
            // (refresh, revisit) is not a new handoff, so that visit can expire like any other.
            s = handed; fresh = true; store('session', HANDOFF_KEY, handed);
        } else if (switched || !HEX32.test(s || '') || (now - at) > IDLE_MS) {
            s = randomHex(); fresh = true;
        }
        // A NEW visit (expired, or an adopted handoff) starts with no inherited campaign: only an incoming mgc (read by campaign()) can give it one.
        if (fresh) { store('session', CAMPAIGN_KEY, ''); }
        store('session', SESSION_KEY, s);
        store('session', SESSION_AT_KEY, String(now));
        return s;
    }

    function campaign() {
        var fromUrl = param('mgc', /^c[a-z0-9]{9}$/);
        if (fromUrl) { store('session', CAMPAIGN_KEY, fromUrl); return fromUrl; }
        var kept = store('session', CAMPAIGN_KEY);
        return kept && /^c[a-z0-9]{9}$/.test(kept) ? kept : null;
    }

    var announced = null; // the visit id this document has already reported a page view for
    var displayed = { calendar: null, form: false }; // funnel steps currently displayed on this document

    // A page left open past the idle limit starts a NEW visit on its next interaction: announce it with a page view first, so its
    // calendar open / form open / booking / inquiry always belongs to a counted visit with a resolvable source.
    function ensureVisit() {
        var s = sessionId();
        if (announced && announced !== s) {
            post('pageview', {});
            // The calendar / form is still on screen: the new visit is also one that displayed it.
            if (displayed.calendar) { post('calendar_open', { bt: displayed.calendar }); }
            if (displayed.form) { post('form_open', {}); }
        }
    }

    function send(kind, extra) {
        if (kind !== 'pageview') { ensureVisit(); }
        post(kind, extra);
    }

    // Landing-page campaign parameters (standard utm_*), sent with the page view only; the server normalises and caps them.
    function utmParams() {
        var out = {}, any = false;
        ['source', 'medium', 'campaign'].forEach(function (n) {
            var v = params.get('utm_' + n);
            if (v) { out[n] = String(v).slice(0, 120); any = true; }
        });
        return any ? out : null;
    }

    function post(kind, extra) {
        var body = {
            k: config.key, t: kind, v: visitorId(), s: sessionId(), e: randomHex(),
            p: window.location.pathname, r: document.referrer || '', c: campaign()
        };
        Object.keys(extra || {}).forEach(function (k) { body[k] = extra[k]; });
        if (kind === 'pageview') {
            announced = body.s;
            var utm = utmParams();
            if (utm) { body.u = utm; }
        }
        var json = JSON.stringify(body);
        try {
            fetch(config.endpoint, { method: 'POST', body: json, headers: { 'Content-Type': 'text/plain' }, mode: 'cors', credentials: 'omit', keepalive: true }).catch(function () {});
        } catch (e) {
            try { navigator.sendBeacon(config.endpoint, new Blob([json], { type: 'text/plain' })); } catch (e2) { /* ignore */ }
        }
    }

    // ---- links to the booking calendar carry the anonymous context to another route or tab
    var handoffToken = null; // minted for THIS page view once collection is allowed; null means links stay undecorated
    var handoffAt = 0;       // when it was minted: the server keeps a token 30 minutes, so it is renewed well before that
    var HANDOFF_RENEW_MS = 15 * 60 * 1000;

    // The visit this document is in is still live (not past the idle limit). Reading it never counts as visitor activity.
    function sessionLive() {
        var at = parseInt(store('session', SESSION_AT_KEY) || '0', 10);
        return HEX32.test(store('session', SESSION_KEY) || '') && (Date.now() - at) <= IDLE_MS;
    }

    function decorateHandoff(a, href) {
        var h = config.handoff;
        if (!h || !h.dest || ctaKey(href) !== ctaKey(h.dest)) { return false; }
        // A token belongs to the visit it was minted for: once that visit has gone idle the link must not carry it, so a
        // click hours later starts a new visit instead of being credited to the old one.
        if (handoffToken && !sessionLive()) { handoffToken = null; }
        var url;
        try { url = new URL(href, window.location.href); } catch (e) { return true; }
        if (handoffToken) { url.searchParams.set('mgt', handoffToken); } else { url.searchParams.delete('mgt'); }
        if (url.toString() !== a.href) { a.setAttribute('href', url.toString()); }
        return true;
    }

    // Ask the server for the opaque token (a text/plain simple request, like the beacons). Failure leaves links as they are.
    // `passive`: a background renewal is not visitor activity. It never starts or extends a visit (so an untouched page still
    // lets its visit expire) and it simply stops once the visit has gone idle.
    function mintHandoff(passive) {
        var h = config.handoff;
        if (config.mode !== 'platform' || !h || !h.issue || !h.dest) { return Promise.resolve(); }
        if (passive && !sessionLive()) { return Promise.resolve(); }
        try { if (new URL(h.dest, window.location.href).origin === window.location.origin) { return Promise.resolve(); } } catch (e) { return Promise.resolve(); }
        var body = JSON.stringify({ k: config.key, v: visitorId(), s: passive ? store('session', SESSION_KEY) : sessionId(), c: campaign(), d: h.scope });
        try {
            return fetch(h.issue, { method: 'POST', body: body, headers: { 'Content-Type': 'text/plain' }, mode: 'cors', credentials: 'omit' })
                .then(function (r) { return r.ok && r.status !== 204 ? r.json() : null; })
                .then(function (j) {
                    if (j && typeof j.t === 'string' && /^[A-Za-z0-9]{40}$/.test(j.t)) { handoffToken = j.t; handoffAt = Date.now(); decorateAll(); }
                })
                .catch(function () {});
        } catch (e) { return Promise.resolve(); /* no token: the booking still works, just unattributed */ }
    }

    // A token is single use and short lived, so a link used once (another tab, then again) or left on a long-open page must not
    // keep the old one: mint a fresh token after every use, and before the current one is old enough to expire.
    function renewHandoff(force, passive) {
        if (!config.handoff || !config.handoff.issue || !started) { return; }
        if (force || !handoffToken || Date.now() - handoffAt > HANDOFF_RENEW_MS) { mintHandoff(passive); }
    }

    function onHandoffUse(event) {
        var a = event.target && event.target.closest ? event.target.closest('a[href]') : null;
        var h = config.handoff;
        if (!a || !h || !h.dest || ctaKey(a.getAttribute('href') || '') !== ctaKey(h.dest)) { return; }
        if (handoffToken) {
            // The click proceeds with the token already on the link; the next use gets a new one as soon as it arrives.
            window.setTimeout(function () { renewHandoff(true); }, 0);
            return;
        }
        // No token for the CURRENT visit (an idle visitor returned, so this click began a new visit, or the first token is still
        // on its way). Wait briefly for one before leaving so the booking can be tied to this visit; never block for long.
        // A modified click or another target is left alone and just renews for the next use.
        if (event.defaultPrevented || event.button > 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey || (a.target && a.target !== '_self')) {
            window.setTimeout(function () { renewHandoff(true); }, 0);
            return;
        }
        event.preventDefault();
        var left = false;
        function leave() {
            if (left) { return; }
            left = true;
            decorate(a);
            window.location.assign(a.href);
        }
        var timer = window.setTimeout(leave, 1200);
        mintHandoff(false).then(function () { window.clearTimeout(timer); leave(); });
    }

    // The booking page: redeem the token (once) so this origin continues the visit the link came from.
    function redeemHandoff(done) {
        var token = param('mgt', /^[A-Za-z0-9]{40}$/);
        var h = config.handoff;
        if (!token || !h || !h.redeem) { done(); return; }
        function finish() {
            try {
                var clean = new URL(window.location.href);
                clean.searchParams.delete('mgt');
                window.history.replaceState(null, '', clean.pathname + clean.search + clean.hash);
                params = clean.searchParams;
            } catch (e) { /* leave the URL */ }
            done();
        }
        try {
            fetch(h.redeem, { method: 'POST', body: JSON.stringify({ k: config.key, t: token, d: h.scope }), headers: { 'Content-Type': 'text/plain' }, credentials: 'omit' })
                .then(function (r) { return r.ok && r.status !== 204 ? r.json() : null; })
                .then(function (j) {
                    if (j && HEX32.test(j.v || '') && HEX32.test(j.s || '')) {
                        store('local', VISITOR_KEY, j.v);
                        store('session', SESSION_KEY, j.s);
                        store('session', SESSION_AT_KEY, String(Date.now()));
                        store('session', HANDOFF_KEY, j.s);
                        store('session', CAMPAIGN_KEY, j.c && /^c[a-z0-9]{9}$/.test(j.c) ? j.c : '');
                    }
                    finish();
                })
                .catch(finish);
        } catch (e) { finish(); }
    }

    function decorate(a) {
        var href = a.getAttribute('href');
        if (href && decorateHandoff(a, href)) { return; }
        if (!href || !BOOK_PATH.test(href)) { return; }
        var url;
        try { url = new URL(href, window.location.href); } catch (e) { return; }
        if (!BOOK_PATH.test(url.pathname)) { return; }
        // Only MotionGrove's own calendar: this page's origin or the collection endpoint's origin, never a third-party scheduler.
        var own = [window.location.origin];
        try { own.push(new URL(config.endpoint, window.location.href).origin); } catch (e) { /* ignore */ }
        if (own.indexOf(url.origin) === -1) { return; }
        url.searchParams.set('mgp', config.key);
        url.searchParams.set('mgv', visitorId());
        url.searchParams.set('mgs', sessionId());
        var c = campaign();
        // The CURRENT visit's campaign only: a link decorated earlier must not keep a campaign the visit no longer has.
        if (c) { url.searchParams.set('mgc', c); } else { url.searchParams.delete('mgc'); }
        a.setAttribute('href', url.toString());
    }

    function decorateAll() { Array.prototype.forEach.call(document.querySelectorAll('a[href]'), decorate); }

    function onLinkIntent(event) {
        var el = event.target && event.target.closest ? event.target.closest('a[href]') : null;
        if (el) { decorate(el); }
    }

    // ---- the booking form gets the anonymous context so the SERVER can attribute the booking it stores
    function annotateBookingForm(form) {
        ensureVisit();
        var fields = { mg_pk: config.key, mg_v: visitorId(), mg_s: sessionId(), mg_c: campaign() || '' };
        Object.keys(fields).forEach(function (name) {
            var input = form.querySelector('input[type="hidden"][name="' + name + '"]');
            if (!input) { input = document.createElement('input'); input.type = 'hidden'; input.name = name; form.appendChild(input); }
            input.value = fields[name];
        });
    }

    // The platform's own /book-demo form posts to /book-demo (not /book/{uuid}); the server checks the booking type itself.
    function isDemoBookingForm(form) {
        if (config.mode !== 'platform') { return false; }
        try { return new URL(form.getAttribute('action') || '', window.location.href).pathname.replace(/\/+$/, '') === '/book-demo'; } catch (e) { return false; }
    }

    function onSubmit(event) {
        var form = event.target;
        if (form && form.tagName === 'FORM' && (/\/book\/[0-9a-f-]{36}/i.test(form.getAttribute('action') || '') || isDemoBookingForm(form))) { annotateBookingForm(form); }
    }

    // ---- platform marketing site: one "Book a demo" / sign-up click = one event (a fresh event id per click)
    function ctaKey(href) {
        try { var u = new URL(href, window.location.href); return u.origin + u.pathname.replace(/\/+$/, ''); } catch (e) { return null; }
    }

    function ctaKind(a) {
        var ctas = config.ctas;
        // Only real buttons (.btn) are calls to action: the Pricing links in the header and footer go to the same
        // address as "Get started" but are navigation, not a conversion click.
        if (!ctas || !a || !a.classList.contains('btn')) { return null; }
        var key = ctaKey(a.getAttribute('href') || '');
        if (!key) { return null; }
        var found = null;
        ['demo', 'signup'].forEach(function (kind) {
            (ctas[kind] || []).forEach(function (u) { if (!found && ctaKey(u) === key) { found = kind; } });
        });
        return found;
    }

    function onCtaClick(event) {
        if (config.mode !== 'platform') { return; }
        var a = event.target && event.target.closest ? event.target.closest('a[href]') : null;
        var kind = ctaKind(a);
        if (kind) { send('cta', { cta: kind }); }
    }

    // ---- display detection
    function whenDisplayed(el, callback) {
        if (!el) { return; }
        if (!('IntersectionObserver' in window)) { callback(); return; }
        var observer = new IntersectionObserver(function (entries) {
            entries.forEach(function (entry) {
                if (entry.isIntersecting && entry.intersectionRatio > 0) { observer.disconnect(); callback(); }
            });
        }, { threshold: 0.1 });
        observer.observe(el);
    }

    function bookingTypeOf(app) {
        try {
            var cfg = JSON.parse(app.getAttribute('data-config') || '{}');
            var m = BOOK_PATH.exec(String(cfg.storeUrl || ''));
            if (m) { return m[1]; }
        } catch (e) { /* ignore */ }
        return config.booking_type && UUID.test(config.booking_type) ? config.booking_type : null;
    }

    function watchCalendar() {
        var app = document.querySelector('[data-role="public-scheduler"]');
        if (!app) { return; }
        var type = bookingTypeOf(app);
        if (!type) { return; }
        whenDisplayed(app, function () { displayed.calendar = type; send('calendar_open', { bt: type }); });
    }

    function watchForm() {
        var frame = document.querySelector('iframe[data-mg-lead-form]');
        if (frame) { whenDisplayed(frame, function () { displayed.form = true; send('form_open'); }); }
    }

    // ---- a stored form submission announced by the Forms thank-you page (origin-, frame- and deployment-checked)
    var inquiriesSent = {};
    function leadFrame(event) {
        var frames = document.querySelectorAll('iframe[data-mg-lead-form]');
        for (var i = 0; i < frames.length; i++) { if (frames[i].contentWindow === event.source) { return frames[i]; } }
        return null;
    }
    window.addEventListener('message', function (event) {
        if (!started) { return; }
        var frame = leadFrame(event);
        if (!frame) { return; }
        var origin;
        try { origin = new URL(frame.src, window.location.href).origin; } catch (e) { return; }
        if (event.origin !== origin) { return; }
        var data = event.data;
        if (!data || typeof data !== 'object' || data.type !== 'motiongrove:lead_submitted' || data.version !== 1) { return; }
        if (typeof data.submission_uid !== 'string' || !UUID.test(data.submission_uid)) { return; }
        if (data.deployment_uid !== frame.getAttribute('data-deployment-uid')) { return; }
        var uid = data.submission_uid.toLowerCase();
        if (inquiriesSent[uid]) { return; }
        inquiriesSent[uid] = true;
        send('form_inquiry', { sub: uid });
    });

    // ---- start: only once the page is really visible and consent allows
    function begin() {
        if (started) { return; }
        started = true;
        send('pageview');
        pendingSteps.splice(0).forEach(function (n) { send('step', { n: n }); });
        mintHandoff();
        decorateAll();
        document.addEventListener('mousedown', onLinkIntent, true);
        document.addEventListener('touchstart', onLinkIntent, true);
        document.addEventListener('focusin', onLinkIntent, true);
        document.addEventListener('keydown', onLinkIntent, true);
        document.addEventListener('submit', onSubmit, true);
        document.addEventListener('click', onCtaClick, true);
        document.addEventListener('click', onHandoffUse, true);
        window.setInterval(function () { if (document.visibilityState === 'visible') { renewHandoff(false, true); } }, 60 * 1000);
        document.addEventListener('visibilitychange', function () { if (document.visibilityState === 'visible') { renewHandoff(false, true); } });
        watchCalendar();
        watchForm();
    }

    function whenVisible(callback) {
        if (document.prerendering) { document.addEventListener('prerenderingchange', function () { whenVisible(callback); }, { once: true }); return; }
        if (document.visibilityState === 'visible') { callback(); return; }
        document.addEventListener('visibilitychange', function handler() {
            if (document.visibilityState === 'visible') { document.removeEventListener('visibilitychange', handler); callback(); }
        });
    }

    function banner() {
        var bar = document.createElement('div');
        bar.setAttribute('role', 'dialog');
        bar.setAttribute('aria-label', 'Cookie preferences');
        bar.style.cssText = 'position:fixed;left:0;right:0;bottom:0;z-index:2147483000;display:flex;flex-wrap:wrap;gap:.75rem;align-items:center;justify-content:center;padding:.9rem 1rem;background:#fff;color:#222;border-top:1px solid #ddd;font:14px/1.4 system-ui,sans-serif;';
        var text = document.createElement('span');
        text.textContent = 'We use cookies to measure how this site performs and which ads bring enquiries.';
        function button(label, value) {
            var b = document.createElement('button');
            b.type = 'button';
            b.textContent = label;
            b.style.cssText = 'padding:.45rem .9rem;border:1px solid #222;border-radius:4px;background:' + (value === 'granted' ? '#222' : '#fff') + ';color:' + (value === 'granted' ? '#fff' : '#222') + ';cursor:pointer;font:inherit;';
            b.addEventListener('click', function () {
                store('local', CONSENT_KEY, value);
                bar.remove();
                window.dispatchEvent(new CustomEvent('mg:consent', { detail: value }));
            });
            return b;
        }
        bar.appendChild(text);
        bar.appendChild(button('Accept', 'granted'));
        bar.appendChild(button('Decline', 'denied'));
        document.body.appendChild(bar);
    }

    function init() {
        // Redeeming the handoff token is collection like any other: only when allowed, so a visitor who declined (or sent
        // Global Privacy Control, which stops this script above) is never linked to the visit on the other domain.
        function start() { whenVisible(function () { redeemHandoff(begin); }); }
        if (allowed()) { start(); return; }
        if (consent() === 'denied') { return; }
        // Consent required and not yet given: wait. The tracking loader shows the bar when it is on the page; otherwise we do.
        window.addEventListener('mg:consent', function (e) { if (e.detail === 'granted') { start(); } });
        if (config.own_banner && consent() === null) { banner(); }
    }

    if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', init); } else { init(); }
}());
