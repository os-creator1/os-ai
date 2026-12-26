{{-- The next 30 days, read-only. Shared by the agency and self-managed screens. --}}
@php $show = fn ($v): string => is_array($v) ? implode('; ', array_map(fn ($x) => is_scalar($x) ? (string) $x : (string) json_encode($x), $v)) : (string) ($v ?? '—'); @endphp
<div class="banner b"><span>Preview only. Nothing on this page is saved, queued or sent to Google.</span></div>
<div class="card" data-section="posts"><div class="ch"><h2>Posts, next 30 days</h2></div>
    @if($preview['posts'] === [])<div class="empty">No post can be written yet: record a service and a town.</div>@else
        <div class="list">@foreach($preview['posts'] as $p)
            <div class="pad" style="border-bottom:1px solid var(--line2);display:flex;gap:12px;flex-wrap:wrap">
                @if($p['photo'])<img src="{{ $p['photo'] }}" alt="{{ $p['photo_alt'] }}" style="width:96px;height:96px;object-fit:cover;border-radius:8px">@else<span class="pill a" style="align-self:flex-start">No photo</span>@endif
                <div style="flex:1 1 220px;min-width:0">
                    <b>{{ \Illuminate\Support\Carbon::parse($p['date'])->format('D j M') }}</b> <span class="pill {{ $p['state'] === 'Would be drafted' ? 'a' : 'b' }}">{{ $p['state'] }}</span>
                    <div>{{ $p['body'] }}</div>
                    <div class="mut sm" style="overflow-wrap:anywhere">{{ $p['cta'] === 'BOOK' ? 'Book button: '.$p['url'] : ($p['cta'] === 'CALL' ? 'Call now button' : 'No button') }}</div>
                </div>
            </div>
        @endforeach</div>
    @endif
</div>
<div class="card" data-section="changes"><div class="ch"><h2>Proposed profile changes</h2></div>
    @if($preview['changes'] === [])<div class="empty">None waiting.</div>@else
        <div class="list">@foreach($preview['changes'] as $c)<div class="pad" style="border-bottom:1px solid var(--line2);overflow-wrap:anywhere"><b>{{ $c['title'] }}</b>
            <div class="mut sm">Now: {{ $show($c['now']) }}</div><div>Proposed: {{ $show($c['proposed']) }}</div></div>@endforeach</div>
    @endif
</div>
<div class="card" data-section="replies"><div class="ch"><h2>Review reply drafts</h2></div>
    @if($preview['replies'] === [])<div class="empty">No unanswered review has a draft.</div>@else
        <div class="list">@foreach($preview['replies'] as $r)<div class="pad" style="border-bottom:1px solid var(--line2)">
            <b>{{ $r['rating'] }} stars</b> @if($r['person'])<span class="pill a">A person must approve this one</span>@endif
            @if($r['review'])<div class="mut sm">“{{ $r['review'] }}”</div>@endif<div>{{ $r['body'] }}</div></div>@endforeach</div>
    @endif
    <div class="pad"><a class="btn s q" style="white-space:normal;height:auto" href="{{ $self_url }}?reviews=1">Show reply wording for current reviews</a></div>
</div>
<div class="card" data-section="costs"><div class="ch"><h2>Expected provider costs</h2></div>
    <div class="list">@foreach($preview['costs'] as [$what, $cost])<div class="chk"><span class="sp">{{ $what }}</span><span>{{ $cost }}</span></div>@endforeach</div>
</div>
