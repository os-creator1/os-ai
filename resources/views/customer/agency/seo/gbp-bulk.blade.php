@extends('customer.agency.seo._layout')
@section('seo-page', 'gbp')
@section('seo-title', 'Prepare for several clients')
@section('seo-sub', 'Preview each business first. Nothing is sent to Google until it is approved.')
@section('seo-actions')
    <a class="btn q" href="{{ route('customer.workspaces.agency.seo.gbp', [$agencyWorkspace->uid]) }}">Back to Google profiles</a>
@endsection
@section('seo')
    <style>.mgseo select.in,.mgseo input.in{max-width:100%}.mgseo form label{max-width:100%}</style>
    @php $operations = \App\Library\GbpAutopilot\BulkPrepare::OPERATIONS; @endphp

    @if($results !== null)
        @if(collect($results)->contains('status', 'waiting'))
            <meta http-equiv="refresh" content="5">
            <p class="note">Still preparing. This page refreshes itself.</p>
        @endif
        <form method="POST" action="{{ route('customer.workspaces.agency.seo.tasks.bulk', [$agencyWorkspace->uid]) }}" class="card">@csrf
            <div class="ch"><h2>{{ $operations[$input['operation']] }}: {{ collect($results)->where('status', 'prepared')->count() }} of {{ count($results) }} prepared</h2></div>
            <div class="list">
                @foreach($results as $row)
                    <div class="pad" style="border-bottom:1px solid var(--line2)">
                        <b>{{ $row['name'] }}</b> <span class="pill {{ ['prepared' => 'g', 'failed' => 'r'][$row['status']] ?? 'a' }}">{{ ucfirst($row['status']) }}</span>
                        <div class="mut sm">{{ $row['note'] }}</div>
                        @foreach($row['tasks'] as $task)
                            <label class="chk"><input type="checkbox" class="cb" name="items[]" value="{{ $task->uid }}|{{ $task->token() }}">
                                <span class="sp">{{ $task->title }}: {{ \Illuminate\Support\Str::limit((string) ($task->proposed_value['v'] ?? ''), 750) }}</span></label>
                        @endforeach
                    </div>
                @endforeach
            </div>
            @if(collect($results)->sum(fn ($r) => count($r['tasks'])))
                <div class="pad"><button class="btn p" name="do" value="approve">Approve ticked</button> <button class="btn q" name="do" value="reject">Withdraw ticked</button></div>
            @endif
        </form>
        @if(collect($results)->where('status', 'failed')->isNotEmpty())
            <form method="POST" action="{{ route('customer.workspaces.agency.seo.gbp.prepare', [$agencyWorkspace->uid]) }}" class="card">@csrf
                @foreach(array_diff_key($input, ['clients' => 1, '_token' => 1, 'step' => 1]) as $k => $v)<input type="hidden" name="{{ $k }}" value="{{ $v }}">@endforeach
                @foreach(collect($results)->where('status', 'failed') as $row)<input type="hidden" name="clients[]" value="{{ $row['uid'] }}">@endforeach
                <div class="pad"><button class="btn" name="step" value="prepare">Retry the failed clients</button></div>
            </form>
        @endif
    @elseif($preview !== null)
        <form method="POST" action="{{ route('customer.workspaces.agency.seo.gbp.prepare', [$agencyWorkspace->uid]) }}" class="card">@csrf
            @foreach(array_diff_key($input, ['clients' => 1, '_token' => 1, 'step' => 1]) as $k => $v)<input type="hidden" name="{{ $k }}" value="{{ $v }}">@endforeach
            <div class="ch"><h2>{{ $operations[$input['operation']] }}: preview</h2></div>
            <div class="list">
                @foreach($preview as $row)
                    <label class="chk pad" style="border-bottom:1px solid var(--line2);align-items:flex-start">
                        <input type="checkbox" class="cb" name="clients[]" value="{{ $row['uid'] }}" @checked($row['eligible']) @disabled(! $row['eligible'])>
                        <span class="sp"><b>{{ $row['name'] }}</b>@unless($row['eligible']) <span class="pill a">Left out</span>@endunless<br><span class="mut sm">{{ $row['line'] }}</span></span>
                    </label>
                @endforeach
            </div>
            <div class="pad">
                @if(collect($preview)->where('eligible', true)->isNotEmpty())<button class="btn p" name="step" value="prepare">Prepare for the ticked clients</button>@endif
                <p class="note">Untick any client to leave it out. Preparing only adds to the approval queue.</p>
            </div>
        </form>
    @else
        <form method="GET" class="card"><div class="pad mgrow">
            <label>Business type <select class="in" name="industry"><option value="">Any</option>@foreach($industries as $i)<option value="{{ $i }}" @selected(($filters['industry'] ?? '') === $i)>{{ \Illuminate\Support\Str::headline($i) }}</option>@endforeach</select></label>
            <label>Town contains <input class="in" name="city" value="{{ $filters['city'] ?? '' }}"></label>
            <label>Google <select class="in" name="connection">@foreach(['' => 'Any', 'connected' => 'Connected', 'not_connected' => 'Not connected'] as $k => $label)<option value="{{ $k }}" @selected(($filters['connection'] ?? '') === $k)>{{ $label }}</option>@endforeach</select></label>
            <button class="btn s">Filter</button>
        </div></form>
        <form method="POST" action="{{ route('customer.workspaces.agency.seo.gbp.prepare', [$agencyWorkspace->uid]) }}" class="card">@csrf
            <div class="ch"><h2>What and for whom</h2></div>
            <div class="pad">
                <div class="mgrow"><label>Prepare <select class="in" name="operation">@foreach($operations as $k => $label)<option value="{{ $k }}" @selected(old('operation') === $k)>{{ $label }}</option>@endforeach</select></label></div>
                <div class="mgrow" style="margin-top:8px"><span class="mut sm">For holiday hours:</span>
                    <label>Date <input class="in" type="date" name="date" value="{{ old('date') }}"></label>
                    <label class="chk" style="display:inline-flex"><input type="checkbox" class="cb" name="closed" value="1" @checked(old('closed'))><span>Closed</span></label>
                    <label>Opens <input class="in" type="time" name="open" value="{{ old('open') }}"></label>
                    <label>Closes <input class="in" type="time" name="close" value="{{ old('close') }}"></label>
                </div>
            </div>
            @if($clients === [])
                <div class="empty">No client matches.</div>
            @else
                <div class="pad"><label class="chk"><input type="checkbox" class="cb" data-check-all="bulk" checked><span class="sp">All {{ count($clients) }} shown clients</span></label></div>
                <div class="list">
                    @foreach($clients as $row)
                        <label class="chk pad" style="border-bottom:1px solid var(--line2)"><input type="checkbox" class="cb" name="clients[]" value="{{ $row['business']->uid }}" data-check="bulk" checked>
                            <span class="sp">{{ $row['business']->name }}</span><span class="mut sm">{{ $row['city'] ?: 'No town' }} · {{ $row['connected'] ? 'Connected' : 'Not connected' }}</span></label>
                    @endforeach
                </div>
                <div class="pad"><button class="btn p" name="step" value="preview">Preview</button></div>
            @endif
        </form>
    @endif
@endsection
