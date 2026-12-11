@extends('layouts/contentLayoutMaster')

{{--
    Settings → New / Edit snippet. The page only collects and previews: saving, the shortcut and token rules, and every
    preview value come from the server (MessageSnippetManager / SnippetRenderer), so what the preview shows is what a
    Conversation or Automation will send.
--}}

@section('title', $snippet ? 'Edit snippet' : 'New snippet')

@section('page-style')
    <link rel="stylesheet" href="{{ asset('css/snippets/snippets.css') }}">
    <script src="{{ asset('js/snippets/core.js') }}"></script>
    <script src="{{ asset('js/snippets/editor.js') }}"></script>
@endsection

@section('content')
    @php
        $scope = [$workspace->uid, $business->uid];
        $route = fn (string $name, array $extra = []) => route('customer.workspaces.businesses.snippets.' . $name, [...$scope, ...$extra]);
        $state = [
            'name' => $snippet?->name ?? '',
            'shortcut' => $snippet?->shortcut ?? '',
            'sms_enabled' => $snippet ? (bool) $snippet->sms_enabled : true,
            'email_enabled' => $snippet ? (bool) $snippet->email_enabled : false,
            'sms_body' => $snippet?->sms_body ?? '',
            'email_subject' => $snippet?->email_subject ?? '',
            'email_body' => $snippet?->email_body ?? '',
            'first_name_fallback' => $snippet?->first_name_fallback ?? '',
        ];
    @endphp

    <div class="mgs mgs-page" data-role="snippet-editor"
         data-save-url="{{ $snippet ? $route('update', [$snippet->uid]) : $route('store') }}"
         data-preview-url="{{ $route('preview') }}"
         data-contacts-url="{{ $route('contacts') }}"
         data-csrf="{{ csrf_token() }}"
         data-groups='@json($groups)'
         data-state='@json($state)'>
        <a href="{{ $route('index') }}" class="d-inline-flex align-items-center gap-1 text-label mb-1">
            <x-ds-icon name="arrow-left" size="16" aria-hidden="true" /> Snippets
        </a>

        <div class="mgs-head">
            <h1 class="mgs-title">{{ $snippet ? 'Edit snippet' : 'New snippet' }}</h1>
            <div class="mgs-actions">
                <a class="btn btn-outline-secondary" href="{{ $route('index') }}">Cancel</a>
                <button type="button" class="btn btn-primary" data-role="snippet-save">Save snippet</button>
            </div>
        </div>

        <div class="mgs-editor-grid">
            <div class="mgs-card mgs-form">
                <div class="mgs-fields">
                    <div>
                        <label class="mgs-label" for="snippet-name">Name</label>
                        <input id="snippet-name" class="form-control" maxlength="120" data-field="name" autocomplete="off">
                        <div class="mgs-err" data-error="name"></div>
                    </div>
                    <div>
                        <label class="mgs-label" for="snippet-shortcut">Shortcut</label>
                        <div class="mgs-slash"><span>/</span><input id="snippet-shortcut" class="form-control" maxlength="33" data-field="shortcut" autocomplete="off"></div>
                        <div class="mgs-err" data-error="shortcut"></div>
                    </div>
                </div>

                <span class="mgs-label">Use it for</span>
                <div class="mgs-pills" role="group" aria-label="Use it for">
                    <label class="mgs-pill" data-pill="sms"><input type="checkbox" data-field="sms_enabled"> SMS</label>
                    <label class="mgs-pill" data-pill="email"><input type="checkbox" data-field="email_enabled"> Email</label>
                </div>
                <div class="mgs-err" data-error="channels"></div>

                <div class="mgs-ctabs" role="tablist">
                    <button type="button" class="mgs-ctab" role="tab" data-ctab="sms" aria-selected="true">SMS text</button>
                    <button type="button" class="mgs-ctab" role="tab" data-ctab="email" aria-selected="false">Email</button>
                </div>

                <div class="mgs-box" data-panel="sms">
                    <div class="mgs-toolbar">
                        <button type="button" class="mgs-vbtn" data-role="var-open">{ } Variable</button>
                        <span class="mgs-count" data-role="sms-count"></span>
                    </div>
                    <div class="mgs-hl"><div class="mgs-mirror" aria-hidden="true"></div><textarea data-field="sms_body" rows="7" aria-label="SMS text" placeholder="Hi @{{contact_first_name}}! …"></textarea></div>
                </div>
                <div class="mgs-err" data-error="sms_body"></div>

                <div class="mgs-box" data-panel="email" hidden>
                    <div class="mgs-toolbar">
                        <button type="button" class="mgs-vbtn" data-role="var-open">{ } Variable</button>
                    </div>
                    <div class="mgs-subject"><span class="mgs-fieldhelp">Subject</span><input class="form-control" maxlength="200" data-field="email_subject" aria-label="Email subject" autocomplete="off"></div>
                    <div class="mgs-hl"><div class="mgs-mirror" aria-hidden="true"></div><textarea data-field="email_body" rows="10" aria-label="Email body" placeholder="Hi @{{contact_first_name}}, …"></textarea></div>
                </div>
                <div class="mgs-err" data-error="email_subject"></div>
                <div class="mgs-err" data-error="email_body"></div>

                <div class="mgs-pop" data-role="var-pop" hidden role="dialog" aria-label="Insert a variable">
                    <input class="form-control form-control-sm" data-role="var-search" placeholder="Search variables" aria-label="Search variables" autocomplete="off">
                    <div class="mgs-pop-list" data-role="var-list" role="listbox"></div>
                    <div class="mgs-pop-foot">↵ Insert &nbsp;·&nbsp; esc Close</div>
                </div>

                <div class="mgs-fallback">
                    <strong>If a value is missing</strong>
                    <span class="mgs-var">@{{contact_first_name}}</span>
                    <span>use</span>
                    <input class="form-control form-control-sm" maxlength="60" data-field="first_name_fallback" aria-label="First name fallback" placeholder="there" autocomplete="off">
                    <span class="mgs-fieldhelp">Others stop the send and ask you.</span>
                </div>
                <div class="mgs-err" data-error="first_name_fallback"></div>
            </div>

            <div>
                <div class="mgs-preview-head">
                    <strong class="text-nowrap">Preview as</strong>
                    <select class="form-select form-select-sm" data-role="preview-contact" aria-label="Preview as">
                        <option value="">No contact (values stay empty)</option>
                    </select>
                </div>
                <input type="search" class="form-control form-control-sm mb-2" data-role="preview-search" placeholder="Search your contacts" aria-label="Search contacts to preview with" autocomplete="off">
                <div class="mgs-resolve" data-role="preview-booking" hidden>
                    <span>This contact has several bookings.</span>
                    <select data-role="preview-booking-select" aria-label="Booking to preview"></select>
                </div>
                <div class="mgs-phone" data-role="preview-phone">
                    <div class="mgs-pv-meta" data-role="preview-meta"></div>
                    <div class="mgs-bubble" data-role="preview-bubble"></div>
                </div>
                <p class="mgs-legend" data-role="preview-legend"></p>
            </div>
        </div>
    </div>
@endsection
