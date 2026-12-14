<?php

namespace App\Console\Commands\Outreach;

use App\Jobs\Outreach\OutreachRespondJob;
use App\Library\AgencyOutreach\OutreachInboundLedger;
use App\Models\AgencyProspectCampaign;
use App\Models\AgencyProspectMessage;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/**
 * The safety net under the delayed reply job: an inbound ledger row exists (the prospect's text was
 * recorded) but the job that answers it was never queued, was lost, or ran early and was not re-queued.
 *
 * It re-dispatches the responder for the NEWEST unanswered message of each conversation whose due moment
 * passed a grace period ago; that responder answers every unanswered message of the conversation as one
 * reply. Harmless to repeat: the responder claims `outreach:reply:{id}` under the member lock, a handled
 * row is a no-op, and a per-row cache key keeps a still-queued job from being re-queued every minute.
 */
class RecoverPendingOutreachReplies extends Command
{
    protected $signature = 'outreach:recover-pending-replies {--limit=200} {--grace=120} {--max-age-hours=24}';

    protected $description = 'Re-dispatch Outreach reply jobs for recorded inbound messages that were never answered';

    public function handle(): int
    {
        $grace = max(0, (int) $this->option('grace'));
        $dispatched = 0;

        AgencyProspectMessage::query()
            ->where('direction', AgencyProspectMessage::DIRECTION_INBOUND)
            ->where('status', AgencyProspectMessage::STATUS_RECEIVED)
            ->whereNotNull('campaign_member_id')
            ->where('created_at', '>=', now()->subHours(max(1, (int) $this->option('max-age-hours'))))
            ->whereRaw('COALESCE(reply_due_at, created_at) <= ?', [now()->subSeconds($grace)])
            // Only the newest unanswered message of a conversation: its responder owns the whole group.
            ->whereNotExists(fn ($newer) => $newer->from('agency_prospect_messages as newer')
                ->whereColumn('newer.campaign_member_id', 'agency_prospect_messages.campaign_member_id')
                ->where('newer.direction', AgencyProspectMessage::DIRECTION_INBOUND)
                ->where('newer.status', '!=', OutreachInboundLedger::STATUS_HANDLED)
                ->whereColumn('newer.id', '>', 'agency_prospect_messages.id'))
            ->whereIn('campaign_member_id', fn ($members) => $members->select('m.id')->from('agency_prospect_campaign_members as m')
                ->whereNotIn('m.stage', [6, 99])
                ->whereIn('m.campaign_id', AgencyProspectCampaign::query()
                    ->where('sending_mode', AgencyProspectCampaign::MODE_MANAGED)
                    ->where('reply_mode', '!=', AgencyProspectCampaign::REPLY_OPENER_ONLY)
                    ->select('id')))
            ->orderBy('id')
            ->limit(max(1, (int) $this->option('limit')))
            ->get(['id', 'campaign_member_id'])
            ->each(function (AgencyProspectMessage $row) use (&$dispatched): void {
                if (! Cache::add('outreach:recover-reply:' . $row->id, 1, now()->addMinutes(10))) {
                    return;
                }

                OutreachRespondJob::dispatch((int) $row->campaign_member_id, (int) $row->id);
                $dispatched++;
            });

        $this->info("Outreach replies re-dispatched: {$dispatched}.");

        return self::SUCCESS;
    }
}
