<div class="card">
    <form method="POST" action="{{ route('customer.workspaces.agency.seo.audit', [$agencyWorkspace->uid]) }}">
        @csrf
        <div class="ch" style="flex-wrap:wrap"><h2>Clients</h2><span class="sp"></span>
            <input class="in" type="search" placeholder="Search clients" aria-label="Search clients" data-for="clients">
            <select class="in" data-for="clients" data-key="automation" aria-label="Automation status"><option value="">Any automation</option><option>On</option><option>Paused</option><option>Waiting for first audit</option></select>
            <select class="in" data-for="clients" data-key="google" aria-label="Google status"><option value="">Any Google status</option><option>Connected</option><option>Not verified</option><option>Not connected</option></select>
            <button class="btn s" name="do" value="audit">Audit selected</button>
            <button class="btn s" name="do" value="pause">Pause</button>
            <button class="btn s" name="do" value="resume">Resume</button>
        </div>
        <div class="scroll">
            <table data-table="clients">
                <thead><tr>
                    <th><input type="checkbox" class="cb" data-check-all="clients" aria-label="Select all shown"></th>
                    <th data-sort>Client</th><th data-sort>Website</th><th data-sort>Health</th><th data-sort class="num">Avg map position</th><th data-sort class="num">Change</th>
                    <th data-sort class="num">Top 3</th><th data-sort class="num">Review requests</th><th data-sort class="num">Organic enquiries</th>
                    <th data-sort>Google</th><th data-sort>Automation</th><th data-sort>Last audit</th><th data-sort class="num">Pending</th><th>Next action</th><th></th>
                </tr></thead>
                <tbody>
                    @foreach($clients as $c)
                        <tr class="hov {{ $c['attention'] >= 100 ? 'attn' : '' }}" data-client-row="{{ $c['business']->uid }}" data-automation="{{ str_starts_with($c['automation'], 'Paused') ? 'Paused' : $c['automation'] }}" data-google="{{ $c['google'] }}">
                            <td><input type="checkbox" class="cb" name="clients[]" value="{{ $c['business']->uid }}" data-check="clients" aria-label="Select {{ $c['business']->name }}"></td>
                            <td data-v="{{ $c['business']->name }}"><a class="mgrow" style="flex-wrap:nowrap" href="{{ route('customer.workspaces.agency.seo.client', [$agencyWorkspace->uid, $c['business']->uid]) }}">@include('customer.agency.seo._avatar', ['business' => $c['business']]) <b>{{ $c['business']->name }}</b></a></td>
                            <td>{{ ['static' => 'Hosted site', 'builder' => 'MotionGrove', 'external' => 'External', 'none' => 'None'][$c['website']] ?? '—' }}</td>
                            <td data-v="{{ $c['health'] }}">@include('customer.agency.seo._ring', ['score' => $c['health']])</td>
                            <td class="num" data-v="{{ $c['position'] }}">{{ $c['position'] ?? '—' }}</td>
                            <td class="num" data-v="{{ $c['position_change'] }}">@if($c['position_change'] > 0)<span class="up">▲ {{ $c['position_change'] }}</span>@elseif($c['position_change'] < 0)<span class="dn">▼ {{ abs($c['position_change']) }}</span>@else —@endif</td>
                            <td class="num">{{ $c['tracked'] ? $c['top3'].' / '.$c['tracked'] : '—' }}</td>
                            <td class="num">{{ $c['requests'] }}</td>
                            <td class="num" data-v="{{ $c['enquiries'] }}">{{ $c['enquiries'] ?? '—' }}</td>
                            <td><span class="pill {{ $c['google'] === 'Connected' ? 'g' : ($c['google'] === '—' ? '' : 'a') }}">{{ $c['google'] }}</span></td>
                            <td><span class="pill {{ $c['automation'] === 'On' ? 'g' : 'a' }}">{{ $c['automation'] }}</span></td>
                            <td data-v="{{ $c['audited']?->timestamp }}">{{ $c['error'] ?: ($c['audited']?->diffForHumans() ?? 'Never') }}</td>
                            <td class="num">{{ $c['pending'] }}</td>
                            <td style="max-width:260px;overflow:hidden;text-overflow:ellipsis">{{ $c['next'] ?? '—' }}</td>
                            <td><a class="btn s" href="{{ route('customer.workspaces.agency.seo.report', [$agencyWorkspace->uid, $c['business']->uid]) }}" data-report-link>Monthly report</a></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <div class="pad mgrow" data-pager="clients"><span class="note" data-count></span><span class="sp"></span><button type="button" class="btn s" data-prev>Previous</button><button type="button" class="btn s" data-next>Next</button></div>
    </form>
</div>
