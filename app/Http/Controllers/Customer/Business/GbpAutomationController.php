<?php

namespace App\Http\Controllers\Customer\Business;

use App\Enums\Entitlement\PlatformFeature;
use App\Http\Controllers\Customer\Business\Concerns\ResolvesBusinessTenancy;
use App\Http\Controllers\Customer\Concerns\ManagesGbpProfile;
use App\Http\Controllers\Customer\CustomerBaseController;
use App\Jobs\AgencySeo\RefreshAgencySeoClient;
use App\Library\AgencySeo\AgencySeoContext;
use App\Library\AgencySeo\Approvals;
use App\Library\AgencySeo\ExecutionRefused;
use App\Library\AgencySeo\TaskStatus;
use App\Library\GbpAutopilot\Authorizations;
use App\Library\GbpAutopilot\CalendarPreview;
use App\Library\GbpAutopilot\GbpSettings;
use App\Library\GbpAutopilot\Performance;
use App\Library\GbpAutopilot\SelfManaged;
use App\Library\Workspace\WorkspaceManagementAuthority;
use App\Models\AgencySeoTask;
use App\Models\Business;
use App\Models\Workspace;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * A business that runs its own Google profile automation. Same tenancy chain as the publishing queue (Workspace,
 * Business, access, Active, Google Business Profile entitlement; anything else is a 404). Changing anything needs
 * manage_google_business_profile; Autopilot authorization is the account owner's alone. A business an agency manages
 * can see that here but cannot run a second automation.
 */
class GbpAutomationController extends CustomerBaseController
{
    use ManagesGbpProfile, ResolvesBusinessTenancy;

    public function __construct(
        private readonly SelfManaged $self,
        private readonly AgencySeoContext $context,
        private readonly WorkspaceManagementAuthority $authority,
    ) {}

    public function show(Request $request, string $workspaceUid, string $businessUid): View
    {
        [$workspace, $business] = $this->tenancy($workspaceUid, $businessUid);
        $this->authorize('view_google_business_profile');
        $available = $this->self->available($business);
        $enrolled = $available && $this->self->enrolled($business);

        $data = ['agencyWorkspace' => $workspace, 'business' => $business, 'available' => $available, 'enrolled' => $enrolled];
        if ($enrolled) {
            $data += $this->profileData($workspace, $business) + [
                'tasks' => AgencySeoTask::query()->where('agency_workspace_id', $workspace->id)->where('business_id', $business->id)
                    // Only what MotionGrove carries out; the things done on Google are listed separately.
                    ->whereIn('action_type', ['gbp_item', 'gbp_profile', 'content'])
                    ->where('status', TaskStatus::AwaitingApproval->value)->orderBy('scheduled_for')->orderBy('id')->limit(40)->get(),
                'report' => $request->boolean('report')
                    ? app(Performance::class)->section($workspace, $business, now()->subMonthNoOverflow()->startOfMonth()) : null,
            ];
        }

        return view('customer.gbp.automation', $data);
    }

    /** The next 30 days as they would look. Read-only; `reviews=1` also reads current reviews (for those who may manage). */
    public function preview(Request $request, string $workspaceUid, string $businessUid): View
    {
        [$workspace, $business] = $request->boolean('reviews') ? $this->managed($workspaceUid, $businessUid) : $this->tenancy($workspaceUid, $businessUid);
        $this->authorize('view_google_business_profile');
        abort_unless($this->self->available($business) && $this->self->enrolled($business), 404);
        $preview = app(CalendarPreview::class);
        $data = $preview->build($workspace, $business);
        if ($request->boolean('reviews')) {
            $data['replies'] = $preview->replyExamples($workspace, $business);
        }

        return view('customer.gbp.preview', ['business' => $business, 'preview' => $data,
            'back' => route('customer.workspaces.businesses.gbp-automation.show', [$workspace->uid, $business->uid]),
            'self_url' => route('customer.workspaces.businesses.gbp-automation.preview', [$workspace->uid, $business->uid])]);
    }

    public function settings(Request $request, string $workspaceUid, string $businessUid): RedirectResponse
    {
        [$workspace, $business] = $this->managed($workspaceUid, $businessUid);
        $response = $this->saveSettings($request, $workspace, $business);
        // The first read and the first month of drafts, without waiting for the daily run.
        RefreshAgencySeoClient::dispatch((int) $workspace->id, (int) $business->id);

        return $response;
    }

    public function pause(Request $request, string $workspaceUid, string $businessUid): RedirectResponse
    {
        [$workspace, $business] = $this->managed($workspaceUid, $businessUid);
        $pause = $request->boolean('pause');
        $this->context->clientSettings((int) $workspace->id, (int) $business->id)->fill(['paused_at' => $pause ? now() : null])->save();

        return back()->with(['status' => 'success', 'message' => $pause ? 'Paused. Nothing is sent to Google until you resume.' : 'Resumed.']);
    }

    public function authorizeOperation(Request $request, string $workspaceUid, string $businessUid): RedirectResponse
    {
        return $this->grantOperation($request, ...$this->managed($workspaceUid, $businessUid));
    }

    public function revoke(Request $request, string $workspaceUid, string $businessUid): RedirectResponse
    {
        return $this->revokeOperation($request, ...$this->managed($workspaceUid, $businessUid));
    }

    public function change(Request $request, string $workspaceUid, string $businessUid): RedirectResponse
    {
        return $this->requestChange($request, ...$this->managed($workspaceUid, $businessUid));
    }

    public function restore(string $workspaceUid, string $businessUid, string $changeUid): RedirectResponse
    {
        return $this->restoreChange(...$this->managed($workspaceUid, $businessUid), changeUid: $changeUid);
    }

    public function acknowledge(string $workspaceUid, string $businessUid, string $changeUid): RedirectResponse
    {
        return $this->acknowledgeChange($this->managed($workspaceUid, $businessUid)[1], $changeUid);
    }

    public function offer(Request $request, string $workspaceUid, string $businessUid): RedirectResponse
    {
        return $this->createOffer($request, ...$this->managed($workspaceUid, $businessUid));
    }

    public function media(Request $request, string $workspaceUid, string $businessUid): RedirectResponse
    {
        return $this->decideMedia($request, $this->managed($workspaceUid, $businessUid)[1]);
    }

    public function approve(Request $request, string $workspaceUid, string $businessUid, string $taskUid, Approvals $approvals): RedirectResponse
    {
        [$workspace, $business] = $this->managed($workspaceUid, $businessUid);
        $this->ownTask($workspace, $business, $taskUid);
        $token = (string) $request->validate(['token' => ['required', 'string', 'max:64']])['token'];

        return $this->attempt(function () use ($approvals, $workspace, $taskUid, $token) {
            $approvals->approve(Auth::user(), $workspace, $taskUid, $token);

            return 'Approved.';
        });
    }

    public function reject(string $workspaceUid, string $businessUid, string $taskUid, Approvals $approvals): RedirectResponse
    {
        [$workspace, $business] = $this->managed($workspaceUid, $businessUid);
        $this->ownTask($workspace, $business, $taskUid);

        return $this->attempt(function () use ($approvals, $workspace, $taskUid) {
            $approvals->reject(Auth::user(), $workspace, $taskUid);

            return 'Removed.';
        });
    }

    /** A task uid from another business in the same workspace is a 404 here. */
    private function ownTask(Workspace $workspace, Business $business, string $uid): void
    {
        abort_unless(AgencySeoTask::query()->where('agency_workspace_id', $workspace->id)->where('business_id', $business->id)->where('uid', $uid)->exists(), 404);
    }

    /** @return array{0: Workspace, 1: Business} */
    private function tenancy(string $workspaceUid, string $businessUid): array
    {
        return $this->resolveEntitledBusinessTenancy($workspaceUid, $businessUid, PlatformFeature::GoogleBusinessProfileModule->value);
    }

    /** @return array{0: Workspace, 1: Business} a business this actor may manage and that manages itself */
    private function managed(string $workspaceUid, string $businessUid): array
    {
        [$workspace, $business] = $this->tenancy($workspaceUid, $businessUid);
        if (! $this->authority->mayManage($workspace, SelfManaged::PERMISSION)) {
            throw new AuthorizationException();
        }
        abort_unless($this->self->available($business), 404);

        return [$workspace, $business];
    }
}
