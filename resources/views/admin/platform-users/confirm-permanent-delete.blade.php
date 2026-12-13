@extends('layouts/contentLayoutMaster')

@section('title', 'Permanently delete account')

@section('content')
    <section id="admin-platform-user-permanent-delete">
        @include('admin.partials.flash')

        @php($retains = $account['protected_records'] !== [] || $account['external_references'] !== [])

        <div class="card border-danger mb-2">
            <div class="card-header">
                <h4 class="card-title text-danger">Permanently delete account: {{ $account['user']['email'] }}</h4>
            </div>
            <div class="card-body">
                @if ($account['verdict'] === 'blocked')
                    <div class="alert alert-danger" role="alert"><div class="alert-body"><strong>Deletion blocked.</strong> {{ implode(' ', $account['reasons']) }}</div></div>
                @endif

                <h5>Account being permanently deleted</h5>
                <p>
                    <strong>{{ $account['user']['name'] ?: $account['user']['email'] }}</strong> — <code>{{ $account['user']['email'] }}</code>, joined {{ $account['user']['created_at'] }}
                    @if ($account['closure'])<span class="badge badge-light-danger">{{ $account['closure']['state_label'] }}</span>@endif
                </p>

                <h5>What happens</h5>
                <ul>
                    <li>The login is removed and the email address <code>{{ $account['user']['email'] }}</code> becomes available to any other account <strong>immediately</strong>.</li>
                    <li>Password-reset links issued for that address stop working. Sessions and API tokens are revoked.</li>
                    <li>The account disappears from the Users list and stops counting as a signup, customer, trial or conversion. Only this account's own records are affected, never a later account that uses the same address.</li>
                </ul>

                <h5>Removed</h5>
                @forelse ($account['owned_workspaces'] as $w)
                    <div class="border rounded p-1 mb-1">
                        <strong>Workspace {{ $w['name'] }}</strong>
                        <span class="text-muted small">plan {{ $w['plan'] ?? 'none' }}</span>
                        <div class="small">Businesses: @forelse ($w['businesses'] as $b){{ $b['name'] }}@unless ($loop->last), @endunless @empty none @endforelse</div>
                        @if ($w['members_losing_access'])
                            <div class="small text-danger">Other members who lose access: {{ collect($w['members_losing_access'])->pluck('email')->implode(', ') }}</div>
                        @endif
                    </div>
                @empty
                    <p class="text-muted">No Workspace. This is an email-only account: only the login is removed.</p>
                @endforelse
                <p class="small text-muted">Database rows erased with it:
                    @forelse ($account['rows_to_remove'] as $table => $count){{ $table }} × {{ $count }}@unless ($loop->last), @endunless @empty none @endforelse
                </p>

                <h5>Retained, anonymized</h5>
                @if ($retains)
                    <ul>
                        @foreach ($account['protected_records'] as $r)<li>{{ $r['count'] }} × {{ $r['label'] }} — kept so historical revenue totals stay correct; the name, email and other identity are removed.</li>@endforeach
                        @foreach ($account['external_references'] as $r)<li>{{ $r['count'] }} record(s) in <code>{{ $r['table'] }}</code> belong to other owners; they are untouched and no longer name this person.</li>@endforeach
                    </ul>
                @else
                    <p class="text-muted">Nothing: there is no financial, provider or audit history that must be kept.</p>
                @endif

                <h5>Billing that is cancelled first</h5>
                <ul>
                    @foreach ($account['billing_commitments']['platform'] as $p)<li>Platform subscription ({{ $p['status'] }}) — cancelled at the payment provider.</li>@endforeach
                    @foreach ($account['billing_commitments']['agency_as_client'] as $p)<li>Subscription paid to an Agency ({{ $p['status'] }}) — cancelled on the Agency's Stripe account.</li>@endforeach
                    @foreach ($account['billing_commitments']['agency_as_agency'] as $p)<li>Client subscription billed through this Agency ({{ $p['status'] }}) — cancelled.</li>@endforeach
                    @foreach ($account['billing_commitments']['slot_agreements'] as $p)<li>Additional-Business slot agreement ({{ $p['state'] }}) — renewal stopped.</li>@endforeach
                    @if (! $account['billing_commitments']['provider_linked'])<li class="text-muted list-unstyled">None.</li>@endif
                </ul>
                <p class="small mb-0">If a provider cancellation or file cleanup fails, the account is <strong>not</strong> reported as deleted: it stays <em>Pending</em>, with the exact blocker and a Retry button.</p>
            </div>
        </div>

        @if ($account['verdict'] !== 'blocked')
            <div class="card border-danger">
                <div class="card-header"><h4 class="card-title">Confirm</h4></div>
                <div class="card-body">
                    <form method="POST" action="{{ route('admin.platform-users.permanent-destroy', $user->uid) }}" class="row g-1">
                        @csrf
                        <input type="hidden" name="fingerprint" value="{{ $account['fingerprint'] }}">
                        <div class="col-md-6">
                            <label class="form-label" for="confirm_email">Type <code>{{ $account['user']['email'] }}</code> to confirm</label>
                            <input class="form-control" id="confirm_email" name="confirm_email" autocomplete="off" required>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label" for="reason">Reason (recorded in the audit trail)</label>
                            <input class="form-control" id="reason" name="reason" required minlength="3" maxlength="500" value="{{ old('reason') }}">
                        </div>
                        <div class="col-12">
                            <button class="btn btn-danger" type="submit">Permanently delete account</button>
                            <a class="btn btn-outline-secondary" href="{{ route('admin.platform-users.show', $user->uid) }}">Cancel</a>
                        </div>
                    </form>
                </div>
            </div>
        @endif
    </section>
@endsection
