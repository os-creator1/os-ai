<?php

namespace App\Library\Assistant\Tools\Ads;

use App\Library\Assistant\AssistantContext;
use App\Library\Assistant\AssistantHandles;
use App\Library\Assistant\Blocks\Blocks;
use App\Library\Assistant\ToolResult;
use App\Library\Assistant\Tools\Support\BaseRead;
use App\Library\GoogleAds\Reporting\GoogleAdsCampaignReader;
use App\Library\GoogleAds\Reporting\GoogleAdsOverviewReader;
use App\Library\GoogleAds\Reporting\GoogleAdsPeriod;
use App\Library\MetaAds\Reporting\MetaAdsCampaignReader;
use App\Library\MetaAds\Reporting\MetaAdsOverviewReader;

/** Spend, leads and campaigns from the synced ad data, against the period before. No provider call. */
final class AdsPerformanceTool extends BaseRead
{
    use SelectsAdAccounts;

    protected const KEY = 'ads_performance';

    protected const TITLE = 'Ad performance';

    protected const MODULE = 'ads';

    protected const FEATURES = ['ads_basic_visibility'];

    public function description(): string
    {
        return 'Ad spending, conversions and campaigns (Google and Meta) with the change from the previous period, from synced data. args: period (optional: last_7_days, last_30_days, this_month, last_month).';
    }

    public function rules(): array
    {
        return ['period' => ['nullable', 'in:last_7_days,last_30_days,this_month,last_month']];
    }

    public function available(AssistantContext $context): bool
    {
        return parent::available($context) && ($context->can('view_google_ads') || $context->can('view_meta_ads'))
            && ! $context->entitlements->moduleHidden(\App\Enums\Workspace\WorkspaceMemberModule::Ads);
    }

    public function read(AssistantContext $context, array $args): ToolResult
    {
        $data = [];
        $facts = [];
        $rows = [];

        foreach (['google' => ['Google Ads', 'view_google_ads'], 'meta' => ['Meta Ads', 'view_meta_ads']] as $key => [$label, $permission]) {
            $account = $context->can($permission) ? ($key === 'google' ? $this->googleAccount($context) : $this->metaAccount($context)) : null;

            if ($account === null) {
                continue;
            }

            $period = GoogleAdsPeriod::resolve(isset($args['period']) ? (string) $args['period'] : null, $account instanceof \App\Models\GoogleAdsAccount ? $account : new \App\Models\GoogleAdsAccount(['time_zone' => $context->business->timezone]));
            $overview = app($key === 'google' ? GoogleAdsOverviewReader::class : MetaAdsOverviewReader::class)->read($account, $period);
            $campaigns = app($key === 'google' ? GoogleAdsCampaignReader::class : MetaAdsCampaignReader::class)->list($account, $period, null, 25);
            $money = fn (?int $micros): ?string => $micros === null ? null : $overview->currencyCode . ' ' . number_format($micros / 1_000_000, 2);
            $spend = $money($overview->spendMicros ?? null);
            $data[$key] = [
                'period' => $period->fromDate() . ' to ' . $period->toDate(),
                'has_data' => $overview->hasData,
                'spend' => $spend,
                'cost_per_lead' => $money($overview->cplMicros ?? null),
                'change_from_previous_period' => $overview->comparison,
                'campaigns' => array_map(fn ($c): array => [
                    'handle' => AssistantHandles::for($context, $key . '_campaign', $c->uid), 'name' => $c->name,
                    'status' => (string) ($c->status instanceof \BackedEnum ? $c->status->value : $c->status),
                    'spend' => $money($c->totals->spendMicros ?? null), 'conversions' => $c->totals->conversions ?? null,
                ], array_slice($campaigns, 0, 10)),
            ];

            if ($spend !== null) {
                $facts[] = ['label' => $label . ' spend', 'value' => $spend];
            }

            foreach ($data[$key]['campaigns'] as $c) {
                $rows[] = [$label, $c['name'], str_replace('_', ' ', $c['status']), (string) ($c['spend'] ?? '—')];
            }
        }

        if ($data === []) {
            return ToolResult::unavailable($this->key(), 'No ad account is connected and selected, or you cannot view ads.');
        }

        $url = $this->url($context, 'customer.workspaces.businesses.ads.overview');

        return new ToolResult($this->key(), $data, $facts, $url === null ? [] : [['label' => 'Open ads', 'url' => $url]],
            ['Figures are as of the last sync. Why a number changed is not recorded; only what changed.'],
            blocks: $rows === [] ? [] : Blocks::list(Blocks::table(['Channel', 'Campaign', 'Status', 'Spend'], $rows, 'Campaigns')));
    }
}
