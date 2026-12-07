<?php

namespace App\Http\Controllers\Customer\Business;

use App\Enums\Entitlement\PlatformFeature;
use App\Exceptions\Seo\SeoBacklinkException;
use App\Http\Controllers\Customer\Business\Concerns\ResolvesBusinessTenancy;
use App\Http\Controllers\Customer\CustomerBaseController;
use App\Jobs\Seo\RunSeoBacklinkCheckJob;
use App\Library\Seo\Backlinks\SeoBacklinkManager;
use App\Models\Business;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * SEO -> Backlinks. Reads need `view_seo`, every write needs `manage_seo`; both need the SeoModule entitlement and a
 * Business the actor may reach (a foreign or unentitled Business is a 404, never a 403). Every record is addressed by uid
 * and resolved through the Business AND the actor's Location access inside SeoBacklinkManager, so another Business's
 * record, or one at a Location the actor cannot reach, is indistinguishable from a missing one.
 *
 * The Backlinks page and the Business Home "next best move" open the SAME record in the SAME drawer: both link to
 * `backlinks.show`, which is the Backlinks page rendered with that record's drawer open.
 */
class SeoBacklinksController extends CustomerBaseController
{
    use ResolvesBusinessTenancy;

    public function __construct(private readonly SeoBacklinkManager $backlinks)
    {
    }

    public function listing(string $workspaceUid, string $businessUid): View
    {
        return $this->page($workspaceUid, $businessUid, null);
    }

    public function show(string $workspaceUid, string $businessUid, string $opportunityUid): View
    {
        return $this->page($workspaceUid, $businessUid, $opportunityUid);
    }

    public function addSource(Request $request, string $workspaceUid, string $businessUid): RedirectResponse
    {
        [, $business] = $this->tenancy($workspaceUid, $businessUid);
        $this->authorize('manage_seo');

        $input = $request->validate([
            'venue_name' => ['required', 'string', 'max:191'],
            'url' => ['required', 'string', 'max:2048'],
        ]);

        return $this->attempt($workspaceUid, $businessUid, null, 'Saved. We will check that page shortly and only show what we actually find on it.', function () use ($business, $input): void {
            $venue = $this->backlinks->addSource(Auth::user(), $business, $input['venue_name'], $input['url']);
            dispatch(new RunSeoBacklinkCheckJob((int) $business->id));
            unset($venue);
        });
    }

    public function saveDraft(Request $request, string $workspaceUid, string $businessUid, string $opportunityUid): RedirectResponse
    {
        [, $business] = $this->tenancy($workspaceUid, $businessUid);
        $this->authorize('manage_seo');

        $input = $request->validate(['subject' => ['required', 'string', 'max:255'], 'body' => ['required', 'string', 'max:6000']]);

        return $this->attempt($workspaceUid, $businessUid, $opportunityUid, 'Draft saved. Nothing was sent.', function () use ($business, $opportunityUid, $input): void {
            $this->backlinks->saveDraft(Auth::user(), $business, $opportunityUid, $input['subject'], $input['body']);
        });
    }

    public function setRecipient(Request $request, string $workspaceUid, string $businessUid, string $opportunityUid): RedirectResponse
    {
        [, $business] = $this->tenancy($workspaceUid, $businessUid);
        $this->authorize('manage_seo');

        $input = $request->validate(['email' => ['required', 'string', 'max:191'], 'first_name' => ['nullable', 'string', 'max:100']]);

        return $this->attempt($workspaceUid, $businessUid, $opportunityUid, 'Contact added. Review the message, then approve it.', function () use ($business, $opportunityUid, $input): void {
            $this->backlinks->setRecipient(Auth::user(), $business, $opportunityUid, $input['email'], $input['first_name'] ?? null);
        });
    }

    public function approve(Request $request, string $workspaceUid, string $businessUid, string $opportunityUid): RedirectResponse
    {
        [, $business] = $this->tenancy($workspaceUid, $businessUid);
        $this->authorize('manage_seo');

        $input = $request->validate(['subject' => ['required', 'string', 'max:255'], 'body' => ['required', 'string', 'max:6000']]);

        $back = redirect()->route('customer.workspaces.businesses.seo.backlinks.show', [$workspaceUid, $businessUid, $opportunityUid]);

        try {
            $outcome = $this->backlinks->approveAndSend(Auth::user(), $business, $opportunityUid, $input['subject'], $input['body']);
        } catch (SeoBacklinkException $e) {
            if ($e->reason === SeoBacklinkException::ACCESS_DENIED) {
                abort(404);
            }

            return $back->with(['status' => 'error', 'message' => $e->customerMessage()]);
        }

        $who = trim((string) $outcome['opportunity']->request?->approvedBy?->displayName());

        [$status, $message] = match ($outcome['outcome']) {
            'sent' => ['success', 'Request sent. We will check whether the link appears.'],
            'already' => ['success', 'This request was already sent' . ($who ? ' by ' . $who : '') . '. Nothing more was sent.'],
            'unconfirmed' => ['error', 'The email was handed off but we could not confirm it. Check your sent mail before trying again.'],
            default => ['error', 'The email could not be sent (' . $this->reasonText((string) $outcome['opportunity']->request?->failure_reason) . '). Your message is saved; you can try again.'],
        };

        return $back->with(['status' => $status, 'message' => $message]);
    }

    public function dismiss(string $workspaceUid, string $businessUid, string $opportunityUid): RedirectResponse
    {
        [, $business] = $this->tenancy($workspaceUid, $businessUid);
        $this->authorize('manage_seo');

        return $this->attempt($workspaceUid, $businessUid, null, 'Dismissed. No email was sent.', function () use ($business, $opportunityUid): void {
            $this->backlinks->dismiss(Auth::user(), $business, $opportunityUid);
        });
    }

    public function restore(string $workspaceUid, string $businessUid, string $opportunityUid): RedirectResponse
    {
        [, $business] = $this->tenancy($workspaceUid, $businessUid);
        $this->authorize('manage_seo');

        return $this->attempt($workspaceUid, $businessUid, $opportunityUid, 'Restored.', function () use ($business, $opportunityUid): void {
            $this->backlinks->restore(Auth::user(), $business, $opportunityUid);
        });
    }

    public function blockVenue(string $workspaceUid, string $businessUid, string $opportunityUid): RedirectResponse
    {
        [, $business] = $this->tenancy($workspaceUid, $businessUid);
        $this->authorize('manage_seo');

        return $this->attempt($workspaceUid, $businessUid, null, 'We will not suggest this venue again. No email was sent.', function () use ($business, $opportunityUid): void {
            $this->backlinks->blockVenue(Auth::user(), $business, $opportunityUid);
        });
    }

    private function page(string $workspaceUid, string $businessUid, ?string $openUid): View
    {
        [, $business] = $this->tenancy($workspaceUid, $businessUid);
        $this->authorize('view_seo');

        $overview = $this->backlinks->overview($business, Auth::user());
        $open = $openUid === null ? null : $this->backlinks->find($business, Auth::user(), $openUid);

        abort_if($openUid !== null && $open === null, 404);

        return view('customer.business.seo.backlinks', [
            'workspaceUid' => $workspaceUid,
            'businessUid' => $businessUid,
            'business' => $business,
            'overview' => $overview,
            'open' => $open,
            'canManage' => Auth::user()->can('manage_seo'),
            // The connected business mailbox a request goes out from (null: nothing is connected, Approve is disabled).
            'fromEmail' => app(\App\Library\BusinessEmail\BusinessEmailSenderResolver::class)->defaultFor($business)?->mailbox_email,
            'routeBase' => 'customer.workspaces.businesses.seo.backlinks.',
            'params' => [$workspaceUid, $businessUid],
        ]);
    }

    /** @return array{0: \App\Models\Workspace, 1: Business} */
    private function tenancy(string $workspaceUid, string $businessUid): array
    {
        return $this->resolveEntitledBusinessTenancy($workspaceUid, $businessUid, PlatformFeature::SeoModule->value);
    }

    private function attempt(string $workspaceUid, string $businessUid, ?string $openUid, string $success, callable $action): RedirectResponse
    {
        $back = $openUid === null
            ? redirect()->route('customer.workspaces.businesses.seo.backlinks.index', [$workspaceUid, $businessUid])
            : redirect()->route('customer.workspaces.businesses.seo.backlinks.show', [$workspaceUid, $businessUid, $openUid]);

        try {
            $action();
        } catch (SeoBacklinkException $e) {
            if ($e->reason === SeoBacklinkException::ACCESS_DENIED) {
                abort(404);
            }

            return $back->with(['status' => 'error', 'message' => $e->customerMessage()]);
        }

        return $success === '' ? $back : $back->with(['status' => 'success', 'message' => $success]);
    }

    private function reasonText(string $reason): string
    {
        return match ($reason) {
            'disconnected_account', 'authentication_expired' => 'your business email needs to be reconnected',
            'recipient_invalid' => 'the address was refused',
            'send_limit_exceeded' => 'too many emails were sent recently',
            'temporary_provider_failure', 'provider_rate_limited' => 'your email provider had a temporary problem',
            '' => 'unknown reason',
            default => str_replace('_', ' ', $reason),
        };
    }
}
