<?php

declare(strict_types=1);

namespace App\Library\Insights;

use App\Library\Growth\GrowthNavigation;
use App\Models\Business;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Which insight areas can be judged for this Business today, and for the rest,
 * exactly what has to be connected or recorded first. An area that cannot be
 * judged is never reported as "no problems".
 */
class InsightCoverage
{
    public function __construct(private readonly InsightThresholds $limits)
    {
    }

    /**
     * @param  array<int, string>  $sections  what the reader may see
     * @return list<array{key: string, label: string, ready: bool, needs: ?string, url: ?string}>
     */
    public function for(Business $business, array $sections, string $workspaceUid, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $id = $business->id;
        $has = fn (string $table) => DB::table($table)->where('business_id', $id)->exists();
        $areas = [];
        $add = function (string $section, string $key, string $label, \Closure $ready, string $needs, ?string $target) use (&$areas, $sections, $workspaceUid, $business): void {
            if (! in_array($section, $sections, true)) {
                return;
            }

            $ok = (bool) $ready();
            $areas[] = [
                'key' => $key, 'label' => $label, 'ready' => $ok,
                'needs' => $ok ? null : $needs,
                'url' => $ok || $target === null ? null : GrowthNavigation::url($target, $workspaceUid, $business->uid),
            ];
        };

        $add('website', 'reviews', 'Unanswered Google reviews', fn () => $has('business_google_locations'),
            'Connect Google Business Profile and choose your profile.', 'gbp');
        $add('website', 'competitors', 'Competitor changes', fn () => DB::table('agency_seo_geo_scans')->where('business_id', $id)->where('status', 'completed')->count() >= 2,
            'Needs map ranking scans from at least two different weeks (run from your agency\'s SEO rankings).', 'seo.keywords');
        $add('website', 'pages', 'Page engagement and traffic', fn () => DB::table('website_analytics_properties')->where('business_id', $id)->where('collection_started_at', '<=', $now->subDays(56))->exists(),
            'Needs eight weeks of visits recorded on your MotionGrove website.', 'website');
        $add('website', 'forms', 'Website form problems', fn () => $has('website_forms'), 'Add a form to your MotionGrove website.', 'website');
        $add('website', 'uptime', 'Website downtime', fn () => (bool) config('business_insights.uptime.enabled') && DB::table('business_website_checks')->where('business_id', $id)->exists(),
            'Needs a published website on an active domain, with website checks switched on for your account.', 'website');
        $add('calendar', 'calendar', 'Appointments and open days', fn () => DB::table('staff_availability_rules as r')->join('business_locations as l', 'l.id', '=', 'r.business_location_id')->where('l.business_id', $id)->exists(),
            'Set working hours in Calendar.', 'calendar');
        $add('calendar', 'external_calendar', 'External calendar failures', fn () => DB::table('staff_availability_rules as r')
            ->join('business_locations as l', 'l.id', '=', 'r.business_location_id')
            ->join('external_calendar_connections as c', 'c.user_id', '=', 'r.staff_user_id')->where('l.business_id', $id)->exists(),
            'Nobody who takes bookings has connected an external calendar.', 'calendar');
        $add('marketing.email', 'email', 'Email campaign delivery', fn () => $has('newsletters'), 'Send a newsletter (connect a business email first). Opens and clicks are not tracked.', 'people');
        $add('marketing.sms', 'campaigns', 'Text campaign results', fn () => $has('campaigns'), 'Send a text campaign.', 'conversations');
        $add('ads', 'ads', 'Advertising cost changes', fn () => $has('google_ads_daily_metrics') || $has('meta_ads_daily_insights'),
            'Connect Google Ads or Meta Ads and let four weeks of results sync.', 'ads');
        $add('crm', 'conversion', 'Conversion changes', fn () => DB::table('crm_opportunities')->where('business_id', $id)->whereIn('status', ['won', 'lost'])->count() >= 2 * $this->limits->get('min_rate_sample'),
            'Needs at least ' . $this->limits->get('min_rate_sample') . ' won or lost deals in each of the last two quarters.', 'crm.board');
        $add('crm', 'events', 'Event business figures', fn () => DB::table('crm_opportunities')->where('business_id', $id)->where('status', 'won')->whereNotNull('event_date')->count() >= $this->limits->get('min_event_bookings'),
            'Record the event date on at least ' . $this->limits->get('min_event_bookings') . ' won deals.', 'crm.board');
        $add('documents', 'payments', 'Invoices, deposits and payments', fn () => $has('business_documents'), 'Create an invoice or proposal in Payments & Contracts.', 'documents');

        return $areas;
    }
}
