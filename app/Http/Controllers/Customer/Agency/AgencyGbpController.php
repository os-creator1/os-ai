<?php

namespace App\Http\Controllers\Customer\Agency;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Customer\Agency\Concerns\AuthorizesAgencyWorkspace;
use App\Http\Controllers\Customer\Concerns\ManagesGbpProfile;
use App\Library\AgencySeo\ActivityLog;
use App\Library\AgencySeo\AgencySeoContext;
use App\Library\AgencySeo\AgencyView;
use App\Library\AgencySeo\ClientFacts;
use App\Library\AgencySeo\ExecutionRefused;
use App\Library\AgencySeo\Gbp\ProfileWriter;
use App\Library\AgencySeo\TaskStatus;
use App\Library\GbpAutopilot\Authorizations;
use App\Library\GbpAutopilot\BulkPrepare;
use App\Library\GbpAutopilot\BulkRuns;
use App\Library\GbpAutopilot\CalendarPreview;
use App\Library\GbpAutopilot\Declines;
use App\Library\GbpAutopilot\GbpSettings;
use App\Library\GbpAutopilot\Health;
use App\Library\GbpAutopilot\Insights;
use App\Library\GbpPublishing\GbpPublisher;
use App\Library\LocalSeo\AgencySeoBoard;
use App\Library\Workspace\AgencyClientRelationshipManager;
use App\Models\AgencySeoActivity;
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
use Illuminate\Support\Carbon;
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

        $health = app(Health::class);
        $next = AgencySeoContent::query()->where('agency_workspace_id', $agency->id)->whereIn('business_id', $ids)->where('type', 'gbp_post')
            ->whereNull('published_at')->where('scheduled_for', '>=', now()->toDateString())
            ->selectRaw('business_id, min(scheduled_for) as d, count(*) as n')->groupBy('business_id')->get()->keyBy('business_id');
        $recent = GbpPublishItem::query()->whereIn('business_id', $ids)->where('status', GbpPublishItem::STATUS_PUBLISHED)
            ->where('published_at', '>=', now()->subDays(14))->latest('published_at')->limit(200)->get();
        $declining = app(Declines::class)->businessIds($ids);

        $rows = ClientFacts::once(fn () => $businesses->map(function (Business $business) use ($agency, $insights, $health, $next, $recent, $declining, $pending, $unanswered, $changes, $granted, $failed) {
            $issues = $health->issues($agency, $business);
            $blocking = array_values(array_filter($issues, fn (array $i): bool => $i['severity'] === 'blocking'));
            $mode = GbpSettings::mode((int) $agency->id, (int) $business->id);
            // Why it cannot run on its own, when it is not doing so.
            $manual = match (true) {
                $mode !== GbpSettings::AUTOPILOT => ucfirst($mode).' mode: a person approves each item.',
                $blocking !== [] => $blocking[0]['text'],
                default => null,
            };
            $checks = $insights->completeness($business);
            $known = array_filter($checks, fn ($c) => $c['ok'] !== null);

            return [
                'business' => $business,
                'mode' => $mode, 'issues' => $issues, 'cannot_run' => $manual,
                'operational' => $mode === GbpSettings::AUTOPILOT && $blocking === [],
                'attention' => $issues !== [],
                'next' => isset($next[$business->id]) ? Carbon::parse($next[$business->id]->d) : null,
                'scheduled' => (int) ($next[$business->id]->n ?? 0),
                'last' => $recent->firstWhere('business_id', $business->id)?->published_at,
                'declining' => in_array((int) $business->id, $declining, true),
                'read' => $checks !== [],
                'done' => count(array_filter($known, fn ($c) => $c['ok'])), 'of' => count($known),
                'pending' => (int) ($pending[$business->id] ?? 0), 'unanswered' => (int) ($unanswered[$business->id] ?? 0),
                'changes' => (int) ($changes[$business->id] ?? 0), 'failed' => $failed->where('business_id', $business->id)->count(),
                'autopilot' => $granted->get($business->id)?->count() ?? 0,
                'paused' => $this->context->paused((int) $agency->id, (int) $business->id),
            ];
        })->values());

        $show = (string) request()->query('show', '');
        $filtered = match ($show) {
            'attention' => $rows->where('attention', true), 'operational' => $rows->where('operational', true),
            'declining' => $rows->where('declining', true), 'reviews' => $rows->filter(fn ($r) => $r['unanswered'] > 0),
            'approval' => $rows->filter(fn ($r) => $r['pending'] > 0), 'scheduled' => $rows->filter(fn ($r) => $r['scheduled'] > 0),
            'manual' => $rows->filter(fn ($r) => $r['cannot_run'] !== null),
            default => $rows,
        };

        // Keep counts, filters and calendar agency-wide. Limit only the selectable table.
        $page = min(\Illuminate\Pagination\Paginator::resolveCurrentPage(), max(1, (int) ceil($filtered->count() / 25)));
        $shown = new \Illuminate\Pagination\LengthAwarePaginator(
            $filtered->forPage($page, 25)->values(), $filtered->count(), 25, $page,
            ['path' => request()->url(), 'query' => request()->only('show')],
        );

        return $this->page('gbp', $agency, [
            'shown' => $shown, 'show' => $show, 'recent' => $recent->take(8),
            'rows' => $rows, 'businesses' => $businesses, 'failed' => $failed,
            'calendar' => $this->calendar($agency, $ids, $businesses),
            'defaults' => GbpSettings::agencyDefaults((int) $agency->id),
            'isOwner' => $this->context->maySpend(Auth::user(), $agency),
        ]);
    }

    public function client(string $workspaceUid, string $businessUid): View
    {
        [$agency, $business] = $this->scope($workspaceUid, $businessUid);

        return $this->page('gbp-client', $agency, ['business' => $business,
            'issues' => app(Health::class)->issues($agency, $business),
            'timeline' => AgencySeoActivity::query()->where('agency_workspace_id', $agency->id)->where('business_id', $business->id)->latest('occurred_at')->latest('id')->limit(15)->get(),
            'nextPost' => AgencySeoContent::query()->where('agency_workspace_id', $agency->id)->where('business_id', $business->id)->where('type', 'gbp_post')
                ->whereNull('published_at')->where('scheduled_for', '>=', now()->toDateString())->orderBy('scheduled_for')->first(),
        ] + $this->profileData($agency, $business));
    }

    /** The next 30 days as they would look. Read-only; `reviews=1` also reads current reviews to show reply wording. */
    public function preview(Request $request, string $workspaceUid, string $businessUid): View
    {
        [$agency, $business] = $this->scope($workspaceUid, $businessUid);
        $preview = app(CalendarPreview::class);
        $data = $preview->build($agency, $business);
        if ($request->boolean('reviews')) {
            $data['replies'] = $preview->replyExamples($agency, $business);
        }

        return $this->page('gbp-preview', $agency, ['business' => $business, 'preview' => $data,
            'back' => route('customer.workspaces.agency.seo.gbp.client', [$agency->uid, $business->uid]),
            'self_url' => route('customer.workspaces.agency.seo.gbp.preview', [$agency->uid, $business->uid])]);
    }

    /** Set the mode of, or authorize Autopilot for, the clients that were explicitly ticked. */
    public function bulk(Request $request, string $workspaceUid): RedirectResponse
    {
        $agency = $this->authorizedAgency($workspaceUid);
        $input = $request->validate([
            'clients' => ['required', 'array', 'max:'.AgencySeoBoard::MAX_BUSINESSES], 'clients.*' => ['string', 'max:64'],
            'mode' => ['required', 'in:manual,assisted,autopilot'],
            'operations' => ['array'], 'operations.*' => ['in:'.implode(',', array_keys(Authorizations::OPERATIONS))],
            'consent_note' => ['nullable', 'string', 'max:300'], 'confirmed' => ['nullable', 'boolean'],
        ]);
        // Resolve every client first: one that is not this agency's refuses the whole request.
        $businesses = array_map(fn (string $uid): Business => $this->business($agency, $uid), array_values(array_unique($input['clients'])));
        $operations = $input['mode'] === 'autopilot' ? ($input['operations'] ?? []) : [];

        return $this->attempt(function () use ($request, $agency, $businesses, $operations, $input) {
            if ($input['mode'] === 'autopilot') {
                if (! Authorizations::availableFor($agency)) {
                    throw new ExecutionRefused(Authorizations::NOT_AVAILABLE);
                }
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
            // Checked for everyone before anything changes, so it is all of them or none.
            $unconnected = $operations === [] ? [] : array_filter($businesses, fn (Business $b): bool => ! Authorizations::connected((int) $b->id));
            if ($unconnected !== []) {
                throw new ExecutionRefused('Nothing was changed. Connect and verify the Google profile first, or untick: '
                    .implode(', ', array_map(fn (Business $b): string => (string) $b->name, $unconnected)).'.');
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

    /** Choose clients and what to prepare for them; nothing is written until "prepare". */
    public function prepareForm(Request $request, string $workspaceUid): View
    {
        $agency = $this->authorizedAgency($workspaceUid);
        $filters = $request->only(['industry', 'city', 'connection']);
        $bulk = app(BulkPrepare::class);

        return $this->page('gbp-bulk', $agency, [
            'clients' => $bulk->clients($agency, array_map('strval', $filters)), 'filters' => $filters,
            'industries' => collect($this->board->businesses($agency))->map(fn (Business $b) => $b->industry?->value)->filter()->unique()->sort()->values(),
            'preview' => null, 'results' => null, 'input' => [],
        ]);
    }

    public function prepare(Request $request, string $workspaceUid): View|RedirectResponse
    {
        $agency = $this->authorizedAgency($workspaceUid);
        $input = $request->validate([
            'operation' => ['required', 'in:'.implode(',', array_keys(BulkPrepare::OPERATIONS))],
            'clients' => ['required', 'array', 'max:'.AgencySeoBoard::MAX_BUSINESSES], 'clients.*' => ['string', 'max:64'],
            'step' => ['required', 'in:preview,prepare'],
            'date' => ['nullable', 'date_format:Y-m-d'], 'closed' => ['nullable', 'boolean'],
            'open' => ['nullable', 'date_format:H:i'], 'close' => ['nullable', 'date_format:H:i'],
        ]);
        $args = [];
        if ($input['operation'] === 'holiday_hours') {
            $closed = $request->boolean('closed');
            if (empty($input['date']) || (! $closed && (empty($input['open']) || empty($input['close'])))) {
                return back()->withInput()->with(['status' => 'error', 'message' => 'Give the date, and either tick Closed or give both times.']);
            }
            $args = ['dates' => [['date' => $input['date'], 'closed' => $closed] + ($closed ? [] : ['open' => $input['open'], 'close' => $input['close']])]];
        }
        try {
            if ($input['step'] === 'prepare') {
                $run = app(BulkRuns::class)->start(Auth::user(), $agency, $input['operation'], $input['clients'], $args,
                    array_diff_key($input, ['clients' => 1, 'step' => 1]));

                return redirect()->route('customer.workspaces.agency.seo.gbp.prepare-results', [$agency->uid, $run]);
            }
            $preview = ClientFacts::once(fn () => app(BulkPrepare::class)->preview(Auth::user(), $agency, $input['operation'], $input['clients'], $args));
        } catch (ExecutionRefused $e) {
            return back()->withInput()->with(['status' => 'error', 'message' => $e->getMessage()]);
        }

        return $this->page('gbp-bulk', $agency, ['clients' => [], 'filters' => [], 'industries' => collect(), 'preview' => $preview, 'results' => null, 'input' => $input]);
    }

    /** Progress and outcome of one preparation; approving from here returns here. */
    public function prepareResults(string $workspaceUid, string $run): View
    {
        $agency = $this->authorizedAgency($workspaceUid);
        $found = app(BulkRuns::class)->results($agency, $run) ?? abort(404);

        return $this->page('gbp-bulk', $agency, ['clients' => [], 'filters' => [], 'industries' => collect(), 'preview' => null,
            'results' => $found['rows'], 'input' => $found['input']]);
    }

    /** "Back" from the preview page lands here (it was posted): the message is kept for the form. */
    public function prepareBack(string $workspaceUid): RedirectResponse
    {
        $agency = $this->authorizedAgency($workspaceUid);
        session()->reflash();

        return redirect()->route('customer.workspaces.agency.seo.gbp.prepare-form', [$agency->uid]);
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
            'autopilotAvailable' => Authorizations::availableFor($agency),
        ]);
    }
}
