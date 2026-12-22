<?php

namespace App\Library\Navigation;

use App\Http\Controllers\Customer\Business\CrmOpportunitiesController;
use App\Library\Ads\AdsFeatureAccess;
use App\Library\Support\RequestScopedCache;
use App\Library\ViewAs\ViewAsRouteClassification;
use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;

/**
 * The context-aware, authorization-driven customer menu (contract §8.2,
 * §8.3, §8.4, §8.6). Replaces the static customer branch of
 * Helper::menuData() for RENDERING; the legacy array is retained only as
 * data for its remaining consumers and is no longer rendered to customers.
 *
 * Rules enforced by construction:
 *  - an entry exists only when its route is registered (T-NAV-3);
 *  - an entry exists only when the actor holds a permission that reaches
 *    it, using the same Gate the routes enforce (T-NAV-2); visibility is
 *    never the authorization boundary (S-3);
 *  - Business-scoped entries carry the SELECTED Workspace/Business uids,
 *    so no link ever guesses across Workspaces;
 *  - the active state is derived from the current route NAME and the
 *    resolved frame, never from the URL's leading segment (§8.5, T-CTX-5);
 *  - the Account frame and the Business frame never share entries.
 */
final class CustomerMenuBuilder
{
    private const CONTACT_PERMISSIONS = [
        'view_contact_group', 'create_contact_group', 'update_contact_group', 'delete_contact_group',
        'view_contact', 'create_contact', 'update_contact', 'delete_contact',
    ];

    private const BLACKLIST_PERMISSIONS = ['view_blacklist', 'create_blacklist', 'update_blacklist', 'delete_blacklist'];

    /**
     * The screens a Business's Settings hub leads to. The single Settings
     * entry is active on the hub and on every one of them.
     */
    private const BUSINESS_SETTINGS_ROUTES = [
        'customer.workspaces.businesses.settings.',
        'customer.business.',
        'customer.workspaces.businesses.locations.',
        'customer.workspaces.businesses.services.',
        'customer.workspaces.businesses.text-messaging.',
        'customer.workspaces.businesses.usage-billing.',
        'customer.workspaces.plan.',
        'customer.workspaces.team.',
        // Account-billing navigation fix (review correction) — "Your agency
        // plan" is offered from the Business frame's Settings hub too
        // (businessSettingsSections()); the top-level "Settings" sidebar
        // entry must stay active while its own page is open.
        'customer.workspaces.agency-plan.',
    ];

    /** The screens an account's Settings hub leads to (see BUSINESS_SETTINGS_ROUTES). */
    private const ACCOUNT_SETTINGS_ROUTES = [
        'customer.workspaces.settings.',
        'customer.workspaces.plan.',
        'customer.workspaces.team.',
        'customer.blacklists.',
        'customer.channels.',
        'customer.senderid.',
        'customer.numbers.',
        'customer.keywords.',
        // Account-billing navigation fix (review correction) — the Agency's
        // own SaaS surfaces (Stripe account, Resale plans, Agency revenue)
        // and the client's "Your agency plan", both offered from
        // accountSettingsSections(); the top-level "Settings" sidebar entry
        // must stay active while any of their own pages is open.
        'customer.workspaces.agency.saas.',
        'customer.workspaces.agency.white-label.',
        'customer.workspaces.agency.site.',
        'customer.workspaces.agency-plan.',
    ];

    /**
     * One plain sentence per Settings hub module, keyed like the module.
     */
    public const SETTINGS_DESCRIPTIONS = [
        'business-details' => 'Name, contact details and what the business does.',
        'locations' => 'Addresses and the areas this business serves.',
        'services' => 'What this business offers, and which service comes first.',
        'custom-fields' => 'The extra details you keep about contacts, like event date or venue.',
        'snippets' => 'Messages you write once and use in Conversations and Automations.',
        'text-messaging' => 'This business’s number and whether texting is ready.',
        'email' => 'The mailbox this business sends and receives email from.',
        'payment-processing' => 'Connect the Stripe account that collects payments from your own clients.',
        'usage-billing' => 'Balance, top-ups, payment method and spending limits.',
        'plan' => 'What your plan includes and your subscription.',
        'team' => 'Who can work here, their role and what they can open.',
        // Clients are listed, invited and billed from Clients (each client's own page), not from this page.
        'account-details' => 'Your agency account\'s name, status and the features included in its plan.',
        'blocked-numbers' => 'Numbers that are never messaged.',
        'messaging-provider' => 'Connect your own messaging provider.',
        'sender-ids' => 'Sender names used on outgoing messages.',
        'numbers' => 'Phone numbers on this account.',
        'keywords' => 'Words people can text in to reach you.',
        'phone-messaging' => 'How your agency sends texts: connect your own Telnyx account, or get a number through us.',
        'agency-stripe' => 'The Stripe account that receives your clients\' subscription payments.',
        'agency-saas-plans' => 'The plans you resell to your clients, and their prices.',
        'agency-saas-revenue' => 'What your resold plans have earned.',
        'agency-white-label' => 'The name, logo and colour your clients see instead of the platform\'s.',
        'agency-plan' => 'The plan your agency bills you for — separate from your own subscription and Business billing.',
    ];

    /**
     * Slice 2A §6.2 — the Business-scoped features that gate a menu entry.
     *
     * Deliberately short. `crm` is listed for the Opportunities entry — the
     * CRM sales board, which its HTTP boundary gates on `crm` — but Contacts
     * is still NOT gated on it: whether any tier's catalog genuinely excludes
     * CRM cannot be established from code, and hiding Contacts from a tier
     * that pays for it is a worse failure than showing it to one that does not.
     * `conversations` IS gated since Slice 2B (§16): Inbox now lives on the
     * Business-scoped conversations route, so there is always a Business to
     * evaluate it against. It has to be listed here, not only checked below —
     * the snapshot answers only what it was asked, and MenuEntitlements fails
     * closed on anything else, so an unlisted key would hide Inbox for
     * everyone. The query cost does not change: every read is bulk.
     */
    public const ENTITLEMENT_GATED_FEATURES = [
        'automations',
        'website_generation',
        'google_business_profile_module',
        'conversations',
        'crm',
        // Calendar (Contract 15 §3.3/§12.D). This list is NAV gating only and is
        // never the security gate: every Calendar route independently carries
        // the entitlement decision (§6). Omitting the key here would hide the
        // entry forever once the feature is entitled.
        'calendar',
        // Forms (Forms V1). Same reason as every entry here: entitled() answers
        // from the bulk snapshot, which fails closed on any key not listed, so
        // an unlisted `forms` would hide the Forms entry for every account
        // forever. Nav gating only — every Forms route independently carries
        // tenancy, the `forms` capability and the entitlement decision.
        'forms',
        // Packages & Products (Contract 16 §12.E). Omitting this line would
        // not merely fall back to a slower query: entitled() answers from the
        // bulk snapshot, which fails closed on any key not listed here, so an
        // unlisted key would silently hide the entry for every account forever.
        'packages_products',
        // Not a menu entry: AI-3's Business Home "What we notice" line reads
        // this answer from the same one bulk snapshot, so checking it costs
        // the page no entitlement query of its own (§16).
        'ai_coo_basic',
        // Payments & Contracts (Contract 17 §12.G). Omitting this line would
        // not merely fall back to a slower query: entitled() answers from the
        // bulk snapshot, which fails closed on any key not listed here, so an
        // unlisted key would silently hide the entry forever even once the
        // feature is Available (the exact lesson Contract 16 §18.E already
        // recorded).
        'payments_contracts',
        // SEO (Contract 18 §14.2, Sub-slice H). Two independent decisions:
        // seo_basic_visibility gates the SEO entry itself, its Overview and
        // Search keywords children (Core+); seo_module additionally gates
        // the Website SEO audit, Citations and Reviews children (Growth+).
        // Same lesson as every entry above — omitting either key here would
        // fail closed and silently hide the entry, even once Available.
        'seo_basic_visibility',
        'seo_module',
        // Reused by Growth Home keyword activation from this same query-free snapshot.
        'seo_rank_tracking',
        // Google Ads (Google Ads Module V1, contract 23 §7). Two independent
        // decisions: ads_basic_visibility gates the Ads entry itself, its
        // Overview and Settings (Core+); google_ads_module additionally gates
        // Campaigns, Keywords, Search terms, Leads & conversions, Budget and
        // Recommendations (Growth+). Same lesson as every entry above —
        // omitting either key would fail closed and silently hide the entry.
        // Nav gating only: every Ads route carries its own entitlement decision.
        'ads_basic_visibility',
        'google_ads_module',
        // Meta Ads V1 (contract 24 §8, M10): the provider-neutral full-module key
        // and its second legacy synonym. AdsFeatureAccess::gatedFeatureKeys()
        // must stay a subset of this list (pinned by AdsFeatureAccessTest).
        'ads_module',
        'meta_ads_module',
    ];

    /**
     * The decisions EntitlementManager already made for this request. Never
     * a policy of its own — see MenuEntitlements.
     */
    private MenuEntitlements $entitlements;

    /**
     * While a View-as-client session is active only entries whose route is
     * reachable inside the viewed Business are rendered (Correction Round 1):
     * the same closed classification the middleware enforces.
     */
    private bool $viewingAsClient = false;

    public function __construct(
        private readonly ViewAsRouteClassification $viewAsRoutes,
        private readonly \App\Repositories\Contracts\AgencyClientWorkspaceRelationshipRepository $agencyClientRelationshipRepository,
        private readonly RequestScopedCache $requestCache,
    ) {
    }

    /**
     * Correction — whether an ACTIVE Agency relationship currently manages
     * this Workspace, for "Your agency plan"'s own gate. There is no tier
     * shortcut for this: AgencyClientRelationshipManager::establish() checks
     * the Agency's own eligibility and an active relationship, but never
     * requires the Client Workspace itself to carry no plan tier, so a
     * tiered (Core/Growth) Client Workspace can be a perfectly genuine
     * Agency-managed client — an earlier version of this fix wrongly
     * assumed tier === null and hid the link for one.
     *
     * Memoized per REQUEST (RequestScopedCache, the same mechanism
     * CustomerShellComposer's own menu-entitlement snapshot already uses):
     * accountFrame()/businessFrame() (every page, to decide whether
     * "Settings" has anything to link to) and the real Settings hub
     * (settingsSections(), when that hub page is actually open) can both
     * ask this in the SAME request, and this keeps that at one query
     * rather than two — never a claim that the query is skipped for an
     * ordinary Workspace, which review correctly rejected as unsafe.
     */
    private function agencyManagesClientWorkspace(int $workspaceId): bool
    {
        // Agency V1 completion — the same request-scoped read the signed-in
        // client chrome (ClientWorkspaceBrandResolver) needs, so a page that
        // renders both asks the database once. The row (or null) is cached;
        // this method only reports whether one exists.
        return $this->requestCache->remember(
            \App\Library\Support\RequestScopedCache::ACTIVE_AGENCY_RELATIONSHIP_PREFIX . $workspaceId,
            fn () => $this->agencyClientRelationshipRepository->findActiveForClientWorkspace($workspaceId),
        ) !== null;
    }

    /**
     * @return array<int, MenuItem>
     */
    public function build(CustomerContext $context, User $user, ?MenuEntitlements $entitlements = null): array
    {
        $current = (string) Route::currentRouteName();
        $this->viewingAsClient = $context->isViewingAsClient();

        // Fail closed. A caller that forgets the snapshot loses the
        // entitlement-gated entries rather than showing them to everyone —
        // the opposite default would make §6.1 unenforceable by accident.
        $this->entitlements = $entitlements ?? MenuEntitlements::none();

        if ($context->hasAgencyShell()) {
            return $this->agencyShell($context, $user, $current);
        }

        return $context->isBusinessFrame()
            ? $this->businessFrame($context, $user, $current)
            : $this->accountFrame($context, $user, $current);
    }

    /**
     * Contract §8.2 — the default Core/Growth experience, and the frame an
     * Agency actor enters after choosing a client account.
     *
     * @return array<int, MenuItem>
     */
    private function businessFrame(CustomerContext $context, User $user, string $current): array
    {
        $scoped = [$context->selectedWorkspace?->uid, $context->selectedBusiness?->uid];

        // Results is not a top-level Business entry (V1 Master Product Blueprint §7): Home's
        // "See details" opens it, and it keeps Home lit while the owner is there. Its routes,
        // controller and permission (`view_reports`) are unchanged.
        $items = [$this->item($user, 'home', 'Home', 'home', ['access_backend'], 'user.home', [], $current, ['user.home', 'customer.workspaces.businesses.growth.', 'customer.workspaces.businesses.analytics.', 'customer.analytics.'])];

        $items = array_merge($items, $this->businessModuleItems($user, $scoped, $current));

        // Settings — ONE destination (owner decision). Nothing expands under it
        // in the sidebar: it opens the Settings hub, a page of cards for the
        // configuration a Business does not need day to day, each linking to
        // its own screen. The entry stays active on every one of those screens.
        if ($this->businessSettingsSections($context, $user, $current) !== []) {
            $items[] = $this->businessSettingsItem($context, $user, $scoped, $current, 'Settings');
        }

        return array_values(array_filter($items));
    }

    /**
     * The Business modules, in order, WITHOUT Home and Settings — the single
     * definition both the plain Business frame and the Agency shell's own-
     * Business group render, so the two can never drift (and the entitlement
     * gates are the same ones).
     *
     * @param  array<int, string|null>  $scoped  [workspaceUid, businessUid]
     * @return array<int, MenuItem|null>
     */
    private function businessModuleItems(User $user, array $scoped, string $current): array
    {
        $items = [];

        // No separate Advisor entry (owner decision): the Business Home already
        // carries the next best move and the way into its recommendations, and
        // customer-facing Opportunities belong to the CRM sales module. Two
        // primary modules for one idea would confuse. The Advisor's routes,
        // pages and Home links are untouched — only the sidebar entry went.

        // Opportunities — the CRM sales board of the selected Business
        // (App\Library\Crm; NOT the AI COO Advisor, which has no sidebar entry).
        // Business frame only: an Agency reaches it after choosing a client
        // Business. Offered exactly when the CRM boundary would let the actor
        // in — the `crm` entitlement and the board's own read permission.
        $items[] = $this->entitled('crm', $this->item($user, 'opportunities', 'Opportunities', 'kanban', [CrmOpportunitiesController::VIEW_PERMISSION], 'customer.workspaces.businesses.crm.board', $scoped, $current, [
            'customer.workspaces.businesses.crm.',
        ]));

        // Contacts opens the people first ("All contacts"); groups are its
        // secondary tab and keep the entry active too.
        $items[] = $this->item($user, 'contacts', 'Contacts', 'users', self::CONTACT_PERMISSIONS, 'customer.workspaces.businesses.people.index', $scoped, $current, [
            'customer.workspaces.businesses.people.', 'customer.workspaces.businesses.contacts.', 'customer.workspaces.businesses.contact.', 'customer.contacts.', 'customer.contact.',
        ]);

        // Conversations — ONE destination, the selected Business's own
        // conversations (owner decision: no "Messages → Inbox" group around a
        // single child). Shown only when that Business is entitled to
        // Conversations (Slice 2B §16). The legacy outbound surfaces (Send,
        // Campaigns) are not a local-business workflow and are not offered;
        // their routes stay registered. Agency outbound prospecting lives in
        // the Agency account frame (Prospecting), never in a client Business.
        $items[] = $this->entitled('conversations', $this->item($user, 'conversations', 'Conversations', 'message-square', ['chat_box'], 'customer.workspaces.businesses.conversations.index', $scoped, $current, [
            'customer.workspaces.businesses.conversations.',
        ]));

        // Calendar — the authenticated day/week schedule (Contract 15 §12.D). Offered
        // only when the Business is entitled to it; while PlatformFeature::Calendar is
        // Planned that answer is always no, so the entry is absent. The route behind it
        // is separately gated and would 404 regardless of what the menu shows.
        $items[] = $this->entitled('calendar', $this->item($user, 'calendar', 'Calendar', 'calendar', ['access_backend'], 'customer.workspaces.businesses.calendar.index', $scoped, $current, [
            'customer.workspaces.businesses.calendar.',
        ]));

        $items[] = $this->entitled('automations', $this->item($user, 'automations', 'Automations', 'cpu', ['automations'], 'customer.workspaces.businesses.automations.workflows.index', $scoped, $current, [
            'customer.workspaces.businesses.automations.', 'customer.automations.',
        ]));

        // Newsletters shares the Automations permission, entitlement and per-member visibility.
        $items[] = $this->entitled('automations', $this->item($user, 'newsletters', 'Newsletters', 'mail', ['automations'], 'customer.workspaces.businesses.newsletters.index', $scoped, $current, [
            'customer.workspaces.businesses.newsletters.',
        ]));

        $items[] = $this->entitled('website_generation', $this->item($user, 'website', 'Website', 'globe', ['website'], 'customer.workspaces.businesses.website.show', $scoped, $current, [
            'customer.workspaces.businesses.website.', 'customer.website.',
        ]));

        // SEO — one parent entry, folding in the existing "Get found" (GBP)
        // page (Contract 18 §14.2, Sub-slice H). The GBP entry is REMOVED as
        // a standalone top-level item and re-offered as this group's child,
        // at the same route/URL it always had (§8.7 of the contract: "GBP
        // routes keep their names and URLs"). Each child is independently
        // entitled — the parent showing is never proof a given child does.
        $items[] = $this->seoMenuItem($user, $scoped, $current);
        // Ads — one parent entry directly after SEO (Google Ads Module V1).
        $items[] = $this->adsMenuItem($user, $scoped, $current);

        // Forms — the standalone Forms / Questionnaires product (Forms V1). Its
        // own top-level entry, independent of whether the Business uses the
        // Website module: offered exactly when the `forms` capability (item())
        // and the Forms entitlement (entitled()) both let the actor in.
        // Visibility is NEVER authorization — every Forms route independently
        // re-runs the full chain, so this entry changes nothing about what a
        // request can do.
        $items[] = $this->entitled('forms', $this->item($user, 'forms', 'Forms', 'clipboard', ['forms'], 'customer.workspaces.businesses.forms.index', $scoped, $current, [
            'customer.workspaces.businesses.forms.',
        ]));

        // Packages & Products — the Business-wide catalog (Contract 16 §12.E).
        // Offered exactly when the catalog boundary would let the actor in on
        // the first two gates: the `packages_products` capability (item()) and
        // the entitlement (entitled()). Visibility is NEVER authorization —
        // every catalog route re-runs the full §6 chain itself, so hiding or
        // showing this entry changes nothing about what a request can do.
        $items[] = $this->entitled('packages_products', $this->item($user, 'packages_products', 'Packages & Products', 'package', ['packages_products'], 'customer.workspaces.businesses.catalog.index', $scoped, $current, [
            'customer.workspaces.businesses.catalog.',
        ]));
        // Payments & Contracts — proposals, contracts and invoices (Contract
        // 17 §12.G). Same shape as Packages & Products immediately above:
        // offered exactly when the single `payments_contracts` capability
        // (item()) and the matching entitlement (entitled()) both let the
        // actor in. Visibility is NEVER authorization — every documents route
        // independently re-runs the full §6.1 chain, so this entry changes
        // nothing about what a request can do; while the feature is Planned,
        // entitled() always answers false and the entry is absent.
        $items[] = $this->entitled('payments_contracts', $this->item($user, 'payments_contracts', 'Payments & Contracts', 'file-text', ['payments_contracts'], 'customer.workspaces.businesses.documents.index', $scoped, $current, [
            'customer.workspaces.businesses.documents.',
        ]));

        return $items;
    }

    /**
     * The Business's Settings entry. An Agency Business's hub has no Plan or
     * Team (they are the Agency account's), so those screens do not light it up.
     *
     * @param  array<int, string|null>  $scoped
     */
    private function businessSettingsItem(CustomerContext $context, User $user, array $scoped, string $current, string $label, string $key = 'settings'): ?MenuItem
    {
        $activeRoutes = $context->frameWorkspace()?->isAgency()
            ? array_values(array_diff(self::BUSINESS_SETTINGS_ROUTES, ['customer.workspaces.plan.', 'customer.workspaces.team.']))
            : self::BUSINESS_SETTINGS_ROUTES;

        return $this->item($user, $key, $label, 'settings', ['access_backend'], 'customer.workspaces.businesses.settings.show', $scoped, $current, $activeRoutes);
    }

    /**
     * Contract 18 §14.2, Sub-slice H — the SEO group, simplified to the five
     * places an owner actually works: Search keywords, Content, Google
     * Business Profile, Citations, Reviews. The former Overview and Site
     * Audit entries are gone from navigation (their routes and domain logic
     * remain; `/seo` redirects to Search keywords, and the audit engine
     * still feeds Website Health and Growth facts).
     *
     * The parent shows exactly when `seo_basic_visibility` is allowed and
     * `view_seo` is held — proved by requiring the Search keywords item
     * itself (Core+, `view_seo`), never a second hand-rolled capability
     * check that could drift from it, so the parent's landing URL inherits
     * that item's route/capability/View-As/tenancy-address shape. The
     * Growth+ children (Citations, Reviews) additionally require
     * `seo_module`, and Google Business Profile keeps its own independent
     * `google_business_profile_module` gate and permission. A child whose
     * route is not registered or whose gate refuses is silently absent —
     * the SAME `item()`/`entitled()` machinery every other entry uses.
     */
    private function seoMenuItem(User $user, array $scoped, string $current): ?MenuItem
    {
        if (! $this->entitlements->allows('seo_basic_visibility')) {
            return null;
        }

        $keywords = $this->item($user, 'seo-keywords', 'Search keywords', 'hash', ['view_seo'], 'customer.workspaces.businesses.seo.keywords.index', $scoped, $current, [
            'customer.workspaces.businesses.seo.index', 'customer.seo.', 'customer.workspaces.businesses.seo.keywords.',
        ]);

        if ($keywords === null) {
            return null;
        }

        $children = array_values(array_filter([
            $keywords,
            $this->seoContentMenuItem($user, $scoped, $current),
            $this->entitled('google_business_profile_module', $this->item($user, 'gbp', 'Google Business Profile', 'map-pin', ['view_google_business_profile'], 'customer.workspaces.businesses.gbp.index', $scoped, $current, [
                'customer.workspaces.businesses.gbp.', 'customer.gbp.',
            ])),
            // Google publishing queue: shown only once publishing is switched on (docs/product/GBP-PUBLISHING.md).
            config('google_business_profile.publishing.enabled') ? $this->entitled('google_business_profile_module', $this->item($user, 'gbp-queue', 'Google posts', 'megaphone', ['view_google_business_profile'], 'customer.workspaces.businesses.gbp-queue.index', $scoped, $current, [
                'customer.workspaces.businesses.gbp-queue.',
            ])) : null,
            $this->entitled('seo_module', $this->item($user, 'seo-citations', 'Citations', 'list', ['view_seo'], 'customer.workspaces.businesses.seo.citations.index', $scoped, $current, [
                'customer.workspaces.businesses.seo.citations.',
            ])),
            $this->entitled('seo_module', $this->item($user, 'seo-reviews', 'Reviews', 'star', ['view_seo'], 'customer.workspaces.businesses.seo.reviews.index', $scoped, $current, [
                'customer.workspaces.businesses.seo.reviews.',
            ])),
            $this->entitled('seo_module', $this->item($user, 'seo-events', 'After events', 'camera', ['view_seo'], 'customer.workspaces.businesses.seo.events.index', $scoped, $current, [
                'customer.workspaces.businesses.seo.events.',
            ])),
            $this->entitled('seo_module', $this->item($user, 'seo-backlinks', 'Backlinks', 'link', ['view_seo'], 'customer.workspaces.businesses.seo.backlinks.index', $scoped, $current, [
                'customer.workspaces.businesses.seo.backlinks.',
            ])),
        ]));

        return new MenuItem('seo', 'SEO', $keywords->url, 'trending-up', false, $children);
    }

    /**
     * SEO Content Engine V1 — SEO → Content, ONE sidebar entry with no children. Autopilot, Articles, Content Plan
     * and Opportunities are the horizontal tabs inside the Content module (seo/content/_nav), so every
     * `seo.content.*` route keeps this single item selected. The landing is Autopilot with the SEO module and Articles
     * without it (so Core is never sent to a 404). Presentation only: the routes enforce the gates themselves.
     *
     * @param  array<int, string|null>  $scoped
     */
    private function seoContentMenuItem(User $user, array $scoped, string $current): ?MenuItem
    {
        $withModule = $this->entitlements->allows('seo_module');

        return $this->item($user, 'seo-content', 'Content', 'file-text', ['view_seo'], $withModule
            ? 'customer.workspaces.businesses.seo.content.autopilot'
            : 'customer.workspaces.businesses.seo.content.articles.index', $scoped, $current, [
            'customer.workspaces.businesses.seo.content.',
        ]);
    }

    /**
     * Agency shell (Blueprint §7 + §28): the Agency owner is a Business owner
     * too, so the sidebar carries BOTH the own-Business modules and the Agency
     * management surface, in either frame. The frame only decides which Home is
     * the page you are on:
     *
     *   Business frame: "Business Home" is current; "Agency Home" is a frame move.
     *   Account frame:  "Agency Home" is current; "Business Home" is a frame move.
     *
     * Business entries come from businessModuleItems() — the one definition the
     * plain Business frame uses, behind the same capability and entitlement
     * gates; nothing is force-shown. Frame moves are the same CSRF POSTs the
     * context switcher uses (SwitchAccountAction / SwitchBusinessAction, which
     * re-authorize every request). Never built while viewing as a client
     * (CustomerContext::hasAgencyShell()), so the Agency menu cannot leak into a
     * client's Business.
     *
     * Platform Automations (Blueprint §28) has no Agency-level product surface
     * in code yet, so there is deliberately no entry for it.
     *
     * @return array<int, MenuItem>
     */
    private function agencyShell(CustomerContext $context, User $user, string $current): array
    {
        $agency = $context->frameWorkspace();
        $own = $context->agencyOwnBusiness();
        $inBusinessFrame = $context->isBusinessFrame();
        $items = [];

        // Agency Home stays the single main entry point. (In the Business frame it is a frame move and the
        // Business's own home is offered first inside "Your agency".)
        $items[] = $inBusinessFrame
            ? $this->frameMove($user, 'agency-home', 'Agency Home', 'home', 'customer.context.account.switch', ['workspace' => $agency->uid])
            : $this->item($user, 'home', 'Agency Home', 'home', ['access_backend'], 'user.home', [], $current, ['user.home']);

        // YOUR AGENCY — what the agency itself runs on: its own leads, calendar, automations, outreach, website, SEO
        // and Ads. Everything here is scoped to the agency's own Business (or, for Outreach, its own Workspace) and
        // never to a managed client.
        $items[] = MenuItem::header('own-business', 'Your agency');

        // No own operating workspace yet (an Agency skips Business onboarding by design): the OWNER can turn it on
        // in one step. A POST the server re-authorizes (AgencyOperationsManager); never offered to anyone else.
        if ($own === null && $agency->isOwner && Route::has('customer.workspaces.agency.operations.enable') && Gate::forUser($user)->any(['access_backend'])) {
            $items[] = new MenuItem('agency-operations-setup', 'Set up agency workspace', null, 'power', false, [], false, [
                'url' => route('customer.workspaces.agency.operations.enable', [$agency->uid]),
                'fields' => [],
            ]);
        }

        // Outreach sits after Automations among the Business modules; it needs no own Business.
        // Phone & Messaging lives under Agency settings, so that page lights Settings, not Outreach.
        $outreach = $this->item($user, 'prospecting', 'Outreach', 'target', ['access_backend'], 'customer.prospecting.index', [], $current, $current === 'customer.workspaces.prospecting.phone-messaging' ? [] : [
            'customer.prospecting.', 'customer.workspaces.prospecting.',
        ]);

        $modules = [];

        if ($own !== null) {
            $scoped = [$agency->uid, $own->uid];

            // Results (and the Growth advisor) open from Business Home, which stays lit while the owner is on them —
            // exactly as in the plain Business frame; without these prefixes nothing in the sidebar was current there.
            $items[] = $inBusinessFrame
                ? $this->item($user, 'home', 'Business Home', 'home', ['access_backend'], 'user.home', [], $current, ['user.home', 'customer.workspaces.businesses.growth.', 'customer.workspaces.businesses.analytics.', 'customer.analytics.'])
                : $this->frameMove($user, 'business-home', 'Business Home', 'home', 'customer.context.business.switch', ['workspace' => $agency->uid, 'business' => $own->uid]);

            // In this shell "Contacts" holds the AGENCY's own leads and customer contacts, never a client's.
            foreach ($this->businessModuleItems($user, $scoped, $current) as $module) {
                if ($module === null) {
                    continue;
                }

                $modules[] = $module->key === 'contacts' ? $this->relabel($module, 'Contacts & CRM') : $module;

                if ($module->key === 'automations') {
                    $modules[] = $outreach;
                    $outreach = null;
                }
            }
        }

        // Without an own Business (or if Automations is not offered) Outreach is still the agency's own tool.
        $items = array_merge($items, $modules, $outreach !== null ? [$outreach] : []);

        if ($own !== null) {
            $items[] = $this->businessSettingsItem($context, $user, $scoped, $current, 'Business settings', 'business-settings');
        }

        // AGENCY MANAGEMENT — the managed customer accounts and the agency's own commercial and team surfaces.
        $items[] = MenuItem::header('agency', 'Agency management');

        $items[] = $this->item($user, 'accounts', 'Clients', 'briefcase', ['access_backend'], 'customer.workspaces.clients.index', [$agency->uid], $current, [
            'customer.workspaces.clients.', 'customer.workspaces.index', 'customer.workspaces.additional-business-slots.',
        ]);

        // Same reading authority as the Settings hub's own SaaS entries
        // (hasAgencyAuthority()); every write stays owner-only inside the managers.
        if ($agency->hasAgencyAuthority()) {
            // Client SEO: every managed client's local-SEO to-do list on one page.
            $items[] = $this->agencySeoItem($user, $agency->uid, $current);
            $items[] = $this->item($user, 'agency-saas-plans', 'SaaS Plans', 'list', ['access_backend'], 'customer.workspaces.agency.saas.plans', [$agency->uid], $current, [
                'customer.workspaces.agency.saas.plans', 'customer.workspaces.agency.saas.plans.',
            ]);
            $items[] = $this->item($user, 'agency-saas-revenue', 'Agency Revenue', 'dollar-sign', ['access_backend'], 'customer.workspaces.agency.saas.revenue', [$agency->uid], $current, [
                'customer.workspaces.agency.saas.revenue',
            ]);
            $items[] = $this->item($user, 'agency-white-label', 'White Label', 'droplet', ['access_backend'], 'customer.workspaces.agency.white-label.show', [$agency->uid], $current, [
                'customer.workspaces.agency.white-label.',
                'customer.workspaces.agency.site.',
            ]);
        }

        if ($agency->canManage()) {
            $items[] = $this->teamItem($user, $agency->uid, $current);
        }

        // Agency settings keeps Stripe, plan & subscription, account details, Phone & Messaging,
        // blocked numbers and the Advanced group. Plans, revenue, white label
        // and team are primary entries above, so they no longer light it up.
        if ($this->accountSettingsSections($context, $agency, $user, $current) !== []) {
            $settingsRoutes = array_merge(
                array_diff(self::ACCOUNT_SETTINGS_ROUTES, ['customer.workspaces.agency.saas.', 'customer.workspaces.agency.white-label.', 'customer.workspaces.team.']),
                ['customer.workspaces.agency.saas.stripe', 'customer.workspaces.agency.saas.stripe.', 'customer.workspaces.prospecting.phone-messaging'],
            );

            $items[] = $this->item($user, 'settings', 'Agency settings', 'settings', ['access_backend'], 'customer.workspaces.settings.show', [$agency->uid], $current, $settingsRoutes);
        }

        return array_values(array_filter($items));
    }

    private function relabel(MenuItem $item, string $label): MenuItem
    {
        return new MenuItem($item->key, $label, $item->url, $item->icon, $item->active, $item->children, $item->header, $item->post);
    }

    /**
     * A menu entry that moves the actor to another frame: a POST the server
     * re-authorizes, shown only when its route is registered and the actor can
     * use the customer backend. Never active — it is a move, not a place.
     *
     * @param  array<string, string>  $fields
     */
    private function frameMove(User $user, string $key, string $label, string $icon, string $routeName, array $fields): ?MenuItem
    {
        if (! Route::has($routeName) || ! Gate::forUser($user)->any(['access_backend'])) {
            return null;
        }

        return new MenuItem($key, $label, null, $icon, false, [], false, ['url' => route($routeName), 'fields' => $fields]);
    }

    /**
     * The Ads group — ONE sidebar parent for every advertising channel
     * (Meta Ads V1 contract 24 §8, M1; supersedes contract 23 §7's eight
     * Google children). Children: Overview (cross-channel), Google, Meta.
     * Google's own pages (Campaigns, Keywords, ...) are reached from the
     * provider sub-navigation in the shared `_header`, not from the sidebar.
     *
     * Every child is produced by the ordinary item()/entitledAny() pair, so a
     * child whose route is not registered (the cross-channel Overview and the
     * Meta pages are registered by later lanes) is silently absent. Core
     * (`ads_basic_visibility`) and Growth/Agency (full module) see the same
     * three children; each provider limits its own sub-pages elsewhere.
     * Capability per child: `view_google_ads` for Google, `view_meta_ads` for
     * Meta, either for the cross-channel Overview.
     *
     * The parent exists exactly when at least one child does; its URL is the
     * cross-channel Overview when that exists, else the first remaining child
     * (the Google Overview — the previous behaviour). Visibility is never
     * authorization: every Ads route re-runs the full tenancy / entitlement /
     * capability chain itself.
     */
    private function adsMenuItem(User $user, array $scoped, string $current): ?MenuItem
    {
        $prefix = 'customer.workspaces.businesses.ads.';

        $overview = $this->entitledAds($this->item($user, 'ads-overview', 'Overview', 'bar-chart-2', ['view_google_ads', 'view_meta_ads'], $prefix . 'overview', $scoped, $current, [
            $prefix . 'overview',
        ]));

        $google = $this->entitledAds($this->item($user, 'ads-google', 'Google', 'search', ['view_google_ads'], $prefix . 'index', $scoped, $current, [
            $prefix . 'index', $prefix . 'series', $prefix . 'budget', $prefix . 'settings', $prefix . 'accounts', $prefix . 'connect', $prefix . 'disconnect', $prefix . 'refresh',
            $prefix . 'campaigns.', $prefix . 'keywords.', $prefix . 'search-terms.', $prefix . 'leads.', $prefix . 'recommendations.',
            'customer.ads.index', 'customer.ads.oauth.',
        ]));

        $meta = $this->entitledAds($this->item($user, 'ads-meta', 'Meta', 'share-2', ['view_meta_ads'], $prefix . 'meta.index', $scoped, $current, [
            $prefix . 'meta.', 'customer.ads.meta.',
        ]));

        $children = array_values(array_filter([$overview, $google, $meta]));

        if ($children === []) {
            return null;
        }

        return new MenuItem('ads', 'Ads', ($overview ?? $children[0])->url, 'megaphone', false, $children);
    }
    /**
     * Contract §8.3 — the Agency (or multi-Business) account frame. Shown
     * whenever no Business is selected.
     *
     * @return array<int, MenuItem>
     */
    private function accountFrame(CustomerContext $context, User $user, string $current): array
    {
        $items = [];

        $items[] = $this->item($user, 'home', 'Home', 'home', ['access_backend'], 'user.home', [], $current, ['user.home']);

        $workspace = $context->selectedWorkspace;

        if ($context->requiresWorkspaceSelection() || $workspace === null) {
            $items[] = $this->item($user, 'accounts', $context->hasMultipleWorkspaces() ? 'Choose an account' : $context->businessesNoun(), 'briefcase', ['access_backend'], 'customer.workspaces.index', [], $current, [
                'customer.workspaces.index', 'customer.workspaces.show', 'customer.workspaces.additional-business-slots.',
            ]);
        } elseif ($context->isAgency()) {
            // Agency UI defects correction — "Client accounts" must open the
            // actual client list (AgencyClientsController::index), not the
            // account overview page. customer.workspaces.show never listed
            // clients; that destination is still reachable, unchanged, from
            // Settings -> "Agency account details" for the actor who wants it.
            $items[] = $this->item($user, 'accounts', $context->businessesNoun(), 'briefcase', ['access_backend'], 'customer.workspaces.clients.index', [$workspace->uid], $current, [
                'customer.workspaces.clients.', 'customer.workspaces.index', 'customer.workspaces.additional-business-slots.',
            ]);
        } else {
            $items[] = $this->item($user, 'accounts', $context->businessesNoun(), 'briefcase', ['access_backend'], 'customer.workspaces.show', [$workspace->uid], $current, [
                'customer.workspaces.show', 'customer.workspaces.index', 'customer.workspaces.additional-business-slots.',
            ]);
        }

        if ($context->isAgency()) {
            $items[] = $this->item($user, 'prospecting', 'Outreach', 'target', ['access_backend'], 'customer.prospecting.index', [], $current, [
                'customer.prospecting.', 'customer.workspaces.prospecting.',
            ]);
        }

        // Settings — the account's own hub, one destination, as in the
        // Business frame. With several accounts and none chosen there is no
        // account to configure, so there is no entry.
        $account = $context->frameWorkspace();

        if ($account !== null && $this->accountSettingsSections($context, $account, $user, $current) !== []) {
            $items[] = $this->item($user, 'settings', 'Settings', 'settings', ['access_backend'], 'customer.workspaces.settings.show', [$account->uid], $current, self::ACCOUNT_SETTINGS_ROUTES);
        }

        return array_values(array_filter($items));
    }

    /**
     * The Settings hub's sections: for the Business the context selected, or
     * — given $account — for that account itself (the Agency account's own
     * settings). Every module is gated exactly as a menu entry is: its route
     * must exist, the actor must hold a permission that reaches it, and it
     * must be reachable while viewing as a client.
     *
     * @return array<int, array{key: string, title: string, items: array<int, MenuItem>}>
     */
    public function settingsSections(CustomerContext $context, User $user, ?MenuEntitlements $entitlements = null, ?WorkspaceCandidate $account = null): array
    {
        $current = (string) Route::currentRouteName();
        $this->viewingAsClient = $context->isViewingAsClient();
        $this->entitlements = $entitlements ?? MenuEntitlements::none();

        return $account !== null
            ? $this->accountSettingsSections($context, $account, $user, $current)
            : $this->businessSettingsSections($context, $user, $current);
    }

    /**
     * A Business's Settings hub (owner decision).
     *
     *   Business setup     Business details, Locations
     *   Communication      Text messaging
     *   Billing & team     Billing, Plan & subscription, Team
     *
     * The Core/Growth account is not a customer-managed object of its own:
     * there is no "Account" module, and its plan and team sit here beside the
     * Business they serve. An Agency client Business is different — its plan
     * and team belong to the Agency account and are configured in the Agency
     * account's own Settings, never repeated inside a client Business. Only
     * the client's own Billing stays here.
     *
     * Blocked numbers (the legacy, user-scoped blacklist) is not a Business
     * setting and is not offered here; see accountSettingsSections().
     *
     * @return array<int, array{key: string, title: string, items: array<int, MenuItem>}>
     */
    private function businessSettingsSections(CustomerContext $context, User $user, string $current): array
    {
        $workspace = $context->selectedWorkspace;
        $business = $context->selectedBusiness;

        if ($workspace === null || $business === null) {
            return [];
        }

        $scoped = [$workspace->uid, $business->uid];
        $agencyClient = $workspace->isAgency();

        $setup = [];

        if ($business->customerId === $context->userId && $business->isPrimary) {
            // BusinessController@edit resolves the customer's PRIMARY
            // Business; it is only offered when that is the selected one.
            $setup[] = $this->item($user, 'business-details', 'Business details', 'briefcase', ['access_backend'], 'customer.business.edit', [], $current, ['customer.business.']);
        }

        // Customer Experience Slice 1A — the selected Business's physical
        // locations. A location is part of the Business, never an account or
        // a switcher level; the destination enforces its own tenancy.
        $setup[] = $this->item($user, 'locations', 'Locations', 'map', ['access_backend'], 'customer.workspaces.businesses.locations.index', $scoped, $current, [
            'customer.workspaces.businesses.locations.',
        ]);

        // The services this Business offers (BusinessService, not catalog items); Business-scoped.
        $setup[] = $this->item($user, 'services', 'Services', 'list', ['access_backend'], 'customer.workspaces.businesses.services.index', $scoped, $current, [
            'customer.workspaces.businesses.services.',
        ]);

        // Business-wide Custom Fields — definitions are Business-level, so they
        // live with the Business's setup (Blueprint §25), not under Contacts.
        $setup[] = $this->item($user, 'custom-fields', 'Custom fields', 'sliders', ['view_contact'], 'customer.workspaces.businesses.custom-fields.index', $scoped, $current, [
            'customer.workspaces.businesses.custom-fields.',
        ]);

        // Reusable Email & SMS messages for Conversations and Automations. Business-scoped, `chat_box` permission.
        $setup[] = $this->item($user, 'snippets', 'Email & SMS snippets', 'message-square', ['chat_box'], 'customer.workspaces.businesses.snippets.index', $scoped, $current, [
            'customer.workspaces.businesses.snippets.',
        ]);

        // Owner product decision — the plain-language, read-only status
        // surface every tier sees (Core, Growth, and an Agency Business using
        // managed transport).
        $communication = [
            $this->item($user, 'text-messaging', 'Text messaging', 'message-circle', ['view_numbers'], 'customer.workspaces.businesses.text-messaging.show', $scoped, $current, [
                'customer.workspaces.businesses.text-messaging.',
            ]),
            // Inbound calling (browser + forwarding): offered to every eligible Business. When telephony is temporarily
            // unavailable the page itself says so; the entry is never hidden.
            $this->item($user, 'calling', 'Calling', 'phone', ['access_backend'], 'customer.workspaces.businesses.calling.show', $scoped, $current, [
                'customer.workspaces.businesses.calling.',
            ]),
            // Business Email foundation — the Business's own connected mailbox.
            $this->item($user, 'email', 'Email', 'mail', ['manage_business_email', 'chat_box'], 'customer.workspaces.businesses.email.show', $scoped, $current, [
                'customer.workspaces.businesses.email.',
            ]),
        ];
        $communication = array_values(array_filter($communication));

        $billingAndTeam = [];

        if ($context->canManageBilling()) {
            $billingAndTeam[] = $this->item($user, 'usage-billing', 'Billing', 'credit-card', ['access_backend'], 'customer.workspaces.businesses.usage-billing.show', $scoped, $current, [
                'customer.workspaces.businesses.usage-billing.',
            ]);
        }

        if (! $agencyClient && $context->canManageWorkspace()) {
            if ((bool) $user->is_customer) {
                // This account's own AI Business OS plan (Workspace plan
                // domain) — never the inherited SMS plans/subscriptions page.
                $billingAndTeam[] = $this->item($user, 'plan', 'Plan & subscription', 'tag', ['access_backend'], 'customer.workspaces.plan.show', [$workspace->uid], $current, [
                    'customer.workspaces.plan.',
                ]);
            }

            $billingAndTeam[] = $this->teamItem($user, $workspace->uid, $current);
        }

        // Account-billing navigation fix — "Your agency plan", the
        // Business-frame counterpart of the identical account-frame entry
        // in accountSettingsSections(): the same Client Workspace, now that
        // its Business is Active and selected. See that method's docblock
        // for the full reasoning; the gate is identical (owner, or an
        // active Admin with account-frame access, AND a genuine active
        // Agency-Client relationship), never the Business's own status.
        //
        // Review correction — a tier shortcut here was wrong: a Client
        // Workspace can genuinely carry a Core or Growth tier and still be
        // Agency-managed (AgencyClientRelationshipManager::establish()
        // never requires the Client Workspace to have no tier), so the
        // actual relationship is checked, memoized per request
        // (agencyManagesClientWorkspace()) since businessFrame() calls this
        // method on every business-frame page render.
        if ($workspace->canManage()
            && $workspace->seesAccountFrame()
            && $this->agencyManagesClientWorkspace($workspace->id)) {
            $billingAndTeam[] = $this->item($user, 'agency-plan', 'Your agency plan', 'tag', ['access_backend'], 'customer.workspaces.agency-plan.show', [$workspace->uid], $current, [
                'customer.workspaces.agency-plan.',
            ]);
        }

        // Payment processing — the Business's own Stripe Connect account for collecting
        // from its clients. Not Stripe subscription billing (Billing & team below).
        // Visibility is never authorization: the Payments routes re-run the full chain.
        $payments = [
            $this->entitled('payments_contracts', $this->item($user, 'payment-processing', 'Payment processing', 'credit-card', ['access_backend'], 'customer.workspaces.businesses.payments.connect.show', $scoped, $current, [
                'customer.workspaces.businesses.payments.connect.',
            ])),
        ];

        return $this->sections([
            'business-setup' => ['Business setup', $setup],
            'communication' => ['Communication', $communication],
            'payments' => ['Payments', $payments],
            // Plain words: "Account" is not a thing a Core or Growth customer manages.
            'billing-team' => [$agencyClient ? 'Billing' : 'Billing & team', $billingAndTeam],
        ]);
    }

    /**
     * An account's own Settings hub — above all the Agency account's.
     *
     *   Agency account  Agency account details, Plan & subscription, Team
     *   Outreach        Blocked numbers
     *   Advanced        the provider-level surfaces, owner only (§8.6)
     *
     * Agency account details is the Agency account page (its name, its client
     * accounts and who pays for each). A Core or Growth account has no such
     * module: it is not a customer-managed object, and its plan and team live
     * in its Business's Settings. This hub is only reached for one when it
     * has no Business to open yet.
     *
     * Blocked numbers is the legacy, user-scoped blacklist, kept for Agencies
     * exactly as it is — not repurposed. SEAM: an Agency's real need is an
     * outreach suppression list, which belongs here as Prospecting →
     * Suppression list; when it exists it replaces this module.
     *
     * @return array<int, array{key: string, title: string, items: array<int, MenuItem>}>
     */
    private function accountSettingsSections(CustomerContext $context, WorkspaceCandidate $account, User $user, string $current): array
    {
        $manages = $account->canManage();
        $accountItems = [];

        if ($manages && $account->isAgency()) {
            $accountItems[] = $this->item($user, 'account-details', 'Agency account details', 'user-check', ['access_backend'], 'customer.workspaces.show', [$account->uid], $current, [
                'customer.workspaces.show',
            ]);
        }

        if ($manages && (bool) $user->is_customer) {
            $accountItems[] = $this->item($user, 'plan', 'Plan & subscription', 'tag', ['access_backend'], 'customer.workspaces.plan.show', [$account->uid], $current, [
                'customer.workspaces.plan.',
            ]);
        }

        if ($manages) {
            $accountItems[] = $this->teamItem($user, $account->uid, $current);
        }

        // Account-billing navigation fix — the Agency's own SaaS revenue
        // surface (AgencySaasController). READING matches that controller's
        // own rule exactly: any active Agency member with agency authority,
        // not only owner/admin (hasAgencyAuthority(), broader than
        // canManage() on purpose) — WRITING anything commercial there stays
        // owner-only, asserted inside AgencyStripeConnectManager/
        // AgencySaasPlanManager themselves, never here.
        if ($account->isAgency() && $account->hasAgencyAuthority()) {
            $accountItems[] = $this->item($user, 'agency-stripe', 'Stripe account', 'credit-card', ['access_backend'], 'customer.workspaces.agency.saas.stripe', [$account->uid], $current, [
                'customer.workspaces.agency.saas.stripe', 'customer.workspaces.agency.saas.stripe.',
            ]);
            $accountItems[] = $this->item($user, 'agency-saas-plans', 'Resale plans', 'list', ['access_backend'], 'customer.workspaces.agency.saas.plans', [$account->uid], $current, [
                'customer.workspaces.agency.saas.plans', 'customer.workspaces.agency.saas.plans.',
            ]);
            $accountItems[] = $this->item($user, 'agency-saas-revenue', 'Agency revenue', 'dollar-sign', ['access_backend'], 'customer.workspaces.agency.saas.revenue', [$account->uid], $current, [
                'customer.workspaces.agency.saas.revenue',
            ]);
            $accountItems[] = $this->item($user, 'agency-white-label', 'White label', 'droplet', ['access_backend'], 'customer.workspaces.agency.white-label.show', [$account->uid], $current, [
                'customer.workspaces.agency.white-label.',
                'customer.workspaces.agency.site.',
            ]);
        }

        // Account-billing navigation fix — "Your agency plan": the Client's
        // OWN subscription to what their managing Agency resells them
        // (AgencyClientPlanPresenter), findable from the account frame's
        // Settings hub while the Client's Business is still Draft (it has
        // no Business frame yet to reach it from). The Business-frame
        // equivalent is businessSettingsSections() below, once Active.
        // Deliberately distinct from "Plan & subscription" above (this
        // account's OWN platform subscription) and from a Business's own
        // "Billing" (usage wallet) — three separate facts, three separate
        // entries. GET authorization matches AgencyPlanController::
        // authorizedWorkspace() exactly: owner, or an active Admin with
        // account-frame (all-scope) access — canManage() AND
        // seesAccountFrame() together are exactly that. The relationship
        // check is the one thing that keeps this from appearing for an
        // ordinary, non-agency-managed account: AgencyPlanController's own
        // page never 404s for one (it renders "no agency billing" instead),
        // but this link is scoped to genuine Agency-managed clients only.
        //
        // Review correction — a tier shortcut here was wrong: a Client
        // Workspace can genuinely carry a Core or Growth tier and still be
        // Agency-managed (AgencyClientRelationshipManager::establish()
        // never requires the Client Workspace to have no tier), so the
        // actual relationship is checked, memoized per request
        // (agencyManagesClientWorkspace()) since accountFrame() calls this
        // method on every account-frame page render, not only the Settings
        // hub itself.
        if ($manages
            && $account->seesAccountFrame()
            && $this->agencyManagesClientWorkspace($account->id)) {
            $accountItems[] = $this->item($user, 'agency-plan', 'Your agency plan', 'tag', ['access_backend'], 'customer.workspaces.agency-plan.show', [$account->uid], $current, [
                'customer.workspaces.agency-plan.',
            ]);
        }

        $outreach = [];

        if ($account->isAgency()) {
            // The ONE messaging setup page: connect your own Telnyx account, or get a number through us.
            $outreach[] = $this->item($user, 'phone-messaging', 'Phone & Messaging', 'phone', ['access_backend'], 'customer.workspaces.prospecting.phone-messaging', [$account->uid], $current, [
                'customer.workspaces.prospecting.phone-messaging',
            ]);
            // Calling (existing business-scoped settings). One Business -> straight to it; several -> a chooser, so calls are
            // never configured for a guessed tenant.
            $callingBusiness = $context->agencyOwnBusiness();
            $outreach[] = $callingBusiness !== null
                ? $this->item($user, 'calling', 'Calling', 'phone', ['access_backend'], 'customer.workspaces.businesses.calling.show', [$account->uid, $callingBusiness->uid], $current, ['customer.workspaces.businesses.calling.'])
                : $this->item($user, 'calling', 'Calling', 'phone', ['access_backend'], 'customer.workspaces.calling.index', [$account->uid], $current, ['customer.workspaces.calling.', 'customer.workspaces.businesses.calling.']);
            $outreach[] = $this->item($user, 'blocked-numbers', 'Blocked numbers', 'shield', self::BLACKLIST_PERMISSIONS, 'customer.blacklists.index', [], $current, ['customer.blacklists.']);
        }

        return $this->sections([
            'account' => [$account->isAgency() ? 'Agency account' : 'Account', $accountItems],
            'outreach' => ['Outreach', $outreach],
            'advanced' => ['Advanced', $this->advancedItems($context, $user, $current, 'customer.channels.index', [])],
        ]);
    }

    /**
     * Settings → Team: the ONE customer destination for who works in this
     * account — members, their role, and which Businesses each may open
     * (the account membership, RFC-003; an Agency assigns client-account
     * access here). Offered only to the account's owner and active Admins,
     * the same authority the member actions enforce — and never to a team
     * member who is currently signed in AS the account holder.
     *
     * The legacy delegated-access surface (customer.sub_accounts.*, "Team
     * members") is deliberately NOT offered any more: two team destinations
     * is the duplication this replaces. Its routes, models and permissions are
     * untouched and still reachable directly, pending its separately
     * contracted retirement (navigation redesign §12.3).
     */
    private function teamItem(User $user, string $workspaceUid, string $current): ?MenuItem
    {
        if (session()->has('parent_user_id') && session()->has('temp_user_id')) {
            return null;
        }

        return $this->item($user, 'team', 'Team', 'users', ['access_backend'], 'customer.workspaces.team.show', [$workspaceUid], $current, ['customer.workspaces.team.']);
    }

    /**
     * @param  array<string, array{0: string, 1: array<int, MenuItem|null>}>  $definitions
     * @return array<int, array{key: string, title: string, items: array<int, MenuItem>}>
     */
    private function sections(array $definitions): array
    {
        $sections = [];

        foreach ($definitions as $key => [$title, $items]) {
            $items = array_values(array_filter($items));

            if ($items !== []) {
                $sections[] = ['key' => $key, 'title' => $title, 'items' => $items];
            }
        }

        return $sections;
    }

    /**
     * Contract §8.6 — provider-level surfaces are Agency owner/admin only,
     * each still permission-gated, and never part of the Core/Growth menu.
     *
     * @param  array<int, string|null>  $channelsParameters
     * @return array<int, MenuItem>
     */
    private function advancedItems(CustomerContext $context, User $user, string $current, string $channelsRoute, array $channelsParameters): array
    {
        if (! $this->hasAdvancedProviderAccess($context, $user)) {
            return [];
        }

        // Developers is NOT here any more (§8). Its six routes stay
        // registered and directly reachable — this slice deletes no route,
        // controller, API key or webhook configuration; physical removal
        // belongs to retention slice 15. Only the menu entry goes.
        $children = array_values(array_filter([
            $this->item($user, 'messaging-provider', 'Messaging provider', 'link', ['view_numbers'], $channelsRoute, $channelsParameters, $current, [
                'customer.workspaces.businesses.channels.', 'customer.channels.',
            ]),
            $this->item($user, 'sender-ids', 'Sender identities', 'book', ['view_sender_id'], 'customer.senderid.index', [], $current, ['customer.senderid.']),
            $this->item($user, 'numbers', 'Numbers', 'phone', ['view_numbers'], 'customer.numbers.index', [], $current, ['customer.numbers.']),
            $this->item($user, 'keywords', 'Keywords', 'hash', ['view_keywords'], 'customer.keywords.index', [], $current, ['customer.keywords.']),
        ]));

        return $children;
    }

    /**
     * Slice 2A §7.1 — the Advanced group's authority, taken from Slice 3's
     * FINAL merged rule rather than restated.
     *
     * Slice 3 narrowed this surface to authoritative Workspace OWNERSHIP.
     * `config/customer-permissions.php` states it outright — the permission
     * "is necessary but never sufficient: the relocated advanced-settings
     * surface additionally requires authoritative Workspace OWNERSHIP
     * (WorkspaceCandidate::$isOwner), not canManage(), not plan tier, and
     * not admin membership" — and MessagingChannelsController's
     * hasAdvancedProviderAccess() enforces exactly that.
     *
     * So an agency-wide active Admin who is not the owner sees NO Advanced
     * group. Substituting canManageWorkspace() here would put a menu entry
     * in front of an actor the controller answers 404 to, which is the
     * discoverability failure §6.1 exists to prevent — in the direction that
     * wastes the customer's time rather than leaking data, but a defect
     * either way.
     *
     * The controller additionally checks Business status and entitlement per
     * request; the menu mirrors the actor-level half, and the controller
     * stays independently fail-closed regardless (§6.1).
     */
    private function hasAdvancedProviderAccess(CustomerContext $context, User $user): bool
    {
        $workspace = $context->frameWorkspace();

        if ($workspace === null || ! $workspace->isAgency() || ! $workspace->isActive) {
            return false;
        }

        if (! $workspace->isOwner) {
            return false;
        }

        return Gate::forUser($user)->allows('manage_advanced_provider');
    }

    /**
     * Drops an entry whose plan feature is not entitled.
     *
     * Absent, never disabled: a greyed row still advertises an action, and
     * the sidebar is the wrong place to sell an upgrade (§6.1). Plan and
     * upgrade explanation belong on the Plan and Account surfaces.
     */
    private function entitled(string $featureKey, ?MenuItem $item): ?MenuItem
    {
        if ($item === null) {
            return null;
        }

        return $this->entitlements->allows($featureKey) ? $item : null;
    }

    /**
     * entitled() for an Ads entry: basic visibility OR the full Ads module
     * under any of its keys (AdsFeatureAccess owns the synonym list).
     */
    private function entitledAds(?MenuItem $item): ?MenuItem
    {
        if ($item === null) {
            return null;
        }

        return AdsFeatureAccess::menuHasAnyAds($this->entitlements) ? $item : null;
    }

    /**
     * entitled() for an entry that either of several features unlocks (the
     * Core Ads Overview is allowed by `ads_basic_visibility` OR
     * `google_ads_module`). Absent when none of them is entitled.
     *
     * @param  array<int, string>  $featureKeys
     */
    private function entitledAny(array $featureKeys, ?MenuItem $item): ?MenuItem
    {
        if ($item === null) {
            return null;
        }

        foreach ($featureKeys as $featureKey) {
            if ($this->entitlements->allows($featureKey)) {
                return $item;
            }
        }

        return null;
    }

    /** Client SEO and its screens: one sidebar entry, the screens as its children. */
    private function agencySeoItem(User $user, string $agencyUid, string $current): ?MenuItem
    {
        $screens = [
            'index' => 'Overview', 'approvals' => 'Approvals', 'clients' => 'Clients', 'rankings' => 'Rank tracking', 'keywords' => 'Keywords',
            'content' => 'Content', 'reviews' => 'Reviews', 'reports' => 'Reports', 'activity' => 'Activity', 'automation' => 'Automation',
        ];
        $children = [];
        foreach ($screens as $screen => $label) {
            $children[] = $this->item($user, 'agency-seo-'.$screen, $label, 'circle', ['access_backend'], 'customer.workspaces.agency.seo.'.$screen,
                [$agencyUid], $current, ['customer.workspaces.agency.seo.'.$screen]);
        }
        $parent = $this->item($user, 'agency-seo', 'Client SEO', 'trending-up', ['access_backend'], 'customer.workspaces.agency.seo.index',
            [$agencyUid], $current, ['customer.workspaces.agency.seo.']);

        return $parent === null ? null
            : new MenuItem($parent->key, $parent->label, $parent->url, $parent->icon, $parent->active, array_values(array_filter($children)));
    }

    /**
     * Emits an entry only when its route exists and the actor may reach it.
     *
     * @param  array<int, string>  $permissions  any-of, the same strings the routes gate on
     * @param  array<int, string|null>  $parameters
     * @param  array<int, string>  $activePrefixes  route-name prefixes (or exact names) marking the entry active
     */
    private function item(
        User $user,
        string $key,
        string $label,
        string $icon,
        array $permissions,
        string $routeName,
        array $parameters,
        string $current,
        array $activePrefixes,
    ): ?MenuItem {
        if (! Route::has($routeName)) {
            return null;
        }

        foreach ($parameters as $parameter) {
            if ($parameter === null || $parameter === '') {
                return null;
            }
        }

        if (! Gate::forUser($user)->any($permissions)) {
            return null;
        }

        // Per-member module visibility: a module the owner switched off for this
        // person is absent from their sidebar (children included, since every
        // child is built through here). Narrowing only; see MenuEntitlements.
        if ($this->entitlements->routeHidden($routeName)) {
            return null;
        }

        if ($this->viewingAsClient && ! $this->viewAsRoutes->allowsMenuEntry($routeName)) {
            // Legacy user-scoped and account-level surfaces are outside the
            // viewed Business; the middleware would 404 them, so they are
            // not offered (T-NAV-2 holds while viewing).
            return null;
        }

        $active = false;

        foreach ($activePrefixes as $prefix) {
            if ($current === $prefix || ($current !== '' && str_ends_with($prefix, '.') && str_starts_with($current, $prefix))) {
                $active = true;
                break;
            }
        }

        return new MenuItem($key, $label, route($routeName, $parameters), $icon, $active);
    }
}
