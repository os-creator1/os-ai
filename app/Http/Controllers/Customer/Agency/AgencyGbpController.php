<?php

namespace App\Http\Controllers\Customer\Agency;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Customer\Agency\Concerns\AuthorizesAgencyWorkspace;
use App\Library\AgencySeo\ActivityLog;
use App\Library\AgencySeo\AgencySeoContext;
use App\Library\AgencySeo\AgencyView;
use App\Library\AgencySeo\ExecutionRefused;
use App\Library\AgencySeo\Gbp\ProfileAudit;
use App\Library\AgencySeo\Gbp\ProfileWriter;
use App\Library\AgencySeo\TaskStatus;
use App\Library\GbpAutopilot\Authorizations;
use App\Library\GbpAutopilot\ChangeRequests;
use App\Library\GbpAutopilot\GbpSettings;
use App\Library\GbpAutopilot\Insights;
use App\Library\GbpAutopilot\MediaRights;
use App\Library\GbpAutopilot\OfferPosts;
use App\Library\GbpAutopilot\ProfileHistory;
use App\Library\GbpPublishing\GbpPublisher;
use App\Library\LocalSeo\AgencySeoBoard;
use App\Library\Workspace\AgencyClientRelationshipManager;
use App\Models\AgencySeoContent;
use App\Models\AgencySeoTask;
use App\Models\Business;
use App\Models\GbpAutopilotAuthorization;
use App\Models\GbpMediaApproval;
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
    use AuthorizesAgencyWorkspace;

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
        $agency = $this->authorizedAgency($workspaceUid);
        $business = $this->business($agency, $businessUid);
        $insights = app(Insights::class);
        $audit = ProfileAudit::latest((int) $business->id);

        return $this->page('gbp-client', $agency, [
            'business' => $business,
            'mode' => GbpSettings::mode((int) $agency->id, (int) $business->id),
            'options' => GbpSettings::options((int) $agency->id, (int) $business->id),
            'grants' => collect(array_keys(Authorizations::OPERATIONS))->mapWithKeys(fn (string $op) => [$op => $this->authorizations->active($agency, $business, $op)]),
            'paused' => $this->context->paused((int) $agency->id, (int) $business->id),
            'isOwner' => $this->context->maySpend(Auth::user(), $agency),
            'audit' => $audit,
            'completeness' => $insights->completeness($business),
            'missingPhotos' => $insights->missingPhotoCategories($business),
            'attributes' => $insights->unsetAttributes($business),
            'compare' => $insights->competitors($agency, $business),
            'changes' => GbpProfileChange::query()->where('business_id', $business->id)
                ->where('detected_at', '>=', now()->subDays(ProfileHistory::days()))->latest('detected_at')->latest('id')->limit(40)->get(),
            'items' => GbpPublishItem::query()->where('business_id', $business->id)->whereIn('status', ['approved', 'sending', 'published', 'failed'])
                ->latest('updated_at')->limit(15)->get(),
            'photos' => MediaRights::photos($business),
            'media' => GbpMediaApproval::query()->where('business_id', $business->id)->get()->keyBy('website_asset_id'),
        ]);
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
        $agency = $this->authorizedAgency($workspaceUid);
        $business = $this->business($agency, $businessUid);
        $mode = $request->validate(['mode' => ['required', 'in:manual,assisted,autopilot']])['mode'];
        $options = $this->options($request);

        return $this->attempt(function () use ($agency, $business, $mode, $options) {
            if ($mode === GbpSettings::AUTOPILOT && ! $this->context->maySpend(Auth::user(), $agency)) {
                throw new ExecutionRefused('Only the agency owner can turn Autopilot on.');
            }
            $this->setMode($agency, $business, $mode, $options);

            return 'Saved.';
        });
    }

    public function authorizeOperation(Request $request, string $workspaceUid, string $businessUid): RedirectResponse
    {
        $agency = $this->authorizedAgency($workspaceUid);
        $business = $this->business($agency, $businessUid);
        $input = $request->validate(['operation' => ['required', 'in:'.implode(',', array_keys(Authorizations::OPERATIONS))],
            'limit' => ['required', 'integer', 'min:1', 'max:30'], 'consent_note' => ['required', 'string', 'max:300'], 'confirmed' => ['accepted']]);

        return $this->attempt(function () use ($agency, $business, $input) {
            $this->authorizations->grant(Auth::user(), $agency, $business, $input['operation'], (int) $input['limit'], $input['consent_note']);

            return 'Authorized. It runs only while this client is in Autopilot mode.';
        });
    }

    public function revoke(Request $request, string $workspaceUid, string $businessUid): RedirectResponse
    {
        $agency = $this->authorizedAgency($workspaceUid);
        $business = $this->business($agency, $businessUid);
        $operation = $request->validate(['operation' => ['nullable', 'in:'.implode(',', array_keys(Authorizations::OPERATIONS))]])['operation'] ?? null;
        $this->authorizations->revoke(Auth::user(), $agency, $business, $operation, 'Removed by the agency.');

        return back()->with(['status' => 'success', 'message' => 'Stopped. Anything not yet sent is back in the approval queue.']);
    }

    public function change(Request $request, string $workspaceUid, string $businessUid, ChangeRequests $changes): RedirectResponse
    {
        $agency = $this->authorizedAgency($workspaceUid);
        $business = $this->business($agency, $businessUid);
        $input = $request->validate([
            'field' => ['required', 'in:hours,special_hours,gbp_description,websiteUri,phone'],
            'value' => ['nullable', 'string', 'max:2000'],
            'days' => ['array'], 'days.*' => ['string', 'in:monday,tuesday,wednesday,thursday,friday,saturday,sunday'],
            'date' => ['nullable', 'date_format:Y-m-d'], 'closed' => ['nullable', 'boolean'],
            'open' => ['nullable', 'date_format:H:i'], 'close' => ['nullable', 'date_format:H:i'],
        ]);

        return $this->attempt(function () use ($request, $agency, $business, $changes, $input) {
            $period = $request->boolean('closed') ? [] : [['open' => $input['open'] ?? null, 'close' => $input['close'] ?? null]];
            $value = match ($input['field']) {
                'hours' => array_fill_keys($input['days'] ?? [], $period),
                'special_hours' => [['date' => $input['date'] ?? '', 'closed' => $request->boolean('closed'), 'open' => $input['open'] ?? null, 'close' => $input['close'] ?? null]],
                default => (string) ($input['value'] ?? ''),
            };
            $changes->request(Auth::user(), $agency, $business, $input['field'], $value);

            return 'Prepared. Check the before and after in Approvals; Google has not been changed.';
        });
    }

    public function restore(string $workspaceUid, string $businessUid, string $changeUid, ChangeRequests $changes): RedirectResponse
    {
        $agency = $this->authorizedAgency($workspaceUid);
        $business = $this->business($agency, $businessUid);

        return $this->attempt(function () use ($agency, $business, $changeUid, $changes) {
            $changes->restore(Auth::user(), $agency, $business, $changeUid);

            return 'The earlier value is waiting in Approvals. Google has not been changed.';
        });
    }

    public function acknowledge(string $workspaceUid, string $businessUid, string $changeUid): RedirectResponse
    {
        $agency = $this->authorizedAgency($workspaceUid);
        $business = $this->business($agency, $businessUid);
        GbpProfileChange::query()->where('business_id', $business->id)->where('uid', $changeUid)->update(['status' => 'acknowledged']);

        return back()->with(['status' => 'success', 'message' => 'Marked as checked.']);
    }

    public function offer(Request $request, string $workspaceUid, string $businessUid, OfferPosts $offers): RedirectResponse
    {
        $agency = $this->authorizedAgency($workspaceUid);
        $business = $this->business($agency, $businessUid);
        $input = $request->validate(['topic' => ['required', 'string'], 'title' => ['required', 'string', 'max:58'], 'body' => ['required', 'string', 'max:1500'],
            'start' => ['required', 'date_format:Y-m-d'], 'end' => ['required', 'date_format:Y-m-d'],
            'coupon' => ['nullable', 'string', 'max:58'], 'terms' => ['nullable', 'string', 'max:500']]);

        return $this->attempt(function () use ($agency, $business, $offers, $input) {
            $offers->create(Auth::user(), $agency, $business, $input);

            return 'Saved. It is waiting in Approvals.';
        });
    }

    public function media(Request $request, string $workspaceUid, string $businessUid): RedirectResponse
    {
        $agency = $this->authorizedAgency($workspaceUid);
        $business = $this->business($agency, $businessUid);
        $input = $request->validate(['asset' => ['required', 'integer'], 'decision' => ['required', 'in:approved,excluded'],
            'category' => ['required', 'in:'.implode(',', array_keys(MediaRights::CATEGORIES))]]);

        return $this->attempt(function () use ($business, $input) {
            app(MediaRights::class)->decide(Auth::user(), $business, (int) $input['asset'], $input['decision'], $input['category']);

            return 'Saved.';
        });
    }

    private function setMode(Workspace $agency, Business $business, string $mode, ?array $options = null): void
    {
        $before = GbpSettings::mode((int) $agency->id, (int) $business->id);
        GbpSettings::save((int) $agency->id, (int) $business->id, $mode, $options, (int) Auth::id());
        // Leaving Autopilot takes back what it approved and has not sent.
        if ($before === GbpSettings::AUTOPILOT && $mode !== GbpSettings::AUTOPILOT) {
            $this->authorizations->revoke(Auth::user(), $agency, $business, null, 'Mode changed to '.$mode.'.');
        }
        if ($before !== $mode) {
            ActivityLog::record((int) $agency->id, (int) $business->id, 'settings', $business->name.' is now in '.GbpSettings::MODES[$mode].' mode.',
                ['actor_user_id' => Auth::id(), 'trigger' => 'manual']);
        }
    }

    /** @return array<string, mixed> validated post and reply preferences */
    private function options(Request $request): array
    {
        $input = $request->validate([
            'tone' => ['required', 'in:'.implode(',', array_keys(GbpSettings::TONES))], 'signoff' => ['nullable', 'string', 'max:60'],
            'posts_per_week' => ['required', 'integer', 'min:1', 'max:3'], 'post_weekday' => ['required', 'integer', 'min:0', 'max:6'],
            'post_templates' => ['nullable', 'string', 'max:6000'],
            'utm_source' => ['nullable', 'string', 'max:40', 'regex:/^[A-Za-z0-9_.-]*$/'], 'utm_medium' => ['nullable', 'string', 'max:40', 'regex:/^[A-Za-z0-9_.-]*$/'],
            'utm_campaign' => ['nullable', 'string', 'max:60', 'regex:/^[A-Za-z0-9_.-]*$/'],
        ]);

        return [
            'tone' => $input['tone'], 'signoff' => trim((string) ($input['signoff'] ?? '')) ?: null,
            'posts_per_week' => (int) $input['posts_per_week'], 'post_weekday' => (int) $input['post_weekday'],
            // One approved template per line.
            'post_templates' => array_values(array_slice(array_filter(array_map('trim', preg_split('/\R/', (string) ($input['post_templates'] ?? '')) ?: [])), 0, 12)),
            'tracking' => array_filter(['utm_source' => $input['utm_source'] ?? '', 'utm_medium' => $input['utm_medium'] ?? '', 'utm_campaign' => $input['utm_campaign'] ?? '']),
        ];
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

    private function attempt(\Closure $action): RedirectResponse
    {
        try {
            return back()->with(['status' => 'success', 'message' => $action()]);
        } catch (ExecutionRefused $e) {
            return back()->withInput()->with(['status' => 'error', 'message' => $e->getMessage()]);
        }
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
