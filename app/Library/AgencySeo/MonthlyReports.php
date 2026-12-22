<?php

namespace App\Library\AgencySeo;

use App\Library\AgencySeo\Content\ContentTypes;
use App\Library\AgencySeo\Google\GoogleSeoSync;
use App\Library\LocalSeo\AgencySeoReport;
use App\Models\AgencySeoContent;
use App\Models\AgencySeoReportRecord;
use App\Models\AgencySeoSnapshot;
use App\Models\AgencySeoTask;
use App\Models\Business;
use App\Models\Workspace;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The white-label monthly report, stored per client and month. It builds on the board's AgencySeoReport (brand, map
 * positions, reviews, Google items) and adds measured organic traffic, completed work and next steps. A figure that
 * was not measured is null and the report says so; declines are shown as they are.
 */
final class MonthlyReports
{
    public const SHARE_DAYS = 90;

    public function __construct(private readonly AgencySeoReport $base) {}

    public function build(Workspace $agency, Business $business, Carbon $month): AgencySeoReportRecord
    {
        $start = $month->copy()->startOfMonth();
        $data = $this->base->build($agency, $business, $start, []);

        $open = AgencySeoTask::query()->where('agency_workspace_id', $agency->id)->where('business_id', $business->id)
            ->whereIn('status', [TaskStatus::AwaitingApproval->value, TaskStatus::Blocked->value])->orderBy('id')->limit(40)->get()
            ->sortBy(fn ($t) => array_search($t->priority, ['critical', 'high', 'normal', 'low'], true))->take(5);
        $done = AgencySeoTask::query()->where('agency_workspace_id', $agency->id)->where('business_id', $business->id)
            ->whereIn('status', [TaskStatus::Completed->value, TaskStatus::Verified->value])
            ->where('executed_at', '>=', $start)->where('executed_at', '<', $start->copy()->addMonth())->orderBy('executed_at')->limit(30)->get();

        $data['traffic'] = $this->traffic($business, $start);
        $data['traffic_previous'] = $this->traffic($business, $start->copy()->subMonthNoOverflow());
        $data['completed_work'] = $done->map(fn ($t) => ['title' => $t->title, 'verified' => $t->status === TaskStatus::Verified])->values()->all();
        $data['next_actions'] = $open->map(fn ($t) => ['key' => $t->rule_id, 'text' => $t->title])->values()->all();
        $data['health'] = AgencySeoSnapshot::query()->where('agency_workspace_id', $agency->id)->where('business_id', $business->id)
            ->where('captured_on', '<', $start->copy()->addMonth()->toDateString())->orderByDesc('captured_on')->value('health_score');
        // Google's own measurements, when connected; kept apart from MotionGrove's website analytics.
        $data['google'] = GoogleSeoSync::summary((int) $business->id, $start->copy(), $start->copy()->endOfMonth());
        $data['google_previous'] = GoogleSeoSync::summary((int) $business->id, $start->copy()->subMonthNoOverflow(), $start->copy()->subMonthNoOverflow()->endOfMonth());
        $data['geo'] = array_map(fn (array $series): array => end($series), GeoTrends::series((int) $business->id));
        // Next month's plan: the calendar drafts for that month, then the most important open items.
        $next = $start->copy()->addMonth();
        $data['strategy'] = array_merge(
            AgencySeoContent::query()->where('agency_workspace_id', $agency->id)->where('business_id', $business->id)
                ->whereBetween('scheduled_for', [$next->toDateString(), $next->copy()->endOfMonth()->toDateString()])->orderBy('scheduled_for')->limit(12)->get()
                ->map(fn ($c) => ContentTypes::label($c->type).': '.$c->title.' ('.$c->scheduled_for->format('M j').')')->all(),
            array_column($data['next_actions'], 'text'),
        );
        $data['summary'] = $this->summary($data);

        return AgencySeoReportRecord::query()->updateOrCreate(
            ['agency_workspace_id' => $agency->id, 'business_id' => $business->id, 'month' => $start->format('Y-m')],
            ['data' => $data],
        );
    }

    /** A new private link for this report. Only its hash is stored; making a new one revokes the old one. */
    public function share(AgencySeoReportRecord $report): string
    {
        $token = Str::random(48);
        $report->update(['share_token_hash' => hash('sha256', $token), 'share_expires_at' => now()->addDays(self::SHARE_DAYS)]);

        return $token;
    }

    public function byToken(string $token): ?AgencySeoReportRecord
    {
        $report = AgencySeoReportRecord::query()->where('share_token_hash', hash('sha256', $token))->where('share_expires_at', '>', now())->first();
        if ($report === null) {
            return null;
        }
        // An unlinked client's link stops working with the relationship.
        $business = Business::query()->find($report->business_id);

        return $business && app(AgencySeoContext::class)->relationship((int) $report->agency_workspace_id, $business) ? $report : null;
    }

    /** @return array{visits: ?int, enquiries: ?int, bookings: ?int} null = website tracking did not exist that month */
    private function traffic(Business $business, Carbon $start): array
    {
        $events = DB::table('website_analytics_events')->whereIn('property_id', DB::table('website_analytics_properties')
            ->where('business_id', $business->id)->where('collection_started_at', '<', $start->copy()->addMonth())->select('id'));
        $events->where('occurred_at', '>=', $start)->where('occurred_at', '<', $start->copy()->addMonth());
        if (! (clone $events)->exists()) {
            return ['visits' => null, 'enquiries' => null, 'bookings' => null];
        }
        $events->where(function ($q) {
            foreach (OrganicTraffic::HOSTS as $host) {
                $q->orWhere('referrer_host', 'like', $host);
            }
        });

        return [
            'visits' => (clone $events)->where('kind', 'pageview')->distinct()->count('session_id'),
            'enquiries' => (clone $events)->where('kind', 'form_inquiry')->count(),
            'bookings' => (clone $events)->where('kind', 'booking_confirmed')->count(),
        ];
    }

    /** Plain sentences from the figures above; nothing is inferred about causes. */
    private function summary(array $d): string
    {
        $up = $down = 0;
        foreach ($d['keywords'] as $k) {
            if ($k['from'] !== null && $k['to'] !== null) {
                $up += (int) ($k['to'] < $k['from']);
                $down += (int) ($k['to'] > $k['from']);
            }
        }
        $lines = [];
        $lines[] = $d['keywords'] === [] ? 'Map positions are not tracked yet.' : 'On the map, '.$up.' tracked searches moved up and '.$down.' moved down.';
        $now = $d['traffic']['visits'];
        $before = $d['traffic_previous']['visits'];
        $lines[] = $now === null ? 'Website traffic was not measured this month.'
            : $now.' visits arrived from search engines'.($before === null ? '.' : ' ('.$before.' the month before).');
        $lines[] = count($d['completed_work']).' improvements were completed and '.$d['reviews_requested'].' review requests were sent.';

        return implode(' ', $lines);
    }
}
