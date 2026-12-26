<?php

namespace App\Http\Controllers\Customer\Agency;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Customer\Agency\Concerns\AuthorizesAgencyWorkspace;
use App\Library\GbpPublishing\GbpPublisher;
use App\Library\LocalSeo\AgencySeoBoard;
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
            'gbp' => app(\App\Library\GbpAutopilot\Performance::class)->section($agency, $business, $month),
        ]);
    }

    public function approve(Request $request, string $workspaceUid): RedirectResponse
    {
        $agency = $this->authorizedAgency($workspaceUid);

        // The publishing kill switch also stops approvals: nothing is queued to go out while it is off.
        if (! GbpPublisher::enabled()) {
            return redirect()->route('customer.workspaces.agency.seo.index', [$agency->uid])
                ->with(['status' => 'error', 'message' => 'Google publishing is switched off. Nothing was approved.']);
        }

        $input = $request->validate(['items' => ['required', 'array', 'max:200'], 'items.*' => ['string', 'max:64']]);

        $approved = 0;
        $refused = 0;
        $manual = 0;
        $disabled = 0;
        $context = app(\App\Library\AgencySeo\AgencySeoContext::class);
        $byBusiness = GbpPublishItem::query()->whereIn('uid', array_values($input['items']))
            ->where('status', GbpPublishItem::STATUS_DRAFT)->get(['uid', 'business_id'])->groupBy('business_id');

        foreach ($this->board->businesses($agency) as $business) {
            $uids = $byBusiness->get($business->id)?->pluck('uid')->all() ?? [];

            // Manual mode means nothing is sent for this client, from any screen.
            if ($uids === []) {
                continue;
            }
            if (\App\Library\GbpAutopilot\GbpSettings::mode((int) $agency->id, (int) $business->id) === \App\Library\GbpAutopilot\GbpSettings::MANUAL) {
                $manual += count($uids);

                continue;
            }
            // A kind switched off by a permission would only sit in the queue, so say so instead.
            $blocked = array_filter(['review_reply' => $context->decision((int) $agency->id, (int) $business->id, 'review_reply'),
                'gbp_post' => $context->decision((int) $agency->id, (int) $business->id, 'gbp_post')], fn (string $d): bool => $d === \App\Library\AgencySeo\Permissions::DISABLED);
            if ($blocked !== []) {
                $allowed = GbpPublishItem::query()->whereIn('uid', $uids)->get(['uid', 'kind'])
                    ->reject(fn (GbpPublishItem $i): bool => isset($blocked[$i->kind === GbpPublishItem::KIND_REVIEW_REPLY ? 'review_reply' : 'gbp_post']))->pluck('uid')->all();
                $disabled += count($uids) - count($allowed);
                $uids = $allowed;
            }

            $result = $this->publisher->approve(Auth::user(), $business, $uids);
            $approved += $result['approved'];
            $refused += count($result['refused']);
        }

        $message = $approved === 1 ? '1 item approved.' : $approved . ' items approved.';
        if ($manual > 0) {
            $message .= ' ' . $manual . ' left as drafts: that client is in Manual mode.';
        }
        if ($disabled > 0) {
            $message .= ' ' . $disabled . ' left as drafts: that kind of publishing is switched off for the client.';
        }
        if ($refused > 0) {
            $message .= ' ' . $refused . ' could not be approved: the text is empty or too long for Google.';
        }

        return redirect()->route('customer.workspaces.agency.seo.index', [$agency->uid])
            ->with(['status' => $approved > 0 ? 'success' : 'error', 'message' => $message]);
    }
}
