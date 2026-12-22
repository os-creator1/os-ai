<?php

namespace App\Library\LocalSeo;

use App\Enums\Business\BusinessServiceStatus;
use App\Library\Seo\Rank\SeoRankEntitlement;
use App\Library\Seo\Rank\SeoRankLocationCatalog;
use App\Library\Seo\Rank\SeoRankTrackingBudget;
use App\Library\Seo\SeoAuditRunner;
use App\Library\Seo\SeoKeywordManager;
use App\Library\Seo\SeoPhraseNormalizer;
use App\Library\SiteLeads\SiteLeadBusinessResolver;
use App\Library\SiteLeads\SiteLeadRegistry;
use App\Library\SiteLeads\SiteLeadUnavailableException;
use App\Models\AgencyClientWorkspaceRelationship;
use App\Models\Business;
use App\Models\SeoKeyword;
use App\Models\SeoRankTarget;
use Illuminate\Support\Facades\Cache;

final class AgencySeoRoutine
{
    public const RULES = 'Whitespark 2026 / 1';

    public static function key(int $agency, Business $business): string
    {
        return "agency-local:v1:$agency:$business->workspace_id:$business->id";
    }

    public static function cost(SeoRankTrackingBudget $budget): int
    {
        return array_sum(array_map(fn ($type) => $budget->estimateMicros($budget->depthFor($type)),
            \App\Enums\Seo\SeoRankCheckType::cases()));
    }

    public function prepare(AgencyClientWorkspaceRelationship $link, Business $business): void
    {
        $key = self::key($link->agency_workspace_id, $business);
        $runner = app(SeoAuditRunner::class);
        $target = $runner->publishedTargetFor($business->id);
        $notes = [];
        if ($target) {
            $run = $runner->runForRevision($business->id, $target['website_id'], $target['revision_id']);
            $notes[] = $run ? 'Website audit #'.$run->id.' · revision '.$target['revision_id'] : 'Website revision could not be checked.';
        }

        $sites = $this->sites($business);
        foreach ($sites as $site) {
            $notes[] = self::inspect(base_path("sites/$site/site"), $site);
        }

        $proposal = $this->proposal($link, $business, $notes);
        Cache::put($key, [
            'at' => now()->toDateTimeString(), 'notes' => $notes,
            'sites' => $sites, 'proposal' => $proposal,
        ], now()->addHours(36));
    }

    private function sites(Business $business): array
    {
        $registry = app(SiteLeadRegistry::class);
        $matched = [];
        foreach ($registry->keys() as $key) {
            if (! preg_match('/^[a-z0-9_-]+$/iD', $key) || ! ($site = $registry->find($key))) {
                continue;
            }

            try {
                [$owner] = app(SiteLeadBusinessResolver::class)->resolve($site);
                if ($owner->is($business)) {
                    $matched[] = $key;
                }
            } catch (SiteLeadUnavailableException) {
                continue;
            }
        }

        return $matched;
    }

    /** Read built pages only. A deployment or index status cannot be inferred from local HTML. */
    public static function inspect(string $root, string $site): string
    {
        if (! is_dir($root)) {
            return "$site · Site files unavailable";
        }

        $count = 0;
        $issues = [];
        $seen = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file->isLink() || ! $file->isFile() || $file->getFilename() !== 'index.html') {
                continue;
            }

            $path = str_replace('\\', '/', substr($file->getPathname(), strlen($root)));
            if ($count >= 150 || $file->getSize() > 2000000) {
                $issues[] = "$path skipped (audit limit)";
                break;
            }
            $count++;
            $doc = new \DOMDocument();
            $html = file_get_contents($file->getPathname());
            if (! $html || ! @$doc->loadHTML($html, LIBXML_NONET)) {
                $issues[] = "$path unreadable";
                continue;
            }
            $xpath = new \DOMXPath($doc);
            foreach (['title' => '//title', 'heading' => '//h1', 'canonical' => '//link[@rel="canonical"]/@href',
                'description' => '//meta[@name="description"]/@content'] as $label => $selector) {
                $value = trim($xpath->evaluate("string($selector)"));
                if ($value === '') {
                    $issues[] = "$path missing $label";
                } elseif ($label !== 'heading' && isset($seen[$label][$value])) {
                    $issues[] = "$path shares $label with ".$seen[$label][$value];
                }
                $seen[$label][$value] = $path;
            }
        }

        return "$site · $count built pages checked · ".count($issues).' findings. '.implode(' · ', array_slice($issues, 0, 4));
    }

    /** Propose one starter search only. Never restart stopped tracking or override client keywords. */
    public function proposal(AgencyClientWorkspaceRelationship $link, Business $business, array &$notes): ?array
    {
        if (SeoRankTarget::where('business_id', $business->id)->exists()) {
            $notes[] = 'Existing rank settings preserved.';
            return null;
        }

        $service = $business->services()->where('status', BusinessServiceStatus::Active->value)
            ->orderBy('sort_order')->orderBy('id')->value('name');
        $location = $business->locations()->orderByDesc('is_primary')->orderBy('id')->get()
            ->first(fn ($l) => $l->isActive() && filled($l->city));
        if (! filled($service) || ! $location) {
            $notes[] = 'Add an active service and a real service city to prepare tracking.';
            return null;
        }

        $city = trim($location->city);
        $phrase = trim($service).' '.$city;
        if (mb_strlen($phrase) > SeoKeywordManager::MAX_PHRASE_LENGTH || SeoPhraseNormalizer::hasSearchOperator($phrase)) {
            $notes[] = 'Check the service name and city before tracking.';
            return null;
        }
        $notes[] = 'Local search to review: '.$phrase;
        $area = app(SeoRankLocationCatalog::class)->search($city.',', 2);
        if ($area->count() !== 1 || $area->first()->country_iso !== strtoupper((string) $location->country_code)) {
            $notes[] = 'Select the exact search area in Keywords. No unique match in the location catalog.';
            return null;
        }

        $keyword = SeoKeyword::where('business_id', $business->id)
            ->where('phrase_normalized', SeoPhraseNormalizer::normalize($phrase))->first();
        if ($keyword && (! $keyword->isActive() || $keyword->business_location_id !== null)) {
            $notes[] = 'Respecting an archived or location-specific keyword.';
            return null;
        }
        $budget = app(SeoRankTrackingBudget::class);
        $plan = app(SeoRankEntitlement::class)->planFor($business);
        if (! $plan || $plan->isTrial || $plan->budgetWorkspaceId !== (int) $link->agency_workspace_id
            || $plan->trackedTargets < 1 || $plan->monthlyCapMicros <= 0 || ! $budget->enabled()
            || ! $budget->businessMaySpend($business) || $budget->isPausedBySpend($business)) {
            $notes[] = 'Paid tracking unavailable. Check plan, budget and provider settings.';
            return null;
        }

        $data = [
            'agency' => $link->agency_workspace_id, 'link' => $link->id, 'business' => $business->id,
            'keyword' => $keyword?->id, 'phrase' => $phrase, 'code' => $area->first()->location_code,
            'area' => $area->first()->location_name, 'provider' => $budget->providerKey(),
            'cost' => self::cost($budget), 'days' => $plan->cadenceDays, 'cap' => $plan->monthlyCapMicros, 'rules' => self::RULES,
        ];
        $data['hash'] = hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));

        return $data;
    }
}
