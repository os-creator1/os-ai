@extends('layouts/contentLayoutMaster')

{{--
    Settings → Email & SMS snippets. Presentation only: the rows, usage counts and the variable list are all computed
    server-side (MessageSnippetManager, SnippetCatalog); this page filters rows already on it and copies tokens.
--}}

@section('title', 'Email & SMS snippets')

@section('page-style')
    <link rel="stylesheet" href="{{ asset('css/snippets/snippets.css') }}">
    <script src="{{ asset('js/snippets/core.js') }}"></script>
    <script>
        document.addEventListener('DOMContentLoaded', function () {
            var rows = [].slice.call(document.querySelectorAll('[data-snippet-row]'));
            var tabs = [].slice.call(document.querySelectorAll('[data-role="snippet-tab"]'));
            var search = document.querySelector('[data-role="snippet-search"]');
            var empty = document.querySelector('[data-role="snippet-none"]');
            var channel = 'all';

            function apply() {
                var q = (search.value || '').trim().toLowerCase().replace(/^\//, '');
                var shown = 0;
                rows.forEach(function (row) {
                    var okChannel = channel === 'all' || row.getAttribute('data-' + channel) === '1';
                    var okText = q === '' || row.getAttribute('data-search').indexOf(q) !== -1;
                    row.hidden = !(okChannel && okText);
                    if (!row.hidden) { shown++; }
                });
                empty.hidden = shown !== 0;
            }
            tabs.forEach(function (tab) {
                tab.addEventListener('click', function () {
                    channel = tab.getAttribute('data-channel');
                    tabs.forEach(function (o) { o.setAttribute('aria-selected', o === tab ? 'true' : 'false'); });
                    apply();
                });
            });
            search.addEventListener('input', apply);

            document.querySelectorAll('[data-copy-token]').forEach(function (button) {
                button.addEventListener('click', function () {
                    var token = button.getAttribute('data-copy-token');
                    MGSnippets.copy(token).then(function () {
                        button.classList.add('is-copied');
                        MGSnippets.toast('Copied ' + token);
                        setTimeout(function () { button.classList.remove('is-copied'); }, 1200);
                    });
                });
            });

            document.querySelectorAll('[data-confirm-delete]').forEach(function (form) {
                form.addEventListener('submit', function (event) {
                    if (!window.confirm(form.getAttribute('data-confirm-delete'))) { event.preventDefault(); }
                });
            });
        });
    </script>
@endsection

@section('content')
    @php
        $scope = [$workspace->uid, $business->uid];
        $route = fn (string $name, array $extra = []) => route('customer.workspaces.businesses.snippets.' . $name, [...$scope, ...$extra]);
        $highlight = function (string $text): string {
            // Escape first, then wrap each {{token}} — the only markup ever produced.
            return preg_replace('/\{\{\s*([^{}]{1,80}?)\s*\}\}/', '<span class="mgs-var">{{$1}}</span>', e($text));
        };
    @endphp

    <div class="mgs mgs-page" data-role="snippets-list">
        <a href="{{ route('customer.workspaces.businesses.settings.show', $scope) }}" class="d-inline-flex align-items-center gap-1 text-label mb-1">
            <x-ds-icon name="arrow-left" size="16" aria-hidden="true" /> Settings
        </a>

        <div class="mgs-head">
            <div>
                <h1 class="mgs-title">Email &amp; SMS snippets</h1>
                <p class="mgs-sub">Write a message once. Use it in Conversations and Automations.</p>
            </div>
            <a class="btn btn-primary" href="{{ $route('create') }}" data-role="snippet-new">+ New snippet</a>
        </div>

        @foreach (['flash_success' => 'success', 'flash_info' => 'neutral', 'flash_error' => 'danger'] as $key => $variant)
            @if (session($key))
                <x-alert :dismissible="true" :variant="$variant" class="mb-2" role="status">{{ session($key) }}</x-alert>
            @endif
        @endforeach

        <div class="mgs-layout">
            <div>
                <div class="mgs-bar">
                    <div class="mgs-tabs" role="tablist" aria-label="Channel">
                        <button type="button" class="mgs-tab" role="tab" data-role="snippet-tab" data-channel="all" aria-selected="true">All <span class="text-muted">{{ count($rows) }}</span></button>
                        <button type="button" class="mgs-tab" role="tab" data-role="snippet-tab" data-channel="sms" aria-selected="false">SMS</button>
                        <button type="button" class="mgs-tab" role="tab" data-role="snippet-tab" data-channel="email" aria-selected="false">Email</button>
                    </div>
                    <input type="search" class="form-control mgs-search" placeholder="Search snippets" aria-label="Search snippets" data-role="snippet-search">
                </div>

                <div class="mgs-card">
                    <div class="mgs-thead"><span>Snippet</span><span>Works in</span><span>Used in</span><span></span></div>
                    @foreach ($rows as $row)
                        <div class="mgs-row" data-snippet-row data-sms="{{ $row['sms'] ? 1 : 0 }}" data-email="{{ $row['email'] ? 1 : 0 }}" data-search="{{ strtolower($row['name'] . ' ' . $row['shortcut']) }}">
                            <div style="min-width:0">
                                <div class="mgs-name"><a href="{{ $route('edit', [$row['uid']]) }}">{{ $row['name'] }}</a><span class="mgs-short">/{{ $row['shortcut'] }}</span></div>
                                <div class="mgs-prev">{!! $highlight(\Illuminate\Support\Str::limit($row['preview'], 140)) !!}</div>
                            </div>
                            <div class="mgs-works">
                                @if ($row['sms'])<span class="mgs-chip is-sms">SMS</span>@endif
                                @if ($row['email'])<span class="mgs-chip is-email">Email</span>@endif
                                @if ($row['draft'])<span class="mgs-chip is-draft">Draft</span>@endif
                            </div>
                            <div class="mgs-used">{{ $row['used'] === 0 ? 'Not used' : $row['used'] . ' ' . \Illuminate\Support\Str::plural('automation', $row['used']) }}</div>
                            <div class="dropdown">
                                <button class="btn btn-sm btn-outline-secondary" type="button" data-bs-toggle="dropdown" aria-expanded="false" aria-label="More: edit, duplicate, delete">&hellip;</button>
                                <ul class="dropdown-menu dropdown-menu-end">
                                    <li><a class="dropdown-item" href="{{ $route('edit', [$row['uid']]) }}">Edit</a></li>
                                    <li>
                                        <form method="post" action="{{ $route('duplicate', [$row['uid']]) }}">@csrf<button class="dropdown-item" type="submit">Duplicate</button></form>
                                    </li>
                                    <li>
                                        <form method="post" action="{{ $route('destroy', [$row['uid']]) }}" data-confirm-delete="Delete “{{ $row['name'] }}”?{{ $row['used'] > 0 ? ' It is used in ' . $row['used'] . ' automation' . ($row['used'] === 1 ? '' : 's') . '.' : '' }}">@csrf<button class="dropdown-item text-danger" type="submit">Delete</button></form>
                                    </li>
                                </ul>
                            </div>
                        </div>
                    @endforeach
                    <p class="mgs-empty" data-role="snippet-none" @if (count($rows) > 0) hidden @endif>
                        {{ count($rows) === 0 ? 'No snippets yet. Create one to reuse a message in Conversations and Automations.' : 'No snippets match.' }}
                    </p>
                </div>

                <p class="mgs-tip">Tip: in Conversations, type <kbd>/</kbd> and a shortcut, like <span class="mgs-short">/deposit</span>.</p>
            </div>

            <aside class="mgs-card mgs-panel" aria-label="Variables" data-role="snippet-variables">
                <h2>{ } Variables</h2>
                <p class="mgs-hint">Fill in for each contact. Click to copy.</p>
                @foreach ($groups as $group)
                    <div class="mgs-group">{{ $group['title'] }}</div>
                    <div class="mgs-vars">
                        @foreach ($group['fields'] as $field)
                            <button type="button" class="mgs-copy" data-copy-token="{{ $field['token'] }}" title="{{ $field['label'] }}">{{ $field['token'] }}</button>
                        @endforeach
                    </div>
                @endforeach
                <div class="mgs-note">If a contact is missing a value, you’ll see it before anything sends.</div>
            </aside>
        </div>
    </div>
@endsection
