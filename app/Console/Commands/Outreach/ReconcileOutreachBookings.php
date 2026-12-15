<?php

namespace App\Console\Commands\Outreach;

use App\Library\AgencyOutreach\AgencyOutreachBusinessResolver;
use App\Library\AgencyOutreach\OutreachBookingDetector;
use App\Models\AgencyProspect;
use App\Models\AgencyProspectBooking;
use App\Models\AgencyProspectCampaign;
use App\Models\AgencyProspectCampaignMember;
use App\Models\AgencyProspectMessage;
use App\Models\Appointment;
use App\Models\BusinessLocation;
use App\Models\Workspace;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Historical reconciliation of Calendar appointments with Outreach prospects and campaigns.
 *
 * DRY RUN BY DEFAULT: nothing is written unless --apply is given. Even then it only calls the booking detector
 * (booking rows, conversion stamp, prospect Booked status, closing pending follow-ups). It never sends a message,
 * never queues a job, never writes or notifies about an appointment, and it is idempotent -- a second run changes nothing.
 *
 * Scope is always resolved from stable identifiers inside ONE Workspace. A campaign NAME ("23") is looked up inside the
 * chosen Workspace and refused unless it matches exactly one campaign; it is never read as a database id.
 */
class ReconcileOutreachBookings extends Command
{
    protected $signature = 'outreach:reconcile-bookings
        {--workspace= : Workspace id or uid}
        {--workspace-name= : Exact Workspace name (case-insensitive); refused unless exactly one matches}
        {--campaign= : Campaign id or uid inside the Workspace}
        {--campaign-name= : Exact campaign name inside the Workspace; refused unless exactly one matches}
        {--from= : Only appointments created on/after this date}
        {--to= : Only appointments created before the end of this date}
        {--apply : Write the proposed corrections (default is a read-only dry run)}';

    protected $description = 'Reconcile Calendar appointments with Outreach campaigns (dry run by default; never sends anything)';

    public function handle(OutreachBookingDetector $detector): int
    {
        $workspace = $this->workspace();

        if ($workspace === null) {
            return self::FAILURE;
        }

        $business = AgencyOutreachBusinessResolver::forWorkspace($workspace);

        if ($business === null) {
            $this->error("Workspace {$workspace->id} has no single active Outreach Business.");

            return self::FAILURE;
        }

        $campaign = null;

        if ($this->option('campaign') !== null || $this->option('campaign-name') !== null) {
            $campaign = $this->campaign($workspace);

            if ($campaign === null) {
                return self::FAILURE;
            }
        }

        $apply = (bool) $this->option('apply');
        $this->line($apply ? 'MODE: APPLY (writes bookings, conversion stamps and suppression only; sends nothing)' : 'MODE: DRY RUN (read-only; nothing is written, nothing is sent)');
        $this->line("Workspace: #{$workspace->id} {$workspace->name} | Business #{$business->id}" . ($campaign ? " | Campaign #{$campaign->id} \"{$campaign->name}\"" : ' | all campaigns'));

        $query = Appointment::query()
            ->whereIn('business_location_id', BusinessLocation::query()->where('business_id', $business->id)->select('id'))
            ->orderBy('id');

        if ($this->option('from')) {
            $query->where('created_at', '>=', Carbon::parse((string) $this->option('from'))->startOfDay());
        }

        if ($this->option('to')) {
            $query->where('created_at', '<=', Carbon::parse((string) $this->option('to'))->endOfDay());
        }

        $totals = ['appointments' => 0, 'matched' => 0, 'already_recorded' => 0, 'missing_attribution' => 0, 'incorrect_attribution' => 0,
            'ambiguous' => 0, 'identity_conflict' => 0, 'pending_followups' => 0, 'applied' => 0];
        $lines = [];

        $query->chunkById(200, function ($appointments) use (&$totals, &$lines, $detector, $workspace, $campaign, $apply) {
            foreach ($appointments as $appointment) {
                $resolution = $detector->resolve($appointment);

                if ($resolution === null) {
                    continue;
                }

                $memberships = $resolution['prospect_id'] === null ? collect()
                    : AgencyProspectCampaignMember::query()->where('workspace_id', $workspace->id)->where('prospect_id', $resolution['prospect_id'])->get();

                if ($campaign !== null && $resolution['prospect_id'] !== null && ! $memberships->contains('campaign_id', $campaign->id)) {
                    continue;
                }

                if ($campaign !== null && $resolution['prospect_id'] === null) {
                    continue;
                }

                $totals['appointments']++;
                $proposals = [];
                $existing = $resolution['existing'];

                if ($resolution['prospect_id'] === null) {
                    $totals['identity_conflict']++;
                    $lines[] = "appointment #{$appointment->id}: identity conflict between prospects [" . implode(',', $resolution['candidates']) . '] - nothing is guessed; manual review';

                    if ($apply) {
                        $detector->record($appointment);
                        $totals['applied']++;
                    }

                    continue;
                }

                $totals['matched']++;
                $prospect = AgencyProspect::query()->find($resolution['prospect_id']);
                $credited = $memberships->filter(fn (AgencyProspectCampaignMember $m) => $m->isCredited());

                if ($existing === null) {
                    $totals['missing_attribution']++;
                    $proposals[] = 'record the booking' . ($resolution['member_id'] !== null && $credited->isEmpty()
                        ? " and credit member #{$resolution['member_id']} (campaign #{$resolution['campaign_id']}, {$resolution['attribution']})"
                        : ' with no campaign credit (' . $resolution['attribution'] . ')');
                } else {
                    $totals['already_recorded']++;
                }

                if (in_array($resolution['attribution'], [AgencyProspectBooking::ATTR_AMBIGUOUS], true)) {
                    $totals['ambiguous']++;
                    $proposals[] = 'ambiguous campaign: outreach is suppressed but no campaign is credited';
                }

                if ($credited->count() > 1) {
                    $totals['incorrect_attribution']++;
                    $proposals[] = 'prospect is credited in ' . $credited->count() . ' campaigns (members ' . $credited->pluck('id')->implode(',') . ') for ONE booking; the correct holder needs a human decision - not auto-changed';
                } elseif ($existing !== null && $existing->campaign_member_id !== null && $credited->isNotEmpty()
                    && ! $credited->contains('id', $existing->campaign_member_id)) {
                    $totals['incorrect_attribution']++;
                    $proposals[] = "booking row points at member #{$existing->campaign_member_id} but the conversion sits on member #" . $credited->first()->id . '; needs a human decision';
                }

                $pending = $this->pendingSales($memberships->pluck('id')->all());

                if ($prospect !== null && $pending > 0) {
                    $totals['pending_followups']++;
                    $proposals[] = "{$pending} pending sales follow-up(s) would be cancelled";
                }

                if ($proposals !== []) {
                    $lines[] = "appointment #{$appointment->id} (prospect #{$resolution['prospect_id']}, via {$resolution['method']}): " . implode('; ', $proposals);
                }

                if ($apply) {
                    $detector->record($appointment);

                    if ($existing === null || $pending > 0) {
                        $totals['applied']++;
                    }
                }
            }
        });

        $this->newLine();

        foreach ($lines as $line) {
            $this->line(' - ' . $line);
        }

        $this->table(['Measure', 'Count'], collect($totals)->map(fn ($n, $k) => [str_replace('_', ' ', $k), $n])->values()->all());
        $this->line($apply ? 'Applied. Re-running changes nothing.' : 'Dry run only. Re-run with --apply to write the corrections above (no message is ever sent).');

        return self::SUCCESS;
    }

    private function workspace(): ?Workspace
    {
        $id = $this->option('workspace');
        $name = $this->option('workspace-name');

        if ($id !== null) {
            $found = Workspace::query()->where('id', ctype_digit((string) $id) ? (int) $id : 0)->orWhere('uid', (string) $id)->get();
        } elseif ($name !== null) {
            $found = Workspace::query()->whereRaw('LOWER(name) = ?', [mb_strtolower(trim((string) $name))])->get();

            if ($found->isEmpty()) {
                $this->error('No Workspace is named exactly "' . $name . '". Similar names (pass one with --workspace=<id>):');

                foreach (Workspace::query()->where('name', 'like', '%' . trim((string) $name) . '%')->limit(10)->get(['id', 'uid', 'name']) as $w) {
                    $this->line("  #{$w->id} {$w->uid} {$w->name}");
                }

                return null;
            }
        } else {
            $this->error('Choose a Workspace with --workspace or --workspace-name.');

            return null;
        }

        if ($found->count() !== 1) {
            $this->error($found->isEmpty() ? 'Workspace not found.' : 'More than one Workspace matches; use --workspace=<id>: ' . $found->pluck('id')->implode(', '));

            return null;
        }

        return $found->first();
    }

    private function campaign(Workspace $workspace): ?AgencyProspectCampaign
    {
        $query = AgencyProspectCampaign::query()->where('workspace_id', $workspace->id);

        if ($this->option('campaign') !== null) {
            $key = (string) $this->option('campaign');
            $query->where(fn ($q) => $q->where('id', ctype_digit($key) ? (int) $key : 0)->orWhere('uid', $key));
        } else {
            $query->where('name', (string) $this->option('campaign-name'));
        }

        $found = $query->get(['id', 'uid', 'name', 'workspace_id']);

        if ($found->count() !== 1) {
            $this->error($found->isEmpty()
                ? 'No campaign matches inside this Workspace (a campaign NAME is never treated as a database id).'
                : 'More than one campaign matches; use --campaign=<id>: ' . $found->map(fn ($c) => "#{$c->id} {$c->name}")->implode(', '));

            return null;
        }

        return $found->first();
    }

    /** Pending automated sales work for these members: open follow-up timers and unsent, non-manual ledger rows. */
    private function pendingSales(array $memberIds): int
    {
        if ($memberIds === []) {
            return 0;
        }

        $timers = AgencyProspectCampaignMember::query()->whereIn('id', $memberIds)
            ->whereNotNull('followup_at')->whereNull('followup_sent_at')->whereNull('followup_cancelled_at')->count();

        $queued = AgencyProspectMessage::query()->whereIn('campaign_member_id', $memberIds)
            ->where('direction', AgencyProspectMessage::DIRECTION_OUTBOUND)->where('status', AgencyProspectMessage::STATUS_PAUSED)
            ->where('source', '!=', AgencyProspectMessage::SOURCE_MANUAL)->where('operation_key', 'not like', 'outreach:booked:%')->count();

        return $timers + $queued;
    }
}
