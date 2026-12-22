<?php

namespace App\Http\Controllers\Customer\Agency;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Customer\Agency\Concerns\AuthorizesAgencyWorkspace;
use App\Library\GbpPublishing\GbpPublisher;
use App\Library\LocalSeo\AgencySeoBoard;
use App\Library\LocalSeo\AgencyRankApproval;
use App\Library\LocalSeo\AgencySeoReport;
use App\Library\Workspace\AgencyClientRelationshipManager;
use App\Models\GbpPublishItem;
use App\Repositories\Contracts\WorkspaceRepository;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;

/**
 * Agency → Client SEO (docs/product/AGENCY-SEO-BOARD.md): every managed client on one page, the "SEO this week" list,
 * and one place to approve every client's Google drafts.
 *
 * Authority: the same as Clients — a real, eligible Agency Workspace the actor holds Agency authority over; every
 * failure is a 404. The client set is the Agency's ACTIVE client relationships, resolved server-side; an item uid of
 * any other Business is ignored. Approving here is the per-item consent Google requires, given by the agency user
 * acting for the client.
 */
class AgencySeoBoardController extends Controller
{
    use AuthorizesAgencyWorkspace;

    public function __construct(
        private readonly WorkspaceRepository $workspaces,
        private readonly AgencyClientRelationshipManager $relationships,
        private readonly AgencySeoBoard $board,
        private readonly GbpPublisher $publisher,
        private readonly AgencySeoReport $report,
    ) {
    }

    public function index(string $workspaceUid): View
    {
        $agency = $this->authorizedAgency($workspaceUid);
        $rows = $this->board->rows($agency);
        $businessIds = array_map(fn (array $row): int => (int) $row['business']->id, $rows);

        $drafts = $businessIds === [] ? collect() : GbpPublishItem::query()
            ->whereIn('business_id', $businessIds)->where('status', GbpPublishItem::STATUS_DRAFT)
            ->with('asset')->orderBy('business_id')->orderBy('id')->limit(200)->get();

        return view('customer.agency.seo-board', [
            'agencyWorkspace' => $agency,
            'rows' => $rows,
            'canSpend' => AgencyRankApproval::permitted($agency),
            'plans' => collect($rows)->filter(fn ($row) => ! empty($row['routine']['proposal'])),
            'drafts' => $drafts,
            'businessNames' => collect($rows)->mapWithKeys(fn (array $row): array => [(int) $row['business']->id => (string) $row['business']->name])->all(),
            'publishingEnabled' => GbpPublisher::enabled(),
            'capped' => count($rows) >= AgencySeoBoard::MAX_BUSINESSES,
        ]);
    }

    /**
     * The printable monthly report for one managed client (?month=YYYY-MM, default last month). A Business that is not
     * a current client of this Agency is a 404, like every other refusal here.
     */
    public function report(Request $request, string $workspaceUid, string $businessUid): View
    {
        $agency = $this->authorizedAgency($workspaceUid);
        $business = $this->board->business($agency, $businessUid);
        abort_if($business === null, 404);

        $input = $request->validate(['month' => ['nullable', 'date_format:Y-m']]);
        $month = isset($input['month']) ? Carbon::createFromFormat('!Y-m', $input['month']) : now()->subMonthNoOverflow()->startOfMonth();
        abort_if($month->greaterThan(now()), 404);

        $row = collect($this->board->rows($agency))->first(fn (array $r): bool => $r['business']->id === $business->id);

        return view('customer.agency.seo-report', [
            'agencyWorkspace' => $agency,
            'business' => $business,
            'month' => $month->format('Y-m'),
            'report' => $this->report->build($agency, $business, $month, $row['actions'] ?? []),
        ]);
    }

    public function approve(Request $request, string $workspaceUid): RedirectResponse
    {
        $agency = $this->authorizedAgency($workspaceUid);

        // The publishing kill switch also stops approvals: nothing is queued to go out while it is off.
        if ($request->has('items') && ! GbpPublisher::enabled()) {
            return redirect()->route('customer.workspaces.agency.seo.index', [$agency->uid])
                ->with(['status' => 'error', 'message' => 'Google publishing is switched off. Nothing was approved.']);
        }

        $input = $request->validate([
            'items' => ['required_without:plans', 'array', 'max:200'], 'items.*' => ['string', 'max:64'],
            'plans' => ['required_without:items', 'array', 'max:50'],
            'plans.*' => ['string', 'distinct', 'regex:/^[a-zA-Z0-9_-]{1,64}:[a-f0-9]{64}$/D'],
        ]);
        $started = 0;
        $skipped = 0;
        if (! empty($input['plans'])) {
            abort_unless(AgencyRankApproval::permitted($agency), 403);
            foreach ($input['plans'] as $token) {
                [$uid, $hash] = explode(':', $token);
                try {
                    AgencyRankApproval::approve($agency, $uid, $hash) ? $started++ : $skipped++;
                } catch (\App\Exceptions\Seo\SeoKeywordException|\App\Library\Seo\Rank\SeoRankException $e) {
                    $skipped++;
                }
            }
        }

        $approved = 0;
        $refused = 0;
        $byBusiness = GbpPublishItem::query()->whereIn('uid', array_values($input['items'] ?? []))
            ->where('status', GbpPublishItem::STATUS_DRAFT)->get(['uid', 'business_id'])->groupBy('business_id');

        foreach ($this->board->businesses($agency) as $business) {
            $uids = $byBusiness->get($business->id)?->pluck('uid')->all() ?? [];

            if ($uids === []) {
                continue;
            }

            $result = $this->publisher->approve(Auth::user(), $business, $uids);
            $approved += $result['approved'];
            $refused += count($result['refused']);
        }

        $message = $approved === 1 ? '1 item approved.' : $approved . ' items approved.';
        if ($started + $skipped > 0) {
            $message .= " Rank tracking started for $started. Skipped $skipped expired, changed or ineligible proposals.";
        }
        if ($refused > 0) {
            $message .= ' ' . $refused . ' could not be approved: the text is empty or too long for Google.';
        }

        return redirect()->route('customer.workspaces.agency.seo.index', [$agency->uid])
            ->with(['status' => $approved + $started > 0 ? 'success' : 'error', 'message' => $message]);
    }
}
