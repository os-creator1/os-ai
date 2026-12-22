{{-- One real grid scan. Every point is a measured Google Maps position at that coordinate; grey means it could not be read. --}}
@php
    $size = $scan->grid_size; $cell = 64; $w = $size * $cell;
    $colour = fn ($p) => $p->status === 'unavailable' ? '#9A918B' : ($p->status !== 'found' || $p->position > 20 ? '#C2463B' : ($p->position <= 3 ? '#1F8A55' : ($p->position <= 10 ? '#E0B020' : '#E27D2E')));
@endphp
<div class="mapw" style="max-width:{{ max(320, $w) }}px">
    <svg viewBox="0 0 {{ $w }} {{ $w }}" role="img" aria-label="{{ $size }} by {{ $size }} map grid for {{ $scan->keyword }}">
        <rect width="{{ $w }}" height="{{ $w }}" style="fill:var(--map)"/>
        @for($i = 1; $i < $size; $i++)
            <line x1="{{ $i * $cell }}" x2="{{ $i * $cell }}" y1="0" y2="{{ $w }}" style="stroke:var(--road2)" stroke-width="3"/>
            <line y1="{{ $i * $cell }}" y2="{{ $i * $cell }}" x1="0" x2="{{ $w }}" style="stroke:var(--road2)" stroke-width="3"/>
        @endfor
        @foreach($scan->points as $p)
            @php $label = $p->status === 'unavailable' ? '–' : ($p->status !== 'found' ? '20+' : $p->position); @endphp
            <g class="gp">
                <circle cx="{{ $p->col * $cell + $cell / 2 }}" cy="{{ $p->row * $cell + $cell / 2 }}" r="20" fill="{{ $colour($p) }}" style="stroke:var(--card)" stroke-width="2"/>
                <text x="{{ $p->col * $cell + $cell / 2 }}" y="{{ $p->row * $cell + $cell / 2 + 5 }}" text-anchor="middle" font-size="13" font-weight="800" fill="{{ $colour($p) === '#E0B020' ? '#1F1A19' : '#FFFFFF' }}">{{ $label }}</text>
                <title>{{ $p->lat }}, {{ $p->lng }}: {{ $p->status === 'unavailable' ? 'not read' : ($p->status !== 'found' ? 'not in the top 20' : 'position '.$p->position) }}@foreach(json_decode((string) $p->getRawOriginal('competitors'), true) ?: [] as $c){{ is_string($c) ? '' : ' · #'.($c['position'] ?? '').' '.($c['name'] ?? '') }}@endforeach</title>
            </g>
        @endforeach
    </svg>
</div>
<div class="legend">
    @foreach(['#1F8A55' => '1–3', '#E0B020' => '4–10', '#E27D2E' => '11–20', '#C2463B' => 'Outside top 20', '#9A918B' => 'Unavailable'] as $hex => $text)<span><i class="dot" style="background:{{ $hex }}"></i>{{ $text }}</span>@endforeach
</div>
