@props(['name', 'color' => '#6F6D67', 'archived' => false])

{{-- One coloured tag pill — the same everywhere a tag is shown. Styles: public/css/crm/tags.css --}}
<span {{ $attributes->merge(['class' => 'mg-tag' . ($archived ? ' mg-tag--archived' : ''), 'data-role' => 'tag-pill']) }} style="--tag: {{ $color }}">{{ $name }}</span>
