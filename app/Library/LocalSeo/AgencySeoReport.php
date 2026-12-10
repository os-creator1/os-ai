<?php

namespace App\Library\LocalSeo;

use App\Library\Branding\AgencyWhiteLabelManager;
use App\Models\AgencyWhiteLabelSetting;
use App\Models\Business;
use App\Models\BusinessEventFollowUp;
use App\Models\GbpPublishItem;
use App\Models\Workspace;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The monthly client report (docs/product/AGENCY-SEO-BOARD.md): what the agency did for one managed client in one
 * calendar month and where the client now shows on the map, under the agency's own white-label name. A printable page:
 * the agency prints it to PDF or sends the link. Read-only; every number comes from the platform's own records.
 */
final class AgencySeoReport
{
    /** How far back a keyword's "start of month" position may come from when the month itself has no earlier check. */
    private const LOOKBACK_DAYS = 45;

    private const MAX_KEYWORDS = 50;

    public function __construct(private readonly AgencyWhiteLabelManager $whiteLabel)
    {
    }

    /**
     * @param  list<array{key: string, weight: int, text: string}>  $nextActions  the board's current actions for this client
     * @return array<string, mixed>
     */
    public function build(Workspace $agency, Business $business, Carbon $month, array $nextActions): array
    {
        $start = $month->copy()->startOfMonth();
        $end = $start->copy()->addMonth();
        $id = (int) $business->id;

        $published = GbpPublishItem::query()->where('business_id', $id)->where('status', GbpPublishItem::STATUS_PUBLISHED)
            ->where('published_at', '>=', $start)->where('published_at', '<', $end)
            ->groupBy('kind')->pluck(DB::raw('count(*)'), 'kind')->map(fn ($n): int => (int) $n);

        return [
            'brand' => $this->brand($agency),
            'business_name' => (string) $business->name,
            'month_label' => $start->format('F Y'),
            'keywords' => $this->keywords($id, $start, $end),
            'reviews_requested' => (int) DB::table('seo_review_requests')->where('business_id', $id)
                ->where('requested_at', '>=', $start)->where('requested_at', '<', $end)->count(),
            'events_done' => BusinessEventFollowUp::query()->where('business_id', $id)->where('status', BusinessEventFollowUp::STATUS_DONE)
                ->where('completed_at', '>=', $start)->where('completed_at', '<', $end)->count(),
            'google_posts' => $published[GbpPublishItem::KIND_POST] ?? 0,
            'google_photos' => $published[GbpPublishItem::KIND_PHOTO] ?? 0,
            'google_replies' => $published[GbpPublishItem::KIND_REVIEW_REPLY] ?? 0,
            // The board speaks to the agency ("their"); the report speaks to the client.
            'next_actions' => array_map(fn (array $a): array => ['key' => $a['key'], 'text' => str_replace(['Their ', 'their '], ['Your ', 'your '], $a['text'])],
                array_slice($nextActions, 0, 5)),
        ];
    }

    /** @return array{name: string, accent: ?string} */
    private function brand(Workspace $agency): array
    {
        // Same rule as the app's own chrome: the white-label brand only while it is switched on AND still in the plan.
        $setting = $this->whiteLabel->isEntitled($agency)
            ? AgencyWhiteLabelSetting::query()->where('agency_workspace_id', $agency->id)->where('is_enabled', true)->first()
            : null;
        $name = trim((string) ($setting?->display_name ?? ''));
        $accent = (string) ($setting?->accent_color ?? '');

        return [
            'name' => $name !== '' ? $name : (string) $agency->name,
            // Only a plain hex colour ever reaches the inline style.
            'accent' => preg_match('/^#[0-9a-fA-F]{6}$/', $accent) ? $accent : null,
        ];
    }

    /**
     * Each tracked map keyword's position at the start and at the end of the month (newest check before each edge).
     *
     * @return list<array{phrase: string, from: ?int, to: ?int, checked: bool}>
     */
    private function keywords(int $businessId, Carbon $start, Carbon $end): array
    {
        $observations = DB::table('seo_rank_observations as o')
            ->join('seo_rank_targets as t', 't.id', '=', 'o.seo_rank_target_id')
            ->join('seo_keywords as k', 'k.id', '=', 't.seo_keyword_id')
            ->where('o.business_id', $businessId)->where('o.check_type', 'local')
            ->where('o.checked_at', '>=', $start->copy()->subDays(self::LOOKBACK_DAYS))->where('o.checked_at', '<', $end)
            ->orderBy('o.seo_rank_target_id')->orderBy('o.checked_at')->orderBy('o.id')
            ->limit(5000)
            ->get(['o.seo_rank_target_id', 'o.checked_at', 'o.status', 'o.position', 'k.phrase']);

        $position = fn ($o): ?int => $o !== null && $o->status === 'found' && $o->position !== null ? (int) $o->position : null;
        $rows = [];

        foreach ($observations->groupBy('seo_rank_target_id') as $series) {
            $before = $series->filter(fn ($o): bool => Carbon::parse($o->checked_at)->lt($start))->last();
            $inMonth = $series->filter(fn ($o): bool => Carbon::parse($o->checked_at)->gte($start));
            $first = $before ?? $inMonth->first();
            $last = $inMonth->last();

            $rows[] = [
                'phrase' => mb_substr((string) $series->first()->phrase, 0, 80),
                'from' => $position($first),
                'to' => $last === null ? null : $position($last),
                'checked' => $last !== null,
            ];
        }

        usort($rows, fn (array $a, array $b): int => [$a['to'] ?? PHP_INT_MAX, $a['phrase']] <=> [$b['to'] ?? PHP_INT_MAX, $b['phrase']]);

        return array_slice($rows, 0, self::MAX_KEYWORDS);
    }
}
