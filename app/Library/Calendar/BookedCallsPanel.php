<?php

namespace App\Library\Calendar;

use App\Enums\Calendar\AppointmentStatus;
use App\Library\Calendar\Zoom\ZoomHostResolver;
use App\Library\Calendar\Zoom\ZoomLinkGate;
use App\Models\Appointment;
use App\Models\Business;
use App\Models\BusinessLocation;
use App\Models\Workspace;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;

/**
 * Presentation of one page of the "Booked calls" panel: turns the rows BookedCalls selected into the plain arrays the
 * Blade partial renders and the drawer reads.
 *
 * It decides which row actions are OFFERED, from the same rules the booking engine enforces (only a `scheduled` call can
 * change state; reschedule needs a free-time source, i.e. an active call type and a currently eligible team member).
 * Offering is a courtesy; every write still goes through AppointmentBookingService, which re-checks under its own lock.
 */
class BookedCallsPanel
{
    public function __construct(
        private readonly BookedCalls $calls,
        private readonly CalendarLocationResolver $locations,
    ) {
    }

    /**
     * Everything the panel (or one "Show more" / refresh response) needs.
     *
     * @param  array{tab?: string, q?: string, type?: string, staff?: string}  $filters
     * @return array<string, mixed>
     */
    public function page(
        Workspace $workspace,
        Business $business,
        BusinessLocation $location,
        string $timezone,
        array $filters,
        ?string $cursor = null,
        int $limit = BookedCalls::PAGE_SIZE,
        ?string $lastGroup = null,
    ): array {
        $filters['tab'] = $this->calls->tab($filters['tab'] ?? null);
        $page = $this->calls->page($location, $business, $filters, $cursor, $limit);
        $appointments = $page['appointments'];
        $cards = $this->calls->contactCards($business, $appointments);
        $eligible = $appointments->contains(fn (Appointment $a): bool => $a->status === AppointmentStatus::Scheduled)
            ? $this->locations->eligibleStaff($workspace, $business, $location)->isNotEmpty()
            : false;
        $scope = [$workspace->uid, $business->uid, $location->uid];
        $canViewContact = Gate::allows('view_contact') && Route::has('customer.workspaces.businesses.people.show');

        $rows = $appointments->map(fn (Appointment $appointment): array => $this->row($appointment, $cards[(int) $appointment->contact_id] ?? null, $location, $scope, $timezone, $eligible, $canViewContact, $workspace, $business))->all();

        $keys = [];

        foreach ($rows as $row) {
            $keys[] = $row['group'];
        }

        $groupCounts = $this->calls->groupCounts($location, $business, $filters, $keys, $timezone);

        $items = [];
        $previous = $lastGroup;

        foreach ($rows as $row) {
            if ($row['group'] !== $previous) {
                $items[] = ['kind' => 'group', 'key' => $row['group'], 'label' => $row['group_label'], 'count' => $groupCounts[$row['group']] ?? 0];
                $previous = $row['group'];
            }

            $items[] = ['kind' => 'call', 'call' => $row];
        }

        $filtering = trim((string) ($filters['q'] ?? '')) !== ''
            || ! in_array($filters['type'] ?? 'all', ['', 'all'], true)
            || ! in_array($filters['staff'] ?? 'all', ['', 'all'], true);

        return [
            'tab' => $filters['tab'],
            'items' => $items,
            'shown' => count($rows),
            'total' => $page['total'],
            'remaining' => $page['remaining'],
            'next_cursor' => $page['next_cursor'],
            'last_group' => $rows === [] ? $lastGroup : end($rows)['group'],
            'filtering' => $filtering,
            'timezone' => $timezone,
        ];
    }

    /**
     * @param  array{uid: string, name: ?string, phone: string, email: ?string, company: ?string}|null  $card
     * @param  array<int, string>  $scope
     * @return array<string, mixed>
     */
    private function row(Appointment $appointment, ?array $card, BusinessLocation $location, array $scope, string $timezone, bool $anyEligibleStaff, bool $canViewContact, Workspace $workspace, Business $business): array
    {
        $start = Carbon::parse($appointment->start_at)->utc()->setTimezone($timezone);
        $end = Carbon::parse($appointment->end_at)->utc()->setTimezone($timezone);
        $bucket = BookedCalls::bucketOf($appointment);
        $scheduled = $appointment->status === AppointmentStatus::Scheduled;
        $needsOutcome = $scheduled && $bucket === 'past';
        $type = $appointment->bookingType;
        [$group, $groupLabel] = BookedCalls::group($start, $timezone);

        $withAppointment = array_merge($scope, [$appointment->uid]);
        $zoomJoin = $scheduled && $bucket === 'upcoming' ? ZoomLinkGate::joinUrl($appointment) : null;

        [$pillLabel, $pillTone] = match (true) {
            $needsOutcome => ['Add outcome', 'warn'],
            $appointment->status === AppointmentStatus::Scheduled => ['Confirmed', 'ok'],
            $appointment->status === AppointmentStatus::Completed => ['Completed', 'mute'],
            $appointment->status === AppointmentStatus::NoShow => ['No-show', 'warn'],
            default => ['Cancelled', 'mute'],
        };

        $name = trim((string) ($card['name'] ?? ''));
        $display = $name !== '' ? $name : (($card['phone'] ?? '') !== '' ? $card['phone'] : 'Customer');

        $contactUrl = $canViewContact && ! empty($card['uid'])
            ? route('customer.workspaces.businesses.people.show', [$workspace->uid, $business->uid, $card['uid']])
            : null;

        return [
            'uid' => (string) $appointment->uid,
            'status' => $appointment->status->value,
            'bucket' => $bucket,
            'needs_outcome' => $needsOutcome,
            'pill' => ['label' => $pillLabel, 'tone' => $pillTone],
            'group' => $group,
            'group_label' => $groupLabel,
            'month' => $start->format('M'),
            'day' => $start->format('j'),
            'weekday' => $start->format('D'),
            'date_label' => $start->format('D, M j') . ($start->year !== Carbon::now($timezone)->year ? ', ' . $start->year : ''),
            'date' => $start->toDateString(),
            'time' => $start->format('g:i A'),
            'end_time' => $end->format('g:i A'),
            'minutes' => (int) round($start->diffInMinutes($end)),
            'type' => ['uid' => (string) ($type?->uid ?? ''), 'name' => (string) ($type?->name ?? 'Appointment')],
            'where' => $this->whereLabel($appointment, $location),
            'staff' => $appointment->staff ? ['id' => (int) $appointment->staff->id, 'name' => BookedCalls::staffName($appointment->staff)] : null,
            'contact' => [
                'name' => $display,
                'phone' => $card['phone'] ?? '',
                'email' => $card['email'] ?? null,
                'company' => $card['company'] ?? null,
                'url' => $contactUrl,
            ],
            'reason' => $appointment->cancellation_reason,
            'reschedules' => (int) $appointment->reschedule_count,
            'can' => [
                // Reschedule needs offered times, which exist only for an active call type and a currently eligible team member.
                'reschedule' => $scheduled && $bucket === 'upcoming' && $type !== null && $type->isActive() && $anyEligibleStaff,
                'cancel' => $scheduled && $bucket === 'upcoming',
                'outcome' => $needsOutcome,
            ],
            'join_url' => $zoomJoin,
            'urls' => [
                'open' => route('customer.workspaces.businesses.calendar.appointments.show', $withAppointment),
                'reschedule' => route('customer.workspaces.businesses.calendar.appointments.reschedule', $withAppointment),
                'cancel' => route('customer.workspaces.businesses.calendar.appointments.cancel', $withAppointment),
                'complete' => route('customer.workspaces.businesses.calendar.appointments.complete', $withAppointment),
                'no_show' => route('customer.workspaces.businesses.calendar.appointments.no-show', $withAppointment),
                'calendar' => route('customer.workspaces.businesses.calendar.schedule', $scope)
                    . '?' . http_build_query(['view' => 'week', 'date' => $start->toDateString(), 'focus' => (string) $appointment->uid]),
            ],
        ];
    }

    /** Where the call meets: the appointment's own choice, else its call type's default, else the Location. */
    private function whereLabel(Appointment $appointment, BusinessLocation $location): string
    {
        $kind = in_array($appointment->meeting_location_type, ZoomHostResolver::TYPES, true) ? $appointment->meeting_location_type : null;
        $custom = $appointment->meeting_location_custom;

        if ($kind === null && $appointment->bookingType !== null) {
            $effective = ZoomHostResolver::effective($appointment->bookingType);
            $kind = $effective['type'] ?? null;
            $custom = $effective['custom'] ?? null;
        }

        return match ($kind) {
            'zoom' => 'Zoom meeting',
            'phone' => 'Phone call',
            'in_person' => 'In person',
            'custom' => filled($custom) ? (string) $custom : 'Custom location',
            default => BookingLocationLabel::for($location) ?? 'At this location',
        };
    }
}
