<?php

namespace App\Library\AgencySeo\Research;

use App\Library\AgencySeo\ActivityLog;
use App\Library\AgencySeo\AgencySeoContext;
use App\Library\AgencySeo\Presets;
use App\Library\AgencySeo\ClientFacts;
use App\Library\AgencySeo\ExecutionRefused;
use App\Library\AgencySeo\KeywordResearch;
use App\Library\AgencySeo\Permissions;
use App\Library\AgencySeo\SpendGate;
use App\Library\AgencySeo\SpendMeter;
use App\Models\AgencySeoCompetitor;
use App\Models\Business;
use App\Models\Workspace;
use Illuminate\Support\Facades\DB;

/**
 * Monthly paid research for one client: search volume, difficulty and organic competitors for its candidate searches.
 * Runs only under the owner's authorization; one run per client per month.
 */
final class KeywordResearchRunner
{
    public const MAX_PHRASES = 100;

    public const COMPETITORS = 10;

    /** DataForSEO country location codes. */
    private const COUNTRIES = ['US' => 2840, 'CA' => 2124, 'GB' => 2826, 'AU' => 2036, 'NZ' => 2554, 'IE' => 2372, 'LT' => 2440];

    public function __construct(
        private readonly KeywordDataProvider $provider,
        private readonly SpendGate $spend,
        private readonly ClientFacts $facts,
        private readonly AgencySeoContext $context,
    ) {}

    public function available(): bool
    {
        return (bool) config('agency_seo.research.enabled') && $this->provider->configured();
    }

    /** The list-price estimate for one client's monthly research, micro-USD. */
    public static function estimate(int $phrases = self::MAX_PHRASES, bool $hasSite = true, int $competitors = self::COMPETITORS): int
    {
        $p = (array) config('agency_seo.prices');

        return $p['search_volume_request'] + $p['labs_request'] + $p['labs_item'] * $phrases
            + ($hasSite ? $p['labs_request'] + $p['labs_item'] * $competitors : 0);
    }

    /** @return int searches updated; 0 when there is nothing to do or this month is already done */
    public function run(Workspace $agency, Business $business): int
    {
        if (! $this->available()) {
            throw new ExecutionRefused('Paid keyword research is switched off on this server.');
        }
        $facts = $this->facts->gather($business);
        $phrases = array_slice(array_values(array_unique(array_merge(
            array_column(KeywordResearch::candidates($facts), 'phrase'),
            array_map(mb_strtolower(...), $facts['rank']['phrases'] ?? []),
        ))), 0, self::MAX_PHRASES);
        $country = self::COUNTRIES[strtoupper((string) ($facts['locations'][0]['country'] ?? ''))] ?? null;
        if ($phrases === [] || $country === null) {
            throw new ExecutionRefused('Add services, a city and a supported country before researching keywords.');
        }
        $url = (string) \App\Library\AgencySeo\ClientFacts::siteUrl($business);
        $host = parse_url(str_contains($url, '://') ? $url : 'https://'.$url, PHP_URL_HOST);
        $domain = $host ? preg_replace('/^www\./', '', strtolower($host)) : null;
        if ($this->context->decision((int) $agency->id, (int) $business->id, 'competitor_monitoring') === Permissions::DISABLED) {
            $domain = null;
        }
        $limit = Presets::competitorLimit($this->context->clientSettings((int) $agency->id, (int) $business->id)->preset);
        $estimate = self::estimate(count($phrases), $domain !== null, $limit);

        $result = $this->spend->run((int) $agency->id, $business, SpendGate::KEYWORD_RESEARCH, $estimate,
            'research:'.$agency->id.':'.$business->id.':'.now()->format('Y-m'), function (SpendMeter $meter) use ($phrases, $country, $domain, $limit) {
                $p = (array) config('agency_seo.prices');
                $volumes = $meter->call($p['search_volume_request'], fn () => $this->provider->volumes($phrases, $country));
                $difficulty = $meter->call($p['labs_request'] + $p['labs_item'] * count($phrases), fn () => $this->provider->difficulty($phrases, $country));
                $competitors = $domain === null ? ['cost' => 0, 'items' => []]
                    : $meter->call($p['labs_request'] + $p['labs_item'] * $limit, fn () => $this->provider->competitorDomains($domain, $country, $limit));

                return [compact('volumes', 'difficulty', 'competitors'), $meter->owed()];
            });
        if ($result === null) {
            return 0;
        }

        $written = $this->context->whileServing((int) $business->id, (int) $agency->id, function () use ($phrases, $country, $result, $agency, $business): void {
            foreach ($phrases as $phrase) {
                $v = $result['volumes']['items'][$phrase] ?? [];
                DB::table('agency_seo_keyword_metrics')->updateOrInsert(
                    ['business_id' => $business->id, 'phrase' => mb_substr($phrase, 0, 120), 'location_code' => $country],
                    ['volume' => $v['volume'] ?? null, 'difficulty' => $result['difficulty']['items'][$phrase] ?? null,
                        'competition' => $v['competition'] ?? null, 'cpc' => $v['cpc'] ?? null, 'monthly' => json_encode($v['monthly'] ?? []), 'fetched_at' => now()]);
            }
            foreach ($result['competitors']['items'] as $c) {
                $row = AgencySeoCompetitor::query()->firstOrNew(['agency_workspace_id' => $agency->id, 'business_id' => $business->id, 'name' => mb_substr($c['domain'], 0, 160)]);
                if (! $row->exists) {
                    $row->fill(['domain' => mb_substr($c['domain'], 0, 190), 'source' => 'organic', 'excluded' => false]);
                }
                $row->metrics = ['shared' => $c['shared'], 'avg_position' => $c['avg_position'], 'seen' => now()->toDateString()] + (array) $row->metrics;
                $row->save();
            }
        });
        if (! $written) {
            return 0;
        }
        ActivityLog::record((int) $agency->id, (int) $business->id, 'researched', 'Researched '.count($phrases).' searches and '.count($result['competitors']['items']).' organic competitors for '.$business->name.'.');

        return count($phrases);
    }

    /** @return array<string, array{volume: ?int, difficulty: ?int, competition: ?float, fetched_at: string}> keyed by phrase */
    public static function metrics(int $businessId): array
    {
        return DB::table('agency_seo_keyword_metrics')->where('business_id', $businessId)->get()->keyBy('phrase')
            ->map(fn ($r) => ['volume' => $r->volume === null ? null : (int) $r->volume, 'difficulty' => $r->difficulty === null ? null : (int) $r->difficulty,
                'competition' => $r->competition === null ? null : (float) $r->competition, 'fetched_at' => (string) $r->fetched_at])->all();
    }
}
