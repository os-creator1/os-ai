<?php

namespace App\Http\Controllers\Public;

use App\Http\Controllers\Controller;
use App\Library\Website\Preview\WebsiteDraftView;
use App\Library\Website\WebsitePublicEntitlementGate;
use App\Models\Website;
use App\Models\WebsitePage;
use Illuminate\Http\Response;

/**
 * `/preview{code}` and `/preview{code}/{slug}`: anyone with the link (no login) sees a generated website's CURRENT DRAFT while it has no real
 * domain. The code is the short number every Website gets (websites.preview_code). Once the site has an Active primary domain, that domain is
 * its address and the preview stops answering. Never indexable, never cached, and throttled (see the route).
 */
class WebsitePreviewController extends Controller
{
    public function __construct(private readonly WebsiteDraftView $draft, private readonly WebsitePublicEntitlementGate $gate)
    {
    }

    public function show(string $code, ?string $slug = null): Response
    {
        $website = Website::where('preview_code', $code)->first();
        abort_if($website === null || $website->activePrimaryDomain() !== null, 404);

        abort_unless($this->gate->allowsPreview($website), 404);

        // Strict comparison: a loose one would make "010" answer the page whose slug is "10".
        $page = $slug === null
            ? $website->pages()->where('is_home', true)->first()
            : $website->pages()->where('is_home', false)->get()->first(fn (WebsitePage $candidate) => (string) $candidate->slug === $slug);
        abort_unless($page !== null, 404);

        $html = view('public.website.page', $this->draft->data(
            $website,
            $page,
            fn (WebsitePage $candidate) => route($candidate->is_home ? 'public.website.preview' : 'public.website.preview.page', array_filter(['code' => $code, 'slug' => $candidate->is_home ? null : $candidate->slug])),
        ))->render();

        return response($html)->withHeaders([
            'X-Robots-Tag' => 'noindex, nofollow, noarchive',
            'Cache-Control' => 'no-store, private',
        ]);
    }
}
