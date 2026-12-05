@extends('layouts/contentLayoutMaster')

@section('title', $newsletter->name)
{{-- The name field below is the page's own <h1>, so the shell must not print a second title. --}}
@section('page-heading', 'own')

@section('page-style')
    <link rel="stylesheet" href="{{ asset('css/newsletters.css') }}">
@endsection

@section('content')
    @php
        $icon = fn (string $n) => new \Illuminate\Support\HtmlString('<svg class="nl-i" aria-hidden="true"><use href="#nl-i-' . $n . '"/></svg>');
        $statusLabel = ['draft' => 'Draft', 'scheduled' => 'Scheduled', 'sending' => 'Sending', 'sent' => 'Sent', 'failed' => 'Failed'][$newsletter->status] ?? ucfirst($newsletter->status);
        $variant = ['draft' => 'neutral', 'scheduled' => 'info', 'sending' => 'warn', 'sent' => 'ok', 'failed' => 'bad'][$newsletter->status] ?? 'neutral';
        $sender = $senders[0] ?? null;
        $listName = collect($lists)->firstWhere('id', $newsletter->contact_group_id)['name'] ?? null;
        $listCount = $newsletter->contact_group_id ? ($listCounts[$newsletter->contact_group_id] ?? 0) : null;
        $senderName = $sender ? trim((string) preg_replace('/\s*<[^>]*>\s*$/', '', $sender['label'])) : '';
        $senderName = $senderName !== '' ? $senderName : $businessName;
        $testHint = 'you@' . ($sender && preg_match('/@([^>\s]+)>?\s*$/', $sender['label'], $m) ? $m[1] : 'example.com');
    @endphp

    <div class="nl" data-role="nl-page" data-mode="{{ $newsletter->mode }}">
        @include('customer.Newsletters.partials.sprite')

        <div class="nl-editor-head">
            <a href="{{ $basePath }}" class="nl-ib" aria-label="Back to newsletters">{{ $icon('back') }}</a>
            <div class="nl-editor-head__title">
                <div class="nl-editor-head__line">
                    <h1 class="nl-h1"><input id="nl-name" class="nl-title" value="{{ $newsletter->name }}" maxlength="160" aria-label="Newsletter name" @disabled(! $editable)></h1>
                    @if ($editable)
                        <button class="nl-ib nl-ib--bare nl-ib--sm" type="button" aria-label="Rename" id="nl-rename">{{ $icon('pencil') }}</button>
                    @endif
                    <span class="nl-pill nl-pill--{{ $variant }}" data-role="nl-status">{{ $statusLabel }}</span>
                </div>
                <span class="nl-muted" data-role="nl-saved" id="nl-saved" role="status">@if ($editable)Saved @else{{ $statusLabel }}@endif</span>
            </div>
            @if ($editable)
                <button class="nl-btn nl-btn--secondary" id="nl-save-design" type="button">Save as template</button>
                <button class="nl-btn nl-btn--primary" id="nl-review" type="button" data-role="nl-review">Review &amp; send {{ $icon('arrow') }}</button>
            @endif
        </div>

        @if (! $editable)
            <div class="nl-card nl-frozen" data-role="nl-frozen">
                <p>This issue is <strong>{{ strtolower($statusLabel) }}</strong>. Its content was frozen when you confirmed it, so editing is locked.
                    @if ($newsletter->scheduled_at && $newsletter->status === 'scheduled')
                        It sends {{ $newsletter->scheduled_at->copy()->setTimezone($timezone)->format('M j, Y, g:i A') }} ({{ $timezone }}).
                    @endif
                </p>
                @if ($newsletter->scheduled_at && $newsletter->status === 'scheduled')
                    <form method="POST" action="{{ $basePath }}/{{ $newsletter->uid }}/unschedule">@csrf <button class="nl-btn nl-btn--secondary nl-btn--sm" data-role="nl-unschedule">Return to draft</button></form>
                @endif
            </div>
            @if ($outcomes)
                <div class="nl-card nl-outcomes" data-role="nl-outcomes">
                    <b>Send results</b>
                    <p class="nl-muted" style="margin:4px 0 0">“Accepted” means your email provider accepted the message for delivery. It is not a delivery, open or click report.</p>
                    <ul>
                        <li><strong data-outcome="accepted">{{ $outcomes['accepted'] }}</strong> accepted</li>
                        <li><strong data-outcome="pending">{{ $outcomes['pending'] }}</strong> waiting</li>
                        <li><strong data-outcome="failed">{{ $outcomes['failed'] }}</strong> failed</li>
                        <li><strong data-outcome="unconfirmed">{{ $outcomes['unconfirmed'] }}</strong> unconfirmed</li>
                        <li><strong data-outcome="skipped_suppressed">{{ $outcomes['skipped_suppressed'] }}</strong> skipped (unsubscribed)</li>
                        <li><strong data-outcome="skipped_invalid">{{ $outcomes['skipped_invalid'] }}</strong> skipped (no usable address)</li>
                    </ul>
                    @if ($outcomes['failed'] > 0 || $outcomes['pending'] > 0)
                        <form method="POST" action="{{ $basePath }}/{{ $newsletter->uid }}/retry" style="display:inline">@csrf <button class="nl-btn nl-btn--secondary nl-btn--sm" data-role="nl-retry">Retry unfinished</button></form>
                        <p class="nl-muted" style="margin:6px 0 0">Retrying never re-sends anyone who already received it.</p>
                    @endif
                </div>
            @endif
        @endif

        @if ($editable)
            {{-- Review before sending: opened by "Review & send", filled by the script below. --}}
            <section class="nl-card nl-review" id="nl-confirm" data-role="nl-confirm" hidden>
                <h3>Review before sending</h3>
                <dl id="nl-summary"></dl>
                <div class="nl-review__problems" id="nl-problems" role="alert"></div>
                <div class="nl-review__warn" id="nl-warnings" role="alert" data-role="nl-warnings"></div>
                <div class="nl-review__when">
                    <label for="nl-when-now"><input type="radio" name="nl-when" id="nl-when-now" value="now" checked>Send now</label>
                    <label for="nl-when-later"><input type="radio" name="nl-when" id="nl-when-later" value="schedule">Schedule ({{ $timezone }})</label>
                    <input type="datetime-local" class="nl-input nl-input--sm" id="nl-schedule-at" data-role="nl-schedule-at" aria-label="Send time">
                    <button class="nl-btn nl-btn--primary" id="nl-confirm-send" type="button" data-role="nl-confirm-send">Confirm</button>
                </div>
                <div class="nl-muted" id="nl-send-result" role="status"></div>
            </section>
        @endif

        <div class="nl-grid">
            <div class="nl-col" data-role="nl-controls">
                <span class="nl-zone">Editor · only you see this</span>

                <section class="nl-card" style="overflow:hidden" aria-label="Setup">
                    <div class="nl-card__head"><b>Setup</b><span class="nl-muted" id="nl-required" data-role="nl-required"></span></div>

                    <div class="nl-step" data-step="to">
                        <span class="nl-step__dot">{{ $icon('check') }}</span>
                        <span class="nl-step__key">To</span>
                        <span class="nl-step__val" data-step-value></span>
                        @if ($editable)<button type="button" class="nl-step__act" data-step-edit aria-expanded="false">Edit</button>@endif
                        <div class="nl-step__edit" hidden>
                            <div class="nl-field">
                                <label for="nl-list">Audience (contact list)</label>
                                <select class="nl-input nl-input--sm" id="nl-list" @disabled(! $editable) data-role="nl-list">
                                    <option value="">Choose a list…</option>
                                    @foreach ($lists as $l)<option value="{{ $l['id'] }}" data-count="{{ $listCounts[$l['id']] ?? 0 }}" @selected($newsletter->contact_group_id == $l['id'])>{{ $l['name'] }}</option>@endforeach
                                </select>
                            </div>
                        </div>
                    </div>

                    <div class="nl-step" data-step="from">
                        <span class="nl-step__dot">{{ $icon('check') }}</span>
                        <span class="nl-step__key">From</span>
                        <span class="nl-step__val" data-step-value></span>
                        @if ($editable && ! $sender)<a class="nl-step__act is-primary" href="{{ $emailUrl }}" data-role="nl-connect">Connect</a>@endif
                        @if ($editable && $sender)<button type="button" class="nl-step__act" data-step-edit aria-expanded="false">Edit</button>@endif
                        <div class="nl-step__edit" hidden>
                            <div class="nl-field">
                                <label for="nl-sender">Sender</label>
                                <select class="nl-input nl-input--sm" id="nl-sender" @disabled(! $editable)>
                                    @forelse ($senders as $s)<option value="{{ $s['id'] }}" data-label="{{ $s['label'] }}" @selected($newsletter->business_email_account_id == $s['id'])>{{ $s['label'] }}</option>@empty<option value="">No connected email account</option>@endforelse
                                </select>
                                @if ($sender && ! $sender['html'])<span class="nl-muted" style="color:#7A4A05">This account sends plain text only; designed layouts arrive as text.</span>@endif
                            </div>
                            <div class="nl-field">
                                <label for="nl-reply">Reply-to <small>· optional</small></label>
                                <input class="nl-input nl-input--sm" id="nl-reply" type="email" maxlength="254" value="{{ $newsletter->reply_to }}" @disabled(! $editable)>
                            </div>
                        </div>
                    </div>

                    <div class="nl-step" data-step="subject">
                        <span class="nl-step__dot">{{ $icon('check') }}</span>
                        <span class="nl-step__key">Subject</span>
                        <span class="nl-step__val" data-step-value></span>
                        @if ($editable)<button type="button" class="nl-step__act" data-step-edit aria-expanded="false">Edit</button>@endif
                        <div class="nl-step__edit" hidden>
                            <div class="nl-field">
                                <label for="nl-subject">Subject</label>
                                <input class="nl-input nl-input--sm" id="nl-subject" maxlength="200" value="{{ $newsletter->subject }}" @disabled(! $editable) data-role="nl-subject">
                            </div>
                            @if ($editable)<x-merge-field-picker :picker="$mergeFieldPicker" target="#nl-subject" />@endif
                        </div>
                    </div>

                    <div class="nl-step" data-step="preview">
                        <span class="nl-step__dot"></span>
                        <span class="nl-step__key">Preview text</span>
                        <span class="nl-step__val" data-step-value></span>
                        @if ($editable)<button type="button" class="nl-step__act" data-step-edit aria-expanded="false">Edit</button>@endif
                        <div class="nl-step__edit" hidden>
                            <div class="nl-field">
                                <label for="nl-preview-text">Preview text <small>· optional</small></label>
                                <input class="nl-input nl-input--sm" id="nl-preview-text" maxlength="200" value="{{ $newsletter->preview_text }}" @disabled(! $editable)>
                            </div>
                        </div>
                    </div>
                </section>

                <div id="nl-editor" data-role="nl-editor"></div>
            </div>

            <div class="nl-col" data-role="nl-subscriber">
                <span class="nl-zone nl-zone--sub">Preview · what subscribers receive</span>
                <div id="nl-preview"></div>

                @if ($editable)
                    <section class="nl-card nl-test" aria-label="Send a test">
                        {{ $icon('send') }}<b>Send a test</b>
                        <input class="nl-input nl-input--sm" id="nl-test-email" type="email" placeholder="{{ $testHint }}" aria-label="Test email address" data-role="nl-test-email">
                        <button class="nl-btn nl-btn--secondary nl-btn--xs" id="nl-test" type="button" data-role="nl-test">Send test</button>
                        <span class="nl-test__hint nl-muted">Only goes to this address. The newsletter stays a draft.</span>
                        <span class="nl-test__out" id="nl-test-result" role="status" data-role="nl-test-result"></span>
                    </section>
                @endif
            </div>
        </div>
    </div>
@endsection

@section('page-script')
    <script src="{{ asset('js/newsletters/email-editor.js') }}"></script>
    <script>
    (function () {
        var base = @json($basePath), uid = @json($newsletter->uid), csrf = @json(csrf_token());
        var editable = @json($editable);
        var el = function (id) { return document.getElementById(id); };
        var saveTimer, saved = el('nl-saved');
        var editor;

        function api(method, url, body) {
            return fetch(url, { method: method, credentials: 'same-origin', headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf }, body: body ? JSON.stringify(body) : undefined })
                .then(function (r) { return r.json().then(function (j) { return { ok: r.ok, status: r.status, body: j }; }); });
        }
        function meta() { return { subject: el('nl-subject').value, preview_text: el('nl-preview-text').value, contact_group_id: el('nl-list').value || null }; }
        function payload() {
            var s = el('nl-sender').value;
            return Object.assign({ name: el('nl-name').value, content: editor.getContent(), business_email_account_id: s ? Number(s) : null, reply_to: el('nl-reply').value }, meta(), { contact_group_id: el('nl-list').value ? Number(el('nl-list').value) : null });
        }
        function say(text) { if (saved) saved.textContent = text; }

        /* ---- Setup card: one summary line per step, with its real field behind "Edit" ---- */
        var steps = {};
        [].forEach.call(document.querySelectorAll('[data-step]'), function (row) { steps[row.getAttribute('data-step')] = row; });
        function paintStep(key, state, html) {
            var row = steps[key]; if (!row) return;
            row.classList.toggle('is-ok', state === 'ok'); row.classList.toggle('is-warn', state === 'warn');
            var dot = row.querySelector('.nl-step__dot use'), val = row.querySelector('[data-step-value]');
            if (dot) dot.setAttribute('href', state === 'warn' ? '#nl-i-alert' : '#nl-i-check');
            val.innerHTML = ''; val.appendChild(html);
        }
        function node(text, cls) { var s = document.createElement('span'); if (cls) s.className = cls; s.textContent = text; return s; }
        function paintSetup() {
            var list = el('nl-list'), opt = list.options[list.selectedIndex], sender = el('nl-sender'), sopt = sender.options[sender.selectedIndex];
            var to = document.createDocumentFragment(), from = document.createDocumentFragment(), subject = el('nl-subject').value.trim(), pv = el('nl-preview-text').value.trim();
            var n = 0;
            if (list.value) { to.appendChild(document.createTextNode(opt.textContent + ' ')); to.appendChild(node('· ' + opt.getAttribute('data-count') + ' contacts', 'nl-muted')); n++; paintStep('to', 'ok', to); }
            else { to.appendChild(node('Choose who receives it', 'is-warn')); paintStep('to', 'warn', to); }
            if (sender.value) { from.appendChild(document.createTextNode(sopt.getAttribute('data-label') || sopt.textContent)); n++; paintStep('from', 'ok', from); }
            else { from.appendChild(node('No email account connected', 'is-warn')); paintStep('from', 'warn', from); }
            var sub = document.createDocumentFragment();
            if (subject) { sub.appendChild(document.createTextNode(subject)); n++; paintStep('subject', 'ok', sub); }
            else { sub.appendChild(node('Add a subject', 'is-warn')); paintStep('subject', 'warn', sub); }
            var p = document.createDocumentFragment();
            p.appendChild(pv ? document.createTextNode(pv) : node('Optional · shows next to the subject', 'is-empty'));
            paintStep('preview', '', p);
            el('nl-required').textContent = n + ' of 3 required';
            // The "Choose a list" row needs a way in: open its editor when it is empty and there is something to choose.
        }
        [].forEach.call(document.querySelectorAll('[data-step-edit]'), function (b) {
            b.addEventListener('click', function () {
                var panel = b.parentNode.querySelector('.nl-step__edit'), show = panel.hidden;
                panel.hidden = !show; b.setAttribute('aria-expanded', String(show)); b.textContent = show ? 'Done' : 'Edit';
                if (show) { var f = panel.querySelector('input,select'); if (f) f.focus(); }
            });
        });
        var nameEl = el('nl-name');
        function sizeName() { nameEl.style.width = Math.max(10, nameEl.value.length + 2) + 'ch'; }
        sizeName(); nameEl.addEventListener('input', sizeName);
        var rename = el('nl-rename'); if (rename) rename.addEventListener('click', function () { el('nl-name').focus(); el('nl-name').select(); });

        // Saves are chained so two can never overlap, and save() always sends the CURRENT field values.
        var chain = Promise.resolve({ ok: true });
        function save() {
            if (!editable) return Promise.resolve({ ok: true });
            clearTimeout(saveTimer);
            var run = function () {
                say('Saving…');
                return api('PUT', base + '/' + uid, payload()).then(function (r) { say(r.ok ? 'Saved just now' : (r.body.message || 'Could not save')); return r; });
            };
            chain = chain.then(run, run);
            return chain;
        }
        function queueSave() {
            clearTimeout(saveTimer); say('Unsaved changes'); saveTimer = setTimeout(save, 800);
            // The review (recipient count, subject, sender) described the OLD content: make the owner look again.
            var panel = el('nl-confirm');
            if (panel && !panel.hidden) { panel.hidden = true; say('Unsaved changes — review again before sending'); }
        }

        editor = MGEmailEditor.mount(el('nl-editor'), {
            layout: 'newsletter', previewRoot: el('nl-preview'), senderName: @json($senderName),
            content: @json($newsletter->content), editable: editable, assets: @json($assets),
            renderUrl: base + '/render', convertUrl: base + '/' + uid + '/convert', csrf: csrf,
            getMeta: meta, onChange: queueSave, onModeChange: function () { el('nl-editor').closest('.nl').setAttribute('data-mode', editor.getContent().mode); queueSave(); }
        });
        paintSetup();

        ['nl-name', 'nl-subject', 'nl-preview-text', 'nl-list', 'nl-sender', 'nl-reply'].forEach(function (id) {
            el(id).addEventListener('input', function () { paintSetup(); queueSave(); editor.refresh(); });
        });
        if (!editable) return;

        el('nl-test').addEventListener('click', function () {
            var out = el('nl-test-result'); out.textContent = 'Sending…'; out.className = 'nl-test__out';
            // Never test older stored content while the screen shows newer edits: a failed save stops here.
            save().then(function (s) {
                if (!s.ok) { out.textContent = ((s.body && s.body.message) || 'Could not save your latest changes') + ' No test was sent.'; out.className = 'nl-test__out is-bad'; return null; }
                return api('POST', base + '/' + uid + '/test', { email: el('nl-test-email').value });
            }).then(function (r) {
                if (!r) return;
                var ok = r.ok && r.body.status === 'accepted';
                out.textContent = r.ok ? (ok ? 'Test accepted by your email provider. Newsletter is still a draft.' : 'Test failed: ' + r.body.detail) : r.body.message;
                out.className = 'nl-test__out ' + (ok ? 'is-ok' : 'is-bad');
            });
        });

        el('nl-save-design').addEventListener('click', function () {
            var name = prompt('Name this template'); if (!name) return;
            api('POST', base + '/designs', Object.assign({ name: name, content: editor.getContent() }, meta())).then(function (r) { say(r.ok ? 'Template saved' : (r.body.message || 'Could not save template')); });
        });

        el('nl-review').addEventListener('click', function () {
            save().then(function (sv) {
                if (!sv.ok) { el('nl-confirm').hidden = true; say(((sv.body && sv.body.message) || 'Could not save your latest changes') + ' Fix this before reviewing.'); return null; }
                return api('GET', base + '/' + uid + '/review');
            }).then(function (r) {
                if (!r) return;
                var b = r.body, s = el('nl-summary'); s.innerHTML = '';
                [['Subject', b.subject || '—'], ['Sender', b.sender || 'Not connected'], ['Reply-to', b.reply_to || '—'], ['Eligible recipients', String(b.eligible_recipients)]].forEach(function (row) {
                    var dt = document.createElement('dt'); dt.textContent = row[0];
                    var dd = document.createElement('dd'); dd.setAttribute('data-summary', row[0]); dd.textContent = row[1]; s.appendChild(dt); s.appendChild(dd);
                });
                el('nl-problems').textContent = (b.issues || []).join(' ');
                el('nl-warnings').textContent = (b.warnings || []).join(' ');
                el('nl-confirm').hidden = false;
                el('nl-confirm').scrollIntoView({ behavior: 'smooth', block: 'nearest' });
            });
        });

        el('nl-confirm-send').addEventListener('click', function () {
            var when = document.querySelector('input[name=nl-when]:checked').value, out = el('nl-send-result');
            // Flush any pending edit first; never freeze and send older saved values.
            out.textContent = 'Saving your latest changes…';
            save().then(function (s) {
                if (!s.ok) { out.textContent = (s.body && s.body.message) || 'Could not save your latest changes, so nothing was sent.'; return null; }
                return api('POST', base + '/' + uid + '/send', { when: when, scheduled_local: el('nl-schedule-at').value || null });
            }).then(function (r) {
                if (!r) return;
                out.textContent = r.ok ? (r.body.status === 'scheduled' && r.body.scheduled_at ? 'Scheduled for ' + r.body.scheduled_at : 'Sending started.') : r.body.message || 'Could not send.';
                if (r.ok) setTimeout(function () { location.reload(); }, 700);
            });
        });
    })();
    </script>
@endsection
