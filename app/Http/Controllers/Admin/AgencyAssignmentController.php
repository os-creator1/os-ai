<?php

namespace App\Http\Controllers\Admin;

use App\Enums\Entitlement\WorkspacePlanTier;
use App\Exceptions\Workspace\AgencyWorkspaceNotEligibleException;
use App\Exceptions\Workspace\ClientWorkspaceAlreadyManagedException;
use App\Exceptions\Workspace\UnauthorizedAgencyRelationshipManagementException;
use App\Library\Workspace\AgencyClientRelationshipManager;
use App\Models\Workspace;
use App\Models\WorkspacePlanAssignment;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class AgencyAssignmentController extends AdminBaseController
{
    public function __construct(private readonly AgencyClientRelationshipManager $links)
    {
    }

    private function operator(Request $request): int
    {
        $this->authorize('view workspace');
        $id = (int) $request->user()->id;
        abort_unless($this->links->isPlatformRelationshipOperator($id), 403);

        return $id;
    }

    public function review(Request $request, Workspace $workspace): View
    {
        $actor = $this->operator($request);
        $agencies = Workspace::query()->where('is_active', true)->whereKeyNot($workspace->id)
            ->whereIn('id', WorkspacePlanAssignment::query()->select('workspace_id')
                ->whereHas('catalog', fn ($query) => $query->where('tier', WorkspacePlanTier::Agency->value)))
            ->orderBy('name')->with('owner')->get();
        $agency = $agencies->first(fn ($item) => $item->uid === $request->query('agency'));
        $review = null;
        $problem = null;
        $businesses = [];

        if ($agency) {
            try {
                ['businesses' => $businesses, 'fingerprint' => $scope] = $this->links->assignmentScope($agency, $workspace);
                $review = Str::random(40);
                $request->session()->put('agency_review.'.$workspace->uid, [
                    'actor' => $actor, 'agency' => $agency->uid, 'scope' => $scope,
                    'token' => $review, 'expires' => now()->addMinutes(10)->timestamp,
                ]);
            } catch (ValidationException $e) {
                $problem = $e->errors()['agency'][0];
            }
        } elseif ($request->has('agency')) {
            $problem = 'That agency is unavailable. Choose another agency.';
        }

        return view('admin.workspaces.assign-agency', compact(
            'workspace', 'agencies', 'agency', 'businesses', 'review', 'problem'
        ));
    }

    public function assign(Request $request, Workspace $workspace): RedirectResponse
    {
        $actor = $this->operator($request);
        $data = $request->validate(['review' => 'required|string|size:40', 'confirmed' => 'accepted']);
        $review = $request->session()->get('agency_review.'.$workspace->uid);
        $back = redirect()->route('admin.workspaces.agency.review', $workspace);
        if (! $review || $review['actor'] !== $actor || $review['expires'] <= now()->timestamp
            || ! hash_equals($review['token'], $data['review'])) {
            return $back->withErrors(['agency' => 'Review the assignment again before confirming.']);
        }

        $request->session()->forget('agency_review.'.$workspace->uid);
        $agency = Workspace::where('uid', $review['agency'])->firstOrFail();
        try {
            $this->links->assignExisting($actor, $agency, $workspace, $review['scope']);
        } catch (UnauthorizedAgencyRelationshipManagementException $e) {
            abort(403);
        } catch (ValidationException $e) {
            return $back->withErrors($e->errors());
        } catch (AgencyWorkspaceNotEligibleException|ClientWorkspaceAlreadyManagedException $e) {
            return $back->withErrors(['agency' => 'The assignment is no longer available. Refresh the workspace.']);
        }

        return redirect()->route('admin.workspaces.show', $workspace)
            ->with('po_flash_success', 'Assigned to '.$agency->name.'. Open Client SEO in the agency account.');
    }
}
