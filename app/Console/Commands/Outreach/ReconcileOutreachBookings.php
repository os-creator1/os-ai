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
        {--apply : Write the proposed corrections (default is a read-only dry run)}
        {--correct-legacy-credits : With --apply, also remove demonstrably wrong old campaign credits (separately controlled)}';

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

        $totals = [
            'appointments examined' => 0,
            'newly attributed bookings' => 0,
            'newly suppressed prospects' => 0,
            'status/time refreshed' => 0,
            'already correct' => 0,
            'identity conflicts (unresolved)' => 0,
            'unattributed bookings' => 0,
            'ambiguous bookings' => 0,
            'appointments with writes' => 0,
            'prospects credited in several campaigns' => 0,
            'wrong legacy credits' => 0,
            'wrong legacy credits corrected' => 0,
        ];
        $lines = [];
        $correct = $apply && (bool) $this->option('correct-legacy-credits');
        // Dry run only: what earlier appointments of the same prospect WOULD already have credited / suppressed.
        $simCredited = [];
        $simSuppressed = [];

        $query->chunkById(200, function ($appointments) use (&$totals, &$lines, &$simCredited, &$simSuppressed, $detector, $workspace, $campaign, $apply) {
            foreach ($appointments as $appointment) {
                $resolution = $detector->resolve($appointment);

                // A booking already recorded for this appointment is still examined when its Contact was edited since (identity
                // no longer resolves): its lifecycle is refreshed by appointment identity and its owner is the stored prospect.
                $recorded = AgencyProspectBooking::query()->where('appointment_id', $appointment->id)->where('workspace_id', $workspace->id)->first();

                if ($resolution === null && $recorded === null) {
                    continue;
                }

                $ownerId = $recorded?->prospect_id ?? ($resolution['prospect_id'] ?? null);
                $resolution = $resolution ?? ['prospect_id' => $recorded->prospect_id];

                if ($campaign !== null && ($ownerId === null
                    || ! AgencyProspectCampaignMember::query()->where('workspace_id', $workspace->id)->where('prospect_id', $ownerId)->where('campaign_id', $campaign->id)->exists())) {
                    continue;
                }

                $totals['appointments examined']++;

                // Dry run: the pure plan. Apply: the real call, whose own account of what it changed is used instead.
                if ($apply) {
                    $result = $detector->process($appointment);
                    $state = (string) ($result['row']->attribution ?? 'conflict');
                    $done = $result;
                } else {
                    $done = $detector->plan($appointment);
                    $pid = $done['prospect_id'] ?? null;

                    if ($pid !== null && $done['attributed'] && isset($simCredited[$pid])) {
                        // Apply would retain this booking against the credit the earlier one just made.
                        $done['attributed'] = false;
                        $done['state'] = AgencyProspectBooking::ATTR_RETAINED;
                    }

                    if ($pid !== null && $done['suppressed'] && isset($simSuppressed[$pid])) {
                        $done['suppressed'] = false;
                    }

                    if ($pid !== null && $done['attributed']) {
                        $simCredited[$pid] = true;
                    }

                    if ($pid !== null && $done['suppressed']) {
                        $simSuppressed[$pid] = true;
                    }

                    $state = (string) $done['state'];
                }

                $writes = $done['created'] || $done['attributed'] || $done['suppressed'] || $done['refreshed'];
                $totals['newly attributed bookings'] += (int) $done['attributed'];
                $totals['newly suppressed prospects'] += (int) $done['suppressed'];
                $totals['status/time refreshed'] += (int) ($done['refreshed'] && ! $done['created']);
                $totals['appointments with writes'] += (int) $writes;

                match ($state) {
                    AgencyProspectBooking::ATTR_CONFLICT => $totals['identity conflicts (unresolved)']++,
                    AgencyProspectBooking::ATTR_UNATTRIBUTED => $totals['unattributed bookings']++,
                    AgencyProspectBooking::ATTR_AMBIGUOUS => $totals['ambiguous bookings']++,
                    default => $totals['already correct'] += (int) ! $writes,
                };

                if ($writes || in_array($state, [AgencyProspectBooking::ATTR_CONFLICT, AgencyProspectBooking::ATTR_UNATTRIBUTED, AgencyProspectBooking::ATTR_AMBIGUOUS], true)) {
                    $lines[] = "appointment #{$appointment->id} (prospect " . ($resolution['prospect_id'] ?? 'none') . ", {$state}): "
                        . implode(', ', array_keys(array_filter(['new booking row' => $done['created'], 'credit a campaign' => $done['attributed'],
                            'stop outreach' => $done['suppressed'], 'refresh status/time' => $done['refreshed'] && ! $done['created']])) ?: ['no change; needs more evidence']);
                }
            }
        });

        // Legacy over-credit: one booking credited in several campaigns. Corrected only when separately asked AND demonstrable.
        $members = AgencyProspectCampaignMember::query()->where('workspace_id', $workspace->id)->credited();

        if ($campaign !== null) {
            $members->whereIn('prospect_id', AgencyProspectCampaignMember::query()->where('campaign_id', $campaign->id)->select('prospect_id'));
        }

        $multi = $members->select('prospect_id')->groupBy('prospect_id')->havingRaw('COUNT(*) > 1')->pluck('prospect_id');

        foreach ($multi as $prospectId) {
            $prospect = AgencyProspect::query()->find($prospectId);
            $plan = $prospect === null ? null : $detector->legacyCreditPlan($prospect);

            if ($plan === null) {
                continue;
            }

            $totals['prospects credited in several campaigns']++;
            $totals['wrong legacy credits'] += $plan['revert']->count();
            $lines[] = "prospect #{$prospectId} is credited in members " . $plan['members']->pluck('id')->implode(',')
                . ($plan['holder'] === null ? ': no demonstrable holder - needs a human decision' : ": holder member #{$plan['holder']->id}"
                    . ($plan['revert']->isEmpty() ? '' : '; wrong credit on ' . $plan['revert']->pluck('id')->implode(','))
                    . ($plan['review']->isEmpty() ? '' : '; review ' . $plan['review']->pluck('id')->implode(',')));

            if ($correct) {
                $totals['wrong legacy credits corrected'] += $detector->correctLegacyCredits($prospect);
            }
        }

        $this->newLine();

        foreach ($lines as $line) {
            $this->line(' - ' . $line);
        }

        $this->table(['Measure', $apply ? 'Count (applied)' : 'Count (dry run, nothing written)'], collect($totals)->map(fn ($n, $k) => [$k, $n])->values()->all());
        $this->line($apply ? 'Applied. Re-running changes nothing.' : 'Dry run only. Re-run with --apply to write the corrections above (add --correct-legacy-credits to also remove demonstrably wrong old credits). No message is ever sent.');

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
}
