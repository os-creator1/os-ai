@extends('layouts/contentLayoutMaster')

{{--
    Agency → Client SEO (docs/product/AGENCY-SEO-BOARD.md). Every row comes from an ACTIVE Agency<->Client relationship of
    this exact Agency Workspace (AgencySeoBoardController). The "SEO this week" list is AgencySeoBoard::actions(): the few
    things that move each client toward the local top 3, most important first. Google drafts of every client can be
    approved here, item by item. Every value is rendered with escaped Blade output only.
--}}

@section('title', 'Client SEO')

@section('content')
<section id="agency-seo-board" data-page="agency-seo-board">
    <div class="mb-2">
        <h2 class="mb-50">Client SEO</h2>
        <p class="text-muted mb-0">Daily site checks and local search planning for active clients. Review public Google drafts and paid tracking together.</p>
    </div>

    <x-flash-alert class="mb-2" />

    @if($capped ?? false)
        <x-alert variant="warning" class="mb-2" title="Showing the first {{ \App\Library\LocalSeo\AgencySeoBoard::MAX_BUSINESSES }} clients">Clients are listed by name. Open any other client's report from Clients.</x-alert>
    @endif

    @if(count($rows) === 0)
        <x-alert variant="info" title="No clients yet">Clients you manage appear here with their SEO to-do list.</x-alert>
    @else
        <div class="card mb-2" data-section="this-week">
            <div class="card-body">
                <h3 class="h5 mb-1">This week</h3>
                @php $open = collect($rows)->filter(fn ($row) => count($row['actions']) > 0); @endphp
                @if($open->isEmpty())
                    <p class="text-muted mb-0">Nothing to do: every client is on track.</p>
                @else
                    @foreach($open as $row)
                        <div class="mb-1" data-client="{{ $row['business']->uid }}">
                            <div class="fw-bold">
                                <a href="{{ route('customer.workspaces.clients.show', [$agencyWorkspace->uid, $row['workspace_uid']]) }}">{{ $row['business']->name }}</a>
                            </div>
                            <ul class="mb-0">
                                @foreach(array_slice($row['actions'], 0, 4) as $action)
                                    <li data-action="{{ $action['key'] }}">{{ $action['text'] }}</li>
                                @endforeach
                                @if(count($row['actions']) > 4)
                                    <li class="text-muted">and {{ count($row['actions']) - 4 }} more</li>
                                @endif
                            </ul>
                        </div>
                    @endforeach
                @endif
            </div>
        </div>

        @if(($publishingEnabled && $drafts->isNotEmpty()) || $plans->isNotEmpty())
            <div class="card mb-2" data-section="google-drafts">
                <div class="card-body">
                    <h3 class="h5 mb-1">Approval queue</h3>
                    <form method="POST" action="{{ route('customer.workspaces.agency.seo.approve', [$agencyWorkspace->uid]) }}">
                        @csrf
                        @foreach($plans as $row)
                            @php $plan = $row['routine']['proposal']; @endphp
                            <label class="d-block border rounded p-1 mb-1">
                                @if($canSpend)
                                    <input type="checkbox" name="plans[]" value="{{ $row['business']->uid }}:{{ $plan['hash'] }}">
                                @else
                                    <strong>Requires direct agency owner sign-in</strong>
                                @endif
                                <strong>{{ $row['business']->name }} · Start paid tracking</strong><br>
                                “{{ $plan['phrase'] }}” in {{ $plan['area'] }} · mobile Maps and organic search every {{ $plan['days'] }} days until stopped.
                                Estimated USD {{ number_format($plan['cost'] / 1000000, 6) }} per cycle.
                                Business monthly cap USD {{ number_format($plan['cap'] / 1000000, 6) }} shared across searches, under the agency budget.
                            </label>
                        @endforeach
                        @if($publishingEnabled && $drafts->isNotEmpty())
                        <h4 class="h6">Google drafts waiting for approval ({{ $drafts->count() }})</h4>
                        @foreach($drafts as $item)
                            <div class="form-check border rounded p-1 ps-4 mb-50">
                                <input class="form-check-input" type="checkbox" name="items[]" value="{{ $item->uid }}" id="draft-{{ $item->uid }}">
                                <label class="form-check-label w-100" for="draft-{{ $item->uid }}">
                                    <span class="fw-bold">{{ $businessNames[$item->business_id] ?? '' }}</span>
                                    <span class="text-muted">· {{ ['post' => 'Post', 'photo' => 'Photo', 'review_reply' => 'Review reply'][$item->kind] ?? $item->kind }}</span><br>
                                    @if($item->kind === 'photo')
                                        <span class="text-muted">{{ $item->asset?->alt_text ?: 'Website photo' }}</span>
                                    @else
                                        {{ $item->body }}
                                    @endif
                                </label>
                            </div>
                        @endforeach
                        @endif
                        @if($canSpend || ($publishingEnabled && $drafts->isNotEmpty()))
                        <x-button type="submit" variant="primary" icon="check" class="mt-1">Approve selected</x-button>
                        <p class="text-muted small mt-50 mb-0">To change a text first, open the client's Google posts page.</p>
                        @endif
                    </form>
                </div>
            </div>
        @endif

        <div class="card" data-section="clients">
            <div class="table-responsive">
                <table class="table mb-0">
                    <thead>
                        <tr>
                            <th scope="col">Client</th>
                            <th scope="col">Best map spot</th>
                            <th scope="col">Google profile</th>
                            <th scope="col">Reviews asked (30 days)</th>
                            <th scope="col">Website</th>
                            <th scope="col">To do</th>
                            <th scope="col"><span class="visually-hidden">Report</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($rows as $row)
                            @php $f = $row['facts']; @endphp
                            <tr data-client-row="{{ $row['business']->uid }}">
                                <td><a href="{{ route('customer.workspaces.clients.show', [$agencyWorkspace->uid, $row['workspace_uid']]) }}">{{ $row['business']->name }}</a>
                                    @if($row['routine'])
                                        <details class="mt-50">
                                            <summary>Checked {{ $row['routine']['at'] }}</summary>
                                            @foreach($row['routine']['notes'] as $note)
                                                <div class="text-wrap">{{ $note }}</div>
                                            @endforeach
                                        </details>
                                    @else
                                        <div class="text-muted small">Awaiting daily check</div>
                                    @endif
                                </td>
                                <td>{{ $f['best_local_position'] !== null ? '#'.$f['best_local_position'] : ($f['tracked_keywords'] > 0 ? 'Not in the top results yet' : 'Not tracked') }}</td>
                                <td>{{ ! $f['gbp_connected'] ? 'Not connected' : (! $f['gbp_verified'] ? 'Not verified' : 'Connected') }}</td>
                                <td>{{ $f['reviews_30d'] }}{{ $f['auto_reviews'] ? ' · automatic' : '' }}</td>
                                <td>{{ ! $f['website_published'] ? ($f['built_site'] ? 'Built site found' : 'Unconfirmed') : ($f['audit_critical'] > 0 ? $f['audit_critical'].' critical issues' : 'Live') }}</td>
                                <td>{{ count($row['actions']) }}</td>
                                <td><a href="{{ route('customer.workspaces.agency.seo.report', [$agencyWorkspace->uid, $row['business']->uid]) }}" data-report-link>Monthly report</a></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @endif
</section>
@endsection
