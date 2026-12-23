<div class="tl pad">
    @forelse($items as $a)
        <div class="tli">
            <span class="d pill {{ $a->result === 'failed' ? 'r' : 'g' }}">{{ $a->result === 'failed' ? '!' : '✓' }}</span>
            <div>
                <div><b>{{ $a->message }}</b></div>
                <div class="note">{{ $a->occurred_at->format('M j, Y g:i A') }} · {{ $a->trigger === 'manual' ? 'by a person' : $a->trigger }}@if($a->rule_id) · rule {{ $a->rule_id }}@endif @if($a->cost_micros) · {{ \App\Library\AgencySeo\AgencyBudget::money($a->cost_micros) }}@endif</div>
                @if($a->verification)<div class="sm up">Verified: {{ $a->verification }}</div>@endif
                @if($a->failure_reason)<div class="sm dn">{{ $a->failure_reason }}</div>@endif
                @if($a->old_value !== null || $a->new_value !== null)
                    <details class="sm"><summary class="mut">What changed</summary>
                        <div>Before: {{ implode('; ', array_map('strval', (array) ($a->old_value['v'] ?? '—'))) }}</div>
                        <div>After: {{ implode('; ', array_map('strval', (array) ($a->new_value['v'] ?? '—'))) }}</div>
                    </details>
                @endif
            </div>
        </div>
    @empty
        <div class="empty"><div class="mut">Nothing has happened yet.</div></div>
    @endforelse
</div>
