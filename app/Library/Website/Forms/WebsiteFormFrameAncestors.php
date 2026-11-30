<?php

namespace App\Library\Website\Forms;

use App\Enums\Forms\FormDeploymentSource;
use App\Enums\Website\WebsiteDomainStatus;
use App\Library\Forms\Embed\ExternalOrigin;
use App\Models\Form;
use App\Models\FormDeployment;
use App\Models\Website;
use App\Models\WebsiteDomain;

/**
 * Which web origins may frame ONE public form.
 *
 * A Website-source FormDeployment is, by definition, "this form, offered to Website pages" (Forms\Embed\FormWebsiteEmbed). The
 * only origins that may therefore frame its public link are the Active custom domains of the published Website(s)
 * of the SAME Business that owns the Form. Any other deployment (a direct link, a disabled or unknown uid, another
 * Business's site) is framed by nobody but MotionGrove itself.
 *
 * A deployment may also carry `external_origins`: exact https origins its business saved for a site it hosts itself
 * (WordPress, Squarespace, Wix, custom). Those apply to that deployment only, of any source.
 *
 * The result feeds a `Content-Security-Policy: frame-ancestors` list. It is built only from persisted, hostname-
 * validated domains: never from a request header, query string or page content, and never a wildcard.
 */
final class WebsiteFormFrameAncestors
{
    /** @return array<int, string> exact origins (https://host), de-duplicated and sorted; empty when nobody else may frame it */
    public function originsFor(string $deploymentUid): array
    {
        $deployment = FormDeployment::query()
            ->where('uid', $deploymentUid)
            ->where('is_enabled', true)
            ->first();

        if ($deployment === null) {
            return [];
        }

        // Origins the owning business saved for THIS deployment (an external website it keeps itself). Re-normalised on
        // every read so a hand-edited row can never widen the policy beyond an exact https origin.
        $origins = collect($deployment->external_origins ?? [])
            ->map(fn ($origin) => ExternalOrigin::normalize((string) $origin))
            ->filter()
            ->all();

        if ($deployment->source === FormDeploymentSource::Website->value) {
            $origins = array_merge($origins, $this->websiteDomainOrigins((int) $deployment->form_id));
        }

        return collect($origins)->unique()->sort()->values()->all();
    }

    /** @return array<int, string> */
    private function websiteDomainOrigins(int $formId): array
    {
        $businessId = Form::query()->whereKey($formId)->value('business_id');

        if ($businessId === null) {
            return [];
        }

        $websiteIds = Website::query()->where('business_id', $businessId)->whereNotNull('published_revision_id')->pluck('id');

        return WebsiteDomain::query()
            ->whereIn('website_id', $websiteIds)
            ->where('status', WebsiteDomainStatus::Active->value)
            ->pluck('domain')
            ->map(fn ($domain) => strtolower(trim((string) $domain)))
            ->filter(fn (string $domain) => $domain !== '' && filter_var($domain, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false && str_contains($domain, '.'))
            ->map(fn (string $domain) => 'https://'.$domain)
            ->all();
    }

    public function policyFor(string $deploymentUid): string
    {
        return implode(' ', array_merge(["frame-ancestors 'self'"], $this->originsFor($deploymentUid)));
    }
}
