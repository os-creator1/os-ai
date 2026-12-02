{{--
    Standalone chrome for a Free Tool (Booking check, review requests) and for the hub on the photo booth domain.
    Receives: $ft (App\Library\FreeTools\Context), $meta, $noindex, $analytics.
--}}
@include('free-tools._head', [
    'title' => $meta['title'],
    'description' => $meta['description'],
    'canonical' => $meta['canonical'],
    'noindex' => $noindex ?? true,
])
<body>
<div class="lp">
<header style="border-bottom:1px solid #EAE4DE;background:#F7F5F2"><div class="wrap" style="display:flex;align-items:center;gap:16px;min-height:68px">
    <span style="flex:1">@include('free-tools._brand', ['href' => rtrim((string) config('app.url'), '/').'/'])</span>
    @php([$backUrl, $backLabel] = $ft->back())
    <a href="{{ $backUrl }}" style="font-size:15px;font-weight:700;color:#8F3B35;text-decoration:none">{{ $backLabel }}</a>
</div></header>
<main id="main">
@yield('content')
</main>
<footer class="wrap foot"><span style="display:flex;align-items:center;gap:14px">@include('free-tools._brand', ['href' => rtrim((string) config('app.url'), '/').'/'])<span>© {{ date('Y') }} MotionGrove</span></span><span><a href="{{ rtrim((string) config('app.url'), '/') }}/privacy-policy">Privacy</a><a href="{{ rtrim((string) config('app.url'), '/') }}/terms-of-service">Terms</a></span></footer>
</div>
<script>
/* Browsers without :has() still show the chosen option: mirror the checked state onto the label. */
document.addEventListener('change', function (e) {
    var input = e.target;
    if (!input || input.type !== 'radio' && input.type !== 'checkbox') { return; }
    if (input.type === 'radio') {
        Array.prototype.forEach.call(document.querySelectorAll('input[type="radio"][name="' + input.name + '"]'), function (r) {
            if (r.parentNode) { r.parentNode.classList.toggle('on', r.checked); }
        });
    } else if (input.parentNode) {
        input.parentNode.classList.toggle('on', input.checked);
    }
});
</script>
@include('public.analytics._script', ['analytics' => $analytics ?? null])
</body>
</html>
