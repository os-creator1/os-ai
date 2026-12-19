@props([
    'mode' => 'form',        // live: assigns on the spot to $contactUid · form: hidden inputs named $name · filter: same, never offers "+ Create"
    'tags' => [],            // the tags already selected: Tag::pickerPayload() rows
    'contactUid' => null,
    'name' => 'tag_uids[]',
    'label' => 'Add a tag',
    'placeholder' => null,
    'empty' => 'No tags',
    'canEdit' => null,       // null = whatever update_contact allows
])

{{--
    THE reusable contact-tag selector (public/js/crm/tag-picker.js). Every surface that shows or edits a contact's tags
    uses this one component on the one canonical tag system — contact details, the contact modals, Conversations, the
    Contacts list, opportunities. Search, multi-select, "+ Create “name”" (never a duplicate), coloured pills, removal.
--}}
@php
    $workspaceUid = request()->route('workspaceUid');
    $businessUid = request()->route('businessUid');
    $editable = $canEdit ?? \Illuminate\Support\Facades\Gate::allows('update_contact');
    $config = [
        'mode' => $mode,
        'canEdit' => (bool) $editable || $mode === 'filter',
        'canCreate' => (bool) $editable && $mode !== 'filter',
        'name' => $name,
        'label' => $label,
        'emptyText' => $empty,
        'contactUid' => $contactUid,
        'searchUrl' => route('customer.workspaces.businesses.settings.tags.search', [$workspaceUid, $businessUid]),
        'createUrl' => $editable && $mode !== 'filter' ? route('customer.workspaces.businesses.settings.tags.quick', [$workspaceUid, $businessUid]) : null,
        'attachUrl' => $mode === 'live' ? route('customer.workspaces.businesses.tags.attach', [$workspaceUid, $businessUid, '__TAG__']) : null,
        'detachUrl' => $mode === 'live' ? route('customer.workspaces.businesses.tags.detach', [$workspaceUid, $businessUid, '__TAG__', '__CONTACT__']) : null,
        'csrf' => csrf_token(),
        'placeholder' => $placeholder,
    ];
@endphp
@once
    <link rel="stylesheet" href="{{ asset('css/crm/tags.css') }}?v=2">
    <script src="{{ asset('js/crm/tag-picker.js') }}?v=1" defer></script>
@endonce
<div {{ $attributes->merge(['class' => 'mgtp']) }} data-mg-tagpicker data-config="{{ json_encode($config, JSON_UNESCAPED_UNICODE) }}" data-tags="{{ json_encode(array_values($tags), JSON_UNESCAPED_UNICODE) }}">
    {{-- Without JavaScript the tags are still shown, as the same pills. --}}
    @foreach ($tags as $tag)
        <x-tag-pill :name="$tag['name']" :color="$tag['color']" :archived="$tag['archived']" />
    @endforeach
</div>
