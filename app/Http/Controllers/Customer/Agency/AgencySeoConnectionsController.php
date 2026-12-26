<?php

namespace App\Http\Controllers\Customer\Agency;

use App\Enums\GoogleBusinessProfile\GoogleConnectionProduct;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Customer\Agency\Concerns\AuthorizesAgencyWorkspace;
use App\Library\AgencySeo\ActivityLog;
use App\Library\AgencySeo\AgencySeoContext;
use App\Library\AgencySeo\Content\AiWriter;
use App\Library\AgencySeo\ExecutionRefused;
use App\Library\AgencySeo\GeoSchedule;
use App\Library\AgencySeo\Google\GoogleSeoConnector;
use App\Library\AgencySeo\Google\GoogleSeoError;
use App\Library\AgencySeo\Google\GoogleSeoSync;
use App\Library\AgencySeo\MonthlyReports;
use App\Library\AgencySeo\ReportDelivery;
use App\Library\AgencySeo\ReportPdf;
use App\Library\AgencySeo\Research\KeywordResearchRunner;
use App\Library\AgencySeo\Sites\SitePreview;
use App\Library\AgencySeo\SpendGate;
use App\Library\GoogleBusinessProfile\GoogleOAuthStateSigner;
use App\Library\LocalSeo\AgencySeoBoard;
use App\Library\Workspace\AgencyClientRelationshipManager;
use App\Models\AgencySeoReportRecord;
use App\Models\AgencySeoTask;
use App\Models\Business;
use App\Models\Workspace;
use App\Repositories\Contracts\WorkspaceRepository;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;

/**
 * Per-client data connections and standing authorizations (spending, email), plus preview and PDF. Every call re-checks
 * agency authority and that the client is still linked; spending consent is the owner's alone (SpendGate).
 */
class AgencySeoConnectionsController extends Controller
{
    use AuthorizesAgencyWorkspace;

    public function __construct(
        private readonly WorkspaceRepository $workspaces,
        private readonly AgencyClientRelationshipManager $relationships,
        private readonly AgencySeoContext $context,
        private readonly AgencySeoBoard $board,
        private readonly GoogleSeoConnector $google,
    ) {}

    public function connect(string $workspaceUid, string $businessUid, string $product)
    {
        [, $business] = $this->resolve($workspaceUid, $businessUid);
        try {
            return redirect()->away($this->google->begin($business, $this->product($product), (int) Auth::id()));
        } catch (ExecutionRefused $e) {
            return back()->with(['status' => 'error', 'message' => $e->getMessage()]);
        }
    }

    /** Google's fixed, tenant-free callback: everything is taken from the signed state and re-checked. */
    public function callback(Request $request, GoogleOAuthStateSigner $signer): RedirectResponse
    {
        $state = $signer->verify((string) $request->query('state'));
        $product = $state ? GoogleConnectionProduct::tryFrom($state['p']) : null;
        abort_if($state === null || ! in_array($product, GoogleSeoConnector::PRODUCTS, true), 404);
        $business = Business::query()->find($state['b']) ?? abort(404);
        // A business owner connecting from their own guided setup comes back to this same registered address.
        $selfServe = app(\App\Library\GuidedSetup\Connections\ConnectionFlow::class);
        if ($selfServe->ownsGoogleCallback($business, $product->value)) {
            return $selfServe->completeGoogle($request, $business, $state);
        }
        $agency = $this->context->agencyFor($business) ?? abort(404);
        abort_unless($this->context->hasAuthority((int) Auth::id(), $agency), 404);
        $back = redirect()->route('customer.workspaces.agency.seo.client', [$agency->uid, $business->uid, 'tab' => 'connections']);

        if ($request->query('error') !== null) {
            return $back->with(['status' => 'error', 'message' => 'Google access was not granted.']);
        }
        try {
            $this->google->complete($business, $state, (string) $request->query('code'), (int) Auth::id());
        } catch (ExecutionRefused|GoogleSeoError $e) {
            return $back->with(['status' => 'error', 'message' => $e->getMessage()]);
        }
        ActivityLog::record((int) $agency->id, (int) $business->id, 'connected', 'Connected '.$this->name($product).' for '.$business->name.'.', ['actor_user_id' => Auth::id(), 'trigger' => 'manual']);

        return $back->with(['status' => 'success', 'message' => $this->name($product).' connected. Now choose the property.']);
    }

    public function property(Request $request, string $workspaceUid, string $businessUid, string $product, GoogleSeoSync $sync): RedirectResponse
    {
        [, $business] = $this->resolve($workspaceUid, $businessUid);
        $id = $request->validate(['property' => ['required', 'string', 'max:255']])['property'];

        return $this->attempt(function () use ($business, $product, $id, $sync) {
            $this->google->select($business, $this->product($product), $id, (int) Auth::id());
            $rows = $sync->sync($business);

            return 'Property saved. '.$rows.' rows of data were read.';
        });
    }

    public function disconnect(string $workspaceUid, string $businessUid, string $product): RedirectResponse
    {
        [$agency, $business] = $this->resolve($workspaceUid, $businessUid);
        $product = $this->product($product);
        $this->google->disconnect($business, $product);
        ActivityLog::record((int) $agency->id, (int) $business->id, 'disconnected', 'Disconnected '.$this->name($product).' for '.$business->name.'.', ['actor_user_id' => Auth::id(), 'trigger' => 'manual']);

        return back()->with(['status' => 'success', 'message' => $this->name($product).' disconnected.']);
    }

    /** Give the agency owner's standing consent for one kind of recurring work for this client. */
    public function authorizeKind(Request $request, string $workspaceUid, string $businessUid, string $kind, SpendGate $gate, GeoSchedule $geo, ReportDelivery $delivery): RedirectResponse
    {
        [$agency, $business] = $this->resolve($workspaceUid, $businessUid);
        $user = Auth::user();

        return $this->attempt(function () use ($request, $agency, $business, $kind, $gate, $geo, $delivery, $user) {
            switch ($kind) {
                case SpendGate::GEO_SCHEDULE:
                    $input = $request->validate(['keywords' => ['required', 'string', 'max:600'], 'size' => ['required', 'integer'], 'radius' => ['required', 'integer'], 'frequency' => ['required', 'string']]);
                    $auth = $geo->authorize($user, $agency, $business, preg_split('/\r\n|\n|,/', $input['keywords']), (int) $input['size'], (int) $input['radius'], $input['frequency']);
                    $message = 'Scans scheduled. Maximum '.\App\Library\AgencySeo\AgencyBudget::money($auth->max_monthly_micros).' a month.';
                    break;
                case SpendGate::REPORT_EMAIL:
                    $input = $request->validate(['recipients' => ['required', 'string', 'max:600']]);
                    $delivery->authorize($user, $agency, $business, preg_split('/[\s,;]+/', $input['recipients']), $request->boolean('client_recipients'));
                    $message = 'Monthly reports will be emailed to those addresses.';
                    break;
                case SpendGate::KEYWORD_RESEARCH:
                case SpendGate::AI_CONTENT:
                    $max = (float) $request->validate(['max_monthly' => ['required', 'numeric', 'min:0.1', 'max:1000']])['max_monthly'];
                    $gate->authorize($user, $agency, $business, $kind, [], (int) round($max * 1_000_000));
                    $message = 'Authorized up to $'.number_format($max, 2).' a month.';
                    break;
                default:
                    abort(404);
            }
            ActivityLog::record((int) $agency->id, (int) $business->id, 'authorized', str_replace('_', ' ', $kind).' was authorized for '.$business->name.'.', ['actor_user_id' => $user->id, 'trigger' => 'manual']);

            return $message;
        });
    }

    public function revoke(string $workspaceUid, string $businessUid, string $kind, SpendGate $gate): RedirectResponse
    {
        [$agency, $business] = $this->resolve($workspaceUid, $businessUid);
        $gate->revoke((int) $agency->id, (int) $business->id, $kind);
        // Stopped by hand: a preset must not switch it back on.
        $client = app(AgencySeoContext::class)->clientSettings((int) $agency->id, (int) $business->id);
        $client->preset_excluded = array_values(array_unique(array_merge((array) $client->preset_excluded, [$kind])));
        $client->save();
        ActivityLog::record((int) $agency->id, (int) $business->id, 'revoked', str_replace('_', ' ', $kind).' was stopped for '.$business->name.'.', ['actor_user_id' => Auth::id(), 'trigger' => 'manual']);

        return back()->with(['status' => 'success', 'message' => 'Stopped. Nothing further will be bought or sent.']);
    }

    public function research(string $workspaceUid, string $businessUid, KeywordResearchRunner $runner): RedirectResponse
    {
        [$agency, $business] = $this->resolve($workspaceUid, $businessUid);

        return $this->attempt(function () use ($runner, $agency, $business) {
            $n = $runner->run($agency, $business);

            return $n === 0 ? 'Research already ran this month.' : 'Researched '.$n.' searches.';
        });
    }

    /** The page as it would look if the task were approved. Sandboxed: no script runs and no form can be sent. */
    public function preview(string $workspaceUid, string $taskUid, SitePreview $preview): Response
    {
        $agency = $this->authorizedAgency($workspaceUid);
        $task = AgencySeoTask::query()->where('agency_workspace_id', $agency->id)->where('uid', $taskUid)->first() ?? abort(404);
        $business = $this->board->business($agency, (string) Business::query()->whereKey($task->business_id)->value('uid')) ?? abort(404);
        try {
            $html = $preview->html($task, $business) ?? abort(404);
        } catch (ExecutionRefused $e) {
            abort(404, $e->getMessage());
        }

        return response($html, 200, ['Content-Type' => 'text/html; charset=utf-8', 'X-Robots-Tag' => 'noindex, nofollow', 'Cache-Control' => 'no-store',
            'Content-Security-Policy' => "sandbox; default-src 'none'; img-src https: data:; style-src https: 'unsafe-inline'; font-src https: data:; base-uri https:"]);
    }

    public function pdf(Request $request, string $workspaceUid, string $businessUid): Response
    {
        [$agency, $business] = $this->resolve($workspaceUid, $businessUid);
        $month = (string) $request->query('month');
        abort_unless(preg_match('/^\d{4}-\d{2}$/', $month) === 1, 404);
        $report = AgencySeoReportRecord::query()->where('agency_workspace_id', $agency->id)->where('business_id', $business->id)->where('month', $month)->first() ?? abort(404);

        return $this->download($report);
    }

    /** Public: the PDF behind a report's private link. */
    public function sharedPdf(string $token, MonthlyReports $reports): Response
    {
        $report = $reports->byToken($token) ?? abort(404);

        return $this->download($report, (bool) config('gbp_autopilot.report.shared_link'));
    }

    private function download(AgencySeoReportRecord $report, bool $google = true): Response
    {
        $data = $report->data;

        return response(ReportPdf::render($data + ['gbp' => $google ? \App\Library\GbpAutopilot\Performance::forReport($report) : null]), 200, ['Content-Type' => 'application/pdf', 'X-Robots-Tag' => 'noindex',
            'Content-Disposition' => 'attachment; filename="'.ReportPdf::filename($data).'"']);
    }

    /** @return array{0: Workspace, 1: Business} */
    private function resolve(string $workspaceUid, string $businessUid): array
    {
        $agency = $this->authorizedAgency($workspaceUid);

        return [$agency, $this->board->business($agency, $businessUid) ?? abort(404)];
    }

    private function product(string $value): GoogleConnectionProduct
    {
        $product = GoogleConnectionProduct::tryFrom($value);
        abort_unless(in_array($product, GoogleSeoConnector::PRODUCTS, true), 404);

        return $product;
    }

    private function name(GoogleConnectionProduct $product): string
    {
        return $product === GoogleConnectionProduct::SearchConsole ? 'Google Search Console' : 'Google Analytics';
    }

    private function attempt(\Closure $action): RedirectResponse
    {
        try {
            return back()->with(['status' => 'success', 'message' => $action()]);
        } catch (ExecutionRefused|GoogleSeoError $e) {
            return back()->with(['status' => 'error', 'message' => $e->getMessage()]);
        }
    }
}
