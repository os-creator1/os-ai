<?php

namespace App\Http\Controllers\Customer\Agency;

use App\Library\AgencySeo\AgencyBudget;
use App\Library\AgencySeo\AgencyRankApproval;
use App\Library\AgencySeo\Presets;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Customer\Agency\Concerns\AuthorizesAgencyWorkspace;
use App\Jobs\AgencySeo\RefreshAgencySeoClient;
use App\Library\AgencySeo\ActivityLog;
use App\Library\AgencySeo\AgencySeoContext;
use App\Library\AgencySeo\Approvals;
use App\Library\AgencySeo\ExecutionRefused;
use App\Library\AgencySeo\GeoScanner;
use App\Library\AgencySeo\MonthlyReports;
use App\Library\AgencySeo\Permissions;
use App\Library\LocalSeo\AgencySeoBoard;
use App\Library\Workspace\AgencyClientRelationshipManager;
use App\Models\AgencySeoCompetitor;
use App\Models\AgencySeoReportRecord;
use App\Models\Business;
use App\Models\Workspace;
use App\Repositories\Contracts\WorkspaceRepository;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;

/** Every change made from the agency SEO screens. Each one re-checks authority; a refusal is shown, never ignored. */
class AgencySeoActionController extends Controller
{
    use AuthorizesAgencyWorkspace;

    public function __construct(
        private readonly WorkspaceRepository $workspaces,
        private readonly AgencyClientRelationshipManager $relationships,
        private readonly AgencySeoContext $context,
        private readonly Approvals $approvals,
        private readonly AgencySeoBoard $board,
    ) {}

    public function task(Request $request, string $workspaceUid, string $taskUid, string $action): RedirectResponse
    {
        $agency = $this->authorizedAgency($workspaceUid);
        $user = Auth::user();

        return $this->attempt(function () use ($request, $agency, $user, $taskUid, $action) {
            switch ($action) {
                case 'approve':
                    $this->approvals->approve($user, $agency, $taskUid, (string) $request->input('token'));

                    return 'Approved.';
                case 'reject':
                    $this->approvals->reject($user, $agency, $taskUid, $request->input('reason'));

                    return 'Rejected. It will not be suggested again unless the facts change.';
                case 'snooze':
                    $this->approvals->snooze($user, $agency, $taskUid, (int) $request->input('days', 7));

                    return 'Snoozed.';
                case 'edit':
                    $this->approvals->edit($user, $agency, $taskUid, (string) $request->input('value'));

                    return 'Saved. Review it and approve.';
                case 'done':
                    $this->approvals->markDone($user, $agency, $taskUid);

                    return 'Marked as done. It shows as verified once the data confirms it.';
                case 'retry':
                    $this->approvals->retry($user, $agency, $taskUid);

                    return 'Back in the queue for approval.';
                default:
                    return $this->approvals->rollback($user, $agency, $taskUid);
            }
        });
    }

    public function bulk(Request $request, string $workspaceUid): RedirectResponse
    {
        $agency = $this->authorizedAgency($workspaceUid);
        $input = $request->validate(['items' => ['required', 'array', 'max:500'], 'items.*' => ['string', 'max:120'], 'do' => ['required', 'in:approve,reject']]);
        // Each value is "uid|token": the token is the version the person saw.
        $items = array_map(fn (string $v): array => array_combine(['uid', 'token'], array_pad(explode('|', $v, 2), 2, '')), $input['items']);

        if ($input['do'] === 'approve') {
            $result = $this->approvals->approveMany(Auth::user(), $agency, $items);

            return back()->with(['status' => $result['refused'] === [] ? 'success' : 'warning',
                'message' => $result['approved'].' approved.'.($result['refused'] ? ' Not approved: '.implode(' ', $result['refused']) : '')]);
        }
        $rejected = 0;
        foreach ($items as $item) {
            try {
                $this->approvals->reject(Auth::user(), $agency, $item['uid']);
                $rejected++;
            } catch (ExecutionRefused) {
            }
        }

        return back()->with(['status' => 'success', 'message' => $rejected.' rejected.']);
    }

    /** The emergency stop for everything, and its release. */
    public function pause(Request $request, string $workspaceUid): RedirectResponse
    {
        $agency = $this->authorizedAgency($workspaceUid);
        $pause = $request->boolean('pause');
        $settings = $this->context->settings((int) $agency->id);
        $settings->fill(['paused_at' => $pause ? now() : null, 'paused_by_user_id' => $pause ? Auth::id() : null])->save();
        ActivityLog::record((int) $agency->id, null, $pause ? 'paused' : 'resumed', $pause ? 'All SEO automation was paused.' : 'SEO automation was resumed.',
            ['actor_user_id' => Auth::id(), 'trigger' => 'manual']);

        return back()->with(['status' => 'success', 'message' => $pause ? 'Everything is paused. Nothing will be published, sent or bought.' : 'Automation resumed.']);
    }

    /** Activate a preset for the chosen clients. The owner confirms the total they were shown. */
    public function activatePreset(Request $request, string $workspaceUid, Presets $presets): RedirectResponse
    {
        $agency = $this->authorizedAgency($workspaceUid);
        $input = $request->validate(['preset' => ['required', 'string', 'max:32'], 'clients' => ['required', 'array', 'max:300'],
            'clients.*' => ['string', 'max:64'], 'expected_total' => ['required', 'integer', 'min:0'], 'confirm' => ['accepted']]);

        return $this->attempt(function () use ($request, $agency, $presets, $input) {
            $chosen = array_values(array_filter($this->board->businesses($agency), fn (Business $b) => in_array($b->uid, $input['clients'], true)));
            $total = $presets->committed((int) $agency->id, array_map(fn ($b) => $b->id, $chosen))
                + $presets->estimate($input['preset'], $request->boolean('ai'))['total'] * count($chosen);
            if ($total !== (int) $input['expected_total']) {
                throw new ExecutionRefused('The estimate changed since you previewed it. Preview again; nothing was switched on.');
            }
            $n = $presets->assign(Auth::user(), $agency, $chosen, $input['preset'], $request->boolean('ai'), $request->boolean('email'));

            return $n.' clients are set up. Anything that could not start yet is listed beside the client.';
        });
    }

    /** The owner's standing approval for newly linked clients, or switching it off. */
    public function presetPolicy(Request $request, string $workspaceUid, Presets $presets): RedirectResponse
    {
        $agency = $this->authorizedAgency($workspaceUid);
        $input = $request->validate(['preset' => ['nullable', 'in:'.implode(',', array_keys(Presets::all()))],
            'max_client' => ['required_with:preset', 'nullable', 'numeric', 'min:0', 'max:10000'],
            'max_agency' => ['required_with:preset', 'nullable', 'numeric', 'min:0', 'max:100000']]);

        return $this->attempt(function () use ($request, $agency, $presets, $input) {
            if (! $this->context->maySpend(Auth::user(), $agency)) {
                throw new ExecutionRefused('Only the agency owner can approve automatic setup.');
            }
            $settings = $this->context->settings((int) $agency->id);
            $preset = $input['preset'] ?? null;
            if ($preset === null) {
                $settings->preset_policy = null;
                $settings->save();

                return 'Newly linked clients are no longer set up automatically with a preset.';
            }
            $each = $presets->estimate($preset, $request->boolean('ai'))['total'];
            $maxClient = (int) round($input['max_client'] * 1_000_000);
            if ($each > $maxClient) {
                throw new ExecutionRefused('That preset is estimated at '.AgencyBudget::money($each).' per client, above the maximum you entered.');
            }
            $settings->preset_policy = ['preset' => $preset, 'ai' => $request->boolean('ai'), 'email' => $request->boolean('email'),
                'max_client_micros' => $maxClient, 'max_agency_micros' => (int) round($input['max_agency'] * 1_000_000),
                'approved_by' => Auth::id(), 'approved_at' => now()->toDateTimeString()];
            $settings->save();
            ActivityLog::record((int) $agency->id, null, 'settings', 'Automatic setup for new clients was approved.', ['actor_user_id' => Auth::id(), 'trigger' => 'manual']);

            return 'Clients you link from now on get this preset, within the limits you set.';
        });
    }

    public function removePreset(Request $request, string $workspaceUid, Presets $presets): RedirectResponse
    {
        $agency = $this->authorizedAgency($workspaceUid);
        $input = $request->validate(['client' => ['required', 'string', 'max:64']]);
        $business = $this->business($agency, $input['client']);

        return $this->attempt(function () use ($agency, $business, $presets) {
            $presets->remove(Auth::user(), $agency, $business);

            return 'The preset was removed and its spending stopped for '.$business->name.'.';
        });
    }

    public function settings(Request $request, string $workspaceUid): RedirectResponse
    {
        $agency = $this->authorizedAgency($workspaceUid);
        $input = $request->validate([
            'policies' => ['array'], 'policies.*' => ['in:automatic,approve,disabled'],
            'monthly_cap' => ['nullable', 'numeric', 'min:0', 'max:100000'], 'client_monthly_cap' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'alert_threshold_percent' => ['required', 'integer', 'min:10', 'max:100'],
        ]);
        $settings = $this->context->settings((int) $agency->id);
        $policies = [];
        foreach (Permissions::TASKS as $key => $_) {
            $value = $input['policies'][$key] ?? null;
            if (in_array($value, Permissions::allowed($key), true)) {
                $policies[$key] = $value;
            }
        }
        $settings->fill(['policies' => $policies, 'automation_enabled' => $request->boolean('automation_enabled'),
            'auto_onboard' => $request->boolean('auto_onboard'), 'alert_threshold_percent' => (int) $input['alert_threshold_percent']]);
        // Spending limits are the owner's alone.
        if ($this->context->maySpend(Auth::user(), $agency)) {
            $settings->monthly_cap_micros = ($input['monthly_cap'] ?? null) === null ? null : (int) round($input['monthly_cap'] * 1_000_000);
            $settings->client_monthly_cap_micros = ($input['client_monthly_cap'] ?? null) === null ? null : (int) round($input['client_monthly_cap'] * 1_000_000);
        }
        $settings->save();
        ActivityLog::record((int) $agency->id, null, 'settings', 'Automation settings were changed.', ['actor_user_id' => Auth::id(), 'trigger' => 'manual']);

        return back()->with(['status' => 'success', 'message' => 'Settings saved.']);
    }

    public function clientSettings(Request $request, string $workspaceUid, string $businessUid): RedirectResponse
    {
        $agency = $this->authorizedAgency($workspaceUid);
        $business = $this->business($agency, $businessUid);
        $input = $request->validate(['policies' => ['array'], 'policies.*' => ['nullable', 'in:automatic,approve,disabled'],
            'monthly_cap' => ['nullable', 'numeric', 'min:0', 'max:100000'], 'rank_cadence_days' => ['nullable', 'integer', 'in:1,7,14,30']]);
        $client = $this->context->clientSettings((int) $agency->id, (int) $business->id);
        if ($request->has('pause')) {
            $client->paused_at = $request->boolean('pause') ? now() : null;
            ActivityLog::record((int) $agency->id, (int) $business->id, $client->paused_at ? 'paused' : 'resumed',
                'Automation for '.$business->name.($client->paused_at ? ' was paused.' : ' was resumed.'), ['actor_user_id' => Auth::id(), 'trigger' => 'manual']);
        } else {
            $policies = [];
            foreach ($input['policies'] ?? [] as $key => $value) {
                if (isset(Permissions::TASKS[$key]) && in_array($value, Permissions::allowed($key), true)) {
                    $policies[$key] = $value;
                }
            }
            $client->policies = $policies ?: null;
            if ($this->context->maySpend(Auth::user(), $agency)) {
                $client->monthly_cap_micros = ($input['monthly_cap'] ?? null) === null ? null : (int) round($input['monthly_cap'] * 1_000_000);
                if (($days = $input['rank_cadence_days'] ?? null) !== null) {
                    $client->rank_cadence_days = (int) $days;
                    // The owner's new frequency replaces the one approved on this client's tracked searches.
                    AgencyRankApproval::recadence($agency, $business, (int) $days);
                }
            }
        }
        $client->save();

        $message = 'Saved.';
        // A new frequency changes the cost; the client's cap is never raised for them, so say where it stands.
        if (! $request->has('pause') && $client->preset !== null && isset(Presets::all()[$client->preset])) {
            $estimate = app(Presets::class)->estimate($client->preset, (bool) $client->preset_ai, $client->rank_cadence_days ?? 7)['total'];
            if ($client->monthly_cap_micros !== null && $estimate > $client->monthly_cap_micros) {
                $message = 'Saved. This client is now estimated at '.AgencyBudget::money($estimate).' a month, above its cap of '
                    .AgencyBudget::money((int) $client->monthly_cap_micros).': paid work stops at the cap unless you raise it.';
            }
        }

        return back()->with(['status' => 'success', 'message' => $message]);
    }

    /** Queue a fresh audit for the chosen clients (or all). Free: it reads MotionGrove's own records and sites. */
    public function audit(Request $request, string $workspaceUid): RedirectResponse
    {
        $agency = $this->authorizedAgency($workspaceUid);
        $input = $request->validate(['clients' => ['array', 'max:300'], 'clients.*' => ['string', 'max:64'], 'do' => ['nullable', 'in:audit,pause,resume']]);
        $uids = $input['clients'] ?? null;
        $do = $input['do'] ?? 'audit';
        $count = 0;
        foreach ($this->board->businesses($agency) as $business) {
            if ($uids !== null && ! in_array($business->uid, $uids, true)) {
                continue;
            }
            if ($do === 'audit') {
                RefreshAgencySeoClient::dispatch((int) $agency->id, (int) $business->id)->delay(now()->addSeconds($count * 5));
            } else {
                $client = $this->context->clientSettings((int) $agency->id, (int) $business->id);
                $client->fill(['paused_at' => $do === 'pause' ? now() : null])->save();
                ActivityLog::record((int) $agency->id, (int) $business->id, $do === 'pause' ? 'paused' : 'resumed',
                    'Automation for '.$business->name.($do === 'pause' ? ' was paused.' : ' was resumed.'), ['actor_user_id' => Auth::id(), 'trigger' => 'manual']);
            }
            $count++;
        }

        return back()->with(['status' => 'success', 'message' => $do === 'audit'
            ? 'Audit queued for '.$count.' clients. Results appear as each one finishes.' : $count.' clients '.($do === 'pause' ? 'paused.' : 'resumed.')]);
    }

    public function scan(Request $request, string $workspaceUid, string $businessUid, GeoScanner $scanner): RedirectResponse
    {
        $agency = $this->authorizedAgency($workspaceUid);
        $business = $this->business($agency, $businessUid);
        $input = $request->validate(['keyword' => ['required', 'string', 'max:100'], 'size' => ['required', 'integer'], 'radius' => ['required', 'integer']]);

        return $this->attempt(function () use ($scanner, $agency, $business, $input) {
            $scanner->request(Auth::user(), $agency, $business, $input['keyword'], (int) $input['size'], (int) $input['radius']);

            return 'Scan prepared. Approve it in Approvals to buy it.';
        });
    }

    public function competitor(Request $request, string $workspaceUid, string $businessUid): RedirectResponse
    {
        $agency = $this->authorizedAgency($workspaceUid);
        $business = $this->business($agency, $businessUid);
        $input = $request->validate(['name' => ['required', 'string', 'max:160'], 'domain' => ['nullable', 'string', 'max:190'], 'excluded' => ['nullable', 'boolean']]);
        $row = AgencySeoCompetitor::query()->firstOrNew(['agency_workspace_id' => $agency->id, 'business_id' => $business->id, 'name' => trim($input['name'])]);
        if (! $row->exists) {
            $row->fill(['domain' => $input['domain'] ?? null, 'source' => 'manual']);
        }
        $row->excluded = $request->boolean('excluded');
        $row->save();

        return back()->with(['status' => 'success', 'message' => 'Competitor list updated.']);
    }

    /** Prepare (or refresh) one month's report. Nothing is sent. */
    public function report(Request $request, string $workspaceUid, string $businessUid, MonthlyReports $reports): RedirectResponse
    {
        $agency = $this->authorizedAgency($workspaceUid);
        $business = $this->business($agency, $businessUid);
        $month = $this->month($request);
        $reports->build($agency, $business, $month);

        return back()->with(['status' => 'success', 'message' => 'Report prepared for '.$business->name.'.']);
    }

    public function share(Request $request, string $workspaceUid, string $businessUid, MonthlyReports $reports): RedirectResponse
    {
        $agency = $this->authorizedAgency($workspaceUid);
        $business = $this->business($agency, $businessUid);
        $record = AgencySeoReportRecord::query()->where('agency_workspace_id', $agency->id)->where('business_id', $business->id)
            ->where('month', $this->month($request)->format('Y-m'))->first() ?? abort(404);
        $url = route('agency-seo.shared-report', [$reports->share($record)]);
        ActivityLog::record((int) $agency->id, (int) $business->id, 'report_shared', 'A share link for the '.$record->month.' report was created.',
            ['actor_user_id' => Auth::id(), 'trigger' => 'manual']);

        return back()->with(['status' => 'success', 'message' => 'Share link created. It works for '.MonthlyReports::SHARE_DAYS.' days.',
            'share_url' => $url, 'share_business' => $business->uid]);
    }

    private function month(Request $request): Carbon
    {
        $input = $request->validate(['month' => ['required', 'date_format:Y-m']]);
        $month = Carbon::createFromFormat('!Y-m', $input['month']);
        abort_if($month->greaterThan(now()), 404);

        return $month;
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
            return back()->with(['status' => 'error', 'message' => $e->getMessage()]);
        }
    }
}
