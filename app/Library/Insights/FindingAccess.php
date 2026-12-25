<?php

declare(strict_types=1);

namespace App\Library\Insights;

use App\Library\Growth\GrowthOpportunityReader;
use App\Library\Growth\GrowthRuleRegistry;
use App\Library\Growth\GrowthViewer;
use App\Models\Business;
use App\Models\Opportunity;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * The Growth reader applies plan, hidden-module and Location rules. A finding
 * also quotes counts and money from one module, so here it needs that module's
 * own permission too: without it the finding is not listed, opened or changed.
 */
class FindingAccess
{
    /** rule source module => permission that opens that module */
    public const PERMISSION = [
        'crm' => 'view_contact',
        'contacts' => 'view_contact',
        'conversations' => 'chat_box',
        'calendar' => 'access_backend',
        'documents' => 'payments_contracts',
        'payments' => 'payments_contracts',
        'website' => 'website',
        'forms' => 'website',
        'automations' => 'automations',
        'google_business_profile' => 'view_google_business_profile',
        'reviews' => 'view_google_business_profile',
    ];

    /** Source modules with no permission of their own (ads are decided per platform). */
    public const OPEN = ['seo', 'citations', 'integrations', 'ads'];

    /** Findings that also quote a second module. */
    private const ALSO = [
        'schedule.balance_due_before_booking:v1' => 'payments_contracts',
        'marketing.email_delivery_problems:v1' => 'automations',
    ];

    public function __construct(private readonly GrowthOpportunityReader $reader)
    {
    }

    /** @return Builder<Opportunity> everything this person may read */
    public function query(Business $business, GrowthViewer $viewer): Builder
    {
        $hidden = $this->hiddenTypes($business, $viewer->userId);

        return $this->reader->base($business, $viewer)->when($hidden !== [], fn (Builder $q) => $q->whereNotIn('type', $hidden));
    }

    /** @return array<int, string> */
    public function hiddenTypes(Business $business, int $userId): array
    {
        $user = User::query()->find($userId);

        if ($user === null) {
            return array_keys(GrowthRuleRegistry::all());
        }

        $gate = Gate::forUser($user);
        $hidden = [];

        foreach (GrowthRuleRegistry::all() as $type => $rule) {
            $module = $rule->definition()->sourceModule;

            if ($module === 'ads') {
                if (! $this->mayReadAds($business, $gate, (string) $type)) {
                    $hidden[] = (string) $type;
                }

                continue;
            }

            $needed = array_filter([self::PERMISSION[$module] ?? null, self::ALSO[$type] ?? null]);

            foreach ($needed as $permission) {
                if (! $gate->allows($permission)) {
                    $hidden[] = (string) $type;

                    break;
                }
            }
        }

        return $hidden;
    }

    /** A finding that draws on both ad platforms needs permission for each one the Business actually uses. */
    private function mayReadAds(Business $business, \Illuminate\Contracts\Auth\Access\Gate $gate, string $type): bool
    {
        $google = $gate->allows('view_google_ads');
        $meta = $gate->allows('view_meta_ads');

        if ($google && $meta) {
            return true;
        }

        if (str_starts_with($type, 'ads.delivery_issue') || str_starts_with($type, 'ads.high_frequency')) {
            return $meta;
        }

        if (str_starts_with($type, 'ads.search_term_waste')) {
            return $google;
        }

        $uses = fn (string $table): bool => DB::table($table)->where('business_id', $business->id)->exists();

        return ($google || $meta)
            && ($google || ! $uses('google_ads_daily_metrics'))
            && ($meta || ! $uses('meta_ads_daily_insights'));
    }
}
