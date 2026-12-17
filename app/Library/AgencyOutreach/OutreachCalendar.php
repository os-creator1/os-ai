<?php

namespace App\Library\AgencyOutreach;

use App\Exceptions\Calendar\BookingRefusedException;
use App\Library\AgencySite\AgencySiteBookingService;
use App\Library\Calendar\AppointmentBookingService;
use App\Library\Calendar\BookingLocationLabel;
use App\Library\Calendar\CalendarLocationResolver;
use App\Library\Calendar\Notifications\AppointmentNotificationScheduler;
use App\Library\Calendar\PublicSlotFinder;
use App\Models\AgencyProspect;
use App\Models\BookingType;
use App\Models\Business;
use App\Models\BusinessLocation;
use App\Models\ContactGroups;
use App\Models\Workspace;
use App\Repositories\Eloquent\EloquentContactsRepository;
use Illuminate\Support\Carbon;

/**
 * Outreach's one door to the Agency's calendar. It is a thin asker, not a second booking engine:
 * the configured calendar is the Agency Business's own booking type (the one its booking link
 * points at), slots come from the public scheduler's PublicSlotFinder (host availability,
 * booking hours, duration, buffers, minimum notice, window, external busy time) and the
 * appointment is written by AppointmentBookingService -- the engine that re-verifies under its own
 * locks and fires the existing appointment events and notifications.
 *
 * Not final: tests replace this boundary with a fake so no calendar is ever written.
 */
class OutreachCalendar
{
    public function __construct(
        private readonly AgencySiteBookingService $agencyCalendar,
        private readonly PublicSlotFinder $slots,
        private readonly AppointmentBookingService $booking,
        private readonly CalendarLocationResolver $locations,
        private readonly EloquentContactsRepository $contacts,
        private readonly AppointmentNotificationScheduler $notifications,
    ) {
    }

    /** Does the Agency's booking link point at one of ITS OWN booking types (whether or not it can be booked right now)? */
    public function configured(Workspace $workspace, ?string $bookingUrl): bool
    {
        return $this->type($workspace, $bookingUrl) !== null;
    }

    /** Does this prospect already hold a future scheduled appointment on the Agency's calendar (a manual booking)? */
    public function hasUpcomingAppointment(OutreachCalendarTarget $target, AgencyProspect $prospect): bool
    {
        [, $location, $business] = $this->load($target);

        $contactIds = \App\Models\Contacts::query()
            ->where('business_id', $business->id)
            ->whereIn('phone', \App\Library\Contacts\ContactPhone::candidates((string) $prospect->phone, \App\Library\Contacts\ContactPhone::regionFor($business, $location)))
            ->pluck('id');

        return $contactIds->isNotEmpty()
            && \App\Models\Appointment::query()
                ->whereIn('contact_id', $contactIds)
                ->where('business_location_id', $location->id)
                ->where('status', \App\Enums\Calendar\AppointmentStatus::Scheduled->value)
                ->where('start_at', '>', now()->utc())
                ->exists();
    }

    /**
     * The configured calendar, or null when this Agency has none that can be booked right now
     * (no booking link of this app, a type of another Business, not ready, not entitled).
     */
    public function resolve(Workspace $workspace, ?string $bookingUrl): ?OutreachCalendarTarget
    {
        $type = $this->type($workspace, $bookingUrl);

        if ($type === null) {
            return null;
        }

        $location = BusinessLocation::query()->find($type->business_location_id);
        $business = $location === null ? null : Business::query()->find($location->business_id);

        if ($location === null || $business === null || $this->agencyCalendar->readiness($workspace, (string) $type->public_booking_uuid)['ready'] !== true) {
            return null;
        }

        return new OutreachCalendarTarget(
            (int) $type->id,
            (string) $type->name,
            (string) ($business->timezone ?: config('app.timezone', 'UTC')),
            (int) $type->duration_minutes,
            BookingLocationLabel::for($location),
            $type->meeting_instructions === null ? null : (string) $type->meeting_instructions,
        );
    }

    /**
     * Every start the calendar would offer on one prospect-local day, soonest first (UTC).
     *
     * @return list<Carbon>
     */
    public function slotsForDay(Workspace $workspace, OutreachCalendarTarget $target, string $date, string $prospectTimezone): array
    {
        [$type, $location] = $this->load($target);

        $rows = $this->slots->slotsForDay($location, $type, $this->staffIds($type, $location), $date, $prospectTimezone, $target->timezone);

        return array_map(static fn (array $row): Carbon => Carbon::parse($row['start'])->utc(), $rows);
    }

    /**
     * Create the appointment through the booking engine. `$afterInsert` runs in the engine's own
     * transaction, so whatever it writes commits with the booking or not at all.
     *
     * @param  (callable(string): void)|null  $afterInsert  receives the new appointment's uid
     * @throws OutreachSlotUnavailableException when the engine refuses the slot
     */
    public function book(Workspace $workspace, OutreachCalendarTarget $target, Carbon $start, AgencyProspect $prospect, string $email, ?callable $afterInsert = null): OutreachBookedAppointment
    {
        [$type, $location, $business] = $this->load($target);

        if (! $this->slots->mayBook($type, $target->timezone, $start->copy()->setTimezone($target->timezone)->toDateString(), $start)) {
            throw new OutreachSlotUnavailableException('outside_booking_window');
        }

        [$first, $last] = $this->names($prospect);

        try {
            $appointment = $this->booking->bookWithRoundRobinContactResolver(
                $type,
                $start,
                function () use ($location, $business, $prospect, $first, $last, $email): int {
                    $group = ContactGroups::query()->where('business_id', $business->id)->orderBy('id')->first()
                        ?? $this->contacts->store(['name' => 'Contacts', 'business_id' => $business->id, 'user_id' => $business->customer_id]);

                    if ($group->getFieldByTag('EMAIL') === null) {
                        $group->contactGroupFields()->create([
                            'contact_group_id' => $group->id, 'type' => 'text', 'label' => __('locale.labels.email'),
                            'tag' => 'EMAIL', 'required' => false, 'visible' => true,
                        ]);
                    }

                    return (int) $this->contacts->findOrCreateForBooking($location, $group, (string) $prospect->phone, [
                        'FIRST_NAME' => $first, 'LAST_NAME' => $last, 'EMAIL' => $email,
                    ])->id;
                },
                null,
                null,
                null,
                $afterInsert === null ? null : static function ($appointment) use ($afterInsert): void {
                    $afterInsert((string) $appointment->uid);
                },
            );
        } catch (BookingRefusedException $exception) {
            throw new OutreachSlotUnavailableException($exception->getMessage(), 0, $exception);
        }

        // The Calendar's own confirmation and reminders, owed from the details gathered for THIS booking.
        // Best-effort by design: the booking is committed, so nothing here may fail it (the due-sweep recovers).
        // No SMS consent is claimed: the prospect agreed to a call, not to automated reminder texts.
        try {
            $this->notifications->recordPublicBooking($appointment, $type, $email, (string) $prospect->phone, false);
        } catch (\Throwable $exception) {
            report($exception);
        }

        return new OutreachBookedAppointment((string) $appointment->uid, Carbon::parse($appointment->start_at)->utc());
    }

    private function type(Workspace $workspace, ?string $bookingUrl): ?BookingType
    {
        $url = trim((string) $bookingUrl);

        if ($url === '') {
            return null;
        }

        $uuid = self::uuidFromUrl($url);

        if ($uuid === null) {
            return null;
        }

        // Scoped to THIS Agency's own Business: another Workspace's calendar can never be reached by a pasted uuid.
        return $this->agencyCalendar->find($workspace, $uuid);
    }

    /**
     * The public booking-type uuid a booking link names: /book/{uuid} (any host, any query string or fragment, an optional
     * trailing slash or sub-path) or /book-demo (the one designated MotionGrove demo type from config). Null for any other
     * shape (an external scheduler, a short link, a landing page).
     */
    public static function uuidFromUrl(?string $bookingUrl): ?string
    {
        $url = trim((string) $bookingUrl);

        if ($url === '') {
            return null;
        }

        $path = (string) parse_url($url, PHP_URL_PATH);

        if (preg_match('~/book/([0-9a-fA-F-]{36})(?:/|$)~', $path, $m) === 1) {
            $uuid = strtolower($m[1]);
        } elseif (preg_match('~/book-demo(?:/|$)~', $path) === 1) {
            $uuid = strtolower(trim((string) config('demo_booking.booking_type_uuid')));
        } else {
            return null;
        }

        return $uuid === '' ? null : $uuid;
    }

    /**
     * WHY a booking link does not resolve to a bookable calendar of this Agency, as one short content-free code
     * (diagnostics only; it never changes what is bookable). 'ok' when it resolves.
     */
    public function diagnose(Workspace $workspace, ?string $bookingUrl): string
    {
        if (trim((string) $bookingUrl) === '') {
            return 'no_booking_url';
        }

        $path = (string) parse_url(trim((string) $bookingUrl), PHP_URL_PATH);
        $uuid = self::uuidFromUrl($bookingUrl);

        if ($uuid === null) {
            return preg_match('~/book-demo(?:/|$)~', $path) === 1 ? 'book_demo_type_not_designated' : 'booking_url_not_an_app_calendar';
        }

        $type = $this->agencyCalendar->find($workspace, $uuid);

        if ($type === null) {
            return preg_match('~/book-demo(?:/|$)~', $path) === 1 ? 'book_demo_type_not_owned_by_agency' : 'booking_type_not_owned_by_agency';
        }

        $location = BusinessLocation::query()->find($type->business_location_id);

        if ($location === null) {
            return 'booking_location_missing';
        }

        $readiness = $this->agencyCalendar->readiness($workspace, $uuid);

        return $readiness['ready'] === true ? 'ok' : 'booking_type_not_ready';
    }

    /** @return array{0: BookingType, 1: BusinessLocation, 2: Business} */
    private function load(OutreachCalendarTarget $target): array
    {
        $type = BookingType::query()->findOrFail($target->bookingTypeId);
        $location = BusinessLocation::query()->findOrFail($type->business_location_id);
        $business = Business::query()->findOrFail($location->business_id);

        return [$type, $location, $business];
    }

    /** @return list<int> */
    private function staffIds(BookingType $type, BusinessLocation $location): array
    {
        return $type->staff()->orderBy('users.id')->pluck('users.id')
            ->map(static fn ($id): int => (int) $id)
            ->filter(fn (int $id): bool => $this->locations->isEligible($id, $location))
            ->values()->all();
    }

    /** @return array{0: string, 1: string} */
    private function names(AgencyProspect $prospect): array
    {
        $name = trim((string) ($prospect->contact_name ?: $prospect->company_name));
        $parts = preg_split('/\s+/', $name, 2) ?: [];

        return [(string) ($parts[0] ?? 'Guest'), (string) ($parts[1] ?? '')];
    }
}
