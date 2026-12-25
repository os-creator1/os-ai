<?php

declare(strict_types=1);

namespace App\Library\Growth\Signals;

use App\Enums\Entitlement\PlatformFeature;
use App\Models\Business;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Email newsletters and text campaigns of the last 30 days: what was accepted
 * or failed. Opens and clicks are not recorded for them, so none are claimed.
 */
final class OutreachSignalReader extends SignalReader
{
    public function domain(): string
    {
        return 'outreach';
    }

    public function feature(): ?PlatformFeature
    {
        return null;
    }

    protected function collect(Business $business, CarbonImmutable $now, SignalFacts $facts): void
    {
        $since = $now->subDays(30);

        // Each channel only while the Business still has the module that sends on it.
        if ($this->featureAllowed($business, PlatformFeature::Automations)) {
            $this->email($business, $since, $facts);
        }

        if ($this->featureAllowed($business, PlatformFeature::Conversations)) {
            $this->texts($business, $since, $facts);
        }
    }

    private function email(Business $business, CarbonImmutable $since, SignalFacts $facts): void
    {
        $email = DB::table('newsletter_recipients as r')
            ->join('newsletters as n', 'n.id', '=', 'r.newsletter_id')
            ->where('n.business_id', $business->id)
            ->where('n.sent_at', '>=', $since)
            ->whereIn('r.status', ['accepted', 'failed', 'unconfirmed', 'skipped_invalid'])
            ->groupBy('r.status')
            ->selectRaw('r.status, COUNT(*) AS c')
            ->pluck('c', 'status');

        $attempted = (int) $email->sum();
        $bad = (int) ($email['failed'] ?? 0) + (int) ($email['skipped_invalid'] ?? 0);
        $facts->population('email_problems', $attempted);

        if ($attempted >= $this->limits->get('min_rate_sample') && $bad * 100 >= $attempted * $this->limits->get('email_failure_percent')) {
            $facts->put('email_problems', 0, ['count' => $bad, 'sent' => $attempted, 'percent' => (int) round($bad * 100 / $attempted), 'window_days' => 30, 'uids' => []]);
        }

    }

    private function texts(Business $business, CarbonImmutable $since, SignalFacts $facts): void
    {
        $campaigns = DB::table('campaigns')->where('business_id', $business->id)->where('created_at', '>=', $since);
        $facts->population('campaign_failed', (clone $campaigns)->count());
        $failed = (clone $campaigns)->whereIn('status', ['failed', 'error'])->count();

        if ($failed > 0) {
            $facts->put('campaign_failed', 0, ['count' => $failed, 'window_days' => 30, 'uids' => []]);
        }
    }
}
