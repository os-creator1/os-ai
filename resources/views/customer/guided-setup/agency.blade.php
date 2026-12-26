@extends('layouts/contentLayoutMaster')

@section('title', 'Client setup')

@section('page-style')
    <style>.gs-card { overflow-wrap: anywhere; }</style>
@endsection

@section('content')
    @if(session('guided_setup_status'))<div class="alert alert-success p-1">{{ session('guided_setup_status') }}</div>@endif
    @if($errors->any())<div class="alert alert-danger p-1">@foreach($errors->all() as $error)<div>{{ $error }}</div>@endforeach</div>@endif

    <div class="row">
        @foreach(['Drafts' => $summary['total'], 'Built' => $summary['built'], 'Activated' => $summary['activated'], 'Average progress' => $summary['average_percent'].'%'] as $label => $value)
            <div class="col-6 col-md-3"><div class="card"><div class="card-body p-1"><div class="text-muted small">{{ $label }}</div><div class="h3 mb-0">{{ $value }}</div></div></div></div>
        @endforeach
    </div>
    <p class="text-muted small">
        @if($summary['median_minutes'] !== null) Typical time to build: {{ $summary['median_minutes'] }} min. @endif
        @if($summary['first_action']) First lead or approval recorded for {{ $summary['first_action'] }}. @endif
        @if($summary['drop_off']) Stopped for 3+ days after: @foreach($summary['drop_off'] as $step => $count) {{ $step }} ({{ $count }})@if(! $loop->last), @endif @endforeach. @endif
        @if($summary['connections']) Connected: @foreach($summary['connections'] as $key => $count) {{ str_replace('_', ' ', $key) }} ({{ $count }})@if(! $loop->last), @endif @endforeach. @endif
    </p>

    <div class="row">
        <div class="col-lg-4">
            <div class="card"><div class="card-body">
                <h4 class="card-title">New client draft</h4>
                <form method="POST" action="{{ route('customer.guided-setup.agency.drafts.store', ['workspaceUid' => $workspace->uid]) }}">
                    @csrf
                    <label class="form-label" for="gs-name">Business name</label><input class="form-control mb-50" id="gs-name" name="name" required maxlength="120">
                    <label class="form-label" for="gs-site">Website</label><input class="form-control mb-50" id="gs-site" name="website" placeholder="client.com">
                    <label class="form-label" for="gs-email">Client email</label><input class="form-control mb-50" id="gs-email" type="email" name="email">
                    <label class="form-label" for="gs-type">Business type</label>
                    <select class="form-select mb-50" id="gs-type" name="type"><option value="">Work it out from the website</option>@foreach($playbooks as $p)<option value="{{ $p->key }}">{{ $p->label }}</option>@endforeach</select>
                    <label class="form-label" for="gs-c">City (optional)</label><input class="form-control mb-50" id="gs-c" name="city">
                    <label class="form-label" for="gs-tpl">Template</label>
                    <select class="form-select mb-1" id="gs-tpl" name="template"><option value="">None</option>@foreach($templates as $t)<option value="{{ $t->uid }}">{{ $t->name }}</option>@endforeach</select>
                    <button class="btn btn-primary">Prepare draft</button>
                </form>
            </div></div>

            <div class="card"><div class="card-body">
                <h4 class="card-title">Import a client list</h4>
                <p class="small text-muted">A CSV or Excel file with a <code>name</code> column; optional website, email, business type, phone, city, region. One separate draft per client. No accounts, subscriptions or invitations are created.</p>
                <form method="POST" enctype="multipart/form-data" action="{{ route('customer.guided-setup.agency.import', ['workspaceUid' => $workspace->uid]) }}">
                    @csrf
                    <input class="form-control mb-50" type="file" name="file" accept=".csv,.txt,.xlsx" required aria-label="Client list">
                    <select class="form-select mb-1" name="template" aria-label="Template"><option value="">No template</option>@foreach($templates as $t)<option value="{{ $t->uid }}">{{ $t->name }}</option>@endforeach</select>
                    <button class="btn btn-outline-primary">Import</button>
                </form>
            </div></div>

            <div class="card"><div class="card-body">
                <h4 class="card-title">Onboarding template</h4>
                <form method="POST" action="{{ route('customer.guided-setup.agency.templates.store', ['workspaceUid' => $workspace->uid]) }}">
                    @csrf
                    <input class="form-control mb-50" name="name" placeholder="Template name" required maxlength="120" aria-label="Template name">
                    <select class="form-select mb-50" name="playbook_key" aria-label="Industry"><option value="">Detect the industry</option>@foreach($playbooks as $p)<option value="{{ $p->key }}">{{ $p->label }}</option>@endforeach</select>
                    <select class="form-select mb-50" name="country_code" aria-label="Country"><option value="">Country…</option>@foreach($locale['countries'] as $code => $label)<option value="{{ $code }}">{{ $label }}</option>@endforeach</select>
                    <select class="form-select mb-50" name="timezone" aria-label="Timezone"><option value="">Timezone…</option>@foreach($locale['timezones'] as $code => $label)<option value="{{ $code }}">{{ $label }}</option>@endforeach</select>
                    <select class="form-select mb-50" name="currency_code" aria-label="Currency"><option value="">Currency…</option>@foreach($locale['currencies'] as $code => $label)<option value="{{ $code }}">{{ $label }}</option>@endforeach</select>
                    <input class="form-control mb-50" name="deposit" placeholder="Usual deposit terms (optional)" aria-label="Deposit terms">
                    <textarea class="form-control mb-1" name="cancellation" rows="2" placeholder="Usual cancellation terms (optional)" aria-label="Cancellation terms"></textarea>
                    <button class="btn btn-outline-primary">Save template</button>
                </form>
                @if($templates->isNotEmpty())<p class="small text-muted mt-1 mb-0">Saved: {{ $templates->pluck('name')->implode(', ') }}</p>@endif
            </div></div>
        </div>

        <div class="col-lg-8">
            <div class="card"><div class="card-body">
                <h4 class="card-title">Client drafts</h4>
                @if(collect($readiness)->contains(fn ($r) => $r['state'] === 'Ready to apply'))
                    <form method="POST" id="gs-apply-many" class="border rounded p-1 mb-1" action="{{ route('customer.guided-setup.agency.apply', ['workspaceUid' => $workspace->uid]) }}">
                        @csrf
                        <div class="small mb-50">Tick clients below, then set them up together (up to {{ (int) config('guided_setup.agency.apply_batch', 5) }} per press).</div>
                        @include('customer.guided-setup._agency-apply-options', ['prefix' => 'many'])
                        <button class="btn btn-sm btn-primary">Set up selected</button>
                    </form>
                @endif
                @forelse($drafts as $draft)
                    @php $r = $readiness[$draft->id]; $owner = $draft->client_email ? ($suggestedClients[$draft->client_email] ?? null) : null; @endphp
                    <div class="border-top py-1 d-flex flex-wrap justify-content-between gap-1" data-role="client-draft">
                        <div class="flex-grow-1" style="min-width: 14rem">
                            @if($r['state'] === 'Ready to apply' || ($draft->configured_at && $r['failures']))
                                <input class="form-check-input me-50" type="checkbox" name="drafts[]" value="{{ $draft->uid }}" form="gs-apply-many" aria-label="Select {{ $draft->label }}">
                                <input type="hidden" name="preview[{{ $draft->uid }}]" value="{{ $previews[$draft->id] }}" form="gs-apply-many">
                            @endif
                            <strong>{{ $draft->label }}</strong> <span class="badge bg-light-secondary">{{ $percents[$draft->id] }}%</span>
                            <span class="badge bg-light-{{ $r['failures'] ? 'danger' : ($r['state'] === 'Finished' ? 'success' : 'info') }}">{{ $r['state'] }}</span>
                            @if($draft->client_email)<div class="small text-muted gs-card">{{ $draft->client_email }}</div>@endif
                            @foreach($r['failures'] as $failure)<div class="small text-danger">{{ $failure }}</div>@endforeach
                            @if($r['missing'] && ! $draft->configured_at)<div class="small"><strong>Missing:</strong> {{ implode(' · ', $r['missing']) }}</div>@endif
                            @if($r['blocker'] && $draft->shared_with_workspace_id)<div class="small"><strong>Waiting on:</strong> {{ $r['blocker'] }}</div>@endif
                            @if($draft->configured_at && ! $draft->activated_at && $r['client'])<div class="small" data-role="client-steps"><strong>Still needs the client:</strong> {{ implode(' · ', $r['client']) }}</div>@endif
                            <details class="small mt-25">
                                <summary>What gets prepared, and what the client does</summary>
                                <div class="mt-25"><strong>Ready from what we have:</strong> {{ implode(' · ', $r['ready']) }}</div>
                                @if($r['client'])<div class="mt-25"><strong>Only the client can:</strong><ul class="mb-0">@foreach($r['client'] as $line)<li>{{ $line }}</li>@endforeach</ul></div>@endif
                            </details>
                        </div>
                        @if(! $draft->business)
                            <div class="d-flex flex-wrap gap-50 align-items-start">
                                <a class="btn btn-sm btn-outline-primary" href="{{ route('customer.guided-setup.show', ['session' => $draft->uid]) }}">Open draft</a>
                                @if($clients->isNotEmpty())
                                    <form method="POST" class="d-flex gap-50" action="{{ route('customer.guided-setup.agency.drafts.share', ['workspaceUid' => $workspace->uid, 'session' => $draft->uid]) }}">
                                        @csrf
                                        <select class="form-select form-select-sm" name="client" required aria-label="Client account">
                                            <option value="">Client account…</option>
                                            @foreach($clients as $c)<option value="{{ $c->uid }}" @selected((int) $c->id === (int) $draft->shared_with_workspace_id || (! $draft->shared_with_workspace_id && $owner !== null && (int) $c->owner_user_id === (int) $owner))>{{ $c->name }}</option>@endforeach
                                        </select>
                                        <button class="btn btn-sm btn-primary">Hand over</button>
                                    </form>
                                @endif
                            </div>
                        @endif
                        @if($r['state'] === 'Ready to apply' || ($draft->configured_at && $draft->shared_with_workspace_id))
                            <form method="POST" class="w-100" action="{{ route('customer.guided-setup.agency.drafts.apply', ['workspaceUid' => $workspace->uid, 'session' => $draft->uid]) }}">
                                @csrf
                                <input type="hidden" name="preview[{{ $draft->uid }}]" value="{{ $previews[$draft->id] }}">
                                @include('customer.guided-setup._agency-apply-options', ['prefix' => $draft->id, 'built' => (bool) $draft->configured_at])
                                <button class="btn btn-sm {{ $draft->configured_at ? 'btn-outline-primary' : 'btn-primary' }}">{{ $draft->configured_at ? 'Add anything missing' : 'Set up their account' }}</button>
                            </form>
                        @endif
                    </div>
                @empty
                    <p class="text-muted mb-0">No drafts yet.</p>
                @endforelse
            </div></div>
        </div>
    </div>
@endsection
