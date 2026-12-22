@extends('layouts/contentLayoutMaster')

@section('title', $workspace->name)

@section('content')
    {{-- Platform Owner / Admin V1 — the support cockpit: the canonical access
         decision first, then the subscription and Agency facts that explain it.
         A separate section from #admin-workspace-show on purpose: that
         section is pinned to carry no mutation controls. --}}
    <section id="admin-workspace-support">
        <div class="row">
            <div class="col-12">
                @if (session('po_flash_success'))
                    <x-alert variant="success" role="status">{{ session('po_flash_success') }}</x-alert>
                @endif
                @if (session('po_flash_error'))
                    <x-alert variant="danger">{{ session('po_flash_error') }}</x-alert>
                @endif

                @include('admin.platform-owner.partials.access')
                @include('admin.platform-owner.partials.subscription')
                @include('admin.platform-owner.partials.offers')
                @include('admin.platform-owner.partials.agency')
                @if ($workspace->is_active && ! ($support['agency']['relationship'] ?? null)
                    && app(\App\Library\Workspace\AgencyClientRelationshipManager::class)->isPlatformRelationshipOperator((int) auth()->id()))
                    <a class="btn btn-outline-primary mb-2" href="{{ route('admin.workspaces.agency.review', $workspace) }}">Assign agency</a>
                @endif
            </div>
        </div>
    </section>

    <section id="admin-workspace-show">
        <div class="row">
            <div class="col-12">
                <x-card title="{{ $workspace->name }}">
                    <dl class="row">
                        <dt class="col-sm-3">Uid</dt>
                        <dd class="col-sm-9">{{ $workspace->uid }}</dd>

                        <dt class="col-sm-3">Status</dt>
                        <dd class="col-sm-9">
                            @if ($workspace->is_active)
                                <x-badge variant="success">Active</x-badge>
                            @else
                                <x-badge variant="neutral">Inactive</x-badge>
                            @endif
                        </dd>

                        <dt class="col-sm-3">Owner</dt>
                        <dd class="col-sm-9">{{ $workspace->owner?->displayName() ?? 'Unknown' }}</dd>

                        <dt class="col-sm-3">Owner email</dt>
                        <dd class="col-sm-9">{{ $workspace->owner?->email ?? '—' }}</dd>

                        @if ($workspace->owner && $workspace->owner->is_customer && ! $workspace->owner->is_admin)
                            @can('edit customer')
                                <dt class="col-sm-3">Support access</dt>
                                <dd class="col-sm-9">
                                    <a href="{{ route('admin.customers.login_as', $workspace->owner) }}" data-testid="po-login-as">Open this customer's account</a>
                                    <span class="text-muted small d-block">Signs you in as the customer through the existing support mechanism. A banner with a return link stays visible; the Platform Owner pages are unavailable until you return.</span>
                                </dd>
                            @endcan
                        @endif

                        <dt class="col-sm-3">Created</dt>
                        <dd class="col-sm-9">{{ $workspace->created_at?->toDateTimeString() ?? '—' }}</dd>

                        <dt class="col-sm-3">Updated</dt>
                        <dd class="col-sm-9">{{ $workspace->updated_at?->toDateTimeString() ?? '—' }}</dd>
                    </dl>
                </x-card>
            </div>

            <div class="col-12">
                <x-card title="Memberships">
                    @if ($support['memberships']->isEmpty())
                        <x-empty-state icon="inbox" title="This Workspace has no members." />
                    @else
                        <x-table :headers="['Name', 'Email', 'Role', 'Business access', 'Status']">
                            @foreach ($support['memberships'] as $membership)
                                <tr>
                                    <td>{{ $membership->user?->displayName() ?? 'Unknown' }}</td>
                                    <td>{{ $membership->user?->email ?? '—' }}</td>
                                    <td>{{ ucfirst($membership->role->value) }}</td>
                                    <td>
                                        @if ($membership->business_access_scope->value === 'all')
                                            All Businesses
                                        @elseif ($membership->assignedBusinesses->isEmpty())
                                            No Businesses assigned
                                        @else
                                            {{ $membership->assignedBusinesses->pluck('name')->implode(', ') }}
                                        @endif
                                    </td>
                                    <td>
                                        @if ($membership->is_active)
                                            <x-badge variant="success">Active</x-badge>
                                        @else
                                            <x-badge variant="neutral">Inactive</x-badge>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </x-table>
                        @if ($support['membersTruncated'])
                            <p class="text-muted mt-2 mb-0">Showing the first {{ \App\Library\PlatformOwner\WorkspaceSupportReader::MAX_MEMBERS }} members.</p>
                        @endif
                    @endif
                </x-card>
            </div>
        </div>
    </section>

    {{-- Platform Owner / Admin V1 — Businesses with their Locations, access,
         payer and provider STATUS, then the recent audit rows. Read-only. --}}
    <section id="admin-workspace-operations">
        <div class="row">
            <div class="col-12">
                @include('admin.platform-owner.partials.businesses')
                @include('admin.platform-owner.partials.audit', ['rows' => $support['recentActions'], 'actors' => $actors])
            </div>
        </div>
    </section>

    @can('view workspace plans')
        <section id="admin-workspace-plan-entitlement">
            <div class="row">
                <div class="col-12">
                    @if (session('flash_success'))
                        <div class="alert alert-success">{{ session('flash_success') }}</div>
                    @endif

                    @if (session('flash_error'))
                        <div class="alert alert-danger">{{ session('flash_error') }}</div>
                    @endif
                </div>

                <div class="col-12">
                    <div class="card">
                        <div class="card-header">
                            <h4 class="card-title">Plan &amp; Entitlement</h4>
                        </div>
                        <div class="card-body">
                            <dl class="row">
                                <dt class="col-sm-3">Assigned</dt>
                                <dd class="col-sm-9">{{ $entitlementSummary->isAssigned ? 'Yes' : 'No' }}</dd>

                                @if ($entitlementSummary->isAssigned)
                                    <dt class="col-sm-3">Tier</dt>
                                    <dd class="col-sm-9">{{ $entitlementSummary->tierDisplayName }} ({{ $entitlementSummary->tier->value }})</dd>

                                    <dt class="col-sm-3">Status</dt>
                                    <dd class="col-sm-9">{{ ucfirst($entitlementSummary->status->value) }}</dd>

                                    <dt class="col-sm-3">Complimentary</dt>
                                    <dd class="col-sm-9">{{ $entitlementSummary->isComplimentary ? 'Yes' : 'No' }}</dd>

                                    <dt class="col-sm-3">Packaged features</dt>
                                    <dd class="col-sm-9">
                                        @if (empty($entitlementSummary->planFeatureKeys))
                                            None
                                        @else
                                            {{ implode(', ', $entitlementSummary->planFeatureKeys) }}
                                        @endif
                                    </dd>
                                @endif

                                <dt class="col-sm-3">Business slot capacity</dt>
                                <dd class="col-sm-9">
                                    {{ $entitlementSummary->capacity->currentBusinessCount }} used
                                    /
                                    @if ($entitlementSummary->capacity->unlimited)
                                        unlimited
                                    @elseif ($entitlementSummary->capacity->effectiveCapacity !== null)
                                        {{ $entitlementSummary->capacity->effectiveCapacity }}
                                    @else
                                        Unavailable ({{ $entitlementSummary->capacity->denialReason }})
                                    @endif
                                    (included {{ $entitlementSummary->capacity->includedSlots }}, additional {{ $entitlementSummary->capacity->additionalSlotsAllocated }})
                                </dd>

                                <dt class="col-sm-3">Workspace overrides</dt>
                                <dd class="col-sm-9">
                                    @if (empty($entitlementSummary->overrides))
                                        None
                                    @else
                                        @foreach ($entitlementSummary->overrides as $featureKey => $state)
                                            <span class="badge {{ $state->value === 'allow' ? 'badge-light-success' : 'badge-light-danger' }}">
                                                {{ $featureKey }}: {{ $state->value }}
                                            </span>
                                        @endforeach
                                    @endif
                                </dd>
                            </dl>

                            <hr>

                            <h5>Explain effective entitlement</h5>
                            <form method="GET" class="row g-2">
                                <div class="col-md-5">
                                    <select name="business_uid" class="form-select">
                                        @foreach ($workspace->businesses as $business)
                                            <option value="{{ $business->uid }}" @selected(($entitlementExplanation['business']->uid ?? null) === $business->uid)>{{ $business->name }}</option>
                                        @endforeach
                                    </select>
                                </div>
                                <div class="col-md-5">
                                    <select name="feature_key" class="form-select">
                                        @foreach (\App\Enums\Entitlement\PlatformFeature::cases() as $feature)
                                            <option value="{{ $feature->value }}" @selected(($entitlementExplanation['feature']->value ?? null) === $feature->value)>{{ $feature->value }}</option>
                                        @endforeach
                                    </select>
                                </div>
                                <div class="col-md-2">
                                    <button type="submit" class="btn btn-outline-primary w-100">Explain</button>
                                </div>
                            </form>

                            @if ($entitlementExplanation !== null)
                                <div class="mt-2">
                                    <strong>{{ $entitlementExplanation['business']->name }} / {{ $entitlementExplanation['feature']->value }}:</strong>
                                    @if ($entitlementExplanation['decision']->allowed)
                                        <span class="badge badge-light-success">Allowed</span>
                                    @else
                                        <span class="badge badge-light-danger">Denied ({{ $entitlementExplanation['decision']->reason }})</span>
                                    @endif
                                </div>
                            @endif
                        </div>
                    </div>
                </div>
            </div>
        </section>
    @endcan

    @can('manage workspace plans')
        <section id="admin-workspace-plan-mutate">
            <div class="row">
                <div class="col-12">
                    <div class="card">
                        <div class="card-header">
                            <h4 class="card-title">Mutate Plan</h4>
                        </div>
                        <div class="card-body">
                            @unless ($entitlementSummary->isAssigned)
                                <h6>Assign first plan</h6>
                                <form method="POST" action="{{ route('admin.workspaces.plan.assign', $workspace) }}" class="row g-2 mb-3">
                                    @csrf
                                    <div class="col-md-3">
                                        <select name="tier" class="form-select" required>
                                            @foreach (\App\Enums\Entitlement\WorkspacePlanTier::cases() as $tier)
                                                <option value="{{ $tier->value }}">{{ ucfirst($tier->value) }}</option>
                                            @endforeach
                                        </select>
                                    </div>
                                    <div class="col-md-4">
                                        <input type="text" name="reason" class="form-control" placeholder="Reason" required>
                                    </div>
                                    <div class="col-md-2">
                                        {{-- Customer Experience Slice 1A (RFC-004 §33.2): only counts the catalog rows actually allow. The tier is chosen in this same form, so only what EVERY tier allows is offered. --}}
                                        <select name="additional_business_slots" class="form-select">
                                            @foreach ($additionalBusinessSlotOptionsForAnyTier as $slotOption)
                                                <option value="{{ $slotOption }}">+{{ $slotOption }} {{ $slotOption === 1 ? 'slot' : 'slots' }}</option>
                                            @endforeach
                                        </select>
                                        @if ($additionalBusinessSlotOptionsForAnyTier === [0])
                                            <small class="text-muted">No plan tier offers an additional Business slot.</small>
                                        @endif
                                    </div>
                                    <div class="col-md-2 form-check mt-1">
                                        <input type="checkbox" class="form-check-input" id="assign-is-complimentary" name="is_complimentary" value="1">
                                        <label class="form-check-label" for="assign-is-complimentary">Complimentary</label>
                                    </div>
                                    <div class="col-md-1">
                                        <button type="submit" class="btn btn-outline-primary w-100">Assign</button>
                                    </div>
                                </form>
                            @else
                                <h6>Change plan</h6>
                                <form method="POST" action="{{ route('admin.workspaces.plan.change', $workspace) }}" class="row g-2 mb-3">
                                    @csrf
                                    <div class="col-md-3">
                                        <select name="tier" class="form-select" required>
                                            @foreach (\App\Enums\Entitlement\WorkspacePlanTier::cases() as $tier)
                                                <option value="{{ $tier->value }}" @selected($entitlementSummary->tier === $tier)>{{ ucfirst($tier->value) }}</option>
                                            @endforeach
                                        </select>
                                    </div>
                                    <div class="col-md-4">
                                        <input type="text" name="reason" class="form-control" placeholder="Reason (optional)">
                                    </div>
                                    <div class="col-md-3">
                                        {{-- Customer Experience Slice 1A (RFC-004 §33.2): the destination tier is chosen in this same form, so only what EVERY tier allows is offered. --}}
                                        <select name="additional_business_slots" class="form-select">
                                            <option value="">Preserve current</option>
                                            @foreach ($additionalBusinessSlotOptionsForAnyTier as $slotOption)
                                                <option value="{{ $slotOption }}">Set to {{ $slotOption }}</option>
                                            @endforeach
                                        </select>
                                    </div>
                                    <div class="col-md-2">
                                        <button type="submit" class="btn btn-outline-primary w-100">Change</button>
                                    </div>
                                </form>

                                <h6>Change plan status</h6>
                                <form method="POST" action="{{ route('admin.workspaces.plan.status', $workspace) }}" class="row g-2 mb-3">
                                    @csrf
                                    <div class="col-md-3">
                                        <select name="status" class="form-select" required>
                                            @foreach (\App\Enums\Entitlement\WorkspacePlanAssignmentStatus::cases() as $status)
                                                <option value="{{ $status->value }}" @selected($entitlementSummary->status === $status)>{{ ucfirst($status->value) }}</option>
                                            @endforeach
                                        </select>
                                    </div>
                                    <div class="col-md-6">
                                        <input type="text" name="reason" class="form-control" placeholder="Reason" required>
                                    </div>
                                    <div class="col-md-3">
                                        <button type="submit" class="btn btn-outline-primary w-100">Change status</button>
                                    </div>
                                </form>

                                @if ($entitlementSummary->isComplimentary)
                                    <h6>Revoke complimentary status</h6>
                                    <form method="POST" action="{{ route('admin.workspaces.plan.complimentary.revoke', $workspace) }}" class="row g-2 mb-3">
                                        @csrf
                                        @method('DELETE')
                                        <div class="col-md-9">
                                            <input type="text" name="reason" class="form-control" placeholder="Reason (optional)">
                                        </div>
                                        <div class="col-md-3">
                                            <button type="submit" class="btn btn-outline-warning w-100">Revoke</button>
                                        </div>
                                    </form>
                                @else
                                    <h6>Grant complimentary status</h6>
                                    <form method="POST" action="{{ route('admin.workspaces.plan.complimentary.grant', $workspace) }}" class="row g-2 mb-3">
                                        @csrf
                                        <div class="col-md-9">
                                            <input type="text" name="reason" class="form-control" placeholder="Reason" required>
                                        </div>
                                        <div class="col-md-3">
                                            <button type="submit" class="btn btn-outline-primary w-100">Grant</button>
                                        </div>
                                    </form>
                                @endif

                                <h6>Update additional Business slots</h6>
                                <form method="POST" action="{{ route('admin.workspaces.plan.additional-slots', $workspace) }}" class="row g-2 mb-3">
                                    @csrf
                                    <div class="col-md-3">
                                        {{-- Customer Experience Slice 1A (RFC-004 §33.2): this Workspace's own tier decides what can be allocated; a value left from the superseded catalog can still be set back to 0. --}}
                                        <select name="additional_business_slots" class="form-select" required>
                                            @foreach ($additionalBusinessSlotOptionsForCurrentTier as $slotOption)
                                                <option value="{{ $slotOption }}">{{ $slotOption }}</option>
                                            @endforeach
                                        </select>
                                        @if ($additionalBusinessSlotOptionsForCurrentTier === [0])
                                            <small class="text-muted">This plan tier offers no additional Business slots.</small>
                                        @endif
                                    </div>
                                    <div class="col-md-6">
                                        <input type="text" name="reason" class="form-control" placeholder="Reason (optional)">
                                    </div>
                                    <div class="col-md-3">
                                        <button type="submit" class="btn btn-outline-primary w-100">Update</button>
                                    </div>
                                </form>
                            @endunless

                            <hr>

                            <h6>Create or change a Workspace entitlement override</h6>
                            <form method="POST" action="{{ route('admin.workspaces.entitlement-overrides.store', $workspace) }}" class="row g-2 mb-3">
                                @csrf
                                <div class="col-md-3">
                                    <select name="feature_key" class="form-select" required>
                                        @foreach (\App\Enums\Entitlement\PlatformFeature::cases() as $feature)
                                            <option value="{{ $feature->value }}">{{ $feature->value }}</option>
                                        @endforeach
                                    </select>
                                </div>
                                <div class="col-md-2">
                                    <select name="state" class="form-select" required>
                                        @foreach (\App\Enums\Entitlement\WorkspaceEntitlementOverrideState::cases() as $state)
                                            <option value="{{ $state->value }}">{{ ucfirst($state->value) }}</option>
                                        @endforeach
                                    </select>
                                </div>
                                <div class="col-md-4">
                                    <input type="text" name="reason" class="form-control" placeholder="Reason" required>
                                </div>
                                <div class="col-md-3">
                                    <button type="submit" class="btn btn-outline-primary w-100">Save override</button>
                                </div>
                            </form>

                            @if (! empty($entitlementSummary->overrides))
                                <h6>Revert an override</h6>
                                @foreach ($entitlementSummary->overrides as $featureKey => $state)
                                    <form method="POST" action="{{ route('admin.workspaces.entitlement-overrides.revert', [$workspace, $featureKey]) }}" class="d-inline">
                                        @csrf
                                        @method('DELETE')
                                        <button type="submit" class="btn btn-sm btn-outline-secondary mb-1">Revert {{ $featureKey }} ({{ $state->value }})</button>
                                    </form>
                                @endforeach
                            @endif
                        </div>
                    </div>
                </div>
            </div>
        </section>
    @endcan

    @can('manage workspace plans')
        @include('admin.workspaces.partials.module-access')
    @endcan
@endsection
