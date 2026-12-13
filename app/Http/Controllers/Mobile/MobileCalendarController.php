<?php

namespace App\Http\Controllers\Mobile;

use App\Exceptions\Calendar\AppointmentSlotUnavailableException;
use App\Exceptions\Calendar\BookingRefusedException;
use App\Exceptions\Calendar\InvalidAppointmentTransitionException;
use App\Exceptions\Calendar\NoEligibleStaffAvailableException;
use App\Exceptions\Calendar\StaffBookingLockUnavailableException;
use App\Exceptions\Calendar\StaffNotAvailableException;
use App\Exceptions\Calendar\StaffNotEligibleForLocationException;
use App\Library\Calendar\AppointmentBookingService;
use App\Library\Calendar\BookingTypeManager;
use App\Library\Calendar\CalendarLocationResolver;
use App\Library\Calendar\CalendarScheduleService;
use App\Library\Calendar\StaffBookingSlots;
use App\Library\Calendar\Zoom\ZoomLinkGate;
use App\Library\Mobile\MobileBusinessAccess;
use App\Models\Appointment;
use App\Models\Business;
use App\Models\BusinessLocation;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use App\Library\Contacts\ContactDirectory;
use App\Models\ContactGroups;
use App\Repositories\Eloquent\EloquentContactsRepository;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use libphonenumber\NumberParseException;
use libphonenumber\PhoneNumberUtil;

/**
 * Calendar for the phone: a thin wrapper over the SAME engine the web calendar uses (CalendarScheduleService for reading,
 * StaffBookingSlots for availability, AppointmentBookingService for every write). Tenancy is Workspace → Business → module
 * visibility → Calendar entitlement → the Location the actor may reach; any miss is the one 404. Times cross the wire as ISO-8601
 * UTC instants plus the Business's IANA timezone; dates/times typed by the person are interpreted in the Business timezone (§3.3),
 * never the phone's. A slot another booking took is a 409 `slot_unavailable` carrying fresh slots so the app can recover in place.
 */
class MobileCalendarController extends MobileController
{
    public function __construct(
        private readonly CalendarScheduleService $schedule,
        private readonly CalendarLocationResolver $locations,
        private readonly BookingTypeManager $bookingTypes,
        private readonly StaffBookingSlots $availability,
        private readonly AppointmentBookingService $booking,
    ) {
    }

    public function locations(Request $request, string $workspaceUid, string $businessUid): JsonResponse
    {
        $business = $this->business($request, $workspaceUid, $businessUid);

        if ($business === null) {
            return $this->notFound();
        }

        return response()->json(['data' => [
            'timezone' => $this->tz($business),
            'locations' => $this->schedule->accessibleLocations($business, (int) $this->actor($request)->id)
                ->map(fn (BusinessLocation $l) => ['uid' => $l->uid, 'name' => $l->name, 'primary' => (bool) $l->is_primary])->values(),
        ]])->header('Cache-Control', 'no-store');
    }

    /** Appointments for [from, to] calendar dates (inclusive, Business timezone), across every Location the actor may reach. */
    public function appointments(Request $request, string $workspaceUid, string $businessUid): JsonResponse
    {
        $business = $this->business($request, $workspaceUid, $businessUid);

        if ($business === null) {
            return $this->notFound();
        }

        $v = Validator::make($request->query(), ['from' => ['required', 'date_format:Y-m-d'], 'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from']]);

        if ($v->fails()) {
            return $this->fail('validation_failed', 'Choose a date range.', 422);
        }

        $tz = $this->tz($business);
        $from = Carbon::createFromFormat('!Y-m-d', (string) $request->query('from'), $tz)->startOfDay();
        $to = Carbon::createFromFormat('!Y-m-d', (string) $request->query('to'), $tz)->addDay()->startOfDay();

        if ($from->diffInDays($to) > 62) {
            return $this->fail('validation_failed', 'Choose a shorter date range.', 422);
        }

        $rows = collect();

        foreach ($this->schedule->accessibleLocations($business, (int) $this->actor($request)->id) as $location) {
            $appointments = $this->schedule->appointmentsForRange($location, $from->copy()->utc(), $to->copy()->utc());
            $contacts = $this->summaries($business, $appointments);

            foreach ($appointments as $a) {
                $rows->push($this->present($a, $location, $contacts[(int) $a->contact_id] ?? null));
            }
        }

        return response()->json(['data' => $rows->sortBy('start_at')->values(), 'meta' => ['timezone' => $tz]])->header('Cache-Control', 'no-store');
    }

    public function show(Request $request, string $workspaceUid, string $businessUid, string $locationUid, string $appointmentUid): JsonResponse
    {
        [$business, $location] = $this->scope($request, $workspaceUid, $businessUid, $locationUid) ?? [null, null];
        $appointment = $location === null ? null : $this->schedule->findAppointment($location, $appointmentUid);

        if ($appointment === null) {
            return $this->notFound();
        }

        $contacts = $this->summaries($business, collect([$appointment]));

        return response()->json(['data' => $this->present($appointment, $location, $contacts[(int) $appointment->contact_id] ?? null) + ['timezone' => $this->tz($business)]])
            ->header('Cache-Control', 'no-store');
    }

    public function bookingTypes(Request $request, string $workspaceUid, string $businessUid, string $locationUid): JsonResponse
    {
        $scope = $this->scope($request, $workspaceUid, $businessUid, $locationUid);

        if ($scope === null) {
            return $this->notFound();
        }

        return response()->json(['data' => $this->bookingTypes->forLocation($scope[1])->filter(fn ($t) => $t->isActive())->map(fn ($t) => [
            'uid' => $t->uid, 'name' => $t->name, 'color' => $t->color, 'duration_minutes' => (int) $t->duration_minutes,
        ])->values()])->header('Cache-Control', 'no-store');
    }

    public function contacts(Request $request, string $workspaceUid, string $businessUid, string $locationUid): JsonResponse
    {
        $scope = $this->scope($request, $workspaceUid, $businessUid, $locationUid);

        if ($scope === null) {
            return $this->notFound();
        }

        return response()->json(['data' => array_map(fn (array $c) => ['uid' => $c['uid'], 'name' => $c['name'], 'phone' => '+' . ltrim((string) $c['phone'], '+')],
            $this->schedule->searchBookableContacts($scope[0], $scope[1], mb_substr((string) $request->query('search', ''), 0, 80)))])->header('Cache-Control', 'no-store');
    }

    /**
     * A contact created just to book a meeting. Same path the public booking form uses: identity is the Location + normalised
     * phone, so a number that already exists here returns THAT contact (nothing is overwritten) instead of a duplicate.
     */
    public function storeContact(Request $request, string $workspaceUid, string $businessUid, string $locationUid): JsonResponse
    {
        $scope = $this->scope($request, $workspaceUid, $businessUid, $locationUid);

        if ($scope === null) {
            return $this->notFound();
        }

        [$business, $location] = $scope;
        $v = Validator::make($request->all(), [
            'name' => ['required', 'string', 'max:120'], 'phone' => ['required', 'string', 'max:32'], 'email' => ['nullable', 'string', 'email', 'max:190'],
        ]);

        if ($v->fails()) {
            return $this->fail('validation_failed', 'Enter a name and a phone number with its country code.', 422);
        }

        $util = PhoneNumberUtil::getInstance();
        try {
            $parsed = $util->parse((string) $request->input('phone'), null);
        } catch (NumberParseException) {
            $parsed = null;
        }

        if ($parsed === null || ! str_starts_with(trim((string) $request->input('phone')), '+') || ! $util->isValidNumber($parsed)) {
            return $this->fail('validation_failed', 'Enter a valid phone number including the country code, for example +14155552671.', 422);
        }

        $e164 = $util->format($parsed, \libphonenumber\PhoneNumberFormat::E164);
        $name = trim(preg_replace('/\s+/', ' ', (string) $request->input('name')) ?? '');
        [$first, $last] = array_pad(explode(' ', $name, 2), 2, '');
        $fields = array_filter(['FIRST_NAME' => $first, 'LAST_NAME' => $last, 'EMAIL' => (string) $request->input('email', '')], fn ($x) => $x !== '');

        $repo = app(EloquentContactsRepository::class);

        try {
            $contact = DB::transaction(function () use ($repo, $business, $location, $e164, $fields) {
                $group = ContactGroups::query()->where('business_id', $business->id)->orderBy('id')->first()
                    ?? $repo->store(['name' => 'Contacts', 'business_id' => $business->id, 'user_id' => $business->customer_id]);

                return $repo->findOrCreateForBooking($location, $group, $e164, $fields);
            });
        } catch (ValidationException) {
            return $this->fail('validation_failed', 'That number cannot be used for a contact.', 422);
        }

        $row = array_values(app(ContactDirectory::class)->summaries($business, [(int) $contact->id]))[0] ?? null;

        if ($row === null) {
            return $this->notFound();
        }

        return response()->json(['data' => ['uid' => $row['uid'], 'name' => $row['name'], 'phone' => '+' . ltrim((string) $row['phone'], '+')]], 201)
            ->header('Cache-Control', 'no-store');
    }

    public function slots(Request $request, string $workspaceUid, string $businessUid, string $locationUid): JsonResponse
    {
        $scope = $this->scope($request, $workspaceUid, $businessUid, $locationUid);

        if ($scope === null) {
            return $this->notFound();
        }

        $v = Validator::make($request->query(), ['booking_type_uid' => ['required', 'string'], 'date' => ['required', 'date_format:Y-m-d']]);

        if ($v->fails()) {
            return $this->fail('validation_failed', 'Choose a service and a date.', 422);
        }

        return response()->json(['data' => $this->slotPayload($scope[0], $scope[1], (string) $request->query('booking_type_uid'), (string) $request->query('date'))])
            ->header('Cache-Control', 'no-store');
    }

    public function store(Request $request, string $workspaceUid, string $businessUid, string $locationUid): JsonResponse
    {
        $scope = $this->scope($request, $workspaceUid, $businessUid, $locationUid);

        if ($scope === null) {
            return $this->notFound();
        }

        [$business, $location] = $scope;
        $v = Validator::make($request->all(), [
            'booking_type_uid' => ['nullable', 'string'], 'contact_uid' => ['required', 'string'],
            'date' => ['required', 'date_format:Y-m-d'], 'time' => ['required', 'date_format:H:i'],
            'title' => ['nullable', 'string', 'max:160'], 'notes' => ['nullable', 'string', 'max:2000'], 'address' => ['nullable', 'string', 'max:255'],
            'duration_minutes' => ['nullable', 'integer', 'min:5', 'max:480'],
        ]);

        if ($v->fails()) {
            return $this->fail('validation_failed', 'Choose a customer, a date, a time and a length.', 422);
        }

        // The design has no service picker: unless one is named, the Location's first active service supplies staff and rules.
        $type = $request->filled('booking_type_uid')
            ? $this->bookingTypes->findForLocation($location, (string) $request->input('booking_type_uid'))
            : $this->bookingTypes->forLocation($location)->first(fn ($t) => $t->isActive());
        $contact = $this->schedule->findBookableContact($business, $location, (string) $request->input('contact_uid'));

        if ($type === null || ! $type->isActive() || $contact === null) {
            return $this->notFound();
        }

        $startAt = Carbon::createFromFormat('!Y-m-d H:i', $request->input('date') . ' ' . $request->input('time'), $this->tz($business))->utc();

        if ($startAt->isPast()) {
            return $this->fail('validation_failed', 'Choose a time in the future.', 422);
        }

        try {
            // Automatic assignment (round robin) is the only mode the phone offers: it picks whoever is free and eligible.
            $appointment = $this->booking->bookWithRoundRobin($type, (int) $contact->id, $startAt, (int) $this->actor($request)->id, null, null, [
                'title' => $request->input('title'), 'notes' => $request->input('notes'), 'location_address' => $request->input('address'),
                'duration_minutes' => $request->filled('duration_minutes') ? (int) $request->input('duration_minutes') : null,
            ]);
        } catch (BookingRefusedException $refusal) {
            $slotTaken = $refusal instanceof AppointmentSlotUnavailableException || $refusal instanceof NoEligibleStaffAvailableException || $refusal instanceof StaffNotAvailableException;

            return response()->json(['error' => [
                'code' => $slotTaken ? 'slot_unavailable' : 'booking_refused',
                'message' => $this->refusalMessage($refusal),
                // Fresh availability for that day so the app can offer the next free times without another round trip.
                'slots' => $slotTaken ? $this->slotPayload($business, $location, (string) $type->uid, (string) $request->input('date')) : null,
            ]], $slotTaken ? 409 : 422)->header('Cache-Control', 'no-store');
        }

        $appointment->load(['bookingType', 'staff:id,first_name,last_name,email']);
        $contacts = $this->summaries($business, collect([$appointment]));

        return response()->json(['data' => $this->present($appointment, $location, $contacts[(int) $appointment->contact_id] ?? null)], 201)->header('Cache-Control', 'no-store');
    }

    public function reschedule(Request $request, string $workspaceUid, string $businessUid, string $locationUid, string $appointmentUid): JsonResponse
    {
        return $this->transition($request, $workspaceUid, $businessUid, $locationUid, $appointmentUid, 'reschedule');
    }

    public function cancel(Request $request, string $workspaceUid, string $businessUid, string $locationUid, string $appointmentUid): JsonResponse
    {
        return $this->transition($request, $workspaceUid, $businessUid, $locationUid, $appointmentUid, 'cancel');
    }

    /** Outcome of a meeting that already started: it happened (completed) or the contact did not show. */
    public function complete(Request $request, string $workspaceUid, string $businessUid, string $locationUid, string $appointmentUid): JsonResponse
    {
        return $this->transition($request, $workspaceUid, $businessUid, $locationUid, $appointmentUid, 'complete');
    }

    public function noShow(Request $request, string $workspaceUid, string $businessUid, string $locationUid, string $appointmentUid): JsonResponse
    {
        return $this->transition($request, $workspaceUid, $businessUid, $locationUid, $appointmentUid, 'no_show');
    }

    private function transition(Request $request, string $workspaceUid, string $businessUid, string $locationUid, string $appointmentUid, string $action): JsonResponse
    {
        $scope = $this->scope($request, $workspaceUid, $businessUid, $locationUid);
        $appointment = $scope === null ? null : $this->schedule->findAppointment($scope[1], $appointmentUid);

        if ($appointment === null) {
            return $this->notFound();
        }

        [$business, $location] = $scope;
        $actorId = (int) $this->actor($request)->id;

        if (in_array($action, ['complete', 'no_show'], true) && Carbon::parse($appointment->start_at)->isFuture()) {
            return $this->fail('validation_failed', 'You can set the outcome once the meeting has started.', 422);
        }

        try {
            if ($action === 'complete') {
                $this->booking->complete($appointment, $actorId);
            } elseif ($action === 'no_show') {
                $this->booking->markNoShow($appointment, $actorId);
            } elseif ($action === 'cancel') {
                $this->booking->cancel($appointment, $actorId, mb_substr((string) $request->input('reason', ''), 0, 255) ?: null);
            } else {
                $v = Validator::make($request->all(), ['date' => ['required', 'date_format:Y-m-d'], 'time' => ['required', 'date_format:H:i']]);

                if ($v->fails()) {
                    return $this->fail('validation_failed', 'Choose a new date and time.', 422);
                }

                $this->booking->reschedule($appointment, Carbon::createFromFormat('!Y-m-d H:i', $request->input('date') . ' ' . $request->input('time'), $this->tz($business))->utc(), null, $actorId);
            }
        } catch (BookingRefusedException $refusal) {
            $slotTaken = $refusal instanceof AppointmentSlotUnavailableException || $refusal instanceof NoEligibleStaffAvailableException || $refusal instanceof StaffNotAvailableException;

            return response()->json(['error' => ['code' => $slotTaken ? 'slot_unavailable' : 'booking_refused', 'message' => $this->refusalMessage($refusal), 'slots' => null]],
                $slotTaken ? 409 : 422)->header('Cache-Control', 'no-store');
        }

        $fresh = $this->schedule->findAppointment($location, $appointmentUid);
        $contacts = $this->summaries($business, collect([$fresh]));

        return response()->json(['data' => $this->present($fresh, $location, $contacts[(int) $fresh->contact_id] ?? null)])->header('Cache-Control', 'no-store');
    }

    /** @return array<string, mixed> */
    private function slotPayload(Business $business, BusinessLocation $location, string $typeUid, string $date): array
    {
        $type = $this->bookingTypes->findForLocation($location, $typeUid);

        if ($type === null || ! $type->isActive()) {
            return ['date' => $date, 'timezone' => $this->tz($business), 'slots' => [], 'minutes' => 0, 'has_staff' => false];
        }

        $staffIds = $this->availability->staffIds($type, $location, 'auto');

        return [
            'date' => $date, 'timezone' => $this->tz($business), 'minutes' => (int) $type->duration_minutes, 'has_staff' => $staffIds !== [],
            'slots' => $this->availability->day($location, $type, $staffIds, $date, $this->tz($business)),
        ];
    }

    /**
     * The calendar's contact summaries plus what the customer's own record knows: their business name (COMPANY) and a Directions link.
     * The link is ONLY the customer's saved Google Maps URL, else their saved coordinates, else their saved street address. Never a guess
     * from our own location's name and never the phone's position.
     *
     * @param  iterable<mixed>  $appointments
     * @return array<int, array<string, mixed>>
     */
    private function summaries(\App\Models\Business $business, $appointments): array
    {
        $contacts = $this->schedule->contactSummaries($business, $appointments);

        if ($contacts === []) {
            return $contacts;
        }

        $ids = array_map('intval', array_keys($contacts));
        $company = [];

        foreach (DB::table('contacts_custom_field as value')->join('contact_group_fields as field', 'field.id', '=', 'value.field_id')
            ->whereIn('value.contact_id', $ids)->where('field.tag', 'COMPANY')->orderBy('value.id')->get(['value.contact_id', 'value.value']) as $row) {
            $company[(int) $row->contact_id] ??= trim((string) $row->value);
        }

        $custom = [];

        foreach (DB::table('custom_field_values as v')->join('custom_field_definitions as d', 'd.id', '=', 'v.definition_id')
            ->whereIn('v.contact_id', $ids)->where('d.business_id', $business->id)->whereNull('d.archived_at')
            ->whereIn('d.key', ['maps_url', 'address', 'city', 'state', 'country', 'latitude', 'longitude'])
            ->get(['v.contact_id', 'd.key', 'v.value_text', 'v.value_number']) as $r) {
            $v = $r->value_text !== null && $r->value_text !== '' ? trim((string) $r->value_text) : ($r->value_number !== null ? rtrim(rtrim(number_format((float) $r->value_number, 6, '.', ''), '0'), '.') : '');

            if ($v !== '') {
                $custom[(int) $r->contact_id][$r->key] ??= $v;
            }
        }

        foreach ($contacts as $id => $c) {
            $f = $custom[(int) $id] ?? [];
            $url = null;
            $maps = isset($f['maps_url']) ? (preg_split('/\s+/', $f['maps_url'])[0] ?? '') : '';
            $place = implode(', ', array_filter([$f['address'] ?? null, $f['city'] ?? null, $f['state'] ?? null, $f['country'] ?? null]));

            if ($maps !== '' && preg_match('~^https?://~i', $maps) === 1) {
                $url = $maps;
            } elseif (isset($f['latitude'], $f['longitude']) && is_numeric($f['latitude']) && is_numeric($f['longitude'])) {
                $url = 'https://www.google.com/maps/search/?api=1&query=' . $f['latitude'] . ',' . $f['longitude'];
            } elseif (isset($f['address']) && $place !== '') {
                $url = 'https://www.google.com/maps/search/?api=1&query=' . rawurlencode($place);
            }

            $contacts[$id]['company'] = ($company[(int) $id] ?? '') !== '' ? $company[(int) $id] : null;
            $contacts[$id]['directions_url'] = $url;
        }

        return $contacts;
    }

    /** @return array<string, mixed> */
    private function present(Appointment $a, BusinessLocation $location, ?array $contact): array
    {
        $start = Carbon::parse($a->start_at)->utc();
        $end = Carbon::parse($a->end_at)->utc();
        $status = $a->status instanceof \BackedEnum ? $a->status->value : (string) $a->status;

        return [
            'uid' => $a->uid,
            'location_uid' => $location->uid,
            'location_name' => $location->name,
            'status' => $status,
            'title' => (string) ($a->title ?: ($a->bookingType?->name ?? 'Appointment')),
            'service' => (string) ($a->bookingType?->name ?? 'Appointment'),
            'notes' => $a->notes,
            'address' => $a->location_address,
            'color' => $a->bookingType?->color,
            'start_at' => $start->toIso8601String(),
            'end_at' => $end->toIso8601String(),
            'duration_minutes' => (int) $start->diffInMinutes($end),
            'staff_name' => $a->staff === null ? null : trim($a->staff->first_name . ' ' . $a->staff->last_name),
            'contact' => $contact === null ? null : ['uid' => $contact['uid'], 'name' => $contact['name'], 'phone' => '+' . ltrim((string) $contact['phone'], '+'), 'company' => $contact['company'] ?? null, 'directions_url' => $contact['directions_url'] ?? null],
            'cancellation_reason' => $a->cancellation_reason,
            'meeting' => $this->meeting($a),
        ];
    }

    /**
     * Where the meeting happens. For Zoom the join link comes ONLY through ZoomLinkGate (the same answer the web uses): a ready meeting
     * whose stored link is a participant link and whose Zoom time equals the appointment's time, and only while the appointment is still
     * scheduled. A host start link, a stale link or a failed meeting never leaves the server as a link.
     *
     * @return array{type: string, label: string, zoom_state?: string, join_url?: ?string}|null
     */
    private function meeting(Appointment $a): ?array
    {
        $type = $a->meeting_location_type;

        if (! is_string($type) || $type === '') {
            return null;
        }

        $out = ['type' => $type, 'label' => ['zoom' => 'Zoom meeting', 'in_person' => 'In person', 'phone' => 'Phone call'][$type] ?? ((string) ($a->meeting_location_custom ?: 'Custom location'))];

        if ($type === 'zoom') {
            $scheduled = $a->status === \App\Enums\Calendar\AppointmentStatus::Scheduled;
            $out['zoom_state'] = $scheduled ? ZoomLinkGate::state($a) : ZoomLinkGate::NONE;
            $out['join_url'] = $scheduled ? ZoomLinkGate::joinUrl($a) : null;
        }

        return $out;
    }

    private function refusalMessage(BookingRefusedException $refusal): string
    {
        return match (true) {
            $refusal instanceof AppointmentSlotUnavailableException => 'That time was just booked by someone else. Pick another time.',
            $refusal instanceof StaffNotAvailableException => 'Nobody is available then (outside working hours, or on time off).',
            $refusal instanceof StaffNotEligibleForLocationException => 'This staff member can no longer be scheduled at this location.',
            $refusal instanceof NoEligibleStaffAvailableException => 'No eligible staff member is free at that time. Pick another time.',
            $refusal instanceof InvalidAppointmentTransitionException => 'This appointment has already changed. Reload to see its current state.',
            $refusal instanceof StaffBookingLockUnavailableException => 'The booking could not be completed just now. Nothing was changed; please try again.',
            default => 'The booking could not be completed. Nothing was changed.',
        };
    }

    private function business(Request $request, string $workspaceUid, string $businessUid): ?Business
    {
        return $this->tenant($request, $workspaceUid, $businessUid, MobileBusinessAccess::FEATURE_CALENDAR, null)[1] ?? null;
    }

    /** @return array{0: Business, 1: BusinessLocation}|null */
    private function scope(Request $request, string $workspaceUid, string $businessUid, string $locationUid): ?array
    {
        $business = $this->business($request, $workspaceUid, $businessUid);

        if ($business === null) {
            return null;
        }

        $location = $this->locations->resolveForActor($business, $locationUid, (int) $this->actor($request)->id);

        return $location === null ? null : [$business, $location];
    }

    private function tz(Business $business): string
    {
        return (string) ($business->timezone ?: config('app.timezone', 'UTC'));
    }
}
