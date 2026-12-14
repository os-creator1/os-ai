<?php

namespace App\Library\AgencyOutreach;

use App\Enums\AgencyProspecting\AgencyProspectStage;
use App\Enums\AgencyProspecting\AgencyProspectStatus;
use App\Enums\Calendar\AppointmentStatus;
use App\Events\Calendar\AppointmentRescheduled;
use App\Events\Calendar\AppointmentScheduled;
use App\Library\Contacts\ContactPhone;
use App\Models\AgencyProspect;
use App\Models\AgencyProspectCampaignMember;
use App\Models\Appointment;
use App\Models\Business;
use App\Models\BusinessLocation;
use App\Models\Contacts;
use Illuminate\Support\Facades\DB;

final class OutreachCalendarBookings
{
    /** Calendar events run after commit, including public self-bookings. */
    public function handle(AppointmentScheduled|AppointmentRescheduled $event): void
    {
        // A listener failure must not interrupt confirmations for an already committed booking.
        try {
            $this->sync($event);
        } catch (\Throwable $error) {
            report($error);
        }
    }

    private function sync(AppointmentScheduled|AppointmentRescheduled $event): void
    {
        $appointment = Appointment::query()->with(['location.business.workspace', 'contact'])
            ->whereKey($event->appointmentId)
            ->where('business_location_id', $event->businessLocationId)
            ->where('status', AppointmentStatus::Scheduled->value)
            ->first();

        $business = $appointment?->location?->business;
        $workspace = $business?->workspace;
        if (! $workspace || (int) $business->id !== $event->businessId
            || (int) $appointment->contact?->business_id !== $event->businessId
            || ! $appointment->contact->phone) {
            return;
        }

        $phones = ContactPhone::candidates((string) $appointment->contact->phone,
            ContactPhone::regionFor($business, $appointment->location));
        $prospect = AgencyProspect::query()->where('workspace_id', $workspace->id)
            ->whereIn('phone', $phones)->first();

        if ($prospect && AgencyOutreachBusinessResolver::forWorkspace($workspace)?->is($business)) {
            $this->record($prospect, $appointment);
        }
    }

    /** Also catch appointments that predate the listener or were committed while a send waited. */
    public function blocks(Business $business, AgencyProspect $prospect): bool
    {
        if (AgencyProspect::query()->whereKey($prospect->id)
            ->where('status', AgencyProspectStatus::Booked->value)->exists()) {
            return true;
        }

        $locations = BusinessLocation::query()->where('business_id', $business->id)->get();
        $phones = $locations->flatMap(fn ($location) => ContactPhone::candidates(
            (string) $prospect->phone, ContactPhone::regionFor($business, $location)
        ))->unique();

        $appointment = Appointment::query()
            ->whereIn('business_location_id', $locations->modelKeys())
            ->whereIn('contact_id', Contacts::query()->select('id')
                ->where('business_id', $business->id)->whereIn('phone', $phones))
            ->where('status', AppointmentStatus::Scheduled->value)
            ->where('end_at', '>', now()->utc())
            ->oldest('created_at')->first();

        if (! $appointment) {
            return false;
        }

        $this->record($prospect, $appointment);

        return true;
    }

    private function record(AgencyProspect $prospect, Appointment $appointment): void
    {
        DB::transaction(function () use ($prospect, $appointment) {
            // Same lock order as the send pipeline. Preserve terminal opt-outs and first attribution.
            $members = $prospect->campaignMemberships()->where('workspace_id', $prospect->workspace_id)
                ->whereNotIn('stage', [AgencyProspectStage::Booked->value, AgencyProspectStage::StoppedOptOut->value])
                ->orderBy('id')->lockForUpdate()->get();
            $current = AgencyProspect::query()->whereKey($prospect->id)
                ->where('workspace_id', $prospect->workspace_id)->lockForUpdate()->first();
            if (! $current || $current->status === AgencyProspectStatus::Stopped) {
                return;
            }

            $current->update([
                'status' => AgencyProspectStatus::Booked,
                'booked_at' => $current->booked_at ?? $appointment->created_at ?? now(),
            ]);
            foreach ($members as $member) {
                $state = $member->scheduling_state;
                $ownBooking = ($state['phase'] ?? null) === 'booked'
                    && ($state['appointment_uid'] ?? null) === $appointment->uid;
                $member->update([
                    'stage' => AgencyProspectStage::Booked,
                    'followup_at' => null,
                    'followup_cancelled_at' => $member->followup_cancelled_at ?? now(),
                    'scheduling_state' => $ownBooking ? $state : null,
                ]);
            }
        }, 3);
    }

    /** Only the scheduler's one idempotent confirmation may follow its own booking. */
    public static function isConfirmation(AgencyProspectCampaignMember $member, ?string $key): bool
    {
        $state = $member->scheduling_state;

        return ($state['phase'] ?? null) === 'booked' && ! empty($state['appointment_uid'])
            && $key === 'outreach:booked:' . $state['appointment_uid'];
    }
}
