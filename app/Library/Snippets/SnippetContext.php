<?php

namespace App\Library\Snippets;

use App\Library\Automation\Workflow\Runtime\AutomationMergeContextFactory;
use App\Models\Appointment;
use App\Models\AutomationEnrollment;
use App\Models\Business;
use App\Models\Contacts;
use Illuminate\Support\Facades\DB;

/**
 * The explicit facts a snippet is rendered against: whose message it is
 * (Business), who it is for (Contact), and which booking it is about.
 *
 * The booking is never looked up on the renderer's behalf unless it is
 * unambiguous. `chosenBookingUid` is an operator's explicit pick; `triggerAppointmentId`
 * and `triggerOpportunityId` are what an automation's trigger fact names.
 * Every one of them is re-proven against the Business and the Contact, so a
 * foreign id is simply ignored.
 */
final class SnippetContext
{
    private ?BookingSelection $selection = null;

    public function __construct(
        public readonly Business $business,
        public readonly ?Contacts $contact,
        public readonly ?string $chosenBookingUid = null,
        public readonly ?int $triggerAppointmentId = null,
        public readonly ?int $triggerOpportunityId = null,
        /** When set (the phone app), only bookings at these Business Location ids may be offered or rendered. Null = no extra limit (web, automations). */
        public readonly ?array $allowedLocationIds = null,
    ) {
    }

    /** @param list<int>|null $allowedLocationIds */
    public static function forConversation(Business $business, ?Contacts $contact, ?string $chosenBookingUid = null, ?array $allowedLocationIds = null): self
    {
        return new self($business, $contact, $chosenBookingUid, null, null, $allowedLocationIds);
    }

    public static function forEnrollment(AutomationEnrollment $enrollment, Business $business, Contacts $contact): self
    {
        $merge = app(AutomationMergeContextFactory::class)->for($enrollment, $business, $contact);

        return new self(
            $business,
            $contact,
            null,
            $merge?->appointment?->id === null ? null : (int) $merge->appointment->id,
            $merge?->opportunity?->id === null ? null : (int) $merge->opportunity->id,
        );
    }

    /** The contact, only when it belongs to the Business (anything else renders as absent). */
    public function safeContact(): ?Contacts
    {
        return $this->contact !== null && (int) $this->contact->business_id === (int) $this->business->id ? $this->contact : null;
    }

    public function booking(): BookingSelection
    {
        return $this->selection ??= $this->select();
    }

    private function select(): BookingSelection
    {
        $contact = $this->safeContact();

        if ($contact === null) {
            return new BookingSelection(BookingSelection::NONE);
        }

        $candidates = $this->upcoming($contact)->all();

        if ($candidates === []) {
            return new BookingSelection(BookingSelection::NONE);
        }

        // 1. The operator's explicit choice, but only among THIS contact's bookings.
        if ($this->chosenBookingUid !== null && $this->chosenBookingUid !== '') {
            foreach ($candidates as $candidate) {
                if ($candidate->uid === $this->chosenBookingUid) {
                    return new BookingSelection(BookingSelection::SELECTED, $candidate, $candidates);
                }
            }
        }

        // 2. The booking the automation's trigger is about.
        if ($this->triggerAppointmentId !== null) {
            foreach ($candidates as $candidate) {
                if ((int) $candidate->id === $this->triggerAppointmentId) {
                    return new BookingSelection(BookingSelection::SELECTED, $candidate, $candidates);
                }
            }
        }

        // 3. The bookings of the opportunity the trigger is about; the contact's other bookings are not "this" one.
        $pool = $candidates;

        if ($this->triggerOpportunityId !== null) {
            $pool = array_values(array_filter($candidates, fn (Appointment $a): bool => (int) $a->crm_opportunity_id === $this->triggerOpportunityId));
        }

        // 4. Only one applicable booking: it. Several: nobody chose, so nothing is guessed.
        if (count($pool) === 1) {
            return new BookingSelection(BookingSelection::SELECTED, $pool[0], $candidates);
        }

        return new BookingSelection(count($pool) === 0 ? BookingSelection::NONE : BookingSelection::AMBIGUOUS, null, $pool === [] ? $candidates : $pool);
    }

    /** @return \Illuminate\Support\Collection<int, Appointment> */
    private function upcoming(Contacts $contact)
    {
        return Appointment::query()
            ->where('appointments.contact_id', (int) $contact->id)
            ->where('appointments.status', 'scheduled')
            ->where('appointments.start_at', '>=', now())
            ->whereIn('appointments.business_location_id', DB::table('business_locations')->where('business_id', (int) $this->business->id)->select('id'))
            ->when($this->allowedLocationIds !== null, fn ($q) => $q->whereIn('appointments.business_location_id', $this->allowedLocationIds))
            ->with(['bookingType', 'location'])
            ->orderBy('appointments.start_at')
            ->orderBy('appointments.id')
            ->get();
    }
}
