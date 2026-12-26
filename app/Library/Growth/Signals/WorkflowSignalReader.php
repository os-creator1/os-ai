<?php

declare(strict_types=1);

namespace App\Library\Growth\Signals;

use App\Enums\Entitlement\PlatformFeature;
use App\Models\Business;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Workflow setup checks: quiet workflows, double messaging, and no follow-up at all. */
final class WorkflowSignalReader extends SignalReader
{
    private const EVENT_TRIGGERS = ['contact_created', 'message_received', 'opportunity_created', 'form_submitted', 'appointment_scheduled'];

    private const MESSAGE_NODES = ['send_sms', 'send_email'];

    private const LEAD_TRIGGERS = ['contact_created', 'opportunity_created', 'form_submitted', 'message_received'];

    public function domain(): string
    {
        return 'workflows';
    }

    public function feature(): ?PlatformFeature
    {
        return PlatformFeature::Automations;
    }

    protected function collect(Business $business, CarbonImmutable $now, SignalFacts $facts): void
    {
        $published = DB::table('automation_workflows as w')
            ->join('automation_workflow_versions as v', 'v.id', '=', 'w.published_version_id')
            ->where('w.business_id', $business->id)
            ->where('w.status', 'published')
            ->orderBy('w.id')
            ->limit(500)
            ->get(['w.id', 'w.uid', 'v.id as version_id', 'v.trigger_type', 'v.published_at']);

        $days = $this->limits->get('workflow_inactive_days');
        $enrolled = DB::table('automation_enrollments')
            ->where('business_id', $business->id)
            ->where('enrolled_at', '>=', $now->subDays($days))
            ->distinct()
            ->pluck('workflow_id')
            ->flip();

        $facts->population('inactive', $published->count());

        foreach ($published as $w) {
            if (in_array($w->trigger_type, self::EVENT_TRIGGERS, true) && $w->published_at !== null
                && CarbonImmutable::parse($w->published_at)->lte($now->subDays($days)) && ! $enrolled->has($w->id)) {
                $facts->hit('inactive', null, $w->uid);
            }
        }

        $sending = $published->isEmpty() ? collect() : DB::table('automation_workflow_nodes')
            ->whereIn('version_id', $published->pluck('version_id')->all())
            ->whereIn('node_type', self::MESSAGE_NODES)
            ->distinct()
            ->get(['version_id', 'node_type']);

        $facts->population('duplicate_sends', $published->count());

        // A workflow that both texts and emails is still one workflow.
        $duplicates = [];

        foreach (self::MESSAGE_NODES as $node) {
            $versions = $sending->where('node_type', $node)->pluck('version_id')->flip();

            foreach ($published->filter(fn ($w) => $versions->has($w->version_id))->groupBy('trigger_type') as $trigger => $group) {
                // Manual and date triggers are deliberately targeted, so two of them are not a duplicate risk.
                if ($group->count() > 1 && in_array($trigger, self::EVENT_TRIGGERS, true)) {
                    foreach ($group as $w) {
                        $duplicates[$w->uid] = true;
                    }
                }
            }
        }

        foreach (array_keys($duplicates) as $uid) {
            $facts->hit('duplicate_sends', null, (string) $uid);
        }

        $leads = (int) DB::table('crm_opportunities')->where('business_id', $business->id)->where('created_at', '>=', $now->subDays(30))->count();
        $facts->population('missing_followup', $leads);

        if ($leads >= $this->limits->get('followup_lead_minimum') && $published->whereIn('trigger_type', self::LEAD_TRIGGERS)->isEmpty()) {
            $facts->put('missing_followup', 0, ['count' => $leads, 'window_days' => 30, 'uids' => []]);
        }
    }
}
