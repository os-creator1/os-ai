{{--
    The ONE Backlinks drawer. Opened from the Backlinks list and from the Business Home next step, both through
    `backlinks.show`, so they always show the same record. Escaped output only: the quote, page title and venue name are
    third-party text.
--}}
@php
    use App\Enums\Seo\SeoBacklinkStatus;
    use App\Enums\Seo\SeoBacklinkType;
    use App\Library\Seo\Backlinks\BacklinkPresenter;

    $e = (array) $item->evidence;
    $status = $item->status;
    $done = in_array($status, [SeoBacklinkStatus::Sent, SeoBacklinkStatus::Verified], true);
    $off = in_array($status, [SeoBacklinkStatus::Dismissed, SeoBacklinkStatus::Blocked], true);
    $isBroken = $item->type === SeoBacklinkType::BrokenLink;
    $request = $item->request;
    $closeUrl = route($routeBase . 'index', $params);
    $writeable = $canManage && ! $done && ! $off && $status !== SeoBacklinkStatus::Sending;
    $dest = $item->destination_url;
@endphp
<div class="bl-scrim" data-role="backlink-drawer" data-opportunity="{{ $item->uid }}">
    <a class="bl-scrim-close" href="{{ $closeUrl }}" aria-label="Close" tabindex="-1"></a>
    <aside class="bl-drawer" role="dialog" aria-modal="true" aria-label="Request to {{ $item->venue->name }}">
        <header>
            <div class="bl-grow">
                <span class="bl-eyebrow">{{ BacklinkPresenter::typeLabel($item) }}</span>
                <h2>{{ $isBroken && ! $done ? 'Fix the link at ' : 'Request to ' }}{{ $item->venue->name }}</h2>
            </div>
            <a class="bl-x" href="{{ $closeUrl }}" aria-label="Close" data-role="close-drawer">&times;</a>
        </header>

        <div class="bl-dc">
            @if($item->check_pending)
                <div class="bl-note" role="status" data-role="check-pending-note"><span><b>Couldn’t check the venue website. We will try again.</b>
                    @if($status === SeoBacklinkStatus::Verified && $item->verified_at) Last verified result: link found {{ $item->verified_at->format('M j, Y \a\t g:i A') }}.
                    @elseif($done) No link verified yet. Your request is still recorded.
                    @else What is shown below is from the last successful check.@endif</span></div>
            @endif

            @if($status === SeoBacklinkStatus::SendFailed && $request)
                <div class="bl-note bl-error" role="alert" data-role="send-failed"><span><b>This did not send.</b> Reason: {{ str_replace('_', ' ', (string) $request->failure_reason) }}. Your message is saved. You can change it and try again.</span></div>
            @endif

            @if($status === SeoBacklinkStatus::Sending)
                <div class="bl-note" role="status" data-role="sending"><span><b>Sending…</b> A teammate approved this just now. It will be sent once.</span></div>
            @endif

            @if($status === SeoBacklinkStatus::Verified)
                <section class="bl-calm" data-role="verified-banner"><div><h3>Link verified {{ $item->verified_at?->format('M j, Y') }}</h3>
                    <p class="bl-small">Request sent by {{ trim((string) $request?->approvedBy?->displayName()) ?: 'a teammate' }} on {{ $item->sent_at?->format('M j, Y \a\t g:i A') }}.</p></div></section>
                <dl class="bl-kv">
                    <dt>From</dt><dd><a class="bl-url" href="{{ $e['page_url'] ?? '#' }}" target="_blank" rel="noopener noreferrer nofollow">{{ $e['page_url'] ?? '' }}</a></dd>
                    <dt>Opens</dt><dd>{{ $item->verified_link_url }}</dd>
                    <dt>Verified</dt><dd>{{ $item->verified_at?->format('M j, Y \a\t g:i A') }}</dd>
                </dl>
            @elseif($status === SeoBacklinkStatus::Sent)
                <section class="bl-calm bl-wait" data-role="already-sent"><div><h3>Request already sent by {{ trim((string) $request?->approvedBy?->displayName()) ?: 'a teammate' }}</h3>
                    <p class="bl-small">{{ $item->sent_at?->format('M j, Y \a\t g:i A') }}. No link verified yet, so there is nothing to send again.
                        @if($request?->state === 'unconfirmed') The email provider did not confirm delivery; check your sent mail. @endif</p></div></section>
            @endif

            @if($status !== SeoBacklinkStatus::Verified)
                <section class="bl-sec" data-role="evidence">
                    <h3>What we found</h3>
                    <div><b>{{ $e['page_title'] ?? $item->venue->name }}</b><br>
                        <a class="bl-url" href="{{ $e['page_url'] ?? '#' }}" target="_blank" rel="noopener noreferrer nofollow" data-role="source-url">{{ $e['page_url'] ?? '' }}</a></div>
                    @if(($e['quote'] ?? '') !== '')
                        <div><span class="bl-small bl-muted">{{ $isBroken ? 'The link text on the page' : 'What the page says' }}</span>
                            <div class="bl-quote" data-role="quote">“{{ $e['quote'] }}”</div></div>
                    @endif
                    @if(($e['page_signal'] ?? '') !== '' && $item->type === SeoBacklinkType::PreferredVendor)
                        <div><span class="bl-small bl-muted">What the page is</span><div data-role="page-evidence">{{ $e['page_signal'] }}</div></div>
                    @endif
                    @if(! empty($e['relationship']))
                        <div><span class="bl-small bl-muted">Your history with this venue</span>
                            <ul style="margin:4px 0 0;padding-left:18px" data-role="relationship-evidence">@foreach(array_slice((array) $e['relationship'], 0, 3) as $line)<li>{{ $line }}</li>@endforeach</ul></div>
                    @endif
                    <dl class="bl-kv">
                        <dt>Checked</dt><dd data-role="checked-at">MotionGrove, {{ ($item->last_checked_at ?? $item->first_seen_at)?->format('M j, Y \a\t g:i A') }}</dd>
                        @if($isBroken)
                            <dt>Link goes to now</dt><dd>{{ $e['broken_target'] ?? '' }} <span class="bl-pill bl-warn">Page not found</span></dd>
                        @endif
                        @if($item->type === SeoBacklinkType::LostLink)
                            <dt>Used to open</dt><dd>{{ $e['previous_link'] ?? '' }}</dd>
                            @if(! empty($e['previous_verified_at']))<dt>Last verified</dt><dd>{{ \Illuminate\Support\Carbon::parse($e['previous_verified_at'])->format('M j, Y') }}</dd>@endif
                        @endif
                        <dt>{{ $isBroken ? 'Should open' : 'Link should open' }}</dt><dd data-role="destination">{{ $dest }}</dd>
                    </dl>
                    @if(($e['fix'] ?? '') !== '')<p class="bl-small" data-role="fix"><b>What to do:</b> {{ $e['fix'] }}</p>@endif
                </section>
            @endif

            @if($off)
                <p class="bl-muted">{{ $status === SeoBacklinkStatus::Blocked ? 'This venue won’t be suggested again.' : 'You dismissed this request. No email was sent.' }}</p>
            @elseif($done)
                <section class="bl-sec" data-role="sent-email"><h3>Email that was sent</h3>
                    <div class="bl-mail"><div class="bl-mh"><div><b>From:</b> {{ $fromEmail ?? 'your business email' }}</div><div><b>To:</b> {{ $request?->to_email }}</div><div><b>Subject:</b> {{ $request?->subject }}</div></div>
                        <div class="bl-mb">{{ $request?->body }}</div></div></section>
            @else
                <section class="bl-sec" data-role="recipient">
                    <h3>Who it goes to</h3>
                    @if($item->recipient_email)
                        <div class="bl-contact"><b>{{ $item->recipient_label ? \Illuminate\Support\Str::before($item->recipient_label, ' · ') : $item->recipient_email }}</b>
                            <span data-role="recipient-email">{{ $item->recipient_email }}</span>
                            <span class="bl-small bl-muted" data-role="recipient-how"><b>How we know:</b> {{ \Illuminate\Support\Str::afterLast((string) $item->recipient_label, ' · ') ?: 'saved contact' }}</span></div>
                    @else
                        <div class="bl-contact bl-none" data-role="no-recipient"><b>No verified recipient</b>
                            <span class="bl-small">We do not have a contact for this venue. Add one, or copy the message and send it yourself.</span>
                            @if($writeable)
                                <details>
                                    <summary class="bl-btn bl-ghost" style="display:inline-flex">Add contact</summary>
                                    <form method="POST" action="{{ route($routeBase . 'recipient', [...$params, $item->uid]) }}" class="bl-stack" style="margin-top:10px">
                                        @csrf
                                        <label class="bl-field">Contact name<input name="first_name" maxlength="100" autocomplete="off"></label>
                                        <label class="bl-field">Email address<input name="email" type="email" maxlength="191" required autocomplete="off"></label>
                                        <div class="bl-row" style="justify-content:flex-end"><button class="bl-btn" type="submit">Save contact</button></div>
                                    </form>
                                </details>
                            @endif
                        </div>
                    @endif
                </section>

                <form id="bl-draft-form" method="POST" action="{{ route($routeBase . 'approve', [...$params, $item->uid]) }}" data-role="draft-form">
                    @csrf
                    <section class="bl-sec">
                        <div><h3>Email</h3><p class="bl-small bl-muted">From {{ $fromEmail ?? 'your business email (not connected yet)' }}. Edit anything below.</p></div>
                        <label class="bl-field">Subject<input name="subject" id="bl-subject" maxlength="200" value="{{ old('subject', $item->draft_subject) }}" @disabled(! $writeable)></label>
                        <label class="bl-field">Message<textarea name="body" id="bl-body" rows="9" maxlength="5000" @disabled(! $writeable)>{{ old('body', $item->draft_body) }}</textarea></label>
                    </section>
                </form>
            @endif
        </div>

        <footer>
            @if($off && $canManage)
                <form method="POST" action="{{ route($routeBase . 'restore', [...$params, $item->uid]) }}" class="bl-right">@csrf<button class="bl-btn bl-ghost" type="submit">Undo</button></form>
            @elseif($done)
                <div class="bl-right"><a class="bl-btn bl-ghost" href="{{ $closeUrl }}">Close</a></div>
            @elseif($writeable)
                <button class="bl-link" type="submit" form="bl-draft-form" formaction="{{ route($routeBase . 'block-venue', [...$params, $item->uid]) }}" formnovalidate data-role="block-venue">Don’t suggest this venue again</button>
                <div class="bl-right">
                    <button class="bl-btn bl-plain" type="submit" form="bl-draft-form" formaction="{{ route($routeBase . 'dismiss', [...$params, $item->uid]) }}" formnovalidate data-role="dismiss">Dismiss</button>
                    @if($item->recipient_email)
                        <button class="bl-btn bl-ghost" type="submit" form="bl-draft-form" formaction="{{ route($routeBase . 'draft', [...$params, $item->uid]) }}" data-role="save-draft">Save draft</button>
                        <button class="bl-btn" type="submit" form="bl-draft-form" data-role="approve" @disabled($fromEmail === null)>Approve and send</button>
                    @else
                        <button class="bl-btn" type="button" data-role="copy-message" data-copy-from="#bl-subject,#bl-body">Copy message</button>
                    @endif
                </div>
            @else
                <div class="bl-right"><a class="bl-btn bl-ghost" href="{{ $closeUrl }}">Close</a></div>
            @endif
        </footer>
    </aside>
</div>

<script>
    (function () {
        var button = document.querySelector('[data-role="copy-message"]');
        if (button) {
            button.addEventListener('click', function () {
                var text = 'Subject: ' + document.getElementById('bl-subject').value + '\n\n' + document.getElementById('bl-body').value;
                var done = function () { button.textContent = 'Copied'; setTimeout(function () { button.textContent = 'Copy message'; }, 2000); };
                // Browser-only: copying changes no state on the server and never marks the request as sent.
                if (navigator.clipboard && navigator.clipboard.writeText) { navigator.clipboard.writeText(text).then(done, done); return; }
                var area = document.createElement('textarea'); area.value = text; document.body.appendChild(area); area.select();
                try { document.execCommand('copy'); } catch (err) {} document.body.removeChild(area); done();
            });
        }
        document.addEventListener('keydown', function (event) {
            if (event.key === 'Escape') { var close = document.querySelector('[data-role="close-drawer"]'); if (close) { window.location = close.href; } }
        });
    })();
</script>
