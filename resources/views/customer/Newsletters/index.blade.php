@extends('layouts/contentLayoutMaster')

{{-- Newsletters: the empty first screen and the populated list share this page. Styling lives in css/newsletters.css (scoped to .nl). --}}
@section('title', 'Newsletters')

@section('page-style')
    <link rel="stylesheet" href="{{ asset('css/newsletters.css') }}">
@endsection

@section('content')
    @php
        $icon = fn (string $n) => new \Illuminate\Support\HtmlString('<svg class="nl-i" aria-hidden="true"><use href="#nl-i-' . $n . '"/></svg>');
        // [label, pill modifier, row button label]
        $statusLabel = ['draft' => ['Draft', 'neutral', 'Open'], 'scheduled' => ['Scheduled', 'info', 'Open'], 'sending' => ['Sending', 'warn', 'View'], 'sent' => ['Sent', 'ok', 'View results'], 'failed' => ['Failed', 'bad', 'Review']];
        $tabs = ['draft' => 'Drafts', 'scheduled' => 'Scheduled', 'sending' => 'Sending', 'sent' => 'Sent', 'failed' => 'Failed'];
        $filterUrl = fn (?string $s) => $basePath . '?' . http_build_query(array_filter(['status' => $s, 'q' => $searchTerm ?: null]));
        $total = (int) ($counts['total'] ?? 0);
        $failedN = (int) ($counts['failed'] ?? 0);
        $fmt = function ($d, bool $time) use ($timezone) {
            if (! $d) { return null; }
            $d = $d->copy()->setTimezone($timezone);
            $date = $d->format($d->year === now($timezone)->year ? 'M j' : 'M j, Y');
            return $time ? $date . ' · ' . $d->format('g:i A') : $date;
        };
    @endphp

    <div class="nl" data-role="nl-page">
        @include('customer.Newsletters.partials.sprite')

        <div class="nl-head">
            <div class="nl-head__text">
                <h1>Newsletters</h1>
                <span class="nl-head__sub">Email your contacts: booking reminders, seasonal offers, updates.</span>
            </div>
            <a class="nl-btn nl-btn--primary" href="{{ $basePath }}/new" data-role="nl-new" data-nl-open-new>{{ $icon('plus') }}New newsletter</a>
        </div>

        @if ($total === 0)
            <section class="nl-card nl-empty" data-role="nl-empty">
                <div class="nl-empty__intro">
                    <span class="nl-empty__mark">{{ $icon('mail') }}</span>
                    <h2>Send your first newsletter</h2>
                    <span>Pick a style to start. You can switch later without losing your words.</span>
                </div>
                <div class="nl-styles">
                    <a class="nl-style" href="{{ $basePath }}/new?mode=simple" data-nl-open-new data-mode="simple">
                        <div class="nl-style__art">
                            <b>Hi Priya,</b>
                            <span class="nl-bar" style="width:92%"></span><span class="nl-bar" style="width:80%"></span><span class="nl-bar" style="width:60%"></span>
                            <span style="color:var(--nl-brand-ink);font-weight:700;text-decoration:underline">Check your date</span>
                        </div>
                        <span class="nl-style__row"><b>Simple email</b>{{ $icon('arrow') }}</span>
                        <span class="nl-style__desc">Looks like a personal note. Best for check-ins and offers.</span>
                    </a>
                    <a class="nl-style" href="{{ $basePath }}/new?mode=designed" data-nl-open-new data-mode="designed">
                        <div class="nl-style__art nl-style__art--designed">
                            <span style="height:44px;border-radius:8px;background:linear-gradient(135deg,#E8D3C4,#C9A48C);display:block"></span>
                            <span class="nl-bar" style="width:70%"></span>
                            <span style="display:flex;gap:6px"><span style="flex:1;height:22px;border-radius:6px;background:#EEE8E2"></span><span style="flex:1;height:22px;border-radius:6px;background:#EEE8E2"></span></span>
                            <span style="align-self:flex-start;height:16px;width:70px;border-radius:5px;background:var(--nl-brand)"></span>
                        </div>
                        <span class="nl-style__row"><b>Designed email</b>{{ $icon('arrow') }}</span>
                        <span class="nl-style__desc">Images, buttons, columns and your brand colours.</span>
                    </a>
                </div>
                <div class="nl-steps">
                    <div><span class="nl-steps__ic">{{ $icon('lines') }}</span><b>Write</b><span class="nl-muted">A personal note or a designed email</span></div>
                    <div><span class="nl-steps__ic">{{ $icon('people') }}</span><b>Pick who gets it</b><span class="nl-muted">Any contact list</span></div>
                    <div><span class="nl-steps__ic">{{ $icon('eye') }}</span><b>Send yourself a test</b><span class="nl-muted">See it in your own inbox</span></div>
                    <div><span class="nl-steps__ic">{{ $icon('send') }}</span><b>Send or schedule</b><span class="nl-muted">Now or at a set time</span></div>
                </div>
            </section>
        @else
            <div class="nl-tools">
                <nav class="nl-seg" aria-label="Filter newsletters">
                    <a href="{{ $filterUrl(null) }}" class="@if (! $activeFilter) is-on @endif">All <i>{{ $total }}</i></a>
                    @foreach ($tabs as $key => $label)
                        @continue($key === 'sending' && ($counts['sending'] ?? 0) === 0 && $activeFilter !== 'sending')
                        <a href="{{ $filterUrl($key) }}" class="@if ($activeFilter === $key) is-on @endif" data-filter="{{ $key }}">{{ $label }} <i @class(['is-bad' => $key === 'failed' && $failedN > 0])>{{ $counts[$key] ?? 0 }}</i></a>
                    @endforeach
                </nav>
                <span class="nl-tools__spacer"></span>
                <form method="GET" action="{{ $basePath }}" role="search" class="nl-search">
                    {{ $icon('search') }}
                    @if ($activeFilter)<input type="hidden" name="status" value="{{ $activeFilter }}">@endif
                    <input type="search" name="q" value="{{ $searchTerm }}" placeholder="Search newsletters" aria-label="Search newsletters">
                </form>
            </div>

            @if ($newsletters->isEmpty())
                <section class="nl-card nl-empty" data-role="nl-no-match">
                    <div class="nl-empty__intro"><h2>No newsletters match</h2><span>Try another filter or search.</span></div>
                    <a class="nl-btn nl-btn--secondary" href="{{ $basePath }}">Show all newsletters</a>
                </section>
            @else
                <section class="nl-card nl-table" aria-label="Newsletters">
                    @foreach ($newsletters as $n)
                        @php
                            [$label, $variant, $open] = $statusLabel[$n->status] ?? [ucfirst($n->status), 'neutral', 'Open'];
                            $audience = $n->contact_group_id ? ($lists[$n->contact_group_id]['name'] ?? '—') : 'No list chosen';
                            $whenLabel = $n->status === 'sent' ? 'Sent' : ($n->status === 'scheduled' ? 'Scheduled' : 'When');
                            $when = match ($n->status) {
                                'sent' => $fmt($n->sent_at, false),
                                'scheduled' => $fmt($n->scheduled_at, true),
                                'failed', 'sending' => $fmt($n->sent_at ?? $n->scheduled_at ?? $n->updated_at, false),
                                default => 'Not scheduled',
                            };
                            $out = $outcomes[$n->id] ?? null;
                            $sub = null; $subBad = false;
                            if ($n->status === 'sent' && $out) { $sub = $out['accepted'] . ' accepted'; }
                            elseif ($n->status === 'sending' && $out) { $sub = $out['accepted'] . ' accepted so far'; }
                            elseif ($n->status === 'failed') { $subBad = true; $sub = ! $hasSender ? 'Sender not connected' : (($out['failed'] ?? 0) > 0 ? $out['failed'] . ' failed' : 'Could not send'); }
                        @endphp
                        <div class="nl-row" data-role="nl-row" data-uid="{{ $n->uid }}" data-status="{{ $n->status }}">
                            <div class="nl-cell nl-cell--name">
                                <a href="{{ $basePath }}/{{ $n->uid }}">{{ $n->name }}</a>
                                <span class="nl-pill nl-pill--{{ $variant }}" data-role="nl-status">{{ $label }}</span>
                            </div>
                            <div class="nl-cell"><span class="nl-muted">Subject</span><span class="nl-cell__v nl-cell__v--clip" title="{{ $n->subject }}">{{ $n->subject !== '' ? $n->subject : '—' }}</span></div>
                            <div class="nl-cell"><span class="nl-muted">To</span><span class="nl-cell__v">{{ $audience }}</span></div>
                            <div class="nl-cell"><span class="nl-muted">{{ $whenLabel }}</span><span class="nl-cell__v">{{ $when ?? '—' }}</span>@if ($sub)<span class="nl-cell__sub @if ($subBad) is-bad @endif">{{ $sub }}</span>@endif</div>
                            <div class="nl-row__act">
                                <a href="{{ $basePath }}/{{ $n->uid }}" class="nl-btn nl-btn--secondary nl-btn--sm">{{ $open }}</a>
                                <details class="nl-menu">
                                    <summary class="nl-ib" aria-label="More actions for {{ $n->name }}">{{ $icon('dots') }}</summary>
                                    <div class="nl-menu__panel">
                                        <form method="POST" action="{{ $basePath }}/{{ $n->uid }}/duplicate">@csrf
                                            <button class="nl-menu__item" data-role="nl-duplicate" type="submit">{{ $icon('copy') }}Duplicate</button>
                                        </form>
                                    </div>
                                </details>
                            </div>
                        </div>
                    @endforeach
                </section>
                @if ($newsletters->hasPages())<div class="nl-pager">{{ $newsletters->links() }}</div>@endif
            @endif

            @if ($failedN > 0)
                <div class="nl-card nl-banner" role="status" data-role="nl-failed-banner">
                    {{ $icon('alert') }}
                    @if (! $hasSender)
                        <span>{{ $failedN === 1 ? 'One newsletter' : $failedN . ' newsletters' }} failed because no email account is connected. Connect one to send.</span>
                        <a class="nl-btn nl-btn--secondary nl-btn--sm" href="{{ $emailUrl }}">Connect email</a>
                    @else
                        <span>{{ $failedN === 1 ? 'One newsletter' : $failedN . ' newsletters' }} could not be sent. Open it to see what happened and retry.</span>
                    @endif
                </div>
            @endif
        @endif

        @include('customer.Newsletters.partials.new-dialog', ['static' => false, 'preselect' => 'simple'])
    </div>
@endsection

@section('page-script')
    <script>
    (function () {
        var dlg = document.getElementById('nl-new-dialog');
        if (!dlg || typeof dlg.showModal !== 'function') return; // the buttons stay plain links to /new
        var opener;
        function open(mode, from) {
            opener = from || null;
            var r = dlg.querySelector('input[name=mode][value=' + (mode === 'designed' ? 'designed' : 'simple') + ']');
            if (r) r.checked = true;
            dlg.showModal();
            var name = document.getElementById('nl-new-name'); if (name) name.focus();
        }
        document.querySelectorAll('[data-nl-open-new]').forEach(function (a) {
            a.addEventListener('click', function (e) { e.preventDefault(); open(a.getAttribute('data-mode'), a); });
        });
        dlg.querySelectorAll('[data-nl-close]').forEach(function (a) {
            a.addEventListener('click', function (e) { e.preventDefault(); dlg.close(); });
        });
        dlg.addEventListener('close', function () { if (opener) opener.focus(); });
        dlg.addEventListener('click', function (e) { if (e.target === dlg) dlg.close(); }); // click on the dimmed backdrop
        // Close any open row menu when clicking elsewhere.
        document.addEventListener('click', function (e) {
            document.querySelectorAll('.nl-menu[open]').forEach(function (m) { if (!m.contains(e.target)) m.removeAttribute('open'); });
        });
    })();
    </script>
@endsection
