<?php

namespace App\Console\Commands\Outreach;

use App\Library\AgencyOutreach\OutreachCalendar;
use App\Library\AgencyOutreach\OutreachFaq;
use App\Library\AgencyOutreach\OutreachRejectionClassifier;
use App\Library\AgencyOutreach\OutreachScript;
use App\Library\AgencyOutreach\OutreachSchedulingParser;
use App\Library\AgencyOutreach\OutreachStopClassifier;
use App\Models\AgencyProspect;
use App\Models\AgencyProspectCampaignMember;
use App\Models\AgencyProspectMessage;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * READ-ONLY. Explains why an Outreach conversation stopped where it did, from what is actually stored: the member's stage and
 * flags, the scheduling state (phase and revision only), the last ledger rows (direction, status, intent and the recorded
 * reason), what the deterministic classifiers say about the latest inbound TODAY, how the campaign's booking link resolves,
 * the AI / fallback settings, the Unanswered queue and recent failed jobs for the member.
 *
 * It writes nothing, sends nothing, books nothing and calls no model. No email address is ever printed; message text is
 * only printed with --bodies (80 characters, to match a screenshot).
 */
class OutreachDiagnoseConversation extends Command
{
    protected $signature = 'outreach:diagnose-conversation
        {phone* : One or more phone numbers (+1714..., or digits)}
        {--workspace= : Limit to one workspace uid}
        {--rows=12 : How many of the latest ledger rows to show}
        {--bodies : Include an 80 character excerpt of each message}';

    protected $description = 'READ-ONLY: explain why an Outreach conversation stopped (stage, ledger reasons, classifier readings, calendar resolution, queue).';

    public function handle(OutreachCalendar $calendar): int
    {
        foreach ((array) $this->argument('phone') as $phone) {
            $digits = preg_replace('/\D/', '', (string) $phone) ?? '';
            $variants = array_values(array_unique(array_filter([$digits, '+' . $digits, strlen($digits) === 11 && $digits[0] === '1' ? substr($digits, 1) : null])));

            $this->line(str_repeat('=', 78));
            $this->info('Phone ending ' . substr($digits, -4));

            $prospects = AgencyProspect::query()
                ->whereIn('phone', $variants)
                ->when($this->option('workspace'), fn ($q, $uid) => $q->whereIn('workspace_id', DB::table('workspaces')->where('uid', $uid)->select('id')))
                ->get();

            if ($prospects->isEmpty()) {
                $this->warn('No prospect has this number' . ($this->option('workspace') ? ' in that workspace.' : '.'));

                continue;
            }

            foreach ($prospects as $prospect) {
                foreach (AgencyProspectCampaignMember::query()->where('prospect_id', $prospect->id)->with(['campaign', 'workspace'])->get() as $member) {
                    $this->member($calendar, $prospect, $member);
                }
            }
        }

        return self::SUCCESS;
    }

    private function member(OutreachCalendar $calendar, AgencyProspect $prospect, AgencyProspectCampaignMember $member): void
    {
        $workspace = $member->workspace;
        $campaign = $member->campaign;
        $state = is_array($member->scheduling_state) ? $member->scheduling_state : [];
        $script = OutreachScript::forCampaign($workspace, $campaign);
        $faq = OutreachFaq::forWorkspace($workspace);

        $this->line('');
        $this->line("workspace_uid={$workspace->uid} campaign=" . ($campaign?->name ?? '-') . " (id " . ($member->campaign_id ?? '-') . ") sending_mode=" . self::plain($campaign?->sending_mode) . ' campaign_status=' . self::plain($campaign?->status) . ' opener_only=' . ($campaign?->isOpenerOnly() ? 'yes' : 'no'));
        $this->line("member_id={$member->id} prospect_status=" . self::plain($prospect->status) . " stop_reason=" . self::plain($prospect->stop_reason) . " stage={$member->stage->value} ({$member->stage->name}) ai_paused=" . ($member->isAiPaused() ? 'yes' : 'no'));
        $this->line('booked_at=' . ($member->booked_at ?? '-') . ' followup_sent=' . ($member->followup_sent_at ?? '-') . ' followup_cancelled=' . ($member->followup_cancelled_at ?? '-') . ' scheduling_phase=' . ($state['phase'] ?? '-') . ' rev=' . ($state['rev'] ?? 0) . ' fallback_sent=' . (($state['fallback_sent'] ?? false) ? 'yes' : 'no') . ' tz=' . ($state['tz'] ?? '-'));
        $this->line('settings: ai_enabled=' . ($script->aiEnabled() ? 'yes' : 'no') . ' faq_fallback=' . $faq->fallback() . ' approved_answers=' . count($faq->applicable($member->campaign_id === null ? null : (int) $member->campaign_id)));

        // Calendar resolution (host and path SHAPE only: no query string, no full uuid).
        $url = $script->schedulingUrl();
        $parts = $url === null ? [] : (array) parse_url($url);
        $shape = $url === null ? 'none' : (preg_match('~/book-demo(?:/|$)~', (string) ($parts['path'] ?? '')) === 1 ? '/book-demo' : (preg_match('~/book/([0-9a-fA-F]{8})~', (string) ($parts['path'] ?? ''), $m) === 1 ? '/book/' . $m[1] . '...' : 'other'));
        $diagnosis = $calendar->diagnose($workspace, $url);
        $this->line('calendar: booking_url_host=' . ($parts['host'] ?? '-') . " path={$shape} resolution={$diagnosis}"
            . ($diagnosis === 'ok' ? '' : '  <-- automatic scheduling cannot book on this link'));

        $rows = AgencyProspectMessage::query()->where('campaign_member_id', $member->id)->orderByDesc('id')->limit(max(1, (int) $this->option('rows')))->get()->reverse()->values();
        $this->line('ledger (oldest first of the latest ' . $rows->count() . '):');

        foreach ($rows as $row) {
            $this->line(sprintf(
                '  #%d %-8s %-9s intent=%-14s reason=%-34s step=%s at=%s len=%d%s',
                $row->id, $row->direction, $row->status, $row->intent ?? '-', $row->failure_reason ?? '-', $row->sequence_step_id ?? '-',
                $row->received_at ?? $row->sent_at ?? $row->created_at, mb_strlen((string) $row->body),
                $this->option('bodies') ? '  "' . str_replace("\n", ' ', mb_substr((string) $row->body, 0, 80)) . '"' : '',
            ));
        }

        $inbound = $rows->where('direction', AgencyProspectMessage::DIRECTION_INBOUND)->last();

        if ($inbound !== null) {
            $body = (string) $inbound->body;
            $rejection = OutreachRejectionClassifier::detect($body);
            $this->line('latest inbound read by TODAY\'s code: stop=' . OutreachStopClassifier::classify($body) . " rejection={$rejection['verdict']}({$rejection['rule']})"
                . ' scheduling: bare_acceptance=' . (OutreachSchedulingParser::isBareAcceptance($body) ? 'yes' : 'no')
                . ' asks_for_times=' . (OutreachSchedulingParser::asksForTimes($body) ? 'yes' : 'no')
                . ' requests_call=' . (OutreachSchedulingParser::requestsCall($body) ? 'yes' : 'no')
                . ' status=' . $inbound->status);
        }

        $unanswered = DB::table('agency_prospect_unanswered_questions')->where('campaign_member_id', $member->id)->selectRaw('status, count(*) c')->groupBy('status')->pluck('c', 'status')->all();
        $this->line('unanswered_queue: ' . ($unanswered === [] ? 'none' : json_encode($unanswered)));

        if (Schema::hasTable('failed_jobs')) {
            $failed = DB::table('failed_jobs')->where('payload', 'like', '%Outreach%')->where('payload', 'like', '%i:' . $member->id . ';%')->orderByDesc('id')->limit(3)->get(['failed_at', 'exception']);
            $this->line('failed_jobs for this member: ' . ($failed->isEmpty() ? 'none' : ''));
            foreach ($failed as $job) {
                $this->line('  ' . $job->failed_at . ' ' . mb_substr(strtok((string) $job->exception, "\n") ?: '', 0, 160));
            }
        }

        $this->line('likely stop reason: ' . $this->stopReason($member, $prospect, $rows, $diagnosis, $state));
    }

    private static function plain(mixed $value): string
    {
        $value = $value instanceof \BackedEnum ? $value->value : $value;

        return $value === null || $value === '' ? '-' : (string) $value;
    }

    /** @param \Illuminate\Support\Collection<int, AgencyProspectMessage> $rows */
    private function stopReason(AgencyProspectCampaignMember $member, AgencyProspect $prospect, $rows, string $diagnosis, array $state): string
    {
        $inbound = $rows->where('direction', AgencyProspectMessage::DIRECTION_INBOUND)->last();
        $outboundAfter = $inbound === null ? null : $rows->where('direction', AgencyProspectMessage::DIRECTION_OUTBOUND)->where('id', '>', $inbound->id)->last();

        if ($inbound === null) {
            return 'no inbound reply is recorded for this member (the reply never reached the Outreach ledger: check the inbound listener / member linking).';
        }

        if ($outboundAfter !== null) {
            return 'an automated reply WAS recorded after the latest inbound (' . $outboundAfter->status . ', intent ' . ($outboundAfter->intent ?? '-') . '); check delivery status and the provider.';
        }

        if ($inbound->status !== 'handled') {
            return 'the latest inbound is still "' . $inbound->status . '": no responder has consumed it (queue worker, reply delay reply_due_at=' . ($inbound->reply_due_at ?? '-') . ', or a lost job: outreach:recover-pending-replies).';
        }

        if ($inbound->failure_reason !== null) {
            return 'the responder handled the latest inbound WITHOUT replying; recorded reason: ' . $inbound->failure_reason . '.';
        }

        return 'handled with no recorded reason and no reply (a decision made before reason recording existed: sequence complete / no scripted reply is the most common cause). Calendar resolution: ' . $diagnosis . '.';
    }
}
