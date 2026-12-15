<?php

namespace App\Library\AgencyOutreach;

use App\Enums\AgencyProspecting\AgencyProspectStage;
use App\Enums\AgencyProspecting\AgencyProspectStatus;
use App\Enums\Calendar\AppointmentStatus;
use App\Library\AgencyProspecting\AgencyProspectPhoneNormalizer;
use App\Library\Contacts\ContactPhone;
use App\Models\AgencyProspect;
use App\Models\AgencyProspectBooking;
use App\Models\AgencyProspectCampaignMember;
use App\Models\AgencyProspectMessage;
use App\Models\Appointment;
use App\Models\Business;
use App\Models\BusinessLocation;
use App\Models\Contacts;
use App\Models\Workspace;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Turns a real Calendar appointment into an Outreach conversion and ends the sales sequence for that
 * person, immediately and idempotently. It is driven by the Calendar's own lifecycle events
 * (App\Listeners\Outreach\SyncOutreachBookingFromAppointment), re-run by the send pipeline when a live
 * appointment is found at dispatch time, and by the read-only-by-default reconciliation command.
 * It never sends a message, writes an appointment or notifies anyone.
 *
 * IDENTITY (never by name; never a guess). Only the appointment's own Business can reach a Workspace's
 * prospects, and only when it is that Workspace's Outreach Business. The appointment's Contact must
 * belong to that Business. A prospect is matched by, in priority order: the Contact the member was
 * imported from (`source_contact_id`) or the member that booked through the bot (`explicit`), the
 * Contact's phone normalised to the prospect's canonical digits, and the Contact's EMAIL field. When
 * those point at different prospects, or an email matches several, the booking is stored with no
 * prospect ('conflict') and nothing about any prospect changes.
 *
 * ATTRIBUTION. One conversion per prospect, credited to ONE campaign member:
 *  1. explicit  - the member whose scheduling exchange created this very appointment (the bot);
 *  2. window    - else the member whose campaign most recently texted the prospect before the booking,
 *                 within `outreach.booking_attribution_window_days` (default 30); a tie is ambiguous;
 *  3. otherwise the booking is kept, outreach is suppressed, and no campaign is credited.
 * A prospect that already holds a conversion is never credited again, so a second appointment, a retry,
 * a reschedule or another campaign membership cannot inflate any counter. A reschedule or cancellation
 * only updates the stored appointment state.
 */
class OutreachBookingDetector
{
    /** The appointment's state names, as stored on the booking row. */
    private const STATUS = [
        'scheduled' => 'scheduled', 'completed' => 'completed', 'no_show' => 'no_show', 'cancelled' => 'cancelled',
    ];

    /**
     * What WOULD happen to this appointment, without writing anything.
     *
     * @return array{
     *   workspace_id: int, business_id: int, prospect_id: ?int, method: ?string, attribution: string,
     *   member_id: ?int, campaign_id: ?int, booked_at: Carbon, candidates: list<int>, existing: ?AgencyProspectBooking
     * }|null null when the appointment does not belong to an Outreach prospect at all
     */
    public function resolve(Appointment $appointment): ?array
    {
        $location = BusinessLocation::query()->find($appointment->business_location_id);
        $business = $location === null ? null : Business::query()->find($location->business_id);
        $workspace = $business === null || $business->workspace_id === null ? null : Workspace::query()->find($business->workspace_id);

        if ($workspace === null) {
            return null;
        }

        $agency = AgencyOutreachBusinessResolver::forWorkspace($workspace);

        // Another Workspace's Business, a client's Business, or an Agency without exactly one Outreach Business: not ours.
        if ($agency === null || (int) $agency->id !== (int) $business->id) {
            return null;
        }

        $existing = AgencyProspectBooking::query()->where('appointment_id', $appointment->id)->first();

        if ($existing === null && $appointment->status === AppointmentStatus::Cancelled) {
            return null;
        }

        $bookedAt = $this->bookedAt($appointment);
        $base = ['workspace_id' => (int) $workspace->id, 'business_id' => (int) $business->id, 'booked_at' => $bookedAt, 'existing' => $existing];

        // The member that created this appointment through the bot is the one deterministic, explicit link.
        $explicit = AgencyProspectCampaignMember::query()
            ->where('workspace_id', $workspace->id)
            ->where(fn ($q) => $q->where('booking_appointment_id', $appointment->id)->orWhere('scheduling_state->appointment_uid', (string) $appointment->uid))
            ->orderBy('id')->get();

        if ($explicit->isNotEmpty()) {
            $prospectIds = $explicit->pluck('prospect_id')->unique()->values();

            if ($prospectIds->count() === 1) {
                $member = $explicit->first();

                return $base + ['prospect_id' => (int) $member->prospect_id, 'method' => 'bot', 'attribution' => AgencyProspectBooking::ATTR_EXPLICIT,
                    'member_id' => (int) $member->id, 'campaign_id' => (int) $member->campaign_id, 'candidates' => [(int) $member->prospect_id]];
            }
        }

        $contact = Contacts::query()->whereKey($appointment->contact_id)->where('business_id', $business->id)->first();

        if ($contact === null) {
            return null;
        }

        $byMethod = $this->candidates($workspace, $business, $location, $contact);
        $all = collect($byMethod)->flatten()->unique()->values();

        if ($all->isEmpty()) {
            return null;
        }

        if ($all->count() > 1) {
            return $base + ['prospect_id' => null, 'method' => null, 'attribution' => AgencyProspectBooking::ATTR_CONFLICT,
                'member_id' => null, 'campaign_id' => null, 'candidates' => $all->map(fn ($id) => (int) $id)->all()];
        }

        $prospectId = (int) $all->first();
        $method = array_key_first(array_filter($byMethod, fn (array $ids) => $ids !== []));

        return $base + ['method' => $method, 'prospect_id' => $prospectId, 'candidates' => [$prospectId]]
            + $this->attribute($workspace, $prospectId, $bookedAt);
    }

    /** Detect, attribute and suppress. Idempotent: the same appointment any number of times is one booking. */
    public function record(Appointment $appointment): ?AgencyProspectBooking
    {
        $resolution = $this->resolve($appointment);

        if ($resolution === null) {
            return null;
        }

        $status = self::STATUS[$appointment->status->value] ?? 'scheduled';
        $start = $appointment->start_at;

        if ($resolution['prospect_id'] === null) {
            return $this->storeUnresolved($appointment, $resolution, $status, $start);
        }

        try {
            return DB::transaction(function () use ($appointment, $resolution, $status, $start) {
                // The prospect row serialises duplicate events, a concurrent mark-booked and a concurrent STOP.
                $prospect = AgencyProspect::query()->whereKey($resolution['prospect_id'])->where('workspace_id', $resolution['workspace_id'])->lockForUpdate()->first();

                if ($prospect === null) {
                    return null;
                }

                $row = AgencyProspectBooking::query()->where('appointment_id', $appointment->id)->lockForUpdate()->first();

                if ($row !== null) {
                    // A retry, a reschedule, a cancellation: the appointment's state moves, the attribution never does.
                    $row->update(['status' => $status, 'start_at' => $start]);
                    $this->suppress($prospect, $row->booked_at);

                    return $row;
                }

                // Attribution is decided under the prospect lock, so two simultaneous appointments cannot both credit.
                if ($resolution['attribution'] !== AgencyProspectBooking::ATTR_EXPLICIT) {
                    $resolution = $this->attribute((int) $resolution['workspace_id'], (int) $prospect->id, $resolution['booked_at']) + $resolution;
                }

                return $this->create($prospect, $resolution, (int) $appointment->id, $status, $start);
            });
        } catch (UniqueConstraintViolationException) {
            // A concurrent worker stored this appointment first; it is the one booking.
            return AgencyProspectBooking::query()->where('appointment_id', $appointment->id)->first();
        }
    }

    /**
     * "Mark booked" by hand. Credits the ONE campaign that most recently texted the prospect (or the only
     * membership there is) and ends outreach for every other campaign without crediting it.
     */
    public function recordManual(AgencyProspect $prospect, ?Carbon $at = null): AgencyProspectBooking
    {
        return DB::transaction(function () use ($prospect, $at) {
            $locked = AgencyProspect::query()->whereKey($prospect->id)->lockForUpdate()->firstOrFail();
            $existing = AgencyProspectBooking::query()->where('prospect_id', $locked->id)->whereNull('appointment_id')->first();

            if ($existing !== null) {
                $this->suppress($locked, $existing->booked_at);

                return $existing;
            }

            $at ??= now();
            $attribution = $this->attribute((int) $locked->workspace_id, (int) $locked->id, $at, true);
            $resolution = ['workspace_id' => (int) $locked->workspace_id, 'business_id' => null, 'prospect_id' => (int) $locked->id, 'method' => 'manual',
                'booked_at' => $at, 'candidates' => [(int) $locked->id]] + $attribution;

            if ($resolution['attribution'] === AgencyProspectBooking::ATTR_WINDOW || $resolution['attribution'] === AgencyProspectBooking::ATTR_EXPLICIT) {
                $resolution['attribution'] = AgencyProspectBooking::ATTR_MANUAL;
            }

            return $this->create($locked, $resolution, null, 'manual', null);
        });
    }

    /**
     * A live, still-scheduled Appointment of this prospect on the Agency's own calendar (by Contact link or phone).
     * Read-only: the dispatch-time safety net for a missed or delayed event.
     */
    public function liveAppointmentFor(AgencyProspect $prospect, Business $business): ?Appointment
    {
        $contactIds = $this->contactIdsForProspect($prospect, $business);

        if ($contactIds === []) {
            return null;
        }

        return Appointment::query()
            ->whereIn('contact_id', $contactIds)
            ->whereIn('business_location_id', BusinessLocation::query()->where('business_id', $business->id)->select('id'))
            ->where('status', AppointmentStatus::Scheduled->value)
            ->where('start_at', '>', now()->utc())
            ->orderBy('id')
            ->first();
    }

    /** Persist the state a dispatch-time hit implies (outside any lock): the event may simply not have run yet. */
    public function syncLive(AgencyProspect $prospect): void
    {
        $workspace = Workspace::query()->find($prospect->workspace_id);
        $business = $workspace === null ? null : AgencyOutreachBusinessResolver::forWorkspace($workspace);
        $appointment = $business === null ? null : $this->liveAppointmentFor($prospect, $business);

        if ($appointment !== null) {
            $this->record($appointment);
        }
    }

    // ------------------------------------------------------------------ identity

    /** @return array{contact_link: list<int>, phone: list<int>, email: list<int>} prospect ids of THIS Workspace, by method */
    private function candidates(Workspace $workspace, Business $business, BusinessLocation $location, Contacts $contact): array
    {
        $region = ContactPhone::regionFor($business, $location);
        $out = ['contact_link' => [], 'phone' => [], 'email' => []];

        $out['contact_link'] = AgencyProspectCampaignMember::query()
            ->where('workspace_id', $workspace->id)->where('source_contact_id', $contact->id)
            ->pluck('prospect_id')->map(fn ($id) => (int) $id)->unique()->values()->all();

        $digits = array_values(array_filter(array_unique(array_merge(
            [AgencyProspectPhoneNormalizer::normalizeStored((string) $contact->getRawOriginal('phone'), $region)],
            ContactPhone::candidates((string) $contact->getRawOriginal('phone'), $region),
        ))));

        if ($digits !== []) {
            $out['phone'] = AgencyProspect::query()->where('workspace_id', $workspace->id)->whereIn('phone', $digits)
                ->pluck('id')->map(fn ($id) => (int) $id)->all();
        }

        $email = mb_strtolower(trim((string) $contact->getValueByTag('EMAIL')));

        // Email is only a signal when it is a real address; an email shared by several prospects is not an identity.
        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) !== false) {
            $out['email'] = AgencyProspect::query()->where('workspace_id', $workspace->id)
                ->whereRaw('LOWER(TRIM(email)) = ?', [$email])->pluck('id')->map(fn ($id) => (int) $id)->all();

            if (count($out['email']) > 1) {
                // Several prospects share it: report all of them so the caller sees a conflict.
                return $out;
            }
        }

        return $out;
    }

    /** @return list<int> */
    private function contactIdsForProspect(AgencyProspect $prospect, Business $business): array
    {
        $region = ContactPhone::regionFor($business);
        $linked = AgencyProspectCampaignMember::query()->where('workspace_id', $prospect->workspace_id)->where('prospect_id', $prospect->id)
            ->whereNotNull('source_contact_id')->pluck('source_contact_id');

        $byPhone = ContactPhone::candidates((string) $prospect->phone, $region);

        return Contacts::query()->where('business_id', $business->id)
            ->where(fn ($q) => $q->whereIn('id', $linked)->orWhereIn('phone', $byPhone === [] ? [0] : $byPhone))
            ->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    // ------------------------------------------------------------------ attribution

    /**
     * @return array{attribution: string, member_id: ?int, campaign_id: ?int}
     */
    private function attribute(int|Workspace $workspace, int $prospectId, Carbon $bookedAt, bool $allowSoleMembership = false): array
    {
        $workspaceId = $workspace instanceof Workspace ? (int) $workspace->id : $workspace;
        $none = ['attribution' => AgencyProspectBooking::ATTR_UNATTRIBUTED, 'member_id' => null, 'campaign_id' => null];

        $members = AgencyProspectCampaignMember::query()
            ->where('workspace_id', $workspaceId)->where('prospect_id', $prospectId)->orderBy('id')->get();

        if ($members->isEmpty()) {
            return $none;
        }

        // A conversion already exists: any further booking is retained against it, never credited again.
        if (($credited = $members->first(fn (AgencyProspectCampaignMember $m) => $m->isCredited())) !== null) {
            return ['attribution' => AgencyProspectBooking::ATTR_RETAINED, 'member_id' => (int) $credited->id, 'campaign_id' => (int) $credited->campaign_id];
        }

        $days = max(1, (int) config('outreach.booking_attribution_window_days', 30));
        $last = AgencyProspectMessage::query()
            ->whereIn('campaign_member_id', $members->pluck('id'))
            ->where('direction', AgencyProspectMessage::DIRECTION_OUTBOUND)
            ->where('status', AgencyProspectMessage::STATUS_SENT)
            ->whereNotNull('sent_at')
            ->where('sent_at', '<=', $bookedAt->copy()->utc())
            ->where('sent_at', '>=', $bookedAt->copy()->utc()->subDays($days))
            ->selectRaw('campaign_member_id, MAX(sent_at) as last_sent')
            ->groupBy('campaign_member_id')->get();

        if ($last->isEmpty()) {
            if ($allowSoleMembership && $members->count() === 1) {
                $only = $members->first();

                return ['attribution' => AgencyProspectBooking::ATTR_WINDOW, 'member_id' => (int) $only->id, 'campaign_id' => (int) $only->campaign_id];
            }

            return $members->count() > 1 ? ['attribution' => AgencyProspectBooking::ATTR_AMBIGUOUS] + $none : $none;
        }

        $newest = $last->max('last_sent');
        $winners = $last->filter(fn ($row) => $row->last_sent === $newest);

        if ($winners->count() !== 1) {
            return ['attribution' => AgencyProspectBooking::ATTR_AMBIGUOUS] + $none;
        }

        $member = $members->firstWhere('id', (int) $winners->first()->campaign_member_id);

        return ['attribution' => AgencyProspectBooking::ATTR_WINDOW, 'member_id' => (int) $member->id, 'campaign_id' => (int) $member->campaign_id];
    }

    // ------------------------------------------------------------------ writes

    /** @param  array<string, mixed>  $resolution */
    private function create(AgencyProspect $prospect, array $resolution, ?int $appointmentId, string $status, mixed $start): AgencyProspectBooking
    {
        $bookedAt = $resolution['booked_at'];
        $credit = in_array($resolution['attribution'], [AgencyProspectBooking::ATTR_EXPLICIT, AgencyProspectBooking::ATTR_WINDOW, AgencyProspectBooking::ATTR_MANUAL], true)
            && $resolution['member_id'] !== null;

        $row = AgencyProspectBooking::create([
            'workspace_id' => $resolution['workspace_id'],
            'prospect_id' => $prospect->id,
            'appointment_id' => $appointmentId,
            'business_id' => $resolution['business_id'],
            'campaign_id' => $resolution['campaign_id'],
            'campaign_member_id' => $resolution['member_id'],
            'attribution' => $resolution['attribution'],
            'match_method' => $resolution['method'],
            'credited' => $credit,
            'status' => $status,
            'start_at' => $start,
            'booked_at' => $bookedAt,
            'evidence' => ['candidates' => $resolution['candidates']],
        ]);

        if ($credit) {
            $member = AgencyProspectCampaignMember::query()->whereKey($resolution['member_id'])->lockForUpdate()->first();

            if ($member !== null) {
                $state = is_array($member->scheduling_state) ? $member->scheduling_state : null;
                $member->update([
                    // An opted-out member keeps its terminal stage; every other credited member becomes Booked.
                    'stage' => $member->stage === AgencyProspectStage::StoppedOptOut ? AgencyProspectStage::StoppedOptOut->value : AgencyProspectStage::Booked->value,
                    'booked_at' => $bookedAt,
                    'booking_appointment_id' => $appointmentId,
                    // The bot's own 'booked' exchange is kept: its confirmation is still owed exactly once.
                    'scheduling_state' => ($state['phase'] ?? null) === 'booked' ? $state : null,
                ]);
            }
        }

        $this->suppress($prospect, $bookedAt);

        return $row;
    }

    /** The booking is real but no prospect can be named: stored once, nothing about any prospect changes. */
    private function storeUnresolved(Appointment $appointment, array $resolution, string $status, mixed $start): AgencyProspectBooking
    {
        try {
            return AgencyProspectBooking::query()->firstOrCreate(['appointment_id' => $appointment->id], [
                'workspace_id' => $resolution['workspace_id'], 'business_id' => $resolution['business_id'], 'attribution' => $resolution['attribution'],
                'credited' => false, 'status' => $status, 'start_at' => $start, 'booked_at' => $resolution['booked_at'],
                'evidence' => ['candidates' => $resolution['candidates']],
            ])->tap(fn ($row) => $row->wasRecentlyCreated ? null : $row->update(['status' => $status, 'start_at' => $start]));
        } catch (UniqueConstraintViolationException) {
            return AgencyProspectBooking::query()->where('appointment_id', $appointment->id)->firstOrFail();
        }
    }

    /**
     * Idempotent suppression for a booked prospect: the prospect becomes Booked (every campaign's eligibility
     * refuses it), pending timers close, and unsent automated rows are failed. An opted-out prospect stays
     * opted out. Owner messages and the bot's own booking confirmation are never touched.
     */
    private function suppress(AgencyProspect $prospect, Carbon $bookedAt): void
    {
        $prospect->refresh();

        $changes = [];

        if ($prospect->status === AgencyProspectStatus::Active) {
            $changes['status'] = AgencyProspectStatus::Booked->value;
        }

        if ($prospect->booked_at === null) {
            $changes['booked_at'] = $bookedAt;
        }

        if ($changes !== []) {
            $prospect->update($changes);
        }

        $memberIds = AgencyProspectCampaignMember::query()->where('prospect_id', $prospect->id)->where('workspace_id', $prospect->workspace_id)->pluck('id');

        AgencyProspectCampaignMember::query()->whereIn('id', $memberIds)
            ->whereNull('followup_sent_at')->whereNull('followup_cancelled_at')
            ->update(['followup_cancelled_at' => now()]);

        AgencyProspectMessage::query()
            ->whereIn('campaign_member_id', $memberIds)
            ->where('direction', AgencyProspectMessage::DIRECTION_OUTBOUND)
            ->where('status', AgencyProspectMessage::STATUS_PAUSED)
            ->where('source', '!=', AgencyProspectMessage::SOURCE_MANUAL)
            ->where('operation_key', 'not like', 'outreach:booked:%')
            ->update(['status' => AgencyProspectMessage::STATUS_FAILED, 'failure_reason' => 'prospect_booked', 'deferred_until' => null]);
    }

    private function bookedAt(Appointment $appointment): Carbon
    {
        $at = $appointment->created_at instanceof Carbon ? $appointment->created_at->copy() : now();

        return $at->greaterThan(now()) ? now() : $at;
    }
}
