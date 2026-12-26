@extends('layouts/contentLayoutMaster')

{{--
    Settings → Tags — the one place a Business manages its tags: create, rename,
    colour, archive and restore, and permanently delete (one or many). Every rule
    lives in TagManager; this view renders its result. The delete dialog is one
    shared dialog filled from the row, so a long list stays light.
--}}

@section('title', 'Tags')

@section('page-style')
    <link rel="stylesheet" href="{{ asset('css/crm/tags.css') }}?v=1">
@endsection

@section('content')
    @php
        $scope = [$workspaceUid, $businessUid];
        $route = fn (string $name, array $extra = []) => route('customer.workspaces.businesses.settings.tags.' . $name, [...$scope, ...$extra]);
        $canManage = auth()->user()?->can('update_contact');
        $active = $rows->reject(fn ($row) => $row['archived'])->values();
        $archived = $rows->filter(fn ($row) => $row['archived'])->values();
    @endphp

    <div class="mg-tags-page" id="mg-tags" data-role="tags-settings"
         data-update-url="{{ $route('update', ['__UID__']) }}"
         data-delete-url="{{ $route('delete', ['__UID__']) }}">
        <a href="{{ route('customer.workspaces.businesses.settings.show', $scope) }}" class="mg-tags-back">
            <x-ds-icon name="arrow-left" size="16" aria-hidden="true" />
            Back to Settings
        </a>

        <div class="mg-tags-head">
            <h1 class="mg-tags-title">Tags</h1>
            @if ($canManage)
                <button type="button" class="btn btn-primary" data-role="tag-create-open">+ Create tag</button>
            @endif
        </div>

        @foreach (['flash_success' => 'success', 'flash_error' => 'danger'] as $key => $variant)
            @if (session($key))
                <x-alert :dismissible="true" :variant="$variant" class="mb-2" role="{{ $variant === 'danger' ? 'alert' : 'status' }}" data-role="tags-flash-{{ $variant }}">
                    {{ session($key) }}
                    @if ($variant === 'danger' && session('tag_blockers'))
                        <ul class="mg-tags-blockers" data-role="tag-blockers">
                            @foreach (session('tag_blockers') as $blocker)
                                @foreach ($blocker['uses'] as $use)
                                    <li>"{{ $blocker['tag'] }}" · <a href="{{ $use['url'] }}">{{ $use['name'] }}</a></li>
                                @endforeach
                            @endforeach
                        </ul>
                    @endif
                </x-alert>
            @endif
        @endforeach

        @error('tag')
            <x-alert variant="danger" class="mb-2" role="alert" data-role="tag-error">{{ $message }}</x-alert>
        @enderror

        <section class="mg-tags-card" aria-label="Tags">
            <div class="mg-tags-bar">
                <div class="mg-tags-tabs" role="tablist" aria-label="Tag status">
                    <button type="button" class="mg-tags-tab" role="tab" aria-selected="true" data-role="tag-tab" data-filter="active">Active · <span data-role="tag-count-active">{{ $active->count() }}</span></button>
                    <button type="button" class="mg-tags-tab" role="tab" aria-selected="false" data-role="tag-tab" data-filter="archived">Archived · <span data-role="tag-count-archived">{{ $archived->count() }}</span></button>
                </div>
                <div class="mg-tags-search">
                    <x-search-field id="tags-search" label="Search tags" placeholder="Search tags" type="text" />
                </div>
            </div>

            @if ($canManage)
                <div class="mg-tags-bulk" data-role="tag-bulk-bar" hidden>
                    <span><strong data-role="tag-bulk-count">0</strong> selected</span>
                    <button type="button" class="btn btn-outline-danger btn-sm" data-role="tag-bulk-delete">Delete selected</button>
                </div>
            @endif

            @if ($rows->isEmpty())
                <p class="mg-tags-empty" data-role="tags-empty">No tags yet. Create one to start labelling contacts.</p>
            @else
                <div class="table-responsive">
                    <table class="mg-tags-table" data-role="tag-list">
                        <thead>
                            <tr>
                                @if ($canManage)
                                    <th class="mg-tags-check" scope="col"><input type="checkbox" class="form-check-input" data-role="tag-select-all" aria-label="Select all shown tags"></th>
                                @endif
                                <th scope="col">Tag</th>
                                <th scope="col" class="mg-tags-col-count">Contacts</th>
                                @if ($canManage)
                                    <th scope="col" class="mg-tags-end"><span class="visually-hidden">Actions</span></th>
                                @endif
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($rows as $row)
                                <tr data-role="tag-row"
                                    data-uid="{{ $row['uid'] }}"
                                    data-name="{{ $row['name'] }}"
                                    data-color="{{ $row['color'] }}"
                                    data-contacts="{{ $row['contacts'] }}"
                                    data-status="{{ $row['archived'] ? 'archived' : 'active' }}"
                                    data-uses="{{ json_encode($row['uses'], JSON_HEX_APOS | JSON_HEX_QUOT) }}"
                                    @if ($row['archived']) hidden @endif>
                                    @if ($canManage)
                                        <td class="mg-tags-check"><input type="checkbox" class="form-check-input" data-role="tag-select" aria-label="Select {{ $row['name'] }}"></td>
                                    @endif
                                    <td><x-tag-pill :name="$row['name']" :color="$row['color']" :archived="$row['archived']" /></td>
                                    <td class="mg-tags-col-count"><span class="mg-tags-count" data-role="tag-contacts">{{ $row['contacts'] }}</span></td>
                                    @if ($canManage)
                                        <td class="mg-tags-end">
                                            <span class="mg-tags-actions">
                                                <button type="button" class="btn btn-outline-secondary btn-sm" data-role="tag-edit">Edit</button>
                                                <div class="dropdown mg-tags-menu">
                                                    <button type="button" class="mg-tags-iconbtn" data-bs-toggle="dropdown" aria-expanded="false" aria-label="More actions for {{ $row['name'] }}" data-role="tag-more"><x-ds-icon name="ellipsis" size="16" aria-hidden="true" /></button>
                                                    <div class="dropdown-menu dropdown-menu-end">
                                                        @if ($row['archived'])
                                                            <form method="POST" action="{{ $route('restore', [$row['uid']]) }}">@csrf<button type="submit" class="dropdown-item" data-role="tag-restore">Restore</button></form>
                                                        @else
                                                            <form method="POST" action="{{ $route('archive', [$row['uid']]) }}">@csrf<button type="submit" class="dropdown-item" data-role="tag-archive">Archive</button></form>
                                                        @endif
                                                        <button type="button" class="dropdown-item text-danger" data-role="tag-delete">Delete…</button>
                                                    </div>
                                                </div>
                                            </span>
                                        </td>
                                    @endif
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <p class="mg-tags-empty" data-role="tags-none" hidden></p>
            @endif
        </section>
    </div>

    @if ($canManage)
        {{-- Create / edit --}}
        <x-dialog id="tag-form-dialog" title="Create tag">
            <form method="POST" action="{{ $route('store') }}" data-role="tag-form" data-create-url="{{ $route('store') }}">
                @csrf
                <div class="mb-1">
                    <label for="tag-form-name" class="form-label">Name</label>
                    <input id="tag-form-name" name="name" class="form-control" maxlength="191" required autocomplete="off" placeholder="e.g. Wedding">
                </div>
                <div class="mb-1">
                    <span class="form-label d-block" id="tag-form-color-label">Colour</span>
                    <input type="hidden" name="color" value="">
                    <div class="mg-tags-swatches" role="radiogroup" aria-labelledby="tag-form-color-label">
                        @foreach ($swatches as $swatch)
                            <button type="button" class="mg-tags-swatch" role="radio" aria-checked="false" aria-label="{{ $swatch }}" data-color="{{ $swatch }}" style="--sw: {{ $swatch }}"></button>
                        @endforeach
                        <label class="mg-tags-custom">Custom <input type="color" value="#B4514A" data-role="tag-color-custom" aria-label="Custom colour"></label>
                    </div>
                </div>
                <div class="mg-tags-preview mb-1" aria-live="polite"><x-tag-pill name="Preview" data-role="tag-preview" /></div>
                <div class="text-end">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary" data-role="tag-form-submit">Create tag</button>
                </div>
            </form>
        </x-dialog>

        {{-- Delete one --}}
        <x-dialog id="tag-delete-dialog" title="Delete tag?">
            <form method="POST" action="#" data-role="tag-delete-form">
                @csrf
                <p data-role="tag-delete-summary"></p>
                <ul class="mg-tags-blockers" data-role="tag-delete-blockers" hidden></ul>
                <div class="text-end mt-1">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-danger" data-role="tag-delete-confirm">Delete tag</button>
                </div>
            </form>
        </x-dialog>

        {{-- Delete many --}}
        <x-dialog id="tag-bulk-dialog" title="Delete selected tags?">
            <form method="POST" action="{{ $route('bulk-delete') }}" data-role="tag-bulk-form">
                @csrf
                <div data-role="tag-bulk-inputs"></div>
                <p data-role="tag-bulk-summary"></p>
                <ul class="mg-tags-blockers" data-role="tag-bulk-blockers" hidden></ul>
                <div class="text-end mt-1">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-danger" data-role="tag-bulk-confirm">Delete tags</button>
                </div>
            </form>
        </x-dialog>
    @endif

    <script src="{{ asset('js/crm/tags-settings.js') }}?v=1" defer></script>
@endsection
