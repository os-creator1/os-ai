<?php

namespace App\Http\Controllers\Customer\Business;

use App\Enums\Business\BusinessStatus;
use App\Enums\Entitlement\PlatformFeature;
use App\Exceptions\Workspace\BusinessWorkspaceMismatchException;
use App\Exceptions\Workspace\WorkspaceBusinessNotFoundException;
use App\Http\Controllers\Customer\Business\Concerns\ResolvesBusinessTenancy;
use App\Http\Controllers\Customer\CustomerBaseController;
use App\Http\Requests\Website\StoreWebsiteAssetRequest;
use App\Library\Business\BusinessKnowledgeProfileManager;
use App\Library\Entitlement\EntitlementManager;
use App\Library\Website\GuidedGeneration\GuidedGenerationCommitService;
use App\Library\Website\WebsiteAiDraftGenerator;
use App\Library\Website\WebsiteAssetUploadService;
use App\Library\Website\WebsiteDraftPageService;
use App\Library\Website\WebsitePageStrategy;
use App\Library\Website\WebsitePublisher;
use App\Library\Website\WebsiteStarterDesigns;
use App\Library\Website\WebsiteStarterDraftService;
use App\Library\Website\Setup\Exceptions\GenerationInProgressException;
use App\Library\Website\Setup\QuestionnaireResolver;
use App\Library\Website\Setup\WizardPresentationAnswers;
use App\Library\Workspace\WorkspaceManager;
use App\Models\Business;
use App\Models\QuestionnaireResponse;
use App\Models\Website;
use App\Models\WebsiteForm;
use App\Models\WebsiteGuidedGenerationAttempt;
use App\Models\WebsitePage;
use App\Models\WebsiteRevision;
use App\Models\WebsiteTemplate;
use App\Repositories\Contracts\WorkspaceRepository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Website Generation + Hosting Slice A — the Business-scoped
 * authenticated management surface (contract §2, §17, §31.1).
 *
 * Every action, without exception, runs the mandatory chain (§2.2):
 * Workspace by UID → Business inside that Workspace →
 * WorkspaceManager::userCanAccessBusiness() → Business-scoped
 * EntitlementManager::decide() for PlatformFeature::WebsiteGeneration →
 * the Website resolved scoped to that Business → any
 * page/revision/asset resolved scoped to that Website. A foreign
 * Workspace, foreign Business, or foreign Website/page/revision/asset
 * uid fails closed as 404 exactly like a nonexistent one. Auth::id()
 * appears only as the capability/audit actor for the always-fresh
 * mutation-path entitlement decision (§26.2) — never as tenant identity.
 *
 * All draft page field mutation is delegated to
 * WebsiteDraftPageService (contract §17.1) — this controller never
 * writes to website_pages directly.
 */
class WebsiteController extends CustomerBaseController
{
    use ResolvesBusinessTenancy;

    public function __construct(
        private readonly WorkspaceRepository $workspaceRepository,
        private readonly WorkspaceManager $workspaceManager,
        private readonly EntitlementManager $entitlementManager,
        private readonly WebsiteDraftPageService $draftPages,
        private readonly WebsiteAssetUploadService $assetUploads,
        private readonly WebsitePublisher $publisher,
        private readonly WebsiteAiDraftGenerator $aiGenerator,
        private readonly WebsiteStarterDraftService $starterDrafts,
        private readonly BusinessKnowledgeProfileManager $profiles,
        private readonly WebsitePageStrategy $pageStrategy,
        private readonly GuidedGenerationCommitService $guidedGeneration,
        private readonly QuestionnaireResolver $questionnaireResolver,
        private readonly \App\Library\Website\GuidedGeneration\WebsiteGenerationCoordinator $generationCoordinator,
        private readonly \App\Library\Website\Setup\WebsiteCreationStateResolver $creationState,
        private readonly \App\Library\Website\WebsiteCatalogReferences $catalogReferences,
    ) {
    }

    /**
     * Bare /website entry/selector route (contract §32's nav entry
     * target). Never guesses a Business — mirrors
     * Business\MessagingChannelsController::entry() exactly.
     */
    public function entry(): View|Factory|Application|RedirectResponse
    {
        $this->authorize('website');

        $accessible = $this->accessibleBusinesses();

        if (count($accessible) === 0) {
            return view('customer.business.website.entry', ['accessible' => []]);
        }

        if (count($accessible) === 1) {
            [$workspace, $business] = $accessible[0];

            return redirect()->route('customer.workspaces.businesses.website.show', [$workspace->uid, $business->uid]);
        }

        return view('customer.business.website.entry', ['accessible' => $accessible]);
    }

    public function show(string $workspaceUid, string $businessUid): View|Factory|Application|RedirectResponse
    {
        $this->authorize('website');
        [, $business] = $this->resolveEntitledBusiness($workspaceUid, $businessUid);

        $website = Website::where('business_id', $business->id)->first();

        if ($website === null) {
            return redirect()->route('customer.workspaces.businesses.website.setup', [$workspaceUid, $businessUid]);
        }

        // Acceptance-correction Blocker 9 — "expose a clear missing-media
        // checklist": the most recent guided-generation attempt's own
        // warnings (MediaBindingService's real, deterministic findings —
        // e.g. "no uploaded photos", "not enough distinct photos for
        // every slot") surfaced directly on the dashboard, never a
        // fabricated or generic message.
        $latestAttempt = $website->guidedGenerationAttempts()->latest('id')->first();

        return view('customer.business.website.show', [
            'workspaceUid' => $workspaceUid,
            'businessUid' => $businessUid,
            'website' => $website,
            'pageCount' => $website->pages()->count(),
            'mediaWarnings' => $latestAttempt?->warnings ?? [],
        ]);
    }

    public function setup(string $workspaceUid, string $businessUid): View|Factory|Application|RedirectResponse
    {
        $this->authorize('website');
        [, $business] = $this->resolveEntitledBusiness($workspaceUid, $businessUid);

        if (Website::where('business_id', $business->id)->exists()) {
            return redirect()->route('customer.workspaces.businesses.website.show', [$workspaceUid, $businessUid]);
        }

        $completeness = $this->profiles->completenessCheck($business);
        $eligibleLocations = $this->pageStrategy->eligibleLocations($business);
        $needsMoreInfoLocations = $this->pageStrategy->locationsNeedingMoreInfo($business);

        return view('customer.business.website.setup', [
            'workspaceUid' => $workspaceUid,
            'businessUid' => $businessUid,
            'business' => $business,
            'templates' => WebsiteTemplate::where('is_active', true)->orderBy('key')->get(),
            'designs' => WebsiteStarterDesigns::all(),
            'services' => $business->services()->where('status', 'active')->orderBy('sort_order')->limit(4)->get(),
            'location' => $business->primaryLocation()->first(),
            'reusable' => WebsiteStarterDraftService::isPhotoBooth($business) ? $this->starterDrafts->reusableContent($business) : null,
            // "Website completeness" (task instruction) — the real,
            // deterministic facts the page-strategy engine and the
            // About/FAQ builders actually consult, never a pretend list.
            // No `photoCount` here on purpose (acceptance-correction
            // Blocker 9's "NEW-WEBSITE MEDIA FLOW"): no Website row (and
            // therefore no WebsiteAsset rows at all) exists yet at this
            // screen, so there is no real count to compute — the view's
            // own static "add real photos after your site is created"
            // line states that honestly instead of faking a number.
            'completeness' => [
                'missingFieldKeys' => $completeness->missingFieldKeys,
                'staleFieldKeys' => $completeness->staleFieldKeys,
                'eligibleServiceCount' => $this->pageStrategy->eligibleServices($business)->count(),
                'eligibleCatalogCount' => $this->pageStrategy->eligibleCatalogItems($business)->count(),
                'eligibleLocationCount' => $eligibleLocations->count(),
                'needsMoreInfoLocationCount' => $needsMoreInfoLocations->count(),
            ],
        ]);
    }

    public function store(Request $request, string $workspaceUid, string $businessUid): RedirectResponse
    {
        $this->authorize('website');
        [, $business] = $this->resolveEntitledBusiness($workspaceUid, $businessUid);

        if (Website::where('business_id', $business->id)->exists()) {
            return redirect()->route('customer.workspaces.businesses.website.show', [$workspaceUid, $businessUid]);
        }

        $request->validate([
            'design' => 'nullable|in:clean,bold,premium,blank',
            'template_key' => 'nullable|string|max:40',
            'name' => 'nullable|string|max:120',
        ]);

        if (! $request->filled('design') && ! $request->filled('template_key') && ! $request->filled('name')) {
            throw ValidationException::withMessages(['design' => ['Choose a design to start your website.']]);
        }

        // The four-template picker (task instruction: "replace the
        // current generic Clean/Bold/Premium selection") — resolved
        // against the operator-owned, `is_active`-checked catalog. The
        // older `design` (clean/bold/premium/blank) path stays fully
        // functional and untouched for a business that still submits it
        // (e.g. the "Start with a blank website" link), never removed —
        // only no longer the primary path the setup screen itself offers.
        if ($request->filled('template_key')) {
            $template = WebsiteTemplate::where('key', $request->input('template_key'))
                ->where('is_active', true)
                ->first();

            if ($template === null) {
                throw ValidationException::withMessages(['template_key' => ['Choose one of the available templates.']]);
            }

            $website = $this->starterDrafts->createFromTemplate($business, $template, $request->input('name'));
        } else {
            $design = $request->input('design', 'blank');
            $website = $this->starterDrafts->create($business, $design, $request->input('name'));
        }

        return redirect()->route('customer.workspaces.businesses.website.pages.index', [$workspaceUid, $businessUid])->with([
            'status' => 'success',
            'message' => $website->pages()->exists()
                ? 'Your starter draft is ready. Review the page and add your own photos before publishing.'
                : 'Website created. Add a homepage to get started.',
        ]);
    }

    public function pages(string $workspaceUid, string $businessUid): View|Factory|Application|RedirectResponse
    {
        $this->authorize('website');
        [, $business] = $this->resolveEntitledBusiness($workspaceUid, $businessUid);
        $website = $this->resolveWebsite($business);

        // A website with no pages has not been created yet — the Pages
        // management screen (checklist, Preview, Publish...) is for a
        // generated site only. Send the owner to the one creation journey.
        if (! $this->creationState->hasGeneratedPages($website)) {
            return redirect()->route('customer.workspaces.businesses.website.show', [$workspaceUid, $businessUid]);
        }

        $isPhotoBooth = WebsiteStarterDraftService::isPhotoBooth($business);

        // The exact Knowledge Profile facts the About/FAQ pages read
        // (WebsiteStarterDraftService::createAboutPage()/createFaqPage())
        // — never the full field set, so this count means "would make
        // THESE pages more complete", not "profile completeness" in
        // general (a different, already-existing surface's concern).
        $aboutFaqFieldKeys = [
            'years_operating', 'ideal_customers', 'differentiators',
            'credentials', 'warranties_guarantees', 'pricing_method', 'financing_available',
        ];
        $aboutFaqMissingCount = $isPhotoBooth
            ? count(array_intersect($this->profiles->completenessCheck($business, $website)->missingFieldKeys, $aboutFaqFieldKeys))
            : null;

        $pages = $website->pages()->orderBy('sort_order')->orderBy('id')->get();
        $reusable = $isPhotoBooth ? $this->starterDrafts->reusableContent($business) : null;
        $photoCount = $isPhotoBooth ? $website->assets()->count() : null;
        $galleryPage = $isPhotoBooth ? $pages->firstWhere('slug', 'gallery') : null;
        $quoteForm = $isPhotoBooth ? $website->forms()->where('type', WebsiteForm::TYPE_QUOTE_REQUEST)->withCount('submissions')->first() : null;

        return view('customer.business.website.pages', [
            'workspaceUid' => $workspaceUid,
            'businessUid' => $businessUid,
            'website' => $website,
            'pages' => $pages,
            'isPhotoBooth' => $isPhotoBooth,
            'reusable' => $reusable,
            'photoCount' => $photoCount,
            'galleryPage' => $galleryPage,
            'quoteForm' => $quoteForm,
            'aboutFaqMissingCount' => $aboutFaqMissingCount,
            'checklist' => $isPhotoBooth
                ? $this->pagesChecklist($workspaceUid, $businessUid, $pages, $reusable, $photoCount, $galleryPage, $quoteForm, $aboutFaqMissingCount)
                : [],
        ]);
    }

    /**
     * The "Make your site stronger" rows. Every row is derived from saved Business/Website data — nothing is
     * assumed done: a page merely existing never completes a row whose requirement (own-words detail, a usable
     * form, a public location) is unmet.
     *
     * @return list<array{key: string, done: bool, title: string, sub: string, action: string, url: ?string}>
     */
    private function pagesChecklist(string $workspaceUid, string $businessUid, $pages, array $reusable, int $photoCount, ?WebsitePage $galleryPage, ?WebsiteForm $quoteForm, ?int $aboutFaqMissingCount): array
    {
        $ids = [$workspaceUid, $businessUid];
        $editUrl = fn (?WebsitePage $page) => $page ? route('customer.workspaces.businesses.website.pages.edit', [...$ids, $page->uid]) : null;
        $hasOwnWords = fn (?WebsitePage $page) => $page !== null && collect($page->sections ?? [])->contains(
            fn ($s) => ($s['type'] ?? null) === 'text' && trim((string) ($s['data']['body'] ?? '')) !== ''
        );
        $plural = fn (int $n, string $one, string $many) => $n . ' ' . ($n === 1 ? $one : $many);
        $rows = [];

        if ($aboutFaqMissingCount !== null) {
            $done = $aboutFaqMissingCount === 0;
            $rows[] = [
                'key' => 'about_faq', 'done' => $done,
                'title' => $done ? 'About & FAQ answers' : 'Answer ' . $plural($aboutFaqMissingCount, 'question', 'questions') . ' for About & FAQ',
                'sub' => $done ? 'Every fact your About and FAQ pages can show is confirmed.' : 'Years in business, credentials, guarantees, pricing, financing, what makes you different, who you serve. We never guess these for you.',
                'action' => $done ? 'Review Knowledge Profile' : 'Complete Knowledge Profile',
                'url' => route('customer.workspaces.businesses.knowledge-profile.edit', $ids),
            ];
        }

        $servicesPage = $pages->firstWhere('slug', 'photo-booth-services');
        $serviceCount = $reusable['services']->count();
        $done = $hasOwnWords($servicesPage);
        $rows[] = [
            'key' => 'services', 'done' => $done,
            'title' => $done ? 'Services described' : 'Describe your booths on the Services page',
            'sub' => $done ? 'Your own booth descriptions are on the Services page.' : ($serviceCount > 0
                ? 'Describe your booth types, backdrops, props, and extras in your own words. Your ' . $plural($serviceCount, 'service is', 'services are') . ' already listed.'
                : 'No services saved yet. Describe your booth types, backdrops, props and extras in your own words.'),
            'action' => 'Edit Services page', 'url' => $editUrl($servicesPage),
        ];

        $packagesPage = $pages->firstWhere('slug', 'photo-booth-packages');
        $catalog = $reusable['catalog'];
        $done = $catalog->isNotEmpty() && $hasOwnWords($packagesPage);
        $rows[] = [
            'key' => 'packages', 'done' => $done,
            'title' => $done ? 'Packages described' : ($catalog->isEmpty() ? 'Add your packages' : "Say what's in each package"),
            'sub' => $done ? 'What each package includes is on the Packages page.' : ($catalog->isNotEmpty()
                ? $catalog->pluck('name')->implode(', ') . ' show price and description only.'
                : 'No packages saved yet.'),
            'action' => $catalog->isEmpty() ? 'Add a package' : 'Edit Packages page',
            'url' => $catalog->isEmpty() ? route('customer.workspaces.businesses.catalog.create', $ids) : $editUrl($packagesPage),
        ];

        $onGallery = count(collect($galleryPage?->sections ?? [])->firstWhere('type', 'gallery')['data']['items'] ?? []);
        $rows[] = [
            'key' => 'photos', 'done' => $photoCount > 0,
            'title' => 'Photos',
            'sub' => $photoCount > 0 ? $photoCount . ' uploaded, ' . $onGallery . ' on your Gallery page.' : 'No photos uploaded yet. Real event photos build trust.',
            'action' => $photoCount > 0 ? 'Manage photos' : 'Upload photos',
            'url' => route('customer.workspaces.businesses.website.photos.index', $ids),
        ];

        $location = $reusable['location'];
        $rows[] = [
            'key' => 'location', 'done' => $location !== null,
            'title' => 'Location',
            'sub' => $location !== null
                ? 'Your public location' . ($location->city ? ' in ' . $location->city : '') . ' is used in your contact details.'
                : 'Your contact details need one: no active public location is available.',
            'action' => $location !== null ? 'Review locations' : 'Add a location',
            'url' => route('customer.workspaces.businesses.locations.index', $ids),
        ];

        $formReady = $quoteForm !== null && $quoteForm->is_active && $quoteForm->location_id !== null;
        $rows[] = [
            'key' => 'quote_form', 'done' => $formReady,
            'title' => 'Quote request form',
            'sub' => $quoteForm === null ? 'Not created yet.' : (! $formReady
                ? 'Switch it on and choose a location before it can take inquiries.'
                : $plural((int) $quoteForm->submissions_count, 'inquiry', 'inquiries') . ' received so far.'),
            'action' => $quoteForm === null ? 'Create form' : 'Manage form',
            'url' => route('customer.workspaces.businesses.website.forms.index', $ids),
        ];

        return $rows;
    }
    public function createPage(string $workspaceUid, string $businessUid): View|Factory|Application
    {
        $this->authorize('website');
        [, $business] = $this->resolveEntitledBusiness($workspaceUid, $businessUid);
        $website = $this->resolveWebsite($business);

        return view('customer.business.website.page-form', [
            'workspaceUid' => $workspaceUid,
            'businessUid' => $businessUid,
            'website' => $website,
            'page' => null,
            'assets' => $website->assets()->latest()->get(),
            'forms' => $website->forms()->get(),
            'formsModule' => app(\App\Library\Website\Forms\WebsiteFormsModuleReferences::class)->options($business, (int) Auth::id()),
        ]);
    }

    public function storePage(Request $request, string $workspaceUid, string $businessUid): RedirectResponse
    {
        $this->authorize('website');
        [, $business] = $this->resolveEntitledBusiness($workspaceUid, $businessUid);
        $website = $this->resolveWebsite($business);
        $attributes = $this->pageAttributesFromRequest($request);
        // A new page the owner creates with "Hide from search engines" ticked is their own choice.
        $attributes['noindex_explicit'] = (bool) $attributes['noindex'];

        // Independent-review correction round 5 (item 1) — this advanced,
        // direct draft-page editor had NO lease guard at all, despite
        // writing straight into the exact page rows a generation/rebuild
        // deletes and recreates wholesale.
        try {
            $page = $this->generationCoordinator->runExclusive(
                $website,
                fn () => $this->draftPages->createPage($website, $attributes),
            );
        } catch (GenerationInProgressException $e) {
            return redirect()->back()->with(['status' => 'error', 'message' => $e->getMessage()]);
        }

        return redirect()->route('customer.workspaces.businesses.website.pages.edit', [$workspaceUid, $businessUid, $page->uid])->with([
            'status' => 'success',
            'message' => 'Page created.',
        ]);
    }

    public function editPage(string $workspaceUid, string $businessUid, string $pageUid): View|Factory|Application
    {
        $this->authorize('website');
        [$workspace, $business] = $this->resolveEntitledBusiness($workspaceUid, $businessUid);
        $website = $this->resolveWebsite($business);
        $page = $this->resolvePage($website, $pageUid);

        return view('customer.business.website.page-form', [
            'canSuggestDescription' => config('app.stage') !== 'demo' && $this->entitlementManager->decide($workspace, $business, PlatformFeature::SeoModule->value, (int) Auth::id())->allowed,
            'workspaceUid' => $workspaceUid,
            'businessUid' => $businessUid,
            'website' => $website,
            'page' => $page,
            'assets' => $website->assets()->latest()->get(),
            'forms' => $website->forms()->get(),
            'formsModule' => app(\App\Library\Website\Forms\WebsiteFormsModuleReferences::class)->options($business, (int) Auth::id()),
        ]);
    }

    /**
     * Owner-requested ONLY (never on page load): one reviewable meta-description suggestion for this draft page. Same authorization chain as
     * editing the page, plus the SEO module. It writes nothing; the owner saves through updatePage() and publishes separately.
     */
    public function suggestDescription(string $workspaceUid, string $businessUid, string $pageUid): \Illuminate\Http\JsonResponse
    {
        $this->authorize('website');
        [$workspace, $business] = $this->resolveEntitledBusiness($workspaceUid, $businessUid);
        abort_unless($this->entitlementManager->decide($workspace, $business, PlatformFeature::SeoModule->value, (int) Auth::id())->allowed, 404);
        abort_if(config('app.stage') === 'demo', 403);
        $website = $this->resolveWebsite($business);
        $page = $this->resolvePage($website, $pageUid);

        $result = app(\App\Library\Website\WebsiteMetaDescriptionSuggester::class)->suggest($business, $page, (int) Auth::id());

        return response()->json($result, $result['ok'] ? 200 : ($result['budget'] ? 429 : 422));
    }

    public function updatePage(Request $request, string $workspaceUid, string $businessUid, string $pageUid): RedirectResponse
    {
        $this->authorize('website');
        [, $business] = $this->resolveEntitledBusiness($workspaceUid, $businessUid);
        $website = $this->resolveWebsite($business);
        $page = $this->resolvePage($website, $pageUid);
        $attributes = $this->pageAttributesFromRequest($request);
        // The box is pre-ticked on a generated page, so merely saving the page is not a choice: only CHANGING
        // the box is. Ticking it makes the hide the owner's own; unticking releases it; unchanged keeps what was.
        $attributes['noindex_explicit'] = $attributes['noindex'] !== (bool) $page->noindex ? (bool) $attributes['noindex'] : (bool) $page->noindex_explicit;

        // Independent-review correction round 5 (item 1) — re-resolves
        // the page UNDER the Website lock (never the pre-lock read above)
        // and performs the write inside the SAME transaction, so a
        // generation/rebuild that deletes-and-recreates every page can
        // never interleave with this update.
        try {
            $stale = $this->generationCoordinator->runExclusive($website, function () use ($website, $pageUid, $attributes, $request) {
                $locked = $this->resolvePage($website, $pageUid);

                // Never silently overwrite newer work: a form that carries a draft token is saved only if the page is unchanged since it was opened.
                if ($request->filled('draft_token') && (string) $request->input('draft_token') !== $locked->draftToken()) {
                    return true;
                }

                $this->draftPages->updatePage($website, $locked, $attributes);

                return false;
            });
        } catch (GenerationInProgressException $e) {
            return redirect()->back()->with(['status' => 'error', 'message' => $e->getMessage()]);
        }

        if ($stale) {
            return redirect()->route('customer.workspaces.businesses.website.pages.edit', [$workspaceUid, $businessUid, $page->uid])->with([
                'status' => 'error',
                'message' => 'This page changed since you opened it, so nothing was saved. Review the current page and apply your change again.',
            ]);
        }

        return redirect()->route('customer.workspaces.businesses.website.pages.edit', [$workspaceUid, $businessUid, $page->uid])->with([
            'status' => 'success',
            'message' => 'Page saved.',
        ]);
    }

    /**
     * Website V1 acceptance — generated pages start hidden from search ("noindex
     * until the owner has reviewed them"). This is the owner's one-step way to
     * say "I have reviewed them: let search engines find these pages", instead of
     * clearing the box on every page. It changes only the per-page setting, under
     * the same Website lock every other page mutation takes; nothing goes live
     * until the owner publishes.
     */
    public function allowIndexing(string $workspaceUid, string $businessUid): RedirectResponse
    {
        $this->authorize('website');
        [, $business] = $this->resolveEntitledBusiness($workspaceUid, $businessUid);
        $website = $this->resolveWebsite($business);

        if ($demo = $this->demoGuard($workspaceUid, $businessUid)) {
            return $demo;
        }

        try {
            $result = $this->generationCoordinator->runExclusive($website, fn () => app(\App\Library\Website\WebsiteSearchVisibility::class)->release($website));
        } catch (GenerationInProgressException $e) {
            return redirect()->back()->with(['status' => 'error', 'message' => $e->getMessage()]);
        }

        return redirect()->route('customer.workspaces.businesses.website.pages.index', [$workspaceUid, $businessUid])->with([
            'status' => 'success',
            'message' => ($result['released'] === 0 && $result['kept_by_owner'] === 0 && $result['kept_thin'] === 0)
                ? 'Every page can already be found in search.'
                : ($result['released'] === 0 ? 'No page was released.' : $result['released'] . ($result['released'] === 1 ? ' page' : ' pages') . ' can now be found in search. Publish to update your live website.')
                    . ($result['kept_by_owner'] > 0 ? ($result['kept_by_owner'] === 1 ? ' 1 page you chose to hide stays hidden.' : ' ' . $result['kept_by_owner'] . ' pages you chose to hide stay hidden.') : '')
                    . ($result['kept_thin'] > 0 ? ($result['kept_thin'] === 1 ? ' 1 page has nothing of its own to show yet and stays hidden.' : ' ' . $result['kept_thin'] . ' pages have nothing of their own to show yet and stay hidden.') : ''),
        ]);
    }

    public function destroyPage(Request $request, string $workspaceUid, string $businessUid, string $pageUid): RedirectResponse
    {
        $this->authorize('website');
        [, $business] = $this->resolveEntitledBusiness($workspaceUid, $businessUid);
        $website = $this->resolveWebsite($business);
        $page = $this->resolvePage($website, $pageUid);
        $promoteUid = $request->input('promote_uid');

        try {
            $this->generationCoordinator->runExclusive($website, function () use ($website, $pageUid, $promoteUid) {
                $locked = $this->resolvePage($website, $pageUid);
                $this->draftPages->deletePage($website, $locked, $promoteUid);
            });
        } catch (GenerationInProgressException $e) {
            return redirect()->back()->with(['status' => 'error', 'message' => $e->getMessage()]);
        }

        return redirect()->route('customer.workspaces.businesses.website.pages.index', [$workspaceUid, $businessUid])->with([
            'status' => 'success',
            'message' => 'Page deleted.',
        ]);
    }

    public function preview(string $workspaceUid, string $businessUid, ?string $pageUid = null): View|Factory|Application|RedirectResponse
    {
        $this->authorize('website');
        [, $business] = $this->resolveEntitledBusiness($workspaceUid, $businessUid);
        $website = $this->resolveWebsite($business);

        if ($pageUid === null && ! $this->creationState->hasGeneratedPages($website)) {
            return redirect()->route('customer.workspaces.businesses.website.show', [$workspaceUid, $businessUid]);
        }

        $page = $pageUid !== null
            ? $this->resolvePage($website, $pageUid)
            : $website->pages()->where('is_home', true)->first();

        abort_unless($page !== null, 404);

        $media = app(\App\Library\Website\Media\WebsiteMediaPayload::class);
        $assetsByUid = $website->assets()->get()->keyBy('uid')->map(fn ($asset) => $media->forAsset($asset))->all();

        $formsByUid = $website->forms()->get()->keyBy('uid')->map(fn ($form) => [
            'uid' => $form->uid,
            'name' => $form->name,
            'fields' => $form->fields,
            'submit_label' => $form->submit_label,
        ])->all();

        // Contract §19 — preview renders the CURRENT DRAFT, never the
        // published revision. Normalized to the exact same shape the
        // public renderer feeds public.website.page (contract §7.3's
        // resolved contact_details values are intentionally NOT
        // pre-resolved here — preview shows live Business state exactly
        // as it will be resolved at the NEXT publish, per §7.3).
        return view('public.website.page', [
            'website' => $website,
            'websiteMeta' => ['name' => $website->name, 'theme' => $website->theme ?? []],
            'page' => (object) [
                'uid' => $page->uid,
                'slug' => $page->slug,
                'title' => $page->title,
                'seo' => (object) [
                    'seo_title' => $page->seo_title,
                    'meta_description' => $page->meta_description,
                    'noindex' => $page->noindex,
                ],
            ],
            'sections' => $media->enrichSections($this->catalogReferences->resolveSections($page->sections ?? [], (int) $website->business_id)),
            'assetsByUid' => $assetsByUid,
            'formsByUid' => $formsByUid,
            'isPreview' => true,
            'navigationPages' => $website->pages()->orderBy('sort_order')->orderBy('id')->get()->map(fn ($candidate) => [
                'uid' => $candidate->uid,
                'title' => $candidate->title,
                'is_home' => $candidate->is_home,
                'slug' => $candidate->slug,
                'has_form' => collect($candidate->sections ?? [])->contains(fn ($section) =>
                    ($section['type'] ?? null) === 'form' ||
                    (($section['type'] ?? null) === 'forms_module_form' &&
                        app(\App\Library\Website\Forms\WebsiteFormsModuleReferences::class)
                            ->renderable((array) ($section['data'] ?? []), $website, true) !== null)
                ),
                'service_uid' => ($candidate->page_intent['service_uid'] ?? null)
                    ?: (str_starts_with((string) $candidate->slug, 'service-')
                        ? collect($candidate->sections ?? [])->map(fn ($section) => $section['data']['service_uid'] ?? null)->filter()->first()
                        : null),
                'role' => $candidate->page_role,
                'place' => $candidate->page_role === 'location' ? ($candidate->page_intent['place'] ?? null) : null,
                'url' => route('customer.workspaces.businesses.website.preview', [$workspaceUid, $businessUid, $candidate->uid]),
            ])->all(),
        ]);
    }

    public function generate(Request $request, string $workspaceUid, string $businessUid): RedirectResponse
    {
        $this->authorize('website');
        [, $business] = $this->resolveEntitledBusiness($workspaceUid, $businessUid);
        $website = $this->resolveWebsite($business);

        if ($demo = $this->demoGuard($workspaceUid, $businessUid)) {
            return $demo;
        }

        // Acceptance-correction Blocker 1 — the normal full-site
        // generation action for a template-backed Website is the
        // guided AI runtime (deterministic WebsitePageStrategy plan ->
        // AI -> validate -> media-bind -> atomic commit), never the
        // older, unguided WebsiteAiDraftGenerator. The old generator
        // remains the path ONLY for a legacy, non-template (`design`
        // clean/bold/premium/blank) Website, which has no WebsiteTemplate
        // to build a deterministic plan from.
        if ($website->template_key !== null) {
            $template = WebsiteTemplate::where('key', $website->template_key)->where('is_active', true)->first();

            if ($template === null) {
                return redirect()->route('customer.workspaces.businesses.website.pages.index', [$workspaceUid, $businessUid])->with([
                    'status' => 'error',
                    'message' => "This website's template is no longer available. Contact support.",
                ]);
            }

            return $this->runGuidedGeneration($request, $workspaceUid, $businessUid, $business, $website, $template, WebsiteGuidedGenerationAttempt::MODE_FULL_GENERATION);
        }

        // Independent-review correction round 6 — the legacy (non-
        // template) AI draft generator now coordinates through the SAME
        // Website-level generation lease every other generation path
        // uses: an active generation refuses here with the identical
        // friendly, immediate GenerationInProgressException guided
        // generation produces, never a second, unguarded code path that
        // could interleave with a template-backed generation/rebuild or
        // with a Studio/wizard mutation (both of which now coordinate
        // through this exact same lease via runExclusive()).
        try {
            $leaseToken = $this->generationCoordinator->beginLease($website);
        } catch (GenerationInProgressException $e) {
            return redirect()->route('customer.workspaces.businesses.website.pages.index', [$workspaceUid, $businessUid])->with([
                'status' => 'error',
                'message' => $e->getMessage(),
            ]);
        }

        try {
            // The "no pages yet" precondition is re-checked HERE (inside
            // generateValidatedPages(), called only once the lease is
            // held) rather than merely trusting whatever was true before
            // beginLease() returned — every page/media mutation now
            // coordinates through this same lease (round 5's
            // runExclusive()), so this check is genuinely stable for the
            // rest of this lease's lifetime, not merely at the instant it
            // ran. The AI provider call inside generateValidatedPages()
            // stays entirely outside any database transaction, exactly
            // as this generator already documented.
            $pages = $this->aiGenerator->generateValidatedPages($website);

            if ($pages === null) {
                // Correction 6 / §11.4 — a paused allowance and a provider
                // outage are different facts and only one of them is worth
                // waiting for. Editing the website by hand is unaffected
                // either way.
                $message = $this->aiGenerator->lastRunWasPausedByBudget()
                    ? 'AI drafting is paused until ' . $this->aiGenerator->budgetResetsOnLabel() . '. You can keep editing your website.'
                    : 'AI generation is currently unavailable. Please try again later or add pages manually.';

                return redirect()->route('customer.workspaces.businesses.website.pages.index', [$workspaceUid, $businessUid])->with([
                    'status' => 'error',
                    'message' => $message,
                ]);
            }

            // The one canonical fenced commit: locks the Website row,
            // verifies THIS worker's lease token is still the one on the
            // row, and only then creates the entire page batch inside
            // that same transaction — an obsolete worker whose lease was
            // reclaimed in the meantime writes zero pages, and any
            // mid-batch failure rolls the whole batch back.
            $committed = $this->generationCoordinator->commitFencedLegacyDraft($website, $leaseToken, function (Website $locked) use ($pages) {
                foreach ($pages as $pageData) {
                    $this->draftPages->createPage($locked, $pageData);
                }
            });

            if (! $committed) {
                return redirect()->route('customer.workspaces.businesses.website.pages.index', [$workspaceUid, $businessUid])->with([
                    'status' => 'error',
                    'message' => 'This generation was superseded before it could finish. Please try again.',
                ]);
            }

            return redirect()->route('customer.workspaces.businesses.website.pages.index', [$workspaceUid, $businessUid])->with([
                'status' => 'success',
                'message' => 'Draft content generated. Review and edit before publishing.',
            ]);
        } finally {
            $this->generationCoordinator->release($website, $leaseToken);
        }
    }

    public function publish(string $workspaceUid, string $businessUid): RedirectResponse
    {
        $this->authorize('website');
        [, $business] = $this->resolveEntitledBusiness($workspaceUid, $businessUid);
        $website = $this->resolveWebsite($business);

        if ($demo = $this->demoGuard($workspaceUid, $businessUid)) {
            return $demo;
        }

        // Nothing to publish before the website is generated; say so
        // plainly instead of surfacing a raw validation exception.
        if (! $website->pages()->exists()) {
            $message = 'Your website has no pages yet. Create your website first, then publish.';

            return redirect()->route('customer.workspaces.businesses.website.show', [$workspaceUid, $businessUid])
                ->withErrors(['website' => $message])
                ->with(['status' => 'error', 'message' => $message]);
        }

        try {
            $this->publisher->publish($website, (int) Auth::id());
        } catch (\Illuminate\Validation\ValidationException $e) {
            // Say plainly what is missing — a refused publish is never a silent bounce.
            $messages = collect($e->errors())->flatten()->values();

            return redirect()->route('customer.workspaces.businesses.website.studio.show', [$workspaceUid, $businessUid])
                ->withErrors($e->errors())
                ->with([
                    'status' => 'error',
                    'message' => 'Your website can\'t be published yet. ' . $messages->take(4)->implode(' ') . ($messages->count() > 4 ? ' …and ' . ($messages->count() - 4) . ' more — see the checklist below.' : ''),
                ]);
        }

        return redirect()->route('customer.workspaces.businesses.website.show', [$workspaceUid, $businessUid])->with([
            'status' => 'success',
            'message' => 'Website published.',
        ]);
    }

    public function history(string $workspaceUid, string $businessUid): View|Factory|Application
    {
        $this->authorize('website');
        [, $business] = $this->resolveEntitledBusiness($workspaceUid, $businessUid);
        $website = $this->resolveWebsite($business);

        return view('customer.business.website.history', [
            'workspaceUid' => $workspaceUid,
            'businessUid' => $businessUid,
            'website' => $website,
            'revisions' => WebsiteRevision::where('website_id', $website->id)->orderByDesc('version_number')->get(),
        ]);
    }

    public function rollback(string $workspaceUid, string $businessUid, string $revisionUid): RedirectResponse
    {
        $this->authorize('website');
        [, $business] = $this->resolveEntitledBusiness($workspaceUid, $businessUid);
        $website = $this->resolveWebsite($business);

        if ($demo = $this->demoGuard($workspaceUid, $businessUid)) {
            return $demo;
        }

        $this->publisher->rollback($website, $revisionUid);

        return redirect()->route('customer.workspaces.businesses.website.history', [$workspaceUid, $businessUid])->with([
            'status' => 'success',
            'message' => 'Website rolled back.',
        ]);
    }

    /**
     * Website Generator + Local SEO Completion — "Rebuild website from
     * template" (task instruction). Shows which template is currently
     * selected, the choice of a new one, and states plainly that a
     * rebuild replaces every current DRAFT page while the site that is
     * actually live right now (if published) keeps serving completely
     * unaffected until the owner explicitly publishes the rebuilt draft.
     */
    public function rebuildForm(string $workspaceUid, string $businessUid): View|Factory|Application
    {
        $this->authorize('website');
        [, $business] = $this->resolveEntitledBusiness($workspaceUid, $businessUid);
        $website = $this->resolveWebsite($business);

        $previews = app(\App\Library\Website\Design\WebsiteTemplatePreviewRenderer::class);
        $templates = WebsiteTemplate::where('is_active', true)->get()
            ->sortBy(fn (WebsiteTemplate $candidate) => \App\Library\Website\Design\WebsiteDesigns::forTemplateKey($candidate->key)?->number ?? 99)
            ->values();

        return view('customer.business.website.rebuild', [
            'workspaceUid' => $workspaceUid,
            'businessUid' => $businessUid,
            'website' => $website,
            'templates' => $templates,
            'templateCards' => $templates->map(fn (WebsiteTemplate $template) => [
                'key' => $template->key,
                'design' => \App\Library\Website\Design\WebsiteDesigns::forTemplateKey($template->key),
                'current' => $website->template_key === $template->key,
                'html' => $previews->render($business, $website, $template),
            ])->all(),
            'currentPageCount' => $website->pages()->count(),
            'rebuildImpact' => $this->rebuildImpact($business, $website),
            'isPublished' => $website->published_revision_id !== null,
        ]);
    }

    /**
     * The progress screen shown right after a generation/rebuild is queued; it polls generationStatus().
     *
     * A FIRST build (mode=full_generation) renders the redesigned "building" / "draft ready" / failed screen from the
     * real outcome on the server, so a refresh or a reopened tab reconnects to the very same build. A rebuild keeps
     * its existing plain screen.
     */
    public function generationProgress(Request $request, string $workspaceUid, string $businessUid): View|Factory|Application
    {
        $this->authorize('website');
        [, $business] = $this->resolveEntitledBusiness($workspaceUid, $businessUid);
        $firstTime = (string) $request->query('mode') === WebsiteGuidedGenerationAttempt::MODE_FULL_GENERATION;
        $params = [$workspaceUid, $businessUid];

        $data = [
            'statusUrl' => route('customer.workspaces.businesses.website.generation.status', [$workspaceUid, $businessUid, 'since' => (int) $request->query('since', 0), 'mode' => (string) $request->query('mode', '')]),
            'pagesUrl' => route('customer.workspaces.businesses.website.pages.index', $params),
            // First-time wizard builds land on the preview, and a failure returns to the setup review to retry.
            'doneUrl' => $firstTime ? route('customer.workspaces.businesses.website.preview', $params) : route('customer.workspaces.businesses.website.pages.index', $params),
            'failUrl' => $firstTime ? route('customer.workspaces.businesses.website.setup.review', $params) : route('customer.workspaces.businesses.website.pages.index', $params),
            'firstBuild' => $firstTime,
        ];

        if (! $firstTime) {
            return view('customer.business.website.generation-progress', $data);
        }

        $website = $this->resolveWebsite($business);
        $outcome = $this->generationOutcome($website, $request);

        return view('customer.business.website.generation-progress', $data + [
            'state' => $outcome['state'],
            'outcomeMessage' => $outcome['message'] ?? null,
            'attemptUid' => $outcome['attempt_uid'] ?? '',
            'business' => $business,
            'website' => $website,
            'progressUrl' => $request->fullUrl(),
            'studioUrl' => route('customer.workspaces.businesses.website.studio.show', $params),
            'packagesUrl' => route('customer.workspaces.businesses.website.studio.show', [$workspaceUid, $businessUid, 'packages']),
            'domainsUrl' => route('customer.workspaces.businesses.website.domains.index', $params),
            'plannedPages' => $outcome['state'] === 'running' ? $this->plannedPageTitles($business, $website) : [],
            'draft' => $outcome['state'] === 'succeeded' ? app(\App\Library\Website\GuidedGeneration\FirstBuildDraftSummary::class)->forWebsite($website) : null,
            'draftPreviewUrl' => $outcome['state'] === 'succeeded' ? $this->draftPreviewUrl($website, $params) : null,
        ]);
    }

    /**
     * The real state of the queued run, read from the lease and the attempt row — never a guess. A stale lease is
     * recovered here (through the coordinator's own exclusive path), so a crashed worker shows as failed, not as
     * "still building" forever.
     */
    public function generationStatus(Request $request, string $workspaceUid, string $businessUid): \Illuminate\Http\JsonResponse
    {
        $this->authorize('website');
        [, $business] = $this->resolveEntitledBusiness($workspaceUid, $businessUid);
        $website = $this->resolveWebsite($business);

        $outcome = $this->generationOutcome($website, $request);

        return response()->json(array_filter($outcome, fn ($value) => $value !== null));
    }

    /**
     * Shared by the progress screen and its status poll so both always agree: running while a lease is held, otherwise the
     * newest attempt since the run began decides succeeded or failed.
     *
     * @return array{state: string, message?: string, attempt_uid?: string}
     */
    private function generationOutcome(Website $website, Request $request): array
    {
        $since = \Illuminate\Support\Carbon::createFromTimestamp(max(0, (int) $request->query('since', 0)));

        try {
            $this->generationCoordinator->runExclusive($website, fn () => null);
        } catch (GenerationInProgressException) {
            return ['state' => 'running'];
        }

        $attempt = WebsiteGuidedGenerationAttempt::where('website_id', $website->id)->where('created_at', '>=', $since)->orderByDesc('id')->first();

        if ($attempt !== null && $attempt->status === WebsiteGuidedGenerationAttempt::STATUS_SUCCEEDED) {
            $rebuilt = (string) $request->query('mode') === WebsiteGuidedGenerationAttempt::MODE_REBUILD && $website->published_revision_id !== null;

            return ['state' => 'succeeded', 'attempt_uid' => $attempt->uid, 'message' => $rebuilt
                ? 'Draft rebuilt with AI. Your currently published site is unaffected until you review and publish this draft.'
                : 'Draft content generated. Review and edit before publishing.'];
        }

        return ['state' => 'failed', 'message' => $attempt !== null && $attempt->failure_reason
            ? \App\Library\Website\GuidedGeneration\GenerationFailureMessage::forCustomer($attempt->failure_reason)
            : "We couldn't finish building your website this time. Your existing draft is unchanged — please try again."];
    }

    /** The exact draft that was just saved: its home page, by uid (the preview route renders the current draft only). */
    private function draftPreviewUrl(Website $website, array $params): string
    {
        $homeUid = $website->pages()->where('is_home', true)->value('uid');

        return $homeUid !== null
            ? route('customer.workspaces.businesses.website.preview', [...$params, $homeUid])
            : route('customer.workspaces.businesses.website.preview', $params);
    }

    /**
     * The page titles the first build is writing, from the same plan the Review screen showed — a plain read of the
     * owner's saved answers, no provider call. Never throws; an empty list just hides the panel.
     *
     * @return array<int, string>
     */
    private function plannedPageTitles(Business $business, Website $website): array
    {
        try {
            $response = \App\Models\QuestionnaireResponse::where('business_id', $business->id)->where('website_id', $website->id)->latest('id')->first();
            $template = WebsiteTemplate::where('key', $website->template_key)->first();

            if ($response === null || $template === null) {
                return [];
            }

            $plan = app(\App\Library\Website\Setup\WebsitePlanSummary::class)->forResponse($business, $website, $template, $response);

            return array_values(array_map(fn (array $page) => (string) $page['title'], $plan['included']));
        } catch (\Throwable $e) {
            report($e);

            return [];
        }
    }

    /**
     * What a full rebuild would do to the current draft's pages, from the same plan and the same preservation
     * policy the rebuild itself uses (an estimate for the current template; null when it cannot be worked out).
     *
     * @return ?array{rewrite: int, preserve: int, create: int, remove: int, blockers: array<int, string>, preserved_titles: array<int, string>}
     */
    private function rebuildImpact(Business $business, Website $website): ?array
    {
        try {
            $template = WebsiteTemplate::where('key', $website->template_key)->first();
            if ($template === null) {
                return null;
            }
            $completed = $this->latestCompletedSetupResponse($business);
            $plan = app(\App\Library\Website\WebsitePageStrategy::class)->withOwnerPages(WizardPresentationAnswers::ownerPages($completed))->buildPlan($business, $template, $website, WizardPresentationAnswers::customSection($completed), WizardPresentationAnswers::catalogSelection($completed), WizardPresentationAnswers::serviceAreas($completed));
            $report = app(\App\Library\Website\GuidedGeneration\DraftPageReconciler::class)->reconcile($website, $business, $plan);

            $summary = 'rewrite ' . count($report['rewrite']) . ', create ' . count($report['create']) . ', keep ' . count($report['preserve']) . ' untouched'
                . (count($report['remove']) > 0 ? ', replace ' . count($report['remove']) . ' starter page(s)' : '') . '.'
                . (count($report['preserve']) > 0 ? ' Kept as they are: ' . implode(', ', array_column($report['preserve'], 'title')) . '.' : '')
                . ($report['duplicate_intent'] !== [] ? ' Review: ' . implode('; ', array_map(fn ($d) => "the new /{$d['planned']} targets the same thing as your existing /{$d['existing']}", array_slice($report['duplicate_intent'], 0, 5))) . '. Nothing is deleted or redirected automatically.' : '');

            return [
                'summary' => $summary,
                'rewrite' => count($report['rewrite']),
                'preserve' => count($report['preserve']),
                'create' => count($report['create']),
                'remove' => count($report['remove']),
                'blockers' => $report['blockers'],
                'preserved_titles' => array_column($report['preserve'], 'title'),
                'duplicate_intent' => $report['duplicate_intent'],
            ];
        } catch (\Throwable) {
            return null;
        }
    }

    public function rebuild(Request $request, string $workspaceUid, string $businessUid): RedirectResponse
    {
        $this->authorize('website');
        [, $business] = $this->resolveEntitledBusiness($workspaceUid, $businessUid);
        $website = $this->resolveWebsite($business);

        if ($demo = $this->demoGuard($workspaceUid, $businessUid)) {
            return $demo;
        }

        $request->validate([
            'template_key' => 'required|string|max:40',
            // Explicit confirmation (task instruction, step 3) — never
            // inferred from merely visiting the page or clicking once.
            'confirm_rebuild' => 'accepted',
        ]);

        $template = WebsiteTemplate::where('key', $request->input('template_key'))
            ->where('is_active', true)
            ->first();

        if ($template === null) {
            throw ValidationException::withMessages(['template_key' => ['Choose one of the available templates.']]);
        }

        // Website V1 final — "change the look only": every page, word, photo
        // and price is kept; only the template's layout changes. No AI call,
        // nothing is regenerated, and the published site is untouched until
        // the owner publishes.
        if ($request->input('mode') === 'look_only') {
            try {
                $this->generationCoordinator->runExclusive($website, function (Website $locked) use ($template) {
                    $this->starterDrafts->changeTemplateKeepingPages($locked, $template);
                });
            } catch (GenerationInProgressException $e) {
                return redirect()->back()->with(['status' => 'error', 'message' => $e->getMessage()]);
            }

            return redirect()->route('customer.workspaces.businesses.website.show', [$workspaceUid, $businessUid])->with([
                'status' => 'success',
                'message' => 'Your website now uses the ' . $template->display_name . ' template. Preview it, then publish to update your live website.',
            ]);
        }

        // Acceptance-correction Blocker 1/4 — the customer-facing
        // "Rebuild website from template" action now goes through the
        // SAME guided AI runtime as full generation (fixed by this
        // correction to genuinely replace the draft, atomically, rather
        // than the earlier deterministic-only rebuild path).
        return $this->runGuidedGeneration($request, $workspaceUid, $businessUid, $business, $website, $template, WebsiteGuidedGenerationAttempt::MODE_REBUILD);
    }

    /**
     * Shared by generate() (full generation, resolving the Website's
     * OWN current template) and rebuild() (an explicitly chosen,
     * possibly different template) — both are, from the guided-generation
     * runtime's point of view, "replace this Website's entire draft with
     * a freshly AI-written batch for this template's deterministic page
     * plan," differing only in which WebsiteTemplate and user-facing
     * copy apply.
     *
     * Independent-review correction round 3 (item 11) — this is also the
     * "deliberate rebuild" the wizard's own post-generation presentation
     * edits (FAQ, custom section, gallery cover/order) require before
     * they take effect: resolving and passing through the SAME
     * customSection/customerFaq facts the wizard itself would ensures a
     * rebuild triggered from here genuinely picks up the current state
     * rather than silently reverting to whatever was true at the last
     * generation.
     *
     * Independent-review correction round 4 (item 1) — now coordinates
     * through the SAME Website-level generation lease wizard generation
     * uses (WebsiteGenerationCoordinator), instead of bypassing it
     * entirely: a wizard generation already in flight refuses a Studio-
     * originated one and vice versa. Also refuses outright while a setup
     * edit session is genuinely in progress (not merely completed) for
     * this Business — generating now would read the LATEST COMPLETED
     * response's facts, silently ignoring whatever FAQ/custom-section/
     * other answers the owner is mid-way through changing in that
     * still-open session.
     */
    private function runGuidedGeneration(Request $request, string $workspaceUid, string $businessUid, Business $business, Website $website, WebsiteTemplate $template, string $mode): RedirectResponse
    {
        $definition = $this->questionnaireResolver->resolveForBusiness($business);

        if ($definition !== null && QuestionnaireResponse::where('business_id', $business->id)
            ->where('questionnaire_definition_id', $definition->id)
            ->where('status', 'in_progress')
            ->exists()) {
            return redirect()->route('customer.workspaces.businesses.website.pages.index', [$workspaceUid, $businessUid])->with([
                'status' => 'error',
                'message' => 'Finish or cancel your in-progress setup edit before generating — generating now would not include the answers you are currently editing.',
            ]);
        }

        try {
            $leaseToken = $this->generationCoordinator->beginLease($website);
        } catch (\App\Library\Website\Setup\Exceptions\GenerationInProgressException $e) {
            return redirect()->route('customer.workspaces.businesses.website.pages.index', [$workspaceUid, $businessUid])->with([
                'status' => 'error',
                'message' => $e->getMessage(),
            ]);
        }

        try {
            // A fresh idempotency nonce per page render (the hidden form
            // field both the "Generate"/"Regenerate" button and the rebuild
            // confirmation form carry) — a genuine double submit of the SAME
            // rendered form carries the SAME nonce and converges to one
            // attempt; a later, deliberate resubmission after seeing a
            // failure gets a fresh nonce and is never permanently stuck
            // (acceptance-correction Blocker 6).
            $idempotencyKey = (string) $request->input('idempotency_key', (string) Str::uuid());

            $completedResponse = $this->latestCompletedSetupResponse($business);
            $customSection = WizardPresentationAnswers::customSection($completedResponse);
            $customerFaq = WizardPresentationAnswers::customerFaq($completedResponse);

            // The run happens on the queue, never inside this request (a slow provider call used to outlive the web
            // server's timeout and surface as a 504). The lease taken above travels with the job as its fencing token
            // and the job releases it; this request returns immediately to a screen that polls the real outcome.
            $startedAt = now()->subSecond()->getTimestamp();

            \App\Jobs\Website\RunGuidedWebsiteGenerationJob::dispatch(
                (int) $website->id, (int) $business->id, (string) $template->key, (int) Auth::id(), $idempotencyKey, $mode, $leaseToken,
                $customSection, $customerFaq, WizardPresentationAnswers::catalogSelection($completedResponse), WizardPresentationAnswers::serviceAreas($completedResponse),
                // An ESTABLISHED site (published, released or generated before) with no completed guided setup — a migrated or older
                // site rebuilt from Studio — still gets the deterministic Photo Booth composition from its canonical records. A first
                // generation keeps the AI-written path, exactly as before.
                WizardPresentationAnswers::blueprintContext($completedResponse)
                    ?? ($completedResponse === null && app(\App\Library\Website\GuidedGeneration\DraftPageReconciler::class)->isEstablished($website) ? WizardPresentationAnswers::canonicalBlueprintContext($business) : null),
            );
        } catch (\Throwable $e) {
            // Nothing was queued (or queuing failed): the lease must not stay held for a job that will never run.
            $this->generationCoordinator->release($website, $leaseToken);
            report($e);

            return redirect()->route('customer.workspaces.businesses.website.pages.index', [$workspaceUid, $businessUid])->with([
                'status' => 'error',
                'message' => "We couldn't start building your website. Your draft is unchanged — please try again.",
            ]);
        }

        return redirect()->route('customer.workspaces.businesses.website.generation.progress', [$workspaceUid, $businessUid, 'since' => $startedAt, 'mode' => $mode]);
    }

    public function storeAsset(StoreWebsiteAssetRequest $request, string $workspaceUid, string $businessUid): RedirectResponse
    {
        $this->authorize('website');
        [, $business] = $this->resolveEntitledBusiness($workspaceUid, $businessUid);
        $website = $this->resolveWebsite($business);

        if ($demo = $this->demoGuard($workspaceUid, $businessUid)) {
            return $demo;
        }

        // Independent-review correction round 5 (item 1) — the check and
        // the mutation now share ONE Website row lock across ONE
        // transaction (WebsiteGenerationCoordinator::runExclusive()),
        // never a check that is released before this upload runs. A
        // generation that acquires the lease cannot do so inside this
        // call's own critical section; a lease already held means this
        // call never reaches uploadService::store() at all.
        $createdPath = null;

        try {
            $this->generationCoordinator->runExclusive($website, function () use ($website, $request, &$createdPath) {
                $asset = $this->assetUploads->store($website, $request->file('image'), $request->input('alt_text'));
                $createdPath = $asset->path;
            });
        } catch (GenerationInProgressException $e) {
            return redirect()->back()->with(['status' => 'error', 'message' => $e->getMessage()]);
        } catch (\Throwable $e) {
            $this->deleteOrphanedAssetFiles([$createdPath]);

            throw $e;
        }

        return redirect()->back()->with([
            'status' => 'success',
            'message' => 'Asset uploaded.',
        ]);
    }

    public function destroyAsset(string $workspaceUid, string $businessUid, string $assetUid): RedirectResponse
    {
        $this->authorize('website');
        [, $business] = $this->resolveEntitledBusiness($workspaceUid, $businessUid);
        $website = $this->resolveWebsite($business);

        $asset = $website->assets()->where('uid', $assetUid)->first();
        abort_unless($asset !== null, 404);

        if ($demo = $this->demoGuard($workspaceUid, $businessUid)) {
            return $demo;
        }

        try {
            $this->generationCoordinator->runExclusive($website, function () use ($website, $asset) {
                $this->assetUploads->delete($website, $asset);
            });
        } catch (GenerationInProgressException $e) {
            return redirect()->back()->with(['status' => 'error', 'message' => $e->getMessage()]);
        }

        return redirect()->back()->with([
            'status' => 'success',
            'message' => 'Asset deleted.',
        ]);
    }

    /**
     * Independent-review correction round 5 (item 1) — mirrors
     * WebsiteWizardController's own helper of the same name exactly: a
     * stored file must never survive a later failure elsewhere in the
     * SAME outer transaction (WebsiteGenerationCoordinator::
     * runExclusive() is the outermost transaction for storeAsset(), not
     * merely WebsiteAssetUploadService::store()'s own unwrapped write).
     *
     * @param  array<int, ?string>  $paths
     */
    private function deleteOrphanedAssetFiles(array $paths): void
    {
        foreach ($paths as $path) {
            if ($path === null) {
                continue;
            }

            $fullPath = public_path($path);

            if (is_file($fullPath)) {
                @unlink($fullPath);
            }
        }
    }

    /**
     * The Website-area photo library: upload real photos (independent of
     * any page — an upload here never attaches to a page by itself, so a
     * photo stays freely deletable until explicitly selected below), then
     * select which ones belong in the Gallery page.
     */
    public function photos(string $workspaceUid, string $businessUid): View|Factory|Application
    {
        $this->authorize('website');
        [, $business] = $this->resolveEntitledBusiness($workspaceUid, $businessUid);
        $website = $this->resolveWebsite($business);

        $galleryPage = $website->pages()->where('slug', 'gallery')->first();
        $gallerySection = $galleryPage !== null
            ? collect($galleryPage->sections ?? [])->firstWhere('type', 'gallery')
            : null;

        return view('customer.business.website.photos', [
            'workspaceUid' => $workspaceUid,
            'businessUid' => $businessUid,
            'website' => $website,
            'assets' => $website->assets()->latest()->get(),
            'galleryPage' => $galleryPage,
            'selectedUids' => collect($gallerySection['data']['items'] ?? [])->pluck('image')->all(),
        ]);
    }

    /**
     * Reuses the SAME photos already selected onto the Gallery page —
     * never a second selection UI, and never a photo the owner has not
     * already chosen — onto any other page of this Website (typically
     * the Photo Booth Services or Packages page). Idempotent: replaces
     * an existing `gallery` section on the target page in place, or
     * appends one, leaving every other section on that page untouched,
     * mirroring storeGallery()'s own upsert exactly.
     */
    public function copyGalleryPhotosToPage(string $workspaceUid, string $businessUid, string $pageUid): RedirectResponse
    {
        $this->authorize('website');
        [, $business] = $this->resolveEntitledBusiness($workspaceUid, $businessUid);
        $website = $this->resolveWebsite($business);
        $page = $this->resolvePage($website, $pageUid);

        if ($demo = $this->demoGuard($workspaceUid, $businessUid)) {
            return $demo;
        }

        // Independent-review correction round 5 (item 1) — this endpoint
        // previously had NO lease guard at all, despite directly
        // mutating draft page content (exactly the state a generation/
        // rebuild replaces wholesale). Re-reads the gallery page/section
        // under the SAME Website lock the write happens under, since a
        // stale pre-lock read could otherwise describe a gallery that a
        // concurrent mutation has since changed.
        try {
            $hadPhotos = $this->generationCoordinator->runExclusive($website, function () use ($website, $page) {
                $galleryPage = $website->pages()->where('slug', 'gallery')->first();
                $gallerySection = $galleryPage !== null
                    ? collect($galleryPage->sections ?? [])->firstWhere('type', 'gallery')
                    : null;
                $items = $gallerySection['data']['items'] ?? [];

                if (empty($items)) {
                    return false;
                }

                $newSection = ['type' => 'gallery', 'data' => [
                    'heading' => $gallerySection['data']['heading'] ?? 'Photos',
                    'items' => $items,
                ]];

                $locked = $this->resolvePage($website, $page->uid);
                $sections = collect($locked->sections ?? []);
                $index = $sections->search(fn ($section) => ($section['type'] ?? null) === 'gallery');
                $index === false ? $sections->push($newSection) : $sections->put($index, $newSection);

                $this->draftPages->updatePage($website, $locked, [
                    'title' => $locked->title,
                    'slug' => $locked->slug,
                    'is_home' => $locked->is_home,
                    'sections' => $sections->values()->all(),
                    'seo_title' => $locked->seo_title,
                    'meta_description' => $locked->meta_description,
                    'noindex' => $locked->noindex,
                ]);

                return true;
            });
        } catch (GenerationInProgressException $e) {
            return redirect()->back()->with(['status' => 'error', 'message' => $e->getMessage()]);
        }

        if (! $hadPhotos) {
            return redirect()->back()->with([
                'status' => 'error',
                'message' => 'Select photos for your Gallery page first, then reuse them here.',
            ]);
        }

        return redirect()->route('customer.workspaces.businesses.website.pages.edit', [$workspaceUid, $businessUid, $page->uid])->with([
            'status' => 'success',
            'message' => 'Gallery photos added to this page.',
        ]);
    }

    /**
     * Creates the Gallery page the first time, or updates only its
     * `gallery` section thereafter — every other section already on that
     * page (if the owner added any) is left untouched. Every uid must
     * belong to this Website's own assets; a photo never enters a page
     * merely because it exists.
     */
    public function storeGallery(Request $request, string $workspaceUid, string $businessUid): RedirectResponse
    {
        $this->authorize('website');
        [, $business] = $this->resolveEntitledBusiness($workspaceUid, $businessUid);
        $website = $this->resolveWebsite($business);

        if ($demo = $this->demoGuard($workspaceUid, $businessUid)) {
            return $demo;
        }

        $validated = validator($request->all(), [
            'asset_uids' => 'required|array|min:1|max:24',
            'asset_uids.*' => 'string',
        ])->validate();

        // Independent-review correction round 5 (item 1) — the ownership
        // re-check and the page write both happen under the SAME Website
        // lock, inside the SAME transaction, via runExclusive(): never a
        // released pre-check followed by an unguarded mutation.
        try {
            $message = $this->generationCoordinator->runExclusive($website, function () use ($website, $validated) {
                $selectedUids = collect($validated['asset_uids'])->unique()->values();
                $ownedCount = $website->assets()->whereIn('uid', $selectedUids)->count();

                if ($ownedCount !== $selectedUids->count()) {
                    throw ValidationException::withMessages([
                        'asset_uids' => ['One or more selected photos could not be found.'],
                    ]);
                }

                $gallerySection = ['type' => 'gallery', 'data' => [
                    'heading' => 'Gallery',
                    'items' => $selectedUids->map(fn ($uid) => ['image' => $uid])->all(),
                ]];

                $existing = $website->pages()->where('slug', 'gallery')->first();

                if ($existing === null) {
                    $this->draftPages->createPage($website, [
                        'title' => 'Gallery',
                        'slug' => 'gallery',
                        'is_home' => false,
                        'sections' => [$gallerySection],
                        'noindex' => true,
                    ]);

                    return 'Gallery page created with your selected photos.';
                }

                $sections = collect($existing->sections ?? []);
                $index = $sections->search(fn ($section) => ($section['type'] ?? null) === 'gallery');
                $index === false ? $sections->push($gallerySection) : $sections->put($index, $gallerySection);

                $this->draftPages->updatePage($website, $existing, [
                    'title' => $existing->title,
                    'slug' => $existing->slug,
                    'is_home' => $existing->is_home,
                    'sections' => $sections->values()->all(),
                    'seo_title' => $existing->seo_title,
                    'meta_description' => $existing->meta_description,
                    'noindex' => $existing->noindex,
                ]);

                return 'Gallery page updated with your selected photos.';
            });
        } catch (GenerationInProgressException $e) {
            return redirect()->back()->with(['status' => 'error', 'message' => $e->getMessage()]);
        }

        return redirect()->route('customer.workspaces.businesses.website.photos.index', [$workspaceUid, $businessUid])->with([
            'status' => 'success',
            'message' => $message,
        ]);
    }

    /**
     * @return array<int, array{0: \App\Models\Workspace, 1: Business}>
     */
    private function accessibleBusinesses(): array
    {
        $userId = (int) Auth::id();
        $accessible = [];

        foreach ($this->workspaceRepository->allForUser($userId) as $workspace) {
            foreach ($this->workspaceRepository->businessesForWorkspace($workspace) as $business) {
                if ($this->workspaceManager->userCanAccessBusiness($userId, $business)) {
                    $accessible[] = [$workspace, $business];
                }
            }
        }

        return $accessible;
    }

    /**
     * Contract §2.2/§26.2 — the mandatory per-request resolution chain,
     * mirroring Business\AutomationsController::resolveEntitledBusiness()
     * exactly: Workspace by UID -> Business inside that Workspace ->
     * userCanAccessBusiness() -> fresh, always-recomputed entitlement
     * decision for PlatformFeature::WebsiteGeneration.
     *
     * @return array{0: \App\Models\Workspace, 1: Business}
     */
    private function resolveEntitledBusiness(string $workspaceUid, string $businessUid): array
    {
        return $this->resolveEntitledBusinessTenancy($workspaceUid, $businessUid, PlatformFeature::WebsiteGeneration->value);
    }

    /**
     * Contract §2.3/§4 — the Website resolved scoped to the
     * already-resolved Business. A Business with no Website yet 404s
     * here (every action except show()/setup()/store() requires one to
     * already exist).
     */
    private function resolveWebsite(Business $business): Website
    {
        $website = Website::where('business_id', $business->id)->first();

        abort_unless($website !== null, 404);

        return $website;
    }

    /**
     * Independent-review correction round 3 (item 11) — the same
     * completed setup response WebsiteWizardController::editSetupAnswers()
     * would reopen, resolved here read-only so a rebuild triggered from
     * this controller (Studio's "Regenerate with AI"/rebuild-form
     * actions) picks up the SAME custom-section/FAQ facts the wizard
     * itself would. A Business with no resolvable niche questionnaire,
     * or no completed response yet, has nothing to resolve — null is a
     * normal, silent no-op for WizardPresentationAnswers' own callers.
     */
    private function latestCompletedSetupResponse(Business $business): ?QuestionnaireResponse
    {
        $definition = $this->questionnaireResolver->resolveForBusiness($business);

        if ($definition === null) {
            return null;
        }

        return QuestionnaireResponse::where('business_id', $business->id)
            ->where('questionnaire_definition_id', $definition->id)
            ->where('status', 'completed')
            ->latest('id')
            ->first();
    }

    private function resolvePage(Website $website, string $pageUid): WebsitePage
    {
        $page = $website->pages()->where('uid', $pageUid)->first();

        abort_unless($page !== null, 404);

        return $page;
    }

    private function pageAttributesFromRequest(Request $request): array
    {
        $sections = $request->input('sections');

        if (is_string($sections)) {
            $decoded = json_decode($sections, true);
            $sections = is_array($decoded) ? $decoded : [];
        }

        return [
            'title' => $request->input('title'),
            'slug' => $request->input('slug'),
            'is_home' => $request->boolean('is_home'),
            'sections' => $sections ?? [],
            'seo_title' => $request->input('seo_title'),
            'meta_description' => $request->input('meta_description'),
            'noindex' => $request->boolean('noindex'),
        ];
    }

    private function demoGuard(string $workspaceUid, string $businessUid): ?RedirectResponse
    {
        if (config('app.stage') !== 'demo') {
            return null;
        }

        return redirect()->route('customer.workspaces.businesses.website.show', [$workspaceUid, $businessUid])->with([
            'status' => 'error',
            'message' => 'Sorry! This option is not available in demo mode',
        ]);
    }
}
