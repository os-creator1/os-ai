@extends('layouts/contentLayoutMaster')

@section('title', $newsletter->name)

@section('content')
    @php
        $statusLabel = ['draft' => 'Draft', 'scheduled' => 'Scheduled', 'sending' => 'Sending', 'sent' => 'Sent', 'failed' => 'Failed'][$newsletter->status] ?? ucfirst($newsletter->status);
        $variant = ['draft' => 'neutral', 'scheduled' => 'warning', 'sending' => 'warning', 'sent' => 'success', 'failed' => 'danger'][$newsletter->status] ?? 'neutral';
        $sender = $senders[0] ?? null;
    @endphp

    <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
        <a href="{{ $basePath }}" class="btn btn-sm btn-outline-secondary">← Newsletters</a>
        <input id="nl-name" class="form-control form-control-sm" style="max-width:22rem" value="{{ $newsletter->name }}" maxlength="160" aria-label="Newsletter name" @disabled(! $editable)>
        <x-badge variant="{{ $variant }}" data-role="nl-status">{{ $statusLabel }}</x-badge>
        <span class="small text-muted ms-auto" data-role="nl-saved" role="status"></span>
        @if ($editable)
            <button class="btn btn-sm btn-outline-secondary" id="nl-save-design" type="button">Save as design</button>
            <button class="btn btn-sm btn-primary" id="nl-review" type="button" data-role="nl-review">Review &amp; send</button>
        @endif
    </div>

    @if (! $editable)
        <div class="alert alert-info" data-role="nl-frozen">
            This issue is <strong>{{ strtolower($statusLabel) }}</strong>. Its content was frozen when you confirmed it, so editing is locked.
            @if ($newsletter->scheduled_at && $newsletter->status === 'scheduled')
                It sends {{ $newsletter->scheduled_at->copy()->setTimezone($timezone)->format('M j, Y, g:i A') }} ({{ $timezone }}).
                <form method="POST" action="{{ $basePath }}/{{ $newsletter->uid }}/unschedule" class="d-inline">@csrf <button class="btn btn-sm btn-outline-secondary" data-role="nl-unschedule">Return to draft</button></form>
            @endif
        </div>
        @if ($outcomes)
            <div class="card mb-3" data-role="nl-outcomes"><div class="card-body">
                <h6>Send results</h6>
                <p class="small text-muted mb-2">“Accepted” means your email provider accepted the message for delivery. It is not a delivery, open or click report.</p>
                <ul class="list-inline mb-2">
                    <li class="list-inline-item"><strong data-outcome="accepted">{{ $outcomes['accepted'] }}</strong> accepted</li>
                    <li class="list-inline-item"><strong data-outcome="pending">{{ $outcomes['pending'] }}</strong> waiting</li>
                    <li class="list-inline-item"><strong data-outcome="failed">{{ $outcomes['failed'] }}</strong> failed</li>
                    <li class="list-inline-item"><strong data-outcome="unconfirmed">{{ $outcomes['unconfirmed'] }}</strong> unconfirmed</li>
                    <li class="list-inline-item"><strong data-outcome="skipped_suppressed">{{ $outcomes['skipped_suppressed'] }}</strong> skipped (unsubscribed)</li>
                    <li class="list-inline-item"><strong data-outcome="skipped_invalid">{{ $outcomes['skipped_invalid'] }}</strong> skipped (no usable address)</li>
                </ul>
                @if ($outcomes['failed'] > 0 || $outcomes['pending'] > 0)
                    <form method="POST" action="{{ $basePath }}/{{ $newsletter->uid }}/retry">@csrf <button class="btn btn-sm btn-outline-primary" data-role="nl-retry">Retry unfinished</button></form>
                    <p class="small text-muted mb-0 mt-50">Retrying never re-sends anyone who already received it.</p>
                @endif
            </div></div>
        @endif
    @endif

    <div class="row g-3 mb-3">
        <div class="col-12 col-lg-6">
            <label class="form-label" for="nl-subject">Subject</label>
            <input class="form-control" id="nl-subject" maxlength="200" value="{{ $newsletter->subject }}" @disabled(! $editable) data-role="nl-subject">
        </div>
        <div class="col-12 col-lg-6">
            <label class="form-label" for="nl-preview-text">Preview text <span class="text-muted">(optional)</span></label>
            <input class="form-control" id="nl-preview-text" maxlength="200" value="{{ $newsletter->preview_text }}" @disabled(! $editable)>
        </div>
        <div class="col-12">
            <x-merge-field-picker :picker="$mergeFieldPicker" target="#nl-subject" />
        </div>
    </div>

    <div class="row g-3 mb-3">
        <div class="col-12 col-md-4">
            <label class="form-label" for="nl-list">Audience (contact list)</label>
            <select class="form-select" id="nl-list" @disabled(! $editable) data-role="nl-list">
                <option value="">Choose a list…</option>
                @foreach ($lists as $l)<option value="{{ $l['id'] }}" @selected($newsletter->contact_group_id == $l['id'])>{{ $l['name'] }}</option>@endforeach
            </select>
        </div>
        <div class="col-12 col-md-4">
            <label class="form-label" for="nl-sender">Sender</label>
            <select class="form-select" id="nl-sender" @disabled(! $editable)>
                @forelse ($senders as $s)<option value="{{ $s['id'] }}" @selected($newsletter->business_email_account_id == $s['id'])>{{ $s['label'] }}</option>@empty<option value="">No connected email account</option>@endforelse
            </select>
            @if ($sender && ! $sender['html'])<div class="small text-warning">This account sends plain text only; designed layouts arrive as text.</div>@endif
        </div>
        <div class="col-12 col-md-4">
            <label class="form-label" for="nl-reply">Reply-to <span class="text-muted">(optional)</span></label>
            <input class="form-control" id="nl-reply" type="email" maxlength="254" value="{{ $newsletter->reply_to }}" @disabled(! $editable)>
        </div>
    </div>

    <div id="nl-editor" data-role="nl-editor"></div>

    @if ($editable)
        <div class="card mt-3"><div class="card-body d-flex flex-wrap gap-2 align-items-end">
            <div>
                <label class="form-label" for="nl-test-email">Send a test</label>
                <input class="form-control" id="nl-test-email" type="email" placeholder="you@example.com" data-role="nl-test-email">
            </div>
            <button class="btn btn-outline-primary" id="nl-test" type="button" data-role="nl-test">Send test</button>
            <span class="small" id="nl-test-result" role="status" data-role="nl-test-result"></span>
            <span class="small text-muted w-100">A test goes only to this address and leaves the newsletter a draft.</span>
        </div></div>

        <div class="card mt-3 d-none" id="nl-confirm" data-role="nl-confirm"><div class="card-body">
            <h6>Review before sending</h6>
            <dl class="row mb-2" id="nl-summary"></dl>
            <div class="text-danger small mb-2" id="nl-problems" role="alert"></div>
            <div class="alert alert-warning small py-1 px-2 mb-2 d-none" id="nl-warnings" role="alert" data-role="nl-warnings"></div>
            <div class="d-flex flex-wrap gap-3 align-items-end">
                <div class="form-check"><input class="form-check-input" type="radio" name="nl-when" id="nl-when-now" value="now" checked><label class="form-check-label" for="nl-when-now">Send now</label></div>
                <div class="form-check"><input class="form-check-input" type="radio" name="nl-when" id="nl-when-later" value="schedule"><label class="form-check-label" for="nl-when-later">Schedule ({{ $timezone }})</label></div>
                <input type="datetime-local" class="form-control" style="max-width:15rem" id="nl-schedule-at" data-role="nl-schedule-at" aria-label="Send time">
                <button class="btn btn-primary" id="nl-confirm-send" type="button" data-role="nl-confirm-send">Confirm</button>
            </div>
            <div class="small mt-2" id="nl-send-result" role="status"></div>
        </div></div>
    @endif
@endsection

@section('page-script')
    <script src="{{ asset('js/newsletters/email-editor.js') }}"></script>
    <script>
    (function () {
        var base = @json($basePath), uid = @json($newsletter->uid), csrf = @json(csrf_token());
        var editable = @json($editable);
        var el = function (id) { return document.getElementById(id); };
        var saveTimer, saved = el('nl-saved') || document.querySelector('[data-role=nl-saved]');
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
        // Saves are chained so two can never overlap, and save() always sends the CURRENT field values.
        var chain = Promise.resolve({ ok: true });
        function save() {
            if (!editable) return Promise.resolve({ ok: true });
            clearTimeout(saveTimer);
            var run = function () {
                saved.textContent = 'Saving…';
                return api('PUT', base + '/' + uid, payload()).then(function (r) { saved.textContent = r.ok ? 'Saved' : (r.body.message || 'Could not save'); return r; });
            };
            chain = chain.then(run, run);
            return chain;
        }
        function queueSave() {
            clearTimeout(saveTimer); saved.textContent = 'Unsaved changes'; saveTimer = setTimeout(save, 800);
            // The review (recipient count, subject, sender) described the OLD content: make the owner look again.
            var panel = el('nl-confirm');
            if (panel && !panel.classList.contains('d-none')) { panel.classList.add('d-none'); saved.textContent = 'Unsaved changes — review again before sending'; }
        }

        editor = MGEmailEditor.mount(el('nl-editor'), {
            content: @json($newsletter->content), editable: editable, assets: @json($assets),
            renderUrl: base + '/render', convertUrl: base + '/' + uid + '/convert', csrf: csrf,
            getMeta: meta, onChange: queueSave, onModeChange: queueSave
        });

        ['nl-name', 'nl-subject', 'nl-preview-text', 'nl-list', 'nl-sender', 'nl-reply'].forEach(function (id) {
            el(id).addEventListener('input', function () { queueSave(); editor.refresh(); });
        });
        if (!editable) return;

        el('nl-test').addEventListener('click', function () {
            var out = el('nl-test-result'); out.textContent = 'Sending…'; out.className = 'small';
            // Never test older stored content while the screen shows newer edits: a failed save stops here.
            save().then(function (s) {
                if (!s.ok) { out.textContent = ((s.body && s.body.message) || 'Could not save your latest changes') + ' No test was sent.'; out.className = 'small text-danger'; return null; }
                return api('POST', base + '/' + uid + '/test', { email: el('nl-test-email').value });
            }).then(function (r) {
                if (!r) return;
                out.textContent = r.ok ? (r.body.status === 'accepted' ? 'Test accepted by your email provider. Newsletter is still a draft.' : 'Test failed: ' + r.body.detail) : r.body.message;
                out.className = 'small ' + (r.ok && r.body.status === 'accepted' ? 'text-success' : 'text-danger');
            });
        });

        el('nl-save-design').addEventListener('click', function () {
            var name = prompt('Name this design'); if (!name) return;
            api('POST', base + '/designs', Object.assign({ name: name, content: editor.getContent() }, meta())).then(function (r) { saved.textContent = r.ok ? 'Design saved' : (r.body.message || 'Could not save design'); });
        });

        el('nl-review').addEventListener('click', function () {
            save().then(function (sv) {
                if (!sv.ok) { el('nl-confirm').classList.add('d-none'); saved.textContent = ((sv.body && sv.body.message) || 'Could not save your latest changes') + ' Fix this before reviewing.'; return null; }
                return api('GET', base + '/' + uid + '/review');
            }).then(function (r) {
                if (!r) return;
                var b = r.body, s = el('nl-summary'); s.innerHTML = '';
                [['Subject', b.subject || '—'], ['Sender', b.sender || 'Not connected'], ['Reply-to', b.reply_to || '—'], ['Eligible recipients', String(b.eligible_recipients)]].forEach(function (row) {
                    var dt = document.createElement('dt'); dt.className = 'col-sm-3'; dt.textContent = row[0];
                    var dd = document.createElement('dd'); dd.className = 'col-sm-9'; dd.setAttribute('data-summary', row[0]); dd.textContent = row[1]; s.appendChild(dt); s.appendChild(dd);
                });
                el('nl-problems').textContent = (b.issues || []).join(' ');
                var w = el('nl-warnings'); w.textContent = (b.warnings || []).join(' '); w.classList.toggle('d-none', !(b.warnings || []).length);
                el('nl-confirm').classList.remove('d-none');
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
