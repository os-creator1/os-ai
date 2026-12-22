@if(count($series) < 2)
    <div class="empty"><div class="mut">Not enough data yet. A trend appears after {{ strtolower($label) }} has been measured on two different days.</div></div>
@else
    @php
        $w = 900; $h = 220; $pad = 34;
        $values = array_column($series, 'value');
        $min = min($values); $max = max($values);
        if ($min === $max) { $min -= 1; $max += 1; }
        $x = fn ($i) => $pad + $i * ($w - 2 * $pad) / (count($series) - 1);
        $y = fn ($v) => $h - $pad - ($v - $min) * ($h - 2 * $pad) / ($max - $min);
        $points = implode(' ', array_map(fn ($p, $i) => round($x($i), 1).','.round($y($p['value']), 1), $series, array_keys($series)));
    @endphp
    <svg viewBox="0 0 {{ $w }} {{ $h }}" width="100%" role="img" aria-label="{{ $label }} from {{ $series[0]['value'] }} on {{ $series[0]['date'] }} to {{ end($series)['value'] }} on {{ end($series)['date'] }}">
        @foreach([$min, ($min + $max) / 2, $max] as $grid)
            <line x1="{{ $pad }}" x2="{{ $w - $pad }}" y1="{{ $y($grid) }}" y2="{{ $y($grid) }}" style="stroke:var(--line2)"/>
            <text x="0" y="{{ $y($grid) + 4 }}" font-size="11" style="fill:var(--faint)">{{ round($grid, 1) }}</text>
        @endforeach
        <polygon points="{{ $pad }},{{ $h - $pad }} {{ $points }} {{ $w - $pad }},{{ $h - $pad }}" style="fill:var(--red);opacity:.08"/>
        <polyline points="{{ $points }}" fill="none" stroke-width="2.5" style="stroke:var(--red)"/>
        @foreach($series as $i => $p)<circle cx="{{ $x($i) }}" cy="{{ $y($p['value']) }}" r="3.5" style="fill:var(--red);stroke:var(--card)"><title>{{ $p['date'] }}: {{ $p['value'] }}</title></circle>@endforeach
        <text x="{{ $pad }}" y="{{ $h - 8 }}" font-size="11" style="fill:var(--faint)">{{ $series[0]['date'] }}</text>
        <text x="{{ $w - $pad }}" y="{{ $h - 8 }}" text-anchor="end" font-size="11" style="fill:var(--faint)">{{ end($series)['date'] }}</text>
    </svg>
@endif
