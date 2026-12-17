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
    /** Whether the most recent create() newly suppressed the prospect (read by process()). */
    private bool $lastSuppressed = false;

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
        return $this->process($appointment)['row'] ?? null;
    }

    /**
     * {@see record()} with an exact account of what this call changed.
     *
     * @return array{row: ?AgencyProspectBooking, created: bool, attributed: bool, suppressed: bool, refreshed: bool}|null
     */
    public function process(Appointment $appointment): ?array
    {
        $resolution = $this->resolve($appointment);
        $status = self::STATUS[$appointment->status->value] ?? 'scheduled';
        $start = $appointment->start_at;
        $none = ['row' => null, 'created' => false, 'attributed' => false, 'suppressed' => false, 'refreshed' => false];

        // A recorded appointment keeps its stable identity (appointment_id). When the Contact's phone/email were edited since,
        // so identity no longer resolves or now points at someone else, only its lifecycle moves; ownership never transfers.
        $recorded = AgencyProspectBooking::query()->where('appointment_id', $appointment->id)->first();

        if ($recorded !== null && $this->identityMoved($recorded, $resolution)) {
            return $this->refreshRecorded($appointment, $recorded, $status, $start) + $none;
        }

        if ($resolution === null) {
            return null;
        }

        if ($resolution['prospect_id'] === null) {
            // A prospect-less row that is still unresolved stays as it is; one that now resolves is handled below.
            $existed = $resolution['existing'] !== null;
            $row = $this->storeUnresolved($appointment, $resolution, $status, $start);

            return ['row' => $row, 'created' => ! $existed, 'refreshed' => $existed && $row->wasChanged()] + $none;
        }

        try {
            return DB::transaction(function () use ($appointment, $resolution, $status, $start, $none) {
                // The prospect row serialises duplicate events, a concurrent mark-booked and a concurrent STOP.
                $prospect = AgencyProspect::query()->whereKey($resolution['prospect_id'])->where('workspace_id', $resolution['workspace_id'])->lockForUpdate()->first();

                if ($prospect === null) {
                    return $none;
                }

                $row = AgencyProspectBooking::query()->where('appointment_id', $appointment->id)->lockForUpdate()->first();

                if ($row === null) {
                    // Attribution is decided under the prospect lock, so two simultaneous appointments cannot both credit.
                    if ($this->needsAttribution($resolution)) {
                        $resolution = $this->attribute((int) $resolution['workspace_id'], (int) $prospect->id, $resolution['booked_at']) + $resolution;
                    }

                    $row = $this->create($prospect, $resolution, (int) $appointment->id, $status, $start);

                    return ['row' => $row, 'created' => true, 'attributed' => $row->credited, 'suppressed' => $this->lastSuppressed, 'refreshed' => false];
                }

                // An existing row: the appointment's state moves, a valid attribution never does.
                $refreshed = $row->status !== $status || ($start !== null && ($row->start_at === null || $row->start_at->ne($start)));
                $row->update(['status' => $status, 'start_at' => $start]);
                $attributed = false;

                if ($this->isUnresolved($row) && ($row->prospect_id === null || (int) $row->prospect_id === (int) $prospect->id)) {
                    // Reliable matching information may have arrived since: reconsider, with the ORIGINAL booking time.
                    $attributed = $this->reconsider($prospect, $row, $resolution);
                    $refreshed = $refreshed || $row->wasChanged();
                }

                // A cancelled or no-show appointment never re-suppresses: an owner may have deliberately re-engaged since.
                $suppressed = in_array($row->status, ['scheduled', 'completed'], true) ? $this->suppress($prospect, $row->booked_at) : false;

                return ['row' => $row, 'created' => false, 'attributed' => $attributed, 'suppressed' => $suppressed, 'refreshed' => $refreshed];
            });
        } catch (UniqueConstraintViolationException) {
            // A concurrent worker stored this appointment first; it is the one booking.
            return ['row' => AgencyProspectBooking::query()->where('appointment_id', $appointment->id)->first()] + $none;
        }
    }

    /** True when a stored booking can no longer be re-matched to the prospect it belongs to (edited contact, new conflict). */
    private function identityMoved(AgencyProspectBooking $recorded, ?array $resolution): bool
    {
        if ($resolution === null) {
            return true;
        }

        return $recorded->prospect_id !== null && (int) $resolution['prospect_id'] !== (int) $recorded->prospect_id;
    }

    /**
     * Move a recorded booking's lifecycle (status, start) by its appointment identity alone. Ownership, credit and attribution
     * are untouched; the owning prospect stays suppressed while the call is scheduled or completed, never after a cancel or no-show.
     *
     * @return array{row: ?AgencyProspectBooking, created: bool, attributed: bool, suppressed: bool, refreshed: bool}
     */
    private function refreshRecorded(Appointment $appointment, AgencyProspectBooking $recorded, string $status, mixed $start): array
    {
        return DB::transaction(function () use ($appointment, $recorded, $status, $start) {
            $prospect = $recorded->prospect_id === null ? null
                : AgencyProspect::query()->whereKey($recorded->prospect_id)->where('workspace_id', $recorded->workspace_id)->lockForUpdate()->first();
            $row = AgencyProspectBooking::query()->where('appointment_id', $appointment->id)->lockForUpdate()->first() ?? $recorded;
            $refreshed = $row->status !== $status || ($start !== null && ($row->start_at === null || $row->start_at->ne($start)));
            $row->update(['status' => $status, 'start_at' => $start ?? $row->start_at]);
            $suppressed = $prospect !== null && in_array($status, ['scheduled', 'completed'], true) ? $this->suppress($prospect, $row->booked_at) : false;

            return ['row' => $row, 'created' => false, 'attributed' => false, 'suppressed' => $suppressed, 'refreshed' => $refreshed];
        });
    }

    /**
     * What process() WOULD do, without writing anything (the reconciliation dry run).
     *
     * @return array{state: string, created: bool, attributed: bool, suppressed: bool, refreshed: bool, prospect_id: ?int, member_id: ?int}|null
     */
    public function plan(Appointment $appointment): ?array
    {
        $r = $this->resolve($appointment);
        $status = self::STATUS[$appointment->status->value] ?? 'scheduled';
        $start = $appointment->start_at;
        $recorded = AgencyProspectBooking::query()->where('appointment_id', $appointment->id)->first();

        if ($recorded !== null && $this->identityMoved($recorded, $r)) {
            $prospect = $recorded->prospect_id === null ? null : AgencyProspect::query()->find($recorded->prospect_id);

            return ['state' => $recorded->attribution, 'created' => false, 'attributed' => false, 'refreshed' => $recorded->status !== $status || ($start !== null && ($recorded->start_at === null || $recorded->start_at->ne($start))),
                'suppressed' => $prospect !== null && in_array($status, ['scheduled', 'completed'], true) && $this->needsSuppression($prospect),
                'prospect_id' => $recorded->prospect_id === null ? null : (int) $recorded->prospect_id, 'member_id' => $recorded->campaign_member_id === null ? null : (int) $recorded->campaign_member_id];
        }

        if ($r === null) {
            return null;
        }

        $existing = $r['existing'];
        $out = ['state' => $r['attribution'], 'created' => $existing === null, 'attributed' => false, 'suppressed' => false, 'refreshed' => false,
            'prospect_id' => $r['prospect_id'], 'member_id' => $r['member_id']];

        if ($r['prospect_id'] === null) {
            return $out;
        }

        if ($existing !== null) {
            $out['refreshed'] = $existing->status !== $status || ($start !== null && ($existing->start_at === null || $existing->start_at->ne($start)));
            $out['state'] = $existing->attribution;
        }

        if ($existing === null || ($this->isUnresolved($existing) && ($existing->prospect_id === null || (int) $existing->prospect_id === (int) $r['prospect_id']))) {
            $at = $existing?->booked_at ?? $r['booked_at'];
            $attr = ! $this->needsAttribution($r) ? $r : $this->attribute((int) $r['workspace_id'], (int) $r['prospect_id'], $at) + $r;
            $out['state'] = $attr['attribution'];
            $out['member_id'] = $attr['member_id'];
            $out['attributed'] = in_array($attr['attribution'], [AgencyProspectBooking::ATTR_EXPLICIT, AgencyProspectBooking::ATTR_WINDOW], true) && $attr['member_id'] !== null;
            $out['refreshed'] = $out['refreshed'] || ($existing !== null && ($existing->attribution !== $attr['attribution'] || $existing->prospect_id === null));
        }

        $prospect = AgencyProspect::query()->find($r['prospect_id']);
        // process() suppresses on creation, and afterwards only while the appointment is scheduled or completed.
        $out['suppressed'] = $prospect !== null && ($existing === null || in_array($status, ['scheduled', 'completed'], true)) && $this->needsSuppression($prospect);

        return $out;
    }

    /**
     * An explicit bot link normally fixes the attribution, but never beats an existing conversion held by ANOTHER member of
     * the same prospect (a re-engaged prospect booking through a second campaign): that booking is retained, not credited.
     *
     * @param  array<string, mixed>  $resolution
     */
    private function needsAttribution(array $resolution): bool
    {
        if ($resolution['attribution'] !== AgencyProspectBooking::ATTR_EXPLICIT) {
            return true;
        }

        return AgencyProspectCampaignMember::query()->where('workspace_id', $resolution['workspace_id'])->where('prospect_id', $resolution['prospect_id'])
            ->where('id', '!=', $resolution['member_id'])->credited()->exists();
    }

    /** True while a booking is unresolved: no prospect, or kept without credit for want of reliable information. */
    public function isUnresolved(AgencyProspectBooking $row): bool
    {
        return $row->prospect_id === null
            || (! $row->credited && in_array($row->attribution, [AgencyProspectBooking::ATTR_CONFLICT, AgencyProspectBooking::ATTR_UNATTRIBUTED, AgencyProspectBooking::ATTR_AMBIGUOUS], true));
    }

    /**
     * Re-run identity and attribution for an unresolved row. Only ever fills what was missing: a valid attribution is
     * never replaced, the original booking time is kept, and name-only or guessed credit is impossible (the same rules
     * as the first pass). Idempotent: nothing changes until the evidence does.
     *
     * @param  array<string, mixed>  $resolution
     * @return bool whether a campaign member was newly credited
     */
    private function reconsider(AgencyProspect $prospect, AgencyProspectBooking $row, array $resolution): bool
    {
        $at = $row->booked_at;

        if ($resolution['attribution'] !== AgencyProspectBooking::ATTR_EXPLICIT) {
            $resolution = $this->attribute((int) $resolution['workspace_id'], (int) $prospect->id, $at) + $resolution;
        }

        $credit = in_array($resolution['attribution'], [AgencyProspectBooking::ATTR_EXPLICIT, AgencyProspectBooking::ATTR_WINDOW], true) && $resolution['member_id'] !== null;

        $row->update([
            'prospect_id' => $prospect->id,
            'campaign_id' => $resolution['campaign_id'],
            'campaign_member_id' => $resolution['member_id'],
            'attribution' => $resolution['attribution'],
            'match_method' => $resolution['method'] ?? $row->match_method,
            'credited' => $credit,
            'evidence' => ['candidates' => $resolution['candidates']],
        ]);

        if ($credit) {
            $this->creditMember((int) $resolution['member_id'], $at, (int) $row->appointment_id);
        }

        return $credit;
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
        $forms = ContactPhone::candidates((string) $prospect->phone, ContactPhone::regionFor($business));
        $linked = AgencyProspectCampaignMember::query()->where('workspace_id', $prospect->workspace_id)->where('prospect_id', $prospect->id)
            ->whereNotNull('source_contact_id')->select('source_contact_id');

        // ONE indexed lookup (appointments.contact_id, contacts.business_id+phone, the Business's own Locations), read fresh on
        // every send: nothing here is cached, so a booking made a moment ago can never be missed.
        $live = fn () => Appointment::query()
            ->select('appointments.*')
            ->join('contacts', 'contacts.id', '=', 'appointments.contact_id')
            ->join('business_locations', 'business_locations.id', '=', 'appointments.business_location_id')
            ->where('business_locations.business_id', $business->id)
            ->where('contacts.business_id', $business->id)
            ->where('appointments.status', AppointmentStatus::Scheduled->value)
            ->where('appointments.start_at', '>', now()->utc());

        $hits = $live()
            ->where(fn ($q) => $q->whereIn('contacts.phone', $forms === [] ? [0] : $forms)->orWhereIn('contacts.id', $linked))
            ->orderBy('appointments.id')
            ->get(); // every upcoming match of this phone/link: a conflicting few must never hide a genuine one

        $workspace = $hits->isEmpty() ? null : Workspace::query()->find($prospect->workspace_id);

        foreach ($hits as $hit) {
            // The same identity rule as detection: a Contact that ALSO points (by email or link) at another prospect is a
            // conflict, not this prospect's booking, and never suppresses anyone on a guess.
            if ($this->ownedByAnotherProspect($hit, $prospect)
                || ($workspace !== null && $this->conflictsWithOtherProspect($hit, $prospect, $business, $workspace))) {
                continue;
            }

            return $hit;
        }

        return $this->liveAppointmentByEmail($prospect, $business, $live);
    }

    /** A recorded booking belongs to the prospect it was stored for, whatever the Contact's details say today. */
    private function ownedByAnotherProspect(Appointment $appointment, AgencyProspect $prospect): bool
    {
        return AgencyProspectBooking::query()->where('appointment_id', $appointment->id)
            ->whereNotNull('prospect_id')->where('prospect_id', '!=', $prospect->id)->exists();
    }

    private function conflictsWithOtherProspect(Appointment $appointment, AgencyProspect $prospect, Business $business, Workspace $workspace): bool
    {
        $contact = Contacts::query()->find($appointment->contact_id);
        $location = BusinessLocation::query()->find($appointment->business_location_id);

        if ($contact === null || $location === null) {
            return false;
        }

        return collect($this->candidates($workspace, $business, $location, $contact))->flatten()->unique()
            ->contains(fn ($id) => (int) $id !== (int) $prospect->id);
    }

    /**
     * Same identity rule as event-driven detection: a Contact whose email is a real address belonging to exactly this one
     * prospect, with no other prospect matched by any signal, is this prospect. Only reached when the phone/link lookup found
     * nothing and the prospect has an email, and it only inspects the Business's few upcoming appointments.
     */
    private function liveAppointmentByEmail(AgencyProspect $prospect, Business $business, \Closure $live): ?Appointment
    {
        $email = mb_strtolower(trim((string) $prospect->email));

        if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return null;
        }

        $workspace = Workspace::query()->find($prospect->workspace_id);

        if ($workspace === null) {
            return null;
        }

        $matches = $live()
            ->join('contacts_custom_field as ccf', 'ccf.contact_id', '=', 'contacts.id')
            ->join('contact_group_fields as cgf', 'cgf.id', '=', 'ccf.field_id')
            ->where('cgf.tag', 'EMAIL')
            ->whereRaw('LOWER(TRIM(ccf.value)) = ?', [$email])
            ->orderBy('appointments.id')->get();

        foreach ($matches as $appointment) {
            $contact = Contacts::query()->find($appointment->contact_id);
            $location = BusinessLocation::query()->find($appointment->business_location_id);

            if ($contact === null || $location === null) {
                continue;
            }

            $all = collect($this->candidates($workspace, $business, $location, $contact))->flatten()->unique()->values();

            if ($all->count() === 1 && (int) $all->first() === (int) $prospect->id && ! $this->ownedByAnotherProspect($appointment, $prospect)) {
                return $appointment;
            }
        }

        return null;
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
            $this->creditMember((int) $resolution['member_id'], $bookedAt, $appointmentId);
        }

        $this->lastSuppressed = $this->suppress($prospect, $bookedAt);

        return $row;
    }

    private function creditMember(int $memberId, Carbon $bookedAt, ?int $appointmentId): void
    {
        $member = AgencyProspectCampaignMember::query()->whereKey($memberId)->lockForUpdate()->first();

        if ($member === null) {
            return;
        }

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
    private function suppress(AgencyProspect $prospect, Carbon $bookedAt): bool
    {
        $prospect->refresh();

        $changed = false;
        $changes = [];

        if ($prospect->status === AgencyProspectStatus::Active) {
            $changes['status'] = AgencyProspectStatus::Booked->value;
            $changed = true;
        }

        if ($prospect->booked_at === null) {
            $changes['booked_at'] = $bookedAt;
        }

        if ($changes !== []) {
            $prospect->update($changes);
        }

        $memberIds = $this->memberIds($prospect);

        $timers = AgencyProspectCampaignMember::query()->whereIn('id', $memberIds)
            ->whereNull('followup_sent_at')->whereNull('followup_cancelled_at')
            ->update(['followup_cancelled_at' => now()]);

        $failed = $this->pausedAutomated($memberIds)
            ->update(['status' => AgencyProspectMessage::STATUS_FAILED, 'failure_reason' => 'prospect_booked', 'deferred_until' => null]);

        return $changed || $timers > 0 || $failed > 0;
    }

    /** Would suppress() change anything? Read-only, for the reconciliation dry run. */
    public function needsSuppression(AgencyProspect $prospect): bool
    {
        $memberIds = $this->memberIds($prospect);

        return $prospect->status === AgencyProspectStatus::Active
            || AgencyProspectCampaignMember::query()->whereIn('id', $memberIds)->whereNull('followup_sent_at')->whereNull('followup_cancelled_at')->exists()
            || $this->pausedAutomated($memberIds)->exists();
    }

    /** @return \Illuminate\Support\Collection<int, int> */
    private function memberIds(AgencyProspect $prospect)
    {
        return AgencyProspectCampaignMember::query()->where('prospect_id', $prospect->id)->where('workspace_id', $prospect->workspace_id)->pluck('id');
    }

    /** Unsent automated ledger rows: owner messages and the bot's own booking confirmation are never among them. */
    private function pausedAutomated($memberIds)
    {
        return AgencyProspectMessage::query()
            ->whereIn('campaign_member_id', $memberIds)
            ->where('direction', AgencyProspectMessage::DIRECTION_OUTBOUND)
            ->where('status', AgencyProspectMessage::STATUS_PAUSED)
            ->where('source', '!=', AgencyProspectMessage::SOURCE_MANUAL)
            ->where('operation_key', 'not like', 'outreach:booked:%');
    }

    // ------------------------------------------------------------------ legacy over-credit

    /**
     * A prospect credited in several campaigns for what is ONE booking (the old "Mark booked" credited every membership).
     * The correct holder is only named when it is demonstrable: the member a credited booking row points at, else the one
     * member that most recently texted the prospect (no tie) inside the attribution window before the booking. Anything
     * else is reported for a human, never guessed.
     *
     * @return array{holder: ?AgencyProspectCampaignMember, revert: \Illuminate\Support\Collection, review: \Illuminate\Support\Collection, members: \Illuminate\Support\Collection}|null
     */
    public function legacyCreditPlan(AgencyProspect $prospect): ?array
    {
        $members = AgencyProspectCampaignMember::query()->where('workspace_id', $prospect->workspace_id)->where('prospect_id', $prospect->id)->credited()->orderBy('id')->get();

        if ($members->count() < 2) {
            return null;
        }

        $holderId = AgencyProspectBooking::query()->where('workspace_id', $prospect->workspace_id)->where('prospect_id', $prospect->id)
            ->where('credited', true)->whereIn('campaign_member_id', $members->pluck('id'))->orderBy('id')->value('campaign_member_id');

        if ($holderId === null) {
            $at = ($prospect->booked_at ?? now())->copy()->utc();
            $days = max(1, (int) config('outreach.booking_attribution_window_days', 30));
            $last = AgencyProspectMessage::query()->whereIn('campaign_member_id', $members->pluck('id'))
                ->where('direction', AgencyProspectMessage::DIRECTION_OUTBOUND)->where('status', AgencyProspectMessage::STATUS_SENT)
                ->whereNotNull('sent_at')->where('sent_at', '<=', $at)->where('sent_at', '>=', $at->copy()->subDays($days))
                ->selectRaw('campaign_member_id, MAX(sent_at) as last_sent')->groupBy('campaign_member_id')->get();
            $newest = $last->max('last_sent');
            $top = $last->filter(fn ($row) => $row->last_sent === $newest);
            $holderId = $top->count() === 1 ? (int) $top->first()->campaign_member_id : null;
        }

        $holder = $holderId === null ? null : $members->firstWhere('id', (int) $holderId);
        $others = $members->reject(fn ($m) => $holder !== null && $m->id === $holder->id);

        return [
            'holder' => $holder,
            // Only old-style credit (stage Booked, never stamped) is demonstrably wrong; a stamped one needs a person.
            'revert' => $holder === null ? collect() : $others->filter(fn ($m) => $m->booked_at === null)->values(),
            'review' => $holder === null ? $members : $others->filter(fn ($m) => $m->booked_at !== null)->values(),
            'members' => $members,
        ];
    }

    /**
     * Apply {@see legacyCreditPlan()}: the holder keeps (and is stamped with) the conversion, every demonstrably wrong extra
     * credit is returned to the stage its own last sent message reached. Booking history and the prospect stay Booked.
     *
     * @return int how many wrong credits were removed
     */
    public function correctLegacyCredits(AgencyProspect $prospect): int
    {
        return DB::transaction(function () use ($prospect): int {
            $locked = AgencyProspect::query()->whereKey($prospect->id)->lockForUpdate()->first();
            $plan = $locked === null ? null : $this->legacyCreditPlan($locked);

            if ($plan === null || $plan['holder'] === null) {
                return 0;
            }

            $holder = $plan['holder'];

            if ($holder->booked_at === null) {
                $holder->update(['booked_at' => $locked->booked_at ?? now()]);
            }

            foreach ($plan['revert'] as $member) {
                $reached = (int) AgencyProspectMessage::query()->where('campaign_member_id', $member->id)
                    ->where('direction', AgencyProspectMessage::DIRECTION_OUTBOUND)->where('status', AgencyProspectMessage::STATUS_SENT)
                    ->whereBetween('stage_to', [1, 5])->max('stage_to');

                $member->update([
                    'stage' => max(1, $reached),
                    'booked_at' => null,
                    'booking_appointment_id' => null,
                    'followup_cancelled_at' => $member->followup_cancelled_at ?? now(),
                ]);
            }

            return $plan['revert']->count();
        });
    }

    private function bookedAt(Appointment $appointment): Carbon
    {
        $at = $appointment->created_at instanceof Carbon ? $appointment->created_at->copy() : now();

        return $at->greaterThan(now()) ? now() : $at;
    }
}
