<?php

namespace App\Library\Assistant\Tools\Support;

use App\Library\Assistant\AssistantActionRefused;
use App\Library\Assistant\AssistantContext;
use App\Library\Assistant\AssistantMissingInformation;
use App\Library\Calendar\CalendarScheduleService;
use App\Models\Appointment;
use App\Models\BusinessLocation;
use Carbon\Carbon;

/** Upcoming scheduled appointments at Locations this actor may reach. */
trait SelectsAppointments
{
    /** The one upcoming appointment for a contact (optionally on a given day), or a question. */
    protected function oneAppointment(AssistantContext $context, string $reference, ?string $date): Appointment
    {
        $contact = $this->oneContact($context, $reference);
        $contactId = (int) $this->contactOrRefuse($context, $contact['uid'])->id;
        $locations = app(CalendarScheduleService::class)->accessibleLocations($context->business, (int) $context->user->id);
        $tz = $context->timezone();
        $rows = Appointment::query()
            ->whereIn('business_location_id', $locations->pluck('id'))
            ->where('contact_id', $contactId)
            ->where('status', 'scheduled')
            ->where('start_at', '>', Carbon::now('UTC'))
            ->with('bookingType:id,name,duration_minutes,business_location_id')
            ->orderBy('start_at')
            ->get()
            ->filter(fn (Appointment $a): bool => $date === null || Carbon::parse($a->start_at, 'UTC')->setTimezone($tz)->toDateString() === $date)
            ->values();

        if ($rows->isEmpty()) {
            throw new AssistantActionRefused('no_appointment', 'I found no upcoming appointment for ' . $this->label($contact) . ($date !== null ? ' on ' . $date : '') . '.');
        }

        if ($rows->count() > 1) {
            throw new AssistantMissingInformation(['Which appointment?'], $rows->map(fn (Appointment $a): string => $this->when($context, $a) . ' — ' . ($a->bookingType?->name ?? 'appointment'))->all());
        }

        return $rows->first();
    }

    protected function appointmentByUid(AssistantContext $context, string $uid): Appointment
    {
        $locations = app(CalendarScheduleService::class)->accessibleLocations($context->business, (int) $context->user->id);

        return Appointment::query()->whereIn('business_location_id', $locations->pluck('id'))->where('uid', $uid)->with('bookingType:id,name,duration_minutes,business_location_id')->first()
            ?? throw new AssistantActionRefused('appointment_gone', 'That appointment is no longer available to you, so nothing was changed.');
    }

    protected function when(AssistantContext $context, Appointment $appointment): string
    {
        return Carbon::parse($appointment->start_at, 'UTC')->setTimezone($context->timezone())->format('l j F Y, g:ia');
    }

    protected function appointmentUrl(AssistantContext $context, Appointment $appointment): ?string
    {
        $location = BusinessLocation::query()->whereKey($appointment->business_location_id)->value('uid');

        return $location === null ? null : $this->url($context, 'customer.workspaces.businesses.calendar.appointments.show', [$location, $appointment->uid]);
    }

    protected function appointmentState(Appointment $appointment): array
    {
        $status = $appointment->status instanceof \BackedEnum ? $appointment->status->value : (string) $appointment->status;

        return ['status' => $status, 'start' => (string) $appointment->getRawOriginal('start_at'), 'staff' => (int) $appointment->staff_user_id];
    }
}
