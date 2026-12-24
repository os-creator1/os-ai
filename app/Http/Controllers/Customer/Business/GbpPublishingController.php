<?php

namespace App\Http\Controllers\Customer\Business;

use App\Enums\Entitlement\PlatformFeature;
use App\Http\Controllers\Customer\Business\Concerns\ResolvesBusinessTenancy;
use App\Http\Controllers\Customer\CustomerBaseController;
use App\Library\GbpAutopilot\Authorizations;
use App\Library\GbpPublishing\GbpPublishDrafter;
use App\Library\GbpPublishing\GbpPublisher;
use App\Library\Workspace\WorkspaceManagementAuthority;
use App\Models\Business;
use App\Models\BusinessGoogleLocation;
use App\Models\GbpAutopilotAuthorization;
use App\Models\GbpPublishItem;
use App\Models\Workspace;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Google publishing queue — the approval page (docs/product/GBP-PUBLISHING.md).
 *
 * Drafted posts, photo uploads and review replies wait here. Nothing reaches Google until a person ticks items and
 * approves them; the approval is recorded per item. Tenancy chain as every GBP page: Workspace -> Business inside it
 * -> access -> Active -> GoogleBusinessProfileModule entitlement. view_google_business_profile reads;
 * manage_google_business_profile (through WorkspaceManagementAuthority, like GBP) approves, edits, rejects, drafts.
 * Every mismatch is a 404; an item is resolved by uid inside the Business only.
 */
class GbpPublishingController extends CustomerBaseController
{
    use ResolvesBusinessTenancy;

    public function __construct(
        private readonly GbpPublisher $publisher,
        private readonly GbpPublishDrafter $drafter,
        private readonly WorkspaceManagementAuthority $authority,
    ) {
    }

    public function queue(string $workspaceUid, string $businessUid): View
    {
        [$workspace, $business] = $this->tenancy($workspaceUid, $businessUid);
        $this->authorize('view_google_business_profile');

        $items = GbpPublishItem::query()->where('business_id', $business->id)
            ->with(['asset', 'binding.businessLocation'])
            ->orderByRaw("FIELD(status, 'draft', 'approved', 'sending', 'failed', 'published', 'rejected')")
            ->orderByDesc('id')
            ->limit(120)
            ->get();

        return view('customer.business.googleBusinessProfile.queue', [
            'workspaceUid' => $workspaceUid,
            'businessUid' => $businessUid,
            'business' => $business,
            'enabled' => GbpPublisher::enabled(),
            'canManage' => $this->authority->mayManage($workspace, 'manage_google_business_profile'),
            'drafts' => $items->where('status', GbpPublishItem::STATUS_DRAFT)->values(),
            'waiting' => $items->whereIn('status', [GbpPublishItem::STATUS_APPROVED, GbpPublishItem::STATUS_SENDING])->values(),
            'done' => $items->whereIn('status', [GbpPublishItem::STATUS_PUBLISHED, GbpPublishItem::STATUS_FAILED, GbpPublishItem::STATUS_REJECTED])->take(30)->values(),
            'autopilot' => GbpAutopilotAuthorization::query()->where('business_id', $business->id)->whereNull('revoked_at')->get(),
            'hasBinding' => BusinessGoogleLocation::query()->where('business_id', $business->id)->exists(),
            'selfManaged' => app(\App\Library\GbpAutopilot\SelfManaged::class)->available($business),
        ]);
    }

    public function approve(Request $request, string $workspaceUid, string $businessUid): RedirectResponse
    {
        [, $business] = $this->managed($workspaceUid, $businessUid);
        $uids = $this->selected($request);

        $result = $this->publisher->approve(Auth::user(), $business, $uids);
        $message = $result['approved'] === 1 ? '1 item approved. It goes to Google within a few minutes.'
            : $result['approved'] . ' items approved. They go to Google within a few minutes.';

        if ($result['refused'] !== []) {
            $message .= ' ' . count($result['refused']) . ' could not be approved: the text is empty or too long for Google.';
        }

        return $this->back($workspaceUid, $businessUid, $message, $result['approved'] > 0 ? 'success' : 'error');
    }

    public function reject(Request $request, string $workspaceUid, string $businessUid): RedirectResponse
    {
        [, $business] = $this->managed($workspaceUid, $businessUid);
        $rejected = $this->publisher->reject($business, $this->selected($request));

        return $this->back($workspaceUid, $businessUid, $rejected === 1 ? '1 item removed.' : $rejected . ' items removed.');
    }

    public function update(Request $request, string $workspaceUid, string $businessUid, string $itemUid): RedirectResponse
    {
        [, $business] = $this->managed($workspaceUid, $businessUid);
        $item = GbpPublishItem::query()->where('business_id', $business->id)->where('uid', $itemUid)->firstOrFail();
        abort_unless($item->isEditable() && $item->kind !== GbpPublishItem::KIND_PHOTO, 404);

        $max = $item->kind === GbpPublishItem::KIND_POST ? GbpPublishItem::POST_MAX_CHARS : 4000;
        $input = $request->validate(['body' => ['required', 'string', 'max:' . $max]]);
        $body = trim($input['body']);

        if ($item->kind === GbpPublishItem::KIND_REVIEW_REPLY && strlen($body) > GbpPublishItem::REPLY_MAX_BYTES) {
            return $this->back($workspaceUid, $businessUid, 'That reply is too long for Google.', 'error');
        }

        GbpPublishItem::query()->whereKey($item->id)->where('status', GbpPublishItem::STATUS_DRAFT)->update(['body' => $body, 'updated_at' => now()]);

        return $this->back($workspaceUid, $businessUid, 'Saved.');
    }

    /** The business may always stop what its agency runs automatically; unsent items go back to waiting. */
    public function stopAutopilot(string $workspaceUid, string $businessUid, Authorizations $authorizations): RedirectResponse
    {
        [, $business] = $this->managed($workspaceUid, $businessUid);
        $agencies = GbpAutopilotAuthorization::query()->where('business_id', $business->id)->whereNull('revoked_at')->pluck('agency_workspace_id')->unique();
        foreach (Workspace::query()->whereIn('id', $agencies)->get() as $agency) {
            $authorizations->revoke(Auth::user(), $agency, $business, null, 'Stopped by the business.');
        }

        return $this->back($workspaceUid, $businessUid, 'Automatic publishing is stopped. Nothing goes to Google without an approval.');
    }

    /** Draft from the website now instead of waiting for the daily pass (posts and photos only; no Google call). */
    public function draft(string $workspaceUid, string $businessUid): RedirectResponse
    {
        [, $business] = $this->managed($workspaceUid, $businessUid);

        if (! GbpPublisher::enabled()) {
            return $this->back($workspaceUid, $businessUid, 'Google publishing is not switched on yet.', 'error');
        }

        $key = 'gbp-queue-draft:' . $business->id;
        if (RateLimiter::tooManyAttempts($key, 3)) {
            return $this->back($workspaceUid, $businessUid, 'Drafted a moment ago. Try again later.', 'error');
        }
        RateLimiter::hit($key, 600);

        $drafted = 0;
        foreach (BusinessGoogleLocation::query()->where('business_id', $business->id)->where('has_voice_of_merchant', true)->get() as $binding) {
            $drafted += $this->drafter->draftFromWebsite($business, $binding);
        }

        return $this->back($workspaceUid, $businessUid, $drafted === 0
            ? 'Nothing new to draft: add photos to your website gallery and publish it, or wait for this week\'s post.'
            : $drafted . ' new drafts are ready to check.');
    }

    /** @return array{0: Workspace, 1: Business} */
    private function tenancy(string $workspaceUid, string $businessUid): array
    {
        return $this->resolveEntitledBusinessTenancy($workspaceUid, $businessUid, PlatformFeature::GoogleBusinessProfileModule->value);
    }

    /** @return array{0: Workspace, 1: Business} */
    private function managed(string $workspaceUid, string $businessUid): array
    {
        $resolved = $this->tenancy($workspaceUid, $businessUid);

        if (! $this->authority->mayManage($resolved[0], 'manage_google_business_profile')) {
            throw new AuthorizationException();
        }

        return $resolved;
    }

    /** @return list<string> */
    private function selected(Request $request): array
    {
        $input = $request->validate(['items' => ['required', 'array', 'max:200'], 'items.*' => ['string', 'max:64']]);

        return array_values($input['items']);
    }

    private function back(string $workspaceUid, string $businessUid, string $message, string $status = 'success'): RedirectResponse
    {
        return redirect()->route('customer.workspaces.businesses.gbp-queue.index', [$workspaceUid, $businessUid])
            ->with(['status' => $status, 'message' => $message]);
    }
}
