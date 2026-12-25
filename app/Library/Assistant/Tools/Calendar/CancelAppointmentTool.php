<?php

namespace App\Library\Assistant\Tools\Calendar;

use App\Library\Assistant\ActionOutcome;
use App\Library\Assistant\ActionPreview;
use App\Library\Assistant\AssistantActionRefused;
use App\Library\Assistant\AssistantContext;
use App\Library\Assistant\Capability\Risk;
use App\Library\Assistant\Tools\Support\BaseAction;
use App\Library\Assistant\Tools\Support\SelectsAppointments;
use App\Library\Calendar\AppointmentBookingService;

final class CancelAppointmentTool extends BaseAction
{
    use SelectsAppointments;

    protected const KEY = 'cancel_appointment';

    protected const TITLE = 'Cancel an appointment';

    protected const MODULE = 'calendar';

    protected const RISK = Risk::High;

    protected const PERMISSIONS = ['access_backend'];

    protected const FEATURES = ['calendar'];

    public function __construct(private readonly AppointmentBookingService $booking)
    {
    }

    public function description(): string
    {
        return 'Cancel an upcoming appointment. args: contact, date (YYYY-MM-DD, optional), reason (optional).';
    }

    public function rules(): array
    {
        return ['contact' => ['required', 'string', 'min:2', 'max:80'], 'date' => ['nullable', 'date_format:Y-m-d'], 'reason' => ['nullable', 'string', 'max:255']];
    }

    public function prepare(AssistantContext $context, array $args): ActionPreview
    {
        $appointment = $this->oneAppointment($context, (string) $args['contact'], $args['date'] ?? null);

        return new ActionPreview(
            title: 'Cancel appointment',
            lines: array_values(array_filter([
                $this->line('Service', (string) ($appointment->bookingType?->name ?? 'Appointment')),
                $this->line('When', $this->when($context, $appointment) . ' (' . $context->timezone() . ')'),
                isset($args['reason']) ? $this->line('Reason', (string) $args['reason']) : null,
            ])),
            effects: ['The appointment is cancelled and the time becomes free. This cannot be undone.', 'Any cancellation notices and automations your calendar is set up to run will run.'],
            recipients: [],
            cost: null,
            resolved: ['appointment_uid' => (string) $appointment->uid, 'reason' => $args['reason'] ?? null],
            confirmLabel: 'Cancel appointment',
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
            $this->booking->cancel($appointment, (int) $context->user->id, $resolved['reason'] ?? null);
        } catch (\RuntimeException $e) {
            throw new AssistantActionRefused('cancel_refused', 'That appointment can no longer be cancelled.');
        }

        return new ActionOutcome('The appointment was cancelled.', $this->appointmentUrl($context, $appointment), ['appointment_uid' => (string) $appointment->uid]);
    }
}
