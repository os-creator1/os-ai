<?php

namespace App\Library\Assistant\Tools\Calendar;

use App\Exceptions\Calendar\BookingRefusedException;
use App\Library\Assistant\ActionOutcome;
use App\Library\Assistant\ActionPreview;
use App\Library\Assistant\AssistantActionRefused;
use App\Library\Assistant\AssistantContext;
use App\Library\Assistant\Capability\Risk;
use App\Library\Assistant\Tools\Support\BaseAction;
use App\Library\Assistant\Tools\Support\SelectsAppointments;
use App\Library\Calendar\AppointmentBookingService;
use Carbon\Carbon;

/** Move an appointment. The booking engine, not this tool, decides whether the new time is free. */
final class RescheduleAppointmentTool extends BaseAction
{
    use SelectsAppointments;

    protected const KEY = 'reschedule_appointment';

    protected const TITLE = 'Reschedule an appointment';

    protected const MODULE = 'calendar';

    protected const RISK = Risk::High;

    protected const PERMISSIONS = ['access_backend'];

    protected const FEATURES = ['calendar'];

    public function __construct(private readonly AppointmentBookingService $booking)
    {
    }

    public function description(): string
    {
        return 'Move an upcoming appointment. args: contact, date (current day, optional), new_date (YYYY-MM-DD), new_time (HH:MM 24h).';
    }

    public function rules(): array
    {
        return [
            'contact' => ['required', 'string', 'min:2', 'max:80'],
            'date' => ['nullable', 'date_format:Y-m-d'],
            'new_date' => ['required', 'date_format:Y-m-d'],
            'new_time' => ['required', 'date_format:H:i'],
        ];
    }

    public function prepare(AssistantContext $context, array $args): ActionPreview
    {
        $appointment = $this->oneAppointment($context, (string) $args['contact'], $args['date'] ?? null);
        $tz = $context->timezone();
        $start = Carbon::createFromFormat('!Y-m-d H:i', $args['new_date'] . ' ' . $args['new_time'], $tz);

        if ($start->isPast()) {
            throw new AssistantActionRefused('in_the_past', 'That time has already passed. Tell me a future date and time.');
        }

        return new ActionPreview(
            title: 'Reschedule appointment',
            lines: [
                $this->line('Service', (string) ($appointment->bookingType?->name ?? 'Appointment')),
                $this->line('From', $this->when($context, $appointment)),
                $this->line('To', $start->format('l j F Y, g:ia') . ' (' . $tz . ')'),
            ],
            effects: ['It moves only if the new time is still free for the same staff member; otherwise nothing changes.', 'Any reschedule notices and automations your calendar is set up to run will run.'],
            recipients: [],
            cost: null,
            resolved: ['appointment_uid' => (string) $appointment->uid, 'start_utc' => $start->copy()->utc()->format('Y-m-d H:i:s')],
            confirmLabel: 'Reschedule',
        );
    }

    protected function state(AssistantContext $context, array $resolved): array
    {
        return $this->appointmentState($this->appointmentByUid($context, (string) $resolved['appointment_uid']));
    }

    public function execute(AssistantContext $context, array $resolved): ActionOutcome
    {
        $appointment = $this->appointmentByUid($context, (string) $resolved['appointment_uid']);

        try {
            $moved = $this->booking->reschedule($appointment, Carbon::parse($resolved['start_utc'], 'UTC'), null, (int) $context->user->id);
        } catch (BookingRefusedException $e) {
            throw new AssistantActionRefused('booking_refused', $e->getMessage() !== '' ? $e->getMessage() : 'That time is not free.');
        } catch (\RuntimeException $e) {
            throw new AssistantActionRefused('reschedule_refused', 'That appointment can no longer be moved.');
        }

        return new ActionOutcome('The appointment was moved.', $this->appointmentUrl($context, $moved), ['appointment_uid' => (string) $moved->uid]);
    }
}
