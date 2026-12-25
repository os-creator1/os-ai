{{-- Google Business Profile figures, read from Google when the report is opened and never stored with it. --}}
<section aria-labelledby="gbp-heading" data-section="google-business-profile">
    <h2 id="gbp-heading">Google Business Profile</h2>
    @if(! $gbp['available'])
        <p class="muted">Google did not return figures for this profile just now.</p>
    @else
        @if($gbp['totals'])
            <div style="overflow-x:auto"><table><thead><tr><th scope="col">Measure</th><th scope="col">This month</th><th scope="col">Month before</th></tr></thead><tbody>
                @foreach($gbp['metrics'] as $m)
                    <tr><td>{{ $m['label'] }}</td><td>{{ $m['current'] ?? 'Not available' }}</td><td>{{ $m['previous'] ?? 'Not available' }}</td></tr>
                @endforeach
                <tr><td>New reviews</td><td>{{ $gbp['reviews_received'] ?? 'Not available' }}</td><td>{{ $gbp['reviews_received_previous'] ?? 'Not available' }}</td></tr>
            </tbody></table></div>
        @elseif($gbp['daily'] !== [])
            <p class="muted">Daily figures as Google reports them.</p>
            <div style="overflow-x:auto;max-height:420px"><table><thead><tr><th scope="col">Date</th>@foreach($gbp['daily_labels'] as $label)<th scope="col">{{ $label }}</th>@endforeach</tr></thead><tbody>
                @foreach($gbp['daily'] as $day)
                    <tr><td style="white-space:nowrap">{{ $day['date'] }}</td>@foreach($gbp['daily_labels'] as $metric => $label)<td>{{ $day['values'][$metric] ?? '—' }}</td>@endforeach</tr>
                @endforeach
            </tbody></table></div>
        @else
            <p class="muted">Google has not reported daily figures for this month yet.</p>
        @endif
        <p>Rating today: {{ $gbp['rating'] ?? 'not available' }} from {{ $gbp['review_count'] ?? 'an unknown number of' }} reviews. Reviews waiting for a reply: {{ $gbp['unanswered'] }}.</p>
    @endif
    @if($gbp['competitors'] !== [])
        <h2>Nearby competitors (last map scan)</h2>
        <div style="overflow-x:auto"><table><thead><tr><th scope="col">Business</th><th scope="col">Rating</th><th scope="col">Reviews</th></tr></thead><tbody>
            @foreach($gbp['competitors'] as $c)<tr><td>{{ $c['name'] }}</td><td>{{ $c['rating'] ?? '—' }}</td><td>{{ $c['reviews'] ?? '—' }}</td></tr>@endforeach
        </tbody></table></div>
    @endif
    @if($gbp['recommendations'] !== [])
        <h2>Recommended next for your profile</h2>
        <ul>@foreach($gbp['recommendations'] as $line)<li>{{ $line }}</li>@endforeach</ul>
    @endif
    <p class="muted">Source: Google Business Profile, read {{ $gbp['read_at'] }}. Google reports a few days late, so a recent month may be incomplete. Suggestions are not promises about ranking.</p>
</section>
