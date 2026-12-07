<?php

namespace App\Library\ViewAs;

use Illuminate\Http\Request;
use Illuminate\Routing\Route;

/**
 * Contract §5.5 "Prohibited while viewing": changing the payer; funding
 * the wallet; purchasing or releasing a phone resource; changing plan or
 * any Business/location slot; changing Workspace staff; entering or
 * revealing any provider credential; deleting data; starting or switching
 * view-as/context. Matched on route NAME, HTTP method and — for the few
 * routes registered without a name — the controller action; never on the
 * URL text.
 *
 * Every list below is a CLOSED inventory guarded by
 * tests/Feature/Security/ViewAsRouteBoundaryTest.php: adding a route in one
 * of these capability families without listing it here fails that test.
 * The Slice 1A physical-location allocation family
 * (`customer.workspaces.businesses.locations.allocations.*`) is a plan/slot
 * mutation and is listed ahead of its arrival.
 */
final class ViewAsProhibitedActions
{
    /** Exact route names. */
    public const EXACT = [
        // starting or switching view-as / context
        'customer.view-as.start',
        'customer.context.business.switch',
        'customer.context.account.switch',
        'user.switch_view',
        'user.account.login_as',
        // Workspace / account structure, plan, slots
        'customer.workspaces.store',
        'customer.workspaces.rename',
        'customer.workspaces.deactivate',
        'customer.workspaces.reactivate',
        'customer.workspaces.ownership.transfer',
        'customer.workspaces.businesses.store',
        'customer.workspaces.businesses.reassign',
        // choosing which of the Agency's own numbers (and so whose Telnyx account) sends its texts
        'customer.workspaces.prospecting.phone-messaging.sender',
        // phone / keyword resources
        'customer.numbers.release',
        'customer.keywords.release',
        'customer.keywords.remove-mms',
        // provider credentials and provisioning (Google Business Profile)
        'customer.workspaces.businesses.gbp.connect',
        'customer.workspaces.businesses.gbp.disconnect',
        'customer.workspaces.businesses.gbp.refresh',
        'customer.workspaces.businesses.gbp.bind',
        'customer.workspaces.businesses.gbp.unbind',
        'customer.gbp.oauth.callback',
        // provider credentials, account choice, settings and refresh (Google Ads)
        'customer.workspaces.businesses.ads.connect',
        'customer.workspaces.businesses.ads.accounts',
        'customer.workspaces.businesses.ads.accounts.select',
        'customer.workspaces.businesses.ads.disconnect',
        'customer.workspaces.businesses.ads.settings.update',
        'customer.workspaces.businesses.ads.refresh',
        'customer.ads.oauth.callback',
        // Meta Ads V1 (contract 24 §8): the fixed Meta OAuth callback, and the account
        // listing GET (it asks Meta for the client's ad accounts: a provider call, like Google's).
        'customer.ads.meta.oauth.callback',
        'customer.workspaces.businesses.ads.meta.accounts',
        // provider credentials and sending as the Business (Business Email)
        'customer.workspaces.businesses.email.connect',
        'customer.workspaces.businesses.email.disconnect',
        'customer.workspaces.businesses.email.send',
        'customer.email.oauth.callback',
        // inbound-call routing and forwarding numbers: where a client's calls (and talk-time cost) go is the client's own decision
        'customer.workspaces.businesses.calling.update',
        'customer.workspaces.businesses.calling.forward.verify',
        'customer.workspaces.businesses.calling.forward.confirm',
        'customer.workspaces.businesses.calling.forward.remove',
        // Zoom (native meetings): authorizing, disconnecting or retrying a client's Zoom host is the client's own act.
        // An Agency never connects its own Zoom for a client Business.
        'customer.workspaces.businesses.calendar.integrations.zoom.connect',
        'customer.workspaces.businesses.calendar.integrations.zoom.disconnect',
        'customer.workspaces.businesses.calendar.appointments.zoom-retry',
        'customer.zoom.oauth.callback',
        // API credentials / sending-server configuration
        'customer.developer.generate',
        'customer.developer.server',
        'customer.developer.webhook',
        // deleting data (names that carry no .destroy/.delete suffix)
        'customer.contact.delete-contact-field',
        'customer.workspaces.businesses.contact.delete-contact-field',
        'user.account.delete',
        // bringing an archived SEO keyword back can put a rank-tracked keyword (and so the client's paid
        // checks and slots) back in play; treated as spend-class like the rank routes below
        'customer.workspaces.businesses.seo.keywords.reactivate',
        // spending the viewed client's AI allowance (AI-3, contract §15.5)
        'customer.workspaces.businesses.performance.explain',
        // funding the actor's own account
        'user.account.top_up',
        'user.account.pay',
    ];

    /** Route-name prefixes (everything under them). */
    public const PREFIXES = [
        // Lane C §C6 — a View As actor may never fabricate a client's
        // financial consent, nor configure the agency's own revenue. The
        // domain refuses both outright; naming them here means the request
        // does not even reach it, and the refusal is visible to an operator
        // reading this list. The CLIENT's read-only agency-plan page is
        // allowed below, because seeing what an account is billed is ordinary
        // support work.
        'customer.workspaces.agency-plan.',
        'customer.workspaces.agency.saas.',
        // Agency V1 completion — the Agency's own brand is its identity, not
        // something a View As session (which is "the client") may read or
        // change. Both the page and the save are refused outright.
        'customer.workspaces.agency.white-label.',
        'customer.workspaces.agency.site.',
        // The Agency's own operating workspace is set up by the Agency, never as "the client".
        'customer.workspaces.agency.operations.',
        'customer.workspaces.members.',
        'customer.workspaces.additional-business-slots.',
        'customer.workspaces.businesses.locations.allocations.',
        'customer.workspaces.businesses.usage-billing.',
        'customer.workspaces.businesses.channels.',
        'customer.workspaces.prospecting.channels.',
        'customer.channels.',
        'customer.subscriptions.',
        'customer.numbers.',
        'customer.senderid.',
        'customer.keywords.',
        'customer.sub_accounts.',
        'customer.top_up.',
        'customer.payment.',
        'customer.callback.',
        'user.callback.',
        'user.registers.',
        'customer.gbp.oauth.',
        'customer.ads.oauth.',
        'customer.ads.meta.oauth.',
        'customer.email.oauth.',
        // Contract 21 §7 — the authenticated V1 signup re-entry and its hosted
        // Checkout return buy a lane-A plan for the ACTOR's own account. A View
        // As session never starts, resumes or confirms a platform purchase.
        'signup.',
        // Private Offers: accepting terms, paying and returning from Checkout
        // commit the ACTOR's own account to a price. Never done while viewing.
        'offers.',
    ];

    /** GET-only read exceptions inside the prefixes above. */
    public const ALLOWED_READS = [
        // Lane C — reading what an account is billed by its agency is ordinary
        // support work. Every action on that page that moves money is a POST,
        // or the GET that returns from hosted Checkout, and none of those is
        // listed here.
        'customer.workspaces.agency-plan.show',
        'customer.workspaces.agency.saas.stripe',
        'customer.workspaces.agency.saas.plans',
        'customer.workspaces.agency.saas.revenue',
        'customer.workspaces.businesses.usage-billing.show',
        'customer.subscriptions.index',
        'customer.numbers.index',
        'customer.senderid.index',
        'customer.keywords.index',
    ];

    /** Controller actions of routes registered without a name of their own. */
    public const ACTIONS = [
        'App\Http\Controllers\Customer\KeywordController@payment',
        'App\Http\Controllers\Customer\NumberController@payment',
        'App\Http\Controllers\Customer\SenderIDController@payment',
        'App\Http\Controllers\Customer\SubscriptionController@changePlan',
        'App\Http\Controllers\Customer\SubscriptionController@checkoutPurchase',
        'App\Http\Controllers\Customer\SubscriptionController@renewPost',
        'App\Http\Controllers\User\AccountController@checkoutTopUp',
    ];

    /**
     * Google Ads Module V1 — EVERY non-GET route under the `ads.` prefix is
     * prohibited while viewing, by PATTERN rather than by listing: connect,
     * account choice, settings, refresh and every change made in the
     * Business's Google Ads account (pause/resume, add negative keyword) are
     * credential- or spend-class actions a View As actor never takes for the
     * client. A route added later under the prefix is covered the moment it
     * is registered; the read pages (GET) stay viewable. SEO rank tracking
     * (spend-class, below) is held to the same rule.
     */
    public const NON_GET_PROHIBITED_PREFIXES = [
        'customer.workspaces.businesses.ads.',
        // SEO rank tracking is SPEND-class: starting or resuming tracking and
        // "Check now" commit the viewed client's paid-provider allowance (budget
        // authority SeoRankTrackingBudget), exactly like a change in the client's
        // Ads account, so they are prohibited by PATTERN here too — keyword
        // tracking (`...seo.keywords.rank.*`: track) and rank targets
        // (`...seo.rank-targets.*`: stop, restart, check). The read pages (GET) and
        // the ordinary SEO keyword edits (`...seo.keywords.*`) stay available;
        // the add-keyword form's "track rank" box is closed in SeoKeywordsController.
        'customer.workspaces.businesses.seo.keywords.rank.',
        'customer.workspaces.businesses.seo.rank-targets.',
        // SEO Backlinks: approving sends an email from the viewed client's own connected mailbox to a third party, so no
        // write beneath it (approve, draft, add contact, add source, dismiss, block) is available to a View As actor.
        'customer.workspaces.businesses.seo.backlinks.',
    ];

    /** Name suffixes that delete data (non-GET only). */
    public const DELETING_SUFFIXES = ['.destroy', '.delete', '.batch_action', '.release'];

    public function isProhibited(Request $request): bool
    {
        $route = $request->route();

        if ($route === null) {
            return false;
        }

        return $this->isProhibitedRoute($route, $request->getMethod());
    }

    public function isProhibitedRoute(Route $route, string $method): bool
    {
        $method = strtoupper($method);
        $name = $route->getName() ?? '';
        $action = $route->getAction('uses');
        $action = is_string($action) ? ltrim($action, '\\') : '';

        if ($method === 'DELETE') {
            return true;
        }

        if (in_array($name, self::ALLOWED_READS, true) && $method === 'GET') {
            return false;
        }

        if (in_array($name, self::EXACT, true)) {
            return true;
        }

        foreach (self::PREFIXES as $prefix) {
            if (str_starts_with($name, $prefix)) {
                return true;
            }
        }

        if ($action !== '' && in_array($action, self::ACTIONS, true)) {
            return true;
        }

        if ($method !== 'GET' && $method !== 'HEAD') {
            foreach (self::NON_GET_PROHIBITED_PREFIXES as $prefix) {
                if (str_starts_with($name, $prefix)) {
                    return true;
                }
            }

            foreach (self::DELETING_SUFFIXES as $suffix) {
                if (str_ends_with($name, $suffix)) {
                    return true;
                }
            }
        }

        return false;
    }

    public function refusalMessage(): string
    {
        return 'That action is not available while you are viewing this client account. Exit the client view to continue.';
    }
}
