<?php

namespace App\Library\ViewAs;

use Illuminate\Routing\Route;
use Illuminate\Routing\RouteCollectionInterface;
use Illuminate\Support\Facades\Route as RouteFacade;

/**
 * The closed inventory that decides what a request may do while a
 * View-as-client session is active (contract §5.5 "Authorization": every
 * check stays constrained to the viewed Business; view-as only narrows).
 *
 * Every authenticated customer route is placed in exactly one class:
 *
 *  1. Prohibited — a §5.5 prohibited action (ViewAsProhibitedActions):
 *     refused with a plain message and audited.
 *  2. Safe — an explicitly listed account-independent route (the actor's
 *     own profile, notifications, announcements, verification, the
 *     landing page, the Exit control). Nothing here reads or writes a
 *     Business.
 *  3. RedirectToViewed — a bare module entry chooser; redirected into the
 *     viewed Business's canonical page rather than allowed to choose.
 *  4. BusinessScoped — carries `businessUid`; allowed only when the
 *     Workspace/Business pair is the viewed one (checked by the middleware).
 *  5. ContextScoped — the Opportunity controller reads the resolved viewed
 *     Business, with the middleware checking the exact viewed pair.
 *  6. Denied — every other route: legacy user-scoped surfaces (contacts,
 *     conversations, campaigns, templates, blacklists…), Workspace-frame
 *     pages, other global pages and provider surfaces. 404 while viewing.
 *  7. Unclassified — not in any list. The boundary test
 *     (tests/Feature/Security/ViewAsRouteBoundaryTest.php) fails on it, so
 *     a new Business-capable route must be classified deliberately.
 *
 * Safety is never inferred from the absence of a Business parameter:
 * Safe is an explicit, closed list.
 */
final class ViewAsRouteClassification
{
    /** Existing Opportunity actions all resolve the selected Business from CustomerContext. */
    public const CONTEXT_SCOPED = [
        'customer.opportunities.index',
        'customer.opportunities.show',
        'customer.opportunities.configure-action',
        'customer.opportunities.request-approval',
        'customer.opportunities.confirm-approval',
        'customer.opportunities.snooze',
        'customer.opportunities.dismiss',
        'customer.opportunities.reopen',
        'customer.opportunities.retry',
        'customer.opportunities.execution-status',
    ];

    /** Exact route names that are safe, account-independent behaviour. */
    public const SAFE = [
        'user.home',
        'user.account',
        'user.avatar',
        'user.remove_avatar',
        'user.account.update',
        'user.account.update_information',
        'user.account.appearance',
        // AI workspace: the actor's own Classic/AI choice, and a read-only command list built from the current
        // context (which View-as has already narrowed to the viewed Business).
        'user.account.workspace-mode',
        'user.workspace.commands',
        'user.account.change.password',
        'user.account.twofactor.auth',
        'user.account.twofactor.generate_code',
        'user.account.notifications',
        'user.account.notifications.batch_action',
        'user.account.notifications.delete',
        'user.account.notifications.toggle',
        'user.account.announcement',
        'user.account.announcement.view',
        'user.account.pricing',
        'user.account.pricing-view',
        'user.account.get.units',
        'user.account.dlt-entity-id',
        'user.account.dlt-telemarketer-id',
        'verification.notice',
        'verification.send',
        'verification.verify',
        'pusher.auth',
        'customer.view-as.exit',
        // Ending the authenticated session ends the view (Logout listener);
        // it never addresses a Business.
        'logout',
        // PR #302 correction 3, finding E. Not "account-independent" in the
        // literal sense every other entry here is — it may read the
        // CURRENTLY VIEWED Workspace's own truthful lock facts (name, plan)
        // when one applies. What it IS is reachable regardless of View-as
        // narrowing, and it never falls back to any OTHER Business: this
        // route carries no {businessUid}/{workspaceUid} of its own, so
        // CustomerContextResolver's existing View-as branch (point 1 of its
        // own docblock) is what narrows the CustomerContext this page reads
        // to exactly the viewed Workspace, before this page ever runs — the
        // same machinery every other classified route already relies on,
        // not a new View-as-specific code path. Classifying it Denied
        // (its previous, unclassified default) 404'd the very page
        // CustomerAccountAccessGate redirects a locked viewed session to,
        // leaving no way to reach the locked-account state, or Exit,
        // without logging out.
        'customer.account-locked.show',
    ];

    /** Controller actions of safe routes registered without a name. */
    public const SAFE_ACTIONS = [
        'App\Http\Controllers\User\AccountController@updateAvatar',
        'App\Http\Controllers\User\AccountController@updateTwoFactorAuthentication',
        'App\Http\Controllers\User\AccountController@searchPricing',
    ];

    /** Bare module entries → the viewed Business's canonical page. */
    public const REDIRECT_TO_VIEWED = [
        'customer.analytics.entry' => 'customer.workspaces.businesses.analytics.overview',
        'customer.website.index' => 'customer.workspaces.businesses.website.show',
        'customer.gbp.index' => 'customer.workspaces.businesses.gbp.index',
        'customer.seo.index' => 'customer.workspaces.businesses.seo.index',
        'customer.ads.index' => 'customer.workspaces.businesses.ads.overview',
        'customer.automations.index' => 'customer.workspaces.businesses.automations.index',
        'customer.outreach.index' => 'customer.workspaces.businesses.outreach.index',
        'customer.outreach.campaigns.entry' => 'customer.workspaces.businesses.outreach.campaigns',
    ];

    /** Route-name prefixes that are denied (404) while viewing. */
    public const DENIED_PREFIXES = [
        // Guided setup acts as the signed-in person on their own account; never while viewing a client.
        'customer.guided-setup.',
        'customer.contacts.',
        'customer.contact.',
        'customer.chatbox.',
        'customer.sms.',
        'customer.mms.',
        'customer.voice.',
        'customer.whatsapp.',
        'customer.viber.',
        'customer.otp.',
        'customer.templates.',
        'customer.tags.',
        'customer.blacklists.',
        'customer.sender-ids.',
        'customer.invoices.',
        'customer.developer.',
        'customer.onboarding.',
        'customer.opportunities.',
        'customer.business.',
        'customer.openai.',
        'customer.prospecting.',
        'customer.workspaces.',
        'customer.channels.',
        'customer.subscriptions.',
        'customer.numbers.',
        'customer.senderid.',
        'customer.keywords.',
        'customer.sub_accounts.',
        'customer.top_up.',
        'customer.payment.',
        'customer.callback.',
        'customer.gbp.oauth.',
        'customer.ads.oauth.',
        'customer.ads.meta.oauth.',
        'user.callback.',
        'user.registers.',
        // Implementation Contract 07 §12 — Agency-side client-workspace
        // provisioning is a Workspace/Agency-frame action unrelated to any
        // viewed Business, and never itself business-scoped; denied while
        // viewing exactly like the other Workspace-frame routes above.
        'client-invitations.',
        // Accepting a Workspace team invitation joins the ACTOR's own account to a Workspace: an account-level action on the
        // actor's membership, never part of the viewed Business. It is closed (404) while viewing, so a View As session can never
        // be used to accept an invitation (the signed-in person must do it as themselves). The token-bearing GET/register steps
        // are not authenticated customer routes and are unaffected.
        'workspace-invitations.accept',
        // Agency V1 final — routes merged after the inventory above was last swept. Each is
        // the ACTOR's own account-level surface, never part of the viewed Business, so each
        // is closed (404) while viewing rather than left to the Unclassified default:
        //  - the Agency's own Stripe revenue-account callback (an Agency-account action);
        //  - the actor's personal external-calendar connection (a provider connection);
        //  - the actor's own Platform notices and banners (their own account's, not the
        //    client's — the shell does not even ask for them while viewing).
        'customer.agency.',
        'customer.calendar-connection.',
        'customer.platform-notices.',
        'customer.platform-announcements.',
    ];

    /** Controller actions of denied routes registered without a name. */
    public const DENIED_ACTIONS = [
        'App\Http\Controllers\Customer\ContactsController@storeImportContact',
    ];

    public function __construct(private readonly ViewAsProhibitedActions $prohibited)
    {
    }

    public function classify(Route $route, string $method = 'GET'): ViewAsRouteClass
    {
        $name = $route->getName() ?? '';
        $action = $route->getAction('uses');
        $action = is_string($action) ? ltrim($action, '\\') : '';

        if ($this->prohibited->isProhibitedRoute($route, $method)) {
            return ViewAsRouteClass::Prohibited;
        }

        if (in_array($name, self::SAFE, true) || ($action !== '' && in_array($action, self::SAFE_ACTIONS, true))) {
            return ViewAsRouteClass::Safe;
        }

        if (array_key_exists($name, self::REDIRECT_TO_VIEWED)) {
            return ViewAsRouteClass::RedirectToViewed;
        }

        if (in_array($name, self::CONTEXT_SCOPED, true)) {
            return ViewAsRouteClass::ContextScoped;
        }

        if (in_array('businessUid', $route->parameterNames(), true)) {
            return ViewAsRouteClass::BusinessScoped;
        }

        foreach (self::DENIED_PREFIXES as $prefix) {
            if (str_starts_with($name, $prefix)) {
                return ViewAsRouteClass::Denied;
            }
        }

        if ($action !== '' && in_array($action, self::DENIED_ACTIONS, true)) {
            return ViewAsRouteClass::Denied;
        }

        return ViewAsRouteClass::Unclassified;
    }

    public function classifyByName(string $routeName, string $method = 'GET'): ViewAsRouteClass
    {
        $route = RouteFacade::getRoutes()->getByName($routeName);

        return $route === null ? ViewAsRouteClass::Unclassified : $this->classify($route, $method);
    }

    public function redirectTargetFor(string $routeName): ?string
    {
        return self::REDIRECT_TO_VIEWED[$routeName] ?? null;
    }

    /**
     * A menu entry may be rendered while viewing only when its route is
     * reachable inside the viewed Business.
     */
    public function allowsMenuEntry(string $routeName): bool
    {
        return in_array($this->classifyByName($routeName), [
            ViewAsRouteClass::BusinessScoped,
            ViewAsRouteClass::ContextScoped,
            ViewAsRouteClass::Safe,
            ViewAsRouteClass::RedirectToViewed,
        ], true);
    }

    /**
     * The routes this inventory must cover: every authenticated customer
     * route — named `customer.*` / `user.*` / `verification.*` /
     * `pusher.auth`, or carrying the `auth` middleware — excluding the admin
     * portal. Shared with the boundary test so the universe cannot drift.
     *
     * @return array<int, Route>
     */
    public static function universe(?RouteCollectionInterface $routes = null): array
    {
        $routes ??= RouteFacade::getRoutes();
        $universe = [];

        foreach ($routes as $route) {
            $name = $route->getName() ?? '';

            if (str_starts_with($name, 'admin.')) {
                continue;
            }

            $middleware = $route->middleware();

            if (str_starts_with($name, 'customer.')
                || str_starts_with($name, 'user.')
                || str_starts_with($name, 'verification.')
                || $name === 'pusher.auth'
                || $name === 'logout'
                || in_array('auth', $middleware, true)) {
                $universe[] = $route;
            }
        }

        return $universe;
    }
}
