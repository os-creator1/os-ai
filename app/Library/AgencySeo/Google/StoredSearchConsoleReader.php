<?php

namespace App\Library\AgencySeo\Google;

use App\Library\Seo\Rank\SeoSearchConsoleReader;
use App\Models\Business;
use App\Models\SeoKeyword;
use Illuminate\Support\Facades\DB;

/** The rank screen's Search Console block, from the last 28 days synced. Shown beside provider rank, never blended. */
final class StoredSearchConsoleReader implements SeoSearchConsoleReader
{
    public function forKeyword(Business $business, SeoKeyword $keyword): ?array
    {
        $r = DB::table('seo_google_metrics')->where('business_id', $business->id)->where('product', 'search_console')->where('dimension', 'query')
            ->where('item_hash', sha1(mb_strtolower($keyword->phrase)))->where('date', '>=', now()->subDays(28)->toDateString())
            ->selectRaw('sum(clicks) as c, sum(impressions) as i, sum(position * impressions) / nullif(sum(impressions), 0) as p, max(date) as d')->first();

        return $r?->d === null ? null : ['clicks' => (int) $r->c, 'impressions' => (int) $r->i,
            'average_position' => $r->p === null ? null : round((float) $r->p, 1), 'as_of' => (string) $r->d];
    }
}
