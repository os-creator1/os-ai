@php
    $icons = [
        'reply' => ['#E3F3EA', '#17693F', '<path d="M4 5h16v11H9l-5 4z"/>'],
        'created' => ['#F8E9E6', '#8F3B35', '<path d="M5 21V4h11l-2 4 2 4H5"/>'],
        'stage' => ['#F8E9E6', '#8F3B35', '<path d="M5 12h14M13 6l6 6-6 6"/>'],
        'form' => ['#F1EDE9', '#4A4340', '<rect x="5" y="3.5" width="14" height="17" rx="2"/><path d="M9 8.5h6M9 12.5h6M9 16.5h3"/>'],
        'contact' => ['#E4EEF6', '#1F5682', '<circle cx="12" cy="8" r="3.5"/><path d="M5 20c0-3.5 3-6 7-6s7 2.5 7 6"/>'],
        'note' => ['#FDF1DC', '#7A4A05', '<path d="M4 20h4L19 9l-4-4L4 16z"/>'],
        'quote' => ['#EFE9F7', '#5B3E8A', '<path d="M6 3.5h8l4 4v13H6zM14 3.5v4h4M9 12.5h6M9 16.5h6"/>'],
        'appointment' => ['#E3F3EA', '#17693F', '<rect x="4" y="5" width="16" height="15" rx="2"/><path d="M4 10h16M8 3v4M16 3v4"/>'],
        'won' => ['#E3F3EA', '#17693F', '<path d="M5 12.5l4.5 4.5L19 7.5"/>'],
        'lost' => ['#F1EDE9', '#5E5652', '<path d="M6 6l12 12M18 6L6 18"/>'],
        'reopened' => ['#E4EEF6', '#1F5682', '<path d="M4 12a8 8 0 1 0 3-6.2M4 4v4h4"/>'],
        'edit' => ['#F1EDE9', '#4A4340', '<path d="M4 20h4L19 9l-4-4L4 16z"/>'],
    ];
    [$bg, $fg, $path] = $icons[$entry['kind']] ?? $icons['created'];
@endphp
@php $eventName = ['stage' => 'stage_changed', 'contact' => 'contact_status_changed', 'edit' => 'field_changed'][$entry['kind']] ?? $entry['kind']; @endphp
<li class="od-ev" data-role="crm-history-entry" data-event="{{ $eventName }}" data-key="{{ $entry['key'] }}">
    <span class="od-ev-dot" style="background:{{ $bg }};color:{{ $fg }}"><svg class="od-ic" viewBox="0 0 24 24" width="15" height="15" aria-hidden="true">{!! $path !!}</svg></span>
    <div class="od-ev-body">
        <b>@foreach ($entry['segments'] as $seg)@if (! empty($seg[1]))<strong>{{ $seg[0] }}</strong>@else{{ $seg[0] }}@endif{{ '' }}@endforeach</b>
        @if (! empty($entry['body']))<span class="od-ev-note">{{ $entry['body'] }}</span>@endif
        <small><time datetime="{{ $entry['iso'] }}">{{ $entry['when'] }}</time>@if ($entry['actor']) · {{ $entry['actor'] }}@endif</small>
    </div>
</li>
