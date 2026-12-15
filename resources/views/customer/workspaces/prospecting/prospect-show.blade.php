@extends('layouts/contentLayoutMaster')

@section('title', $prospect->company_name)
@section('page-heading', 'own')

@section('content')
    <div class="row mb-2">
        <div class="col-12 d-flex justify-content-between align-items-center">
            <h4 class="mb-0">{{ $prospect->company_name }}</h4>
            <x-button variant="outline" size="sm" icon="arrow-left"
                      :href="route('customer.workspaces.prospecting.prospects.index', $workspaceUid)">
                Back
            </x-button>
        </div>
    </div>

    <div class="row">
        <div class="col-md-6 mb-2">
            <x-card title="Prospect" :padded="true">
                <dl class="row mb-0">
                    <dt class="col-sm-4">Contact</dt>
                    <dd class="col-sm-8">{{ $prospect->contact_name ?? '—' }}</dd>

                    <dt class="col-sm-4">Phone</dt>
                    <dd class="col-sm-8">{{ $prospect->phone }}</dd>

                    <dt class="col-sm-4">Email</dt>
                    <dd class="col-sm-8">{{ $prospect->email ?? '—' }}</dd>

                    <dt class="col-sm-4">Website</dt>
                    <dd class="col-sm-8">{{ $prospect->website ?? '—' }}</dd>

                    <dt class="col-sm-4">Source</dt>
                    <dd class="col-sm-8">{{ $prospect->source ?? '—' }}</dd>

                    <dt class="col-sm-4">Location</dt>
                    <dd class="col-sm-8">{{ $prospect->location ?? '—' }}</dd>

                    @if($prospect->business_type)<dt class="col-sm-4">Business type</dt><dd class="col-sm-8">{{ $prospect->business_type }}</dd>@endif
                    @if($prospect->google_rating !== null)<dt class="col-sm-4">Google rating</dt><dd class="col-sm-8">{{ $prospect->google_rating }}@if($prospect->review_count !== null) ({{ $prospect->review_count }} reviews)@endif</dd>@endif
                    @if($prospect->address)<dt class="col-sm-4">Address</dt><dd class="col-sm-8">{{ $prospect->address }}</dd>@endif
                    @if($prospect->social_url)<dt class="col-sm-4">Social page</dt><dd class="col-sm-8">{{ $prospect->social_url }}</dd>@endif

                    <dt class="col-sm-4">Client</dt>
                    <dd class="col-sm-8" data-role="client-won-status">@if($prospect->client_won_at)<x-badge variant="success">Client won {{ $prospect->client_won_at->format('M j, Y') }}</x-badge>@else —@endif</dd>

                    <dt class="col-sm-4">Status</dt>
                    <dd class="col-sm-8">
                        @if($prospect->status->value === 'active')
                            <x-badge variant="success">Active</x-badge>
                        @elseif($prospect->status->value === 'booked')
                            <x-badge variant="accent">Booked</x-badge>
                        @else
                            <x-badge variant="neutral">Stopped</x-badge>
                        @endif
                    </dd>

                    @foreach(($bookings ?? collect()) as $booking)
                        @php
                            $bookingLabels = ['scheduled' => 'Scheduled', 'completed' => 'Completed', 'no_show' => 'No-show', 'cancelled' => 'Cancelled', 'manual' => 'Marked booked'];
                            $bookingWhen = $booking->start_at ? $booking->start_at->copy()->setTimezone($calendarTimezone ?? 'UTC')->format('D, M j, Y g:i A T') . ' (' . ($calendarTimezone ?? 'UTC') . ')' : 'Booked manually';
                            $bookingTone = in_array($booking->status, ['cancelled', 'no_show'], true) ? 'neutral' : 'accent';
                            $bookingNote = 'Booked ' . $booking->booked_at->format('M j, Y') . ($booking->credited ? ' · counted as a conversion' : '');
                        @endphp
                        <dt class="col-sm-4" data-role="booking-label">{{ $loop->first ? 'Call booked' : 'Other appointment' }}</dt>
                        <dd class="col-sm-8" data-role="booking-row">
                            {{ $bookingWhen }}
                            <x-badge variant="{{ $bookingTone }}">{{ $bookingLabels[$booking->status] ?? ucfirst($booking->status) }}</x-badge>
                            <small class="text-muted d-block">{{ $bookingNote }}</small>
                            @foreach((array) ($booking->evidence['re_engagements'] ?? []) as $again)
                                <small class="text-muted d-block" data-role="re-engaged">Re-engaged {{ \Illuminate\Support\Carbon::parse($again['at'])->setTimezone($calendarTimezone ?? 'UTC')->format('M j, Y g:i A T') }}</small>
                            @endforeach
                        </dd>
                    @endforeach

                    @if($prospect->status->value === 'booked')
                        <dt class="col-sm-4">Re-engage</dt>
                        <dd class="col-sm-8" data-role="re-engage">
                            @if(($reEngageBlocked ?? null) === null)
                                <form method="post" action="{{ route('customer.workspaces.prospecting.prospects.re-engage', [$workspaceUid, $prospect->uid]) }}" onsubmit="return confirm('Make this prospect contactable again? Their booked call stays counted and nothing is sent until you enrol them in a campaign.');">
                                    @csrf
                                    <input type="hidden" name="confirm" value="1">
                                    <x-button type="submit" variant="secondary" size="sm">Re-engage prospect</x-button>
                                </form>
                            @else
                                <small class="text-muted">{{ \App\Library\AgencyOutreach\OutreachReEngagement::REASONS[$reEngageBlocked] ?? '' }}</small>
                            @endif
                        </dd>
                    @endif
                </dl>

                @unless($prospect->client_won_at)
                    <form method="post" class="mt-3" action="{{ route('customer.workspaces.prospecting.prospects.client-won', [$workspaceUid, $prospect->uid]) }}">
                        @csrf
                        <x-button type="submit" variant="outline" size="sm" data-role="mark-client-won">Mark client won</x-button>
                    </form>
                @endunless

                @if($prospect->status->value === 'active')
                    <div class="d-flex gap-2 mt-3">
                        <form method="post" action="{{ route('customer.workspaces.prospecting.prospects.stop', [$workspaceUid, $prospect->uid]) }}">
                            @csrf
                            <x-button type="submit" variant="outline" size="sm">Stop</x-button>
                        </form>
                        <form method="post" action="{{ route('customer.workspaces.prospecting.prospects.mark-booked', [$workspaceUid, $prospect->uid]) }}">
                            @csrf
                            <x-button type="submit" variant="primary" size="sm">Mark booked</x-button>
                        </form>
                    </div>
                @endif
            </x-card>
        </div>

        <div class="col-md-6 mb-2">
            <x-card title="Campaign enrollments" :padded="true">
                @if($memberships->isEmpty())
                    <p class="text-caption mb-0">Not enrolled in any campaign yet.</p>
                @else
                    <ul class="list-unstyled mb-0">
                        @foreach($memberships as $member)
                            <li class="mb-1">
                                <a href="{{ route('customer.workspaces.prospecting.campaigns.show', [$workspaceUid, $member->campaign->uid]) }}">{{ $member->campaign->name }}</a>
                                <x-badge variant="neutral">{{ \App\Library\AgencyOutreach\OutreachProspectStatusPresenter::stageLabel($member->stage) }}</x-badge>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </x-card>
        </div>
    </div>
@endsection
