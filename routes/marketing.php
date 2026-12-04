<?php

use App\Http\Controllers\Public\FreeToolsController;
use App\Http\Controllers\Public\FreeWebsiteController;
use App\Http\Controllers\Public\LegalController;
use App\Http\Controllers\Public\MarketingController;
use App\Http\Controllers\Public\PhotoBoothLandingController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| MotionGrove marketing website
|--------------------------------------------------------------------------
|
| The marketing site's public pages. The application's own routes (login,
| register, /book-demo, /sites, ...) are untouched. Two marketing URLs already
| belonged to the application, so they are not registered here (a second route
| on the same URI would silently replace the first):
|   `/`        routes/web.php: the marketing homepage for guests, otherwise the
|              unchanged redirect into the application.
|   `/pricing` routes/auth.php: the signed-in customer's own pricing page, with
|              ServeMarketingPricingToGuests answering guests with the public page.
| The Legal Center (`/legal` and the document slugs in config/legal.php) is registered here too, except
| `/privacy-policy`: that URI already belongs to routes/public.php (the legacy, admin-editable page), so
| PublicController::privacyPolicy() hands the marketing host to the Legal Center instead of a second route
| shadowing it. `/terms-of-use` likewise redirects to /terms-of-service on the marketing host.
| When marketing.enabled is false, or the request host is not in marketing.hosts,
| none of this matches.
*/

$legalSlugs = array_values(array_diff(array_keys((array) config('legal.documents')), ['privacy-policy']));

$register = function (bool $named = true) use ($legalSlugs) {
    $route = fn ($r, $name) => $named ? $r->name($name) : $r;

    $route(Route::get('product', [MarketingController::class, 'product']), 'marketing.product');
    $route(Route::get('solutions', [MarketingController::class, 'solutions']), 'marketing.solutions');
    $route(Route::get('how-it-works', [MarketingController::class, 'howItWorks']), 'marketing.how-it-works');
    $route(Route::get('customers', [MarketingController::class, 'customers']), 'marketing.customers');
    $route(Route::get('support', [MarketingController::class, 'support']), 'marketing.support');
    $route(Route::get('docs/zoom', [MarketingController::class, 'zoomDocs']), 'marketing.zoom-docs');
    // Call-only landing pages (see MarketingController::photobooth / ::dogs).
    $route(Route::get('photobooth', [MarketingController::class, 'photobooth']), 'marketing.photobooth');
    $route(Route::get('photobooth/{page}', [MarketingController::class, 'photobooth'])->where('page', 'product|solutions|how-it-works|customers|pricing'), 'marketing.photobooth.page');
    $route(Route::get('dogs', [MarketingController::class, 'dogs']), 'marketing.dogs');
    $route(Route::get('dogs/{page}', [MarketingController::class, 'dogs'])->where('page', 'product|solutions|how-it-works|customers|pricing'), 'marketing.dogs.page');
    $route(Route::get('legal', [LegalController::class, 'index']), 'marketing.legal');
    foreach ($legalSlugs as $slug) {
        $route(Route::get($slug, [LegalController::class, 'show'])->defaults('slug', $slug), 'marketing.legal.'.$slug);
    }
};

if (config('marketing.enabled', true)) {
    $hosts = (array) config('marketing.hosts', []);

    if ($hosts === []) {
        $register();
    } else {
        // Route names must be unique, so only the first host carries them; the rest share the actions.
        foreach ($hosts as $i => $host) {
            Route::domain($host)->group(fn () => $register($i === 0));
        }
    }
}

/*
|--------------------------------------------------------------------------
| Photo booth landing page and Free Tools
|--------------------------------------------------------------------------
|
| Registered WITHOUT a domain constraint and gated per request, so the host list is read at request time
| (config marketing.hosts / marketing.landing.photobooth_hosts) and an unlisted host gets a plain 404:
|   - /free-tools, /free-tools/booking-check, /free-tools/local-search-review, /free-tools/google-ads-review answer on the
|     marketing host AND on every photo booth host (MARKETING_PHOTOBOOTH_HOSTS), sharing one controller;
|   - the photo booth landing page is the ROOT of a photo booth host (the `/` route in routes/web.php hands it over) and is
|     also reachable at /photobooth/bookings on the marketing host, which is how it is tried before the domain is connected.
| The existing /photobooth and /photobooth/{page} routes above are unchanged.
*/
if (config('marketing.enabled', true)) {
    Route::get('free-tools', [FreeToolsController::class, 'hub'])->name('free-tools.hub');
    Route::get('free-tools/booking-check', [FreeToolsController::class, 'check'])->name('free-tools.check');
    Route::post('free-tools/booking-check', [FreeToolsController::class, 'checkResult'])->middleware('throttle:free-tools-check')->name('free-tools.check.result');
    Route::get('free-tools/{slug}', [FreeToolsController::class, 'review'])
        ->where('slug', 'local-search-review|google-ads-review')->name('free-tools.review');
    Route::post('free-tools/{slug}', [FreeToolsController::class, 'submitReview'])
        ->where('slug', 'local-search-review|google-ads-review')->middleware('throttle:free-tools-review')->name('free-tools.review.submit');
    Route::get('photobooth/bookings', [PhotoBoothLandingController::class, 'show'])->middleware('attribution.capture')->name('photobooth.bookings');

    // Free website preview page (Meta campaign): /photobooth/free-website on the marketing host and /website on a photo booth
    // host. The second answers ONLY on a landing host (LandingHostOnly), so the signed-in app's own /website is untouched.
    Route::get('photobooth/free-website', [FreeWebsiteController::class, 'show'])->middleware('attribution.capture')->name('free-website.page');
    // The `{landing_host}` domain parameter only gives this route its own lookup key (Laravel keeps one route per method + domain + path),
    // so the signed-in app's own GET /website still exists; LandingHostOnly then lets this one match only on a landing host.
    Route::domain('{landing_host}')->get('website', [FreeWebsiteController::class, 'show'])->where('landing_host', '[^/]+')->middleware('attribution.capture')->defaults('landing_host_only', true)->name('free-website.landing');
    // The page the form leads to once the request is saved: its own URL, so an ad platform can count it (e.g. a Meta custom
    // conversion with the URL rule "contains thank-you").
    Route::get('photobooth/free-website/thank-you', [FreeWebsiteController::class, 'thanks'])->middleware('attribution.capture')->name('free-website.thanks');
    Route::get('website/thank-you', [FreeWebsiteController::class, 'thanks'])->middleware('attribution.capture')->name('free-website.thanks.landing');
    Route::post('free-website/request', [FreeWebsiteController::class, 'save'])->middleware('throttle:free-website')->name('free-website.save');
    Route::post('free-website/request/{uid}/choice', [FreeWebsiteController::class, 'choose'])->middleware('throttle:free-website')->name('free-website.choose');
}
