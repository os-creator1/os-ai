<?php

namespace App\Http\Controllers\Customer\Agency;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Customer\Agency\Concerns\AuthorizesAgencyWorkspace;
use App\Http\Controllers\Customer\Concerns\ManagesGbpProfile;
use App\Library\AgencySeo\ActivityLog;
use App\Library\AgencySeo\AgencySeoContext;
use App\Library\AgencySeo\AgencyView;
use App\Library\AgencySeo\ExecutionRefused;
use App\Library\AgencySeo\Gbp\ProfileWriter;
use App\Library\AgencySeo\TaskStatus;
use App\Library\GbpAutopilot\Authorizations;
use App\Library\GbpAutopilot\GbpSettings;
use App\Library\GbpAutopilot\Insights;
use App\Library\GbpPublishing\GbpPublisher;
use App\Library\LocalSeo\AgencySeoBoard;
use App\Library\Workspace\AgencyClientRelationshipManager;
use App\Models\AgencySeoContent;
use App\Models\AgencySeoTask;
use App\Models\Business;
use App\Models\GbpAutopilotAuthorization;
use App\Models\GbpProfileChange;
use App\Models\GbpPublishItem;
use App\Models\Workspace;
use App\Repositories\Contracts\WorkspaceRepository;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

/**
 * The agency's Google Business Profile screens (docs/seo/GBP-AUTOPILOT.md). Same authority as the rest of Client SEO:
 * a client that is not this agency's is a 404. Approvals stay on the existing approval queue.
 */
class AgencyGbpController extends Controller
{
    use AuthorizesAgencyWorkspace, ManagesGbpProfile;

    public function __construct(
        private readonly WorkspaceRepository $workspaces,
        private readonly AgencyClientRelationshipManager $relationships,
        private readonly AgencySeoContext $context,
        private readonly AgencySeoBoard $board,
        private readonly Authorizations $authorizations,
    ) {}

    public function index(string $workspaceUid): View
    {
        $agency = $this->authorizedAgency($workspaceUid);
        $businesses = collect($this->board->businesses($agency))->keyBy('id');
        $ids = $businesses->keys()->all() ?: [0];
        $insights = app(Insights::class);
        $pending = AgencySeoTask::query()->where('agency_workspace_id', $agency->id)->whereIn('business_id', $ids)
            ->where('status', TaskStatus::AwaitingApproval->value)->whereIn('action_type', ['gbp_item', 'gbp_profile', 'content'])
            ->selectRaw('business_id, count(*) as n')->groupBy('business_id')->pluck('n', 'business_id');
        $unanswered = GbpPublishItem::query()->whereIn('business_id', $ids)->where('kind', GbpPublishItem::KIND_REVIEW_REPLY)
            ->where('status', GbpPublishItem::STATUS_DRAFT)->selectRaw('business_id, count(*) as n')->groupBy('business_id')->pluck('n', 'business_id');
        $changes = GbpProfileChange::query()->whereIn('business_id', $ids)->where('status', 'open')->where('origin', 'external')
            ->selectRaw('business_id, count(*) as n')->groupBy('business_id')->pluck('n', 'business_id');
        $granted = GbpAutopilotAuthorization::query()->where('agency_workspace_id', $agency->id)->whereNull('revoked_at')->get()->groupBy('business_id');
        $failed = GbpPublishItem::query()->whereIn('business_id', $ids)->where('status', GbpPublishItem::STATUS_FAILED)
            ->where('updated_at', '>=', now()->subDays(30))->latest('updated_at')->limit(30)->get();

        $rows = $businesses->map(function (Business $business) use ($agency, $insights, $pending, $unanswered, $changes, $granted, $failed) {
            $checks = $insights->completeness($business);
            $known = array_filter($checks, fn ($c) => $c['ok'] !== null);

            return [
                'business' => $business,
                'mode' => GbpSettings::mode((int) $agency->id, (int) $business->id),
                'read' => $checks !== [],
                'done' => count(array_filter($known, fn ($c) => $c['ok'])), 'of' => count($known),
                'pending' => (int) ($pending[$business->id] ?? 0), 'unanswered' => (int) ($unanswered[$business->id] ?? 0),
                'changes' => (int) ($changes[$business->id] ?? 0), 'failed' => $failed->where('business_id', $business->id)->count(),
                'autopilot' => $granted->get($business->id)?->count() ?? 0,
                'paused' => $this->context->paused((int) $agency->id, (int) $business->id),
            ];
        })->values();

        return $this->page('gbp', $agency, [
            'rows' => $rows, 'businesses' => $businesses, 'failed' => $failed,
            'calendar' => $this->calendar($agency, $ids, $businesses),
            'defaults' => GbpSettings::agencyDefaults((int) $agency->id),
            'isOwner' => $this->context->maySpend(Auth::user(), $agency),
        ]);
    }

    public function client(string $workspaceUid, string $businessUid): View
    {
        [$agency, $business] = $this->scope($workspaceUid, $businessUid);

        return $this->page('gbp-client', $agency, ['business' => $business] + $this->profileData($agency, $business));
    }

    /** Set the mode of, or authorize Autopilot for, the clients that were explicitly ticked. */
    public function bulk(Request $request, string $workspaceUid): RedirectResponse
    {
        $agency = $this->authorizedAgency($workspaceUid);
        $input = $request->validate([
            'clients' => ['required', 'array', 'max:200'], 'clients.*' => ['string', 'max:64'],
            'mode' => ['required', 'in:manual,assisted,autopilot'],
            'operations' => ['array'], 'operations.*' => ['in:'.implode(',', array_keys(Authorizations::OPERATIONS))],
            'consent_note' => ['nullable', 'string', 'max:300'], 'confirmed' => ['nullable', 'boolean'],
        ]);
        // Resolve every client first: one that is not this agency's refuses the whole request.
        $businesses = array_map(fn (string $uid): Business => $this->business($agency, $uid), array_values(array_unique($input['clients'])));
        $operations = $input['mode'] === 'autopilot' ? ($input['operations'] ?? []) : [];

        return $this->attempt(function () use ($request, $agency, $businesses, $operations, $input) {
            if ($input['mode'] === 'autopilot') {
                if (! $this->context->maySpend(Auth::user(), $agency)) {
                    throw new ExecutionRefused('Only the agency owner can turn Autopilot on.');
                }
                if ($operations === [] || ! $request->boolean('confirmed')) {
                    throw new ExecutionRefused('Choose what may run automatically and confirm that each selected client agreed.');
                }
                if (mb_strlen(trim((string) ($input['consent_note'] ?? ''))) < 10) {
                    throw new ExecutionRefused('Record how the clients agreed (who, when, and where it is kept).');
                }
            }
            foreach ($businesses as $business) {
                $this->setMode($agency, $business, $input['mode']);
                foreach ($operations as $operation) {
                    $this->authorizations->grant(Auth::user(), $agency, $business, $operation, Authorizations::OPERATIONS[$operation][4], (string) $input['consent_note']);
                }
            }

            return count($businesses).' '.(count($businesses) === 1 ? 'client is' : 'clients are').' now in '.GbpSettings::MODES[$input['mode']].' mode.';
        });
    }

    public function defaults(Request $request, string $workspaceUid): RedirectResponse
    {
        $agency = $this->authorizedAgency($workspaceUid);
        $options = $this->options($request);
        $mode = $request->validate(['mode' => ['required', 'in:manual,assisted']])['mode'];
        $settings = $this->context->settings((int) $agency->id);
        $settings->gbp_defaults = $options + ['mode' => $mode];
        $settings->save();
        ActivityLog::record((int) $agency->id, null, 'settings', 'Google profile defaults were changed.', ['actor_user_id' => Auth::id(), 'trigger' => 'manual']);

        return back()->with(['status' => 'success', 'message' => 'Defaults saved. New clients start with them; Autopilot is always authorized client by client.']);
    }

    public function settings(Request $request, string $workspaceUid, string $businessUid): RedirectResponse
    {
        return $this->saveSettings($request, ...$this->scope($workspaceUid, $businessUid));
    }

    public function authorizeOperation(Request $request, string $workspaceUid, string $businessUid): RedirectResponse
    {
        return $this->grantOperation($request, ...$this->scope($workspaceUid, $businessUid));
    }

    public function revoke(Request $request, string $workspaceUid, string $businessUid): RedirectResponse
    {
        return $this->revokeOperation($request, ...$this->scope($workspaceUid, $businessUid));
    }

    public function change(Request $request, string $workspaceUid, string $businessUid): RedirectResponse
    {
        return $this->requestChange($request, ...$this->scope($workspaceUid, $businessUid));
    }

    public function restore(string $workspaceUid, string $businessUid, string $changeUid): RedirectResponse
    {
        return $this->restoreChange(...$this->scope($workspaceUid, $businessUid), changeUid: $changeUid);
    }

    public function acknowledge(string $workspaceUid, string $businessUid, string $changeUid): RedirectResponse
    {
        return $this->acknowledgeChange($this->scope($workspaceUid, $businessUid)[1], $changeUid);
    }

    public function offer(Request $request, string $workspaceUid, string $businessUid): RedirectResponse
    {
        return $this->createOffer($request, ...$this->scope($workspaceUid, $businessUid));
    }

    public function media(Request $request, string $workspaceUid, string $businessUid): RedirectResponse
    {
        return $this->decideMedia($request, $this->scope($workspaceUid, $businessUid)[1]);
    }

    /** Planned and queued posts for the next 30 days, by date. */
    private function calendar(Workspace $agency, array $ids, $businesses): \Illuminate\Support\Collection
    {
        return AgencySeoContent::query()->where('agency_workspace_id', $agency->id)->whereIn('business_id', $ids)->where('type', 'gbp_post')
            ->whereBetween('scheduled_for', [now()->toDateString(), now()->addDays(30)->toDateString()])
            ->orderBy('scheduled_for')->limit(200)->get()
            ->map(function (AgencySeoContent $c) use ($businesses) {
                $item = str_starts_with((string) $c->published_ref, 'gbp:') ? GbpPublishItem::query()->where('uid', substr($c->published_ref, 4))->value('status') : null;

                return ['date' => \Illuminate\Support\Carbon::parse($c->scheduled_for), 'client' => $businesses[$c->business_id]->name, 'text' => $c->body,
                    'state' => $item ?? ($c->published_at ? 'published' : 'planned')];
            });
    }

    private function business(Workspace $agency, string $uid): Business
    {
        return $this->board->business($agency, $uid) ?? abort(404);
    }

    /** @return array{0: Workspace, 1: Business} */
    private function scope(string $workspaceUid, string $businessUid): array
    {
        $agency = $this->authorizedAgency($workspaceUid);

        return [$agency, $this->business($agency, $businessUid)];
    }

    private function page(string $name, Workspace $agency, array $data): View
    {
        return view('customer.agency.seo.'.$name, $data + [
            'agencyWorkspace' => $agency,
            'seoSettings' => $this->context->settings((int) $agency->id),
            'publishingEnabled' => GbpPublisher::enabled(),
            'writesEnabled' => ProfileWriter::enabled(),
            'autopilotEnabled' => Authorizations::enabled(),
        ]);
    }
}
