<?php

namespace App\Http\Controllers\Customer\Agency;

use App\Exceptions\Workspace\AgencyWorkspaceNotEligibleException;
use App\Http\Controllers\Customer\CustomerBaseController;
use App\Library\Insights\AgencyOverview;
use App\Library\Workspace\AgencyClientRelationshipManager;
use App\Models\Workspace;
use App\Repositories\Contracts\WorkspaceRepository;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

/** Which linked clients need attention. Same Agency authority and eligibility gate as Agency Clients. */
class AgencyInsightsController extends CustomerBaseController
{
    public function __construct(
        private readonly WorkspaceRepository $workspaces,
        private readonly AgencyClientRelationshipManager $relationships,
        private readonly AgencyOverview $overview,
    ) {
    }

    public function clients(Request $request, string $workspaceUid)
    {
        abort_unless((bool) config('business_insights.enabled', false), 404);

        $agency = $this->authorizedAgency($workspaceUid);
        $filters = $request->validate([
            'concern' => ['nullable', Rule::in(array_keys(AgencyOverview::CONCERNS))],
            'q' => ['nullable', 'string', 'max:80'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $concern = $filters['concern'] ?? null;
        $search = trim((string) ($filters['q'] ?? ''));
        $data = $this->overview->forAgency((int) $agency->id, $concern, $search, (int) ($filters['page'] ?? 1));

        return $request->expectsJson()
            ? response()->json($data)
            : view('customer.business.insights.agency', $data + ['workspaceUid' => $agency->uid, 'concern' => $concern, 'search' => $search]);
    }

    private function authorizedAgency(string $workspaceUid): Workspace
    {
        $agency = $this->workspaces->findByUid($workspaceUid) ?? abort(404);

        abort_unless($this->relationships->actorHasAgencyAuthority((int) Auth::id(), $agency), 404);

        try {
            $this->relationships->assertAgencyWorkspaceHasManagementEligibility($agency);
        } catch (AgencyWorkspaceNotEligibleException) {
            abort(404);
        }

        return $agency;
    }
}
