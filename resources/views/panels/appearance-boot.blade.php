{{--
    Light / Dark / Mocha / System appearance — resolved BEFORE the first paint.

    Included at the top of panels/styles.blade.php so every authenticated shell
    runs it synchronously in <head>. The saved preference comes from the server
    (users.appearance), never from browser storage, so a new tab, another device
    or a different person signing in on the same browser always gets the right
    theme and nothing is cached across sign-out. "dark" and "mocha" are already on
    <html> from the server; this script only resolves "system" (which only the
    browser knows), keeps it in step with the operating system, and exposes
    window.MGAppearance for the appearance pickers: set() applies a theme at once,
    choose() applies and saves it.
--}}
@php
    $appearancePreference = \App\Library\Appearance\Appearance::forUser(Auth::user());
    $appearanceSaveUrl = Auth::check() ? route('user.account.appearance') : null;
@endphp
<script data-role="appearance-boot">
(function () {
    var root = document.documentElement;
    var pref = @json($appearancePreference);
    var saveUrl = @json($appearanceSaveUrl);
    var values = ['light', 'dark', 'mocha', 'system'];
    var query = window.matchMedia ? window.matchMedia('(prefers-color-scheme: dark)') : null;
    var explicit = false;

    function emit(name, detail) {
        try { document.dispatchEvent(new CustomEvent(name, { detail: detail })); } catch (e) {}
    }

    // The Mocha stylesheets are only in the page for a Mocha user. Anyone else gets them here, once, in
    // the place panels/styles reserves for them; `done` runs when they are ready to paint.
    function loadMocha(done) {
        var anchor = document.querySelector('meta[name="mg-mocha-styles"]');
        if (!anchor || document.querySelector('link[data-mg-mocha]')) { done(); return; }
        var sheets = JSON.parse(anchor.getAttribute('content'));
        var waiting = sheets.length;
        var settle = function () { if (--waiting === 0) { done(); } };
        sheets.forEach(function (href) {
            var link = document.createElement('link');
            link.rel = 'stylesheet';
            link.href = href;
            link.setAttribute('data-mg-mocha', '');
            link.onload = link.onerror = settle;
            anchor.parentNode.insertBefore(link, anchor);
        });
    }

    function apply() {
        // An unset/light preference leaves the server-rendered shell untouched.
        if (pref === 'light' && !explicit) { return; }
        if (pref === 'mocha' && explicit) { loadMocha(paint); return; }
        paint();
    }

    // Reads the current choice, so a slow stylesheet can never paint over a newer selection.
    function paint() {
        var mocha = pref === 'mocha';
        var dark = mocha || pref === 'dark' || (pref === 'system' && !!query && query.matches);
        root.classList.toggle('dark-layout', dark);
        root.classList.toggle('mocha-layout', mocha);
        if (dark) { root.setAttribute('data-layout', 'dark-layout'); } else { root.removeAttribute('data-layout'); }
        root.setAttribute('data-mg', mocha ? 'mocha' : (dark ? 'dark' : 'light'));
        root.style.colorScheme = dark ? 'dark' : 'light';
        root.setAttribute('data-appearance', pref);
        emit('mg:appearance', { preference: pref, dark: dark });
    }

    function set(value) {
        if (values.indexOf(value) === -1) { return; }
        pref = value; explicit = true; apply();
    }

    // Saving. `wanted` is the person's last choice (what the screen shows), `confirmed` the last value the
    // server accepted. Saves are serialized: one request in flight at a time, and each follow-up sends only
    // the latest choice, so the server always ends on the last selection and an older response can never
    // overwrite or visually revert a newer one.
    var wanted = pref;
    var confirmed = pref;
    var uncertain = false;   // a request failed, so the server's value is not known for sure
    var inFlight = false;

    function say(text, isError) { emit('mg:appearance-status', { text: text, error: !!isError }); }

    function flush() {
        if (!saveUrl || inFlight || (wanted === confirmed && !uncertain)) { return; }
        var sending = wanted;
        var token = document.querySelector('meta[name="csrf-token"]');
        inFlight = true;
        say('Saving…', false);
        fetch(saveUrl, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-CSRF-TOKEN': token ? token.getAttribute('content') : ''
            },
            body: JSON.stringify({ appearance: sending })
        }).then(function (response) {
            if (!response.ok) { throw new Error('save failed'); }
            confirmed = sending;
            uncertain = false;
            inFlight = false;
            if (wanted === confirmed) { say('Saved.', false); } else { flush(); }
        }).catch(function () {
            inFlight = false;
            uncertain = true;
            // A newer choice is already waiting: it is what the account should end on.
            if (wanted !== sending) { flush(); return; }
            // The latest choice could not be saved: fall back to what the account has.
            wanted = confirmed;
            set(confirmed);
            say('Could not save your appearance. Showing your saved setting.', true);
        });
    }

    window.MGAppearance = {
        preference: function () { return pref; },
        isDark: function () { return root.classList.contains('dark-layout'); },
        set: set,
        preload: function () { loadMocha(function () {}); },
        choose: function (value) {
            if (values.indexOf(value) === -1) { return; }
            wanted = value;
            set(value);
            flush();
        }
    };

    // Charts read their colours from the tokens when they are built, so an
    // already-drawn ApexChart is refreshed in place when the appearance changes.
    document.addEventListener('mg:appearance', function () {
        try {
            var theme = window.PlatformTheme, registry = window.Apex && window.Apex._chartInstances;
            if (!theme || !registry) { return; }
            var axis = theme.chartAxis(), grid = theme.chartGrid();
            registry.forEach(function (entry) {
                var chart = entry && entry.chart, config = chart && chart.w && chart.w.config;
                if (!config) { return; }
                var yaxis = Array.isArray(config.yaxis) ? config.yaxis.map(function () { return { labels: { style: { colors: axis } } }; }) : { labels: { style: { colors: axis } } };
                chart.updateOptions({
                    chart: { foreColor: axis },
                    grid: { borderColor: grid },
                    xaxis: { labels: { style: { colors: axis } } },
                    yaxis: yaxis,
                    legend: { labels: { colors: axis } }
                }, false, false);
            });
        } catch (e) {}
    });

    if (query) {
        var onChange = function () { if (pref === 'system') { apply(); } };
        if (query.addEventListener) { query.addEventListener('change', onChange); } else if (query.addListener) { query.addListener(onChange); }
    }
    apply();
})();
</script>
{{-- Shell logos render a light and a dark <img> (components/branding-logo.blade.php, `adaptive`);
     the same html.dark-layout class that themes the page picks which one shows, so a theme switch is
     instant and needs no request. --}}
<style>.mg-logo-dark{display:none}html.dark-layout .mg-logo-light{display:none}html.dark-layout .mg-logo-dark{display:inline}</style>
