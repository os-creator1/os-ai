<?php

namespace App\Http\Controllers\Customer\Workspace;

use App\Http\Controllers\Customer\CustomerBaseController;
use App\Http\Controllers\Customer\Workspace\Concerns\ResolvesAgencyProspectingWorkspace;
use App\Library\AgencyOutreach\OutreachTemplateManager;
use App\Library\Entitlement\EntitlementManager;
use App\Models\AgencyOutreachTemplate;
use App\Repositories\Contracts\WorkspaceMembershipRepository;
use App\Repositories\Contracts\WorkspaceRepository;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Outreach -> Templates: save the current setup as a named template, duplicate, rename and edit it.
 *
 * Every template is looked up inside the entitled Workspace (another Workspace's uid is a 404), and nothing
 * here touches a campaign: a campaign keeps the copy it took when it was created.
 */
class AgencyOutreachTemplateController extends CustomerBaseController
{
    use ResolvesAgencyProspectingWorkspace;

    public function __construct(
        private readonly WorkspaceRepository $workspaceRepository,
        private readonly WorkspaceMembershipRepository $membershipRepository,
        private readonly EntitlementManager $entitlementManager,
        private readonly OutreachTemplateManager $templates,
    ) {
    }

    public function templates(string $workspaceUid)
    {
        $workspace = $this->resolveEntitledWorkspace($workspaceUid);

        return view('customer.workspaces.prospecting.templates', [
            'workspaceUid' => $workspaceUid,
            'templates' => $this->templates->all($workspace),
            'current' => OutreachTemplateManager::currentSettings($workspace),
        ]);
    }

    public function saveTemplate(Request $request, string $workspaceUid): RedirectResponse
    {
        $workspace = $this->resolveEntitledWorkspace($workspaceUid);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'reply_mode' => ['nullable', 'in:' . implode(',', OutreachTemplateManager::MODES)],
        ]);

        $template = $this->templates->saveCurrent($workspace, $data['name'], $data['reply_mode'] ?? OutreachTemplateManager::MODES[0]);

        return $this->back($workspaceUid)->with('flash_success', 'Saved “' . $template->name . '” from your current setup.');
    }

    public function duplicateTemplate(string $workspaceUid, string $template): RedirectResponse
    {
        $workspace = $this->resolveEntitledWorkspace($workspaceUid);
        $copy = $this->templates->duplicate($workspace, $this->owned($workspace, $template));

        return $this->back($workspaceUid)->with('flash_success', 'Created “' . $copy->name . '”. Edit the copy below.');
    }

    public function renameTemplate(Request $request, string $workspaceUid, string $template): RedirectResponse
    {
        $workspace = $this->resolveEntitledWorkspace($workspaceUid);
        $data = $request->validate(['name' => ['required', 'string', 'max:120']]);
        $this->templates->rename($workspace, $this->owned($workspace, $template), $data['name']);

        return $this->back($workspaceUid)->with('flash_success', 'Template renamed.');
    }

    public function updateTemplate(Request $request, string $workspaceUid, string $template): RedirectResponse
    {
        $workspace = $this->resolveEntitledWorkspace($workspaceUid);
        $this->templates->update($workspace, $this->owned($workspace, $template), $request->all());

        return $this->back($workspaceUid)->with('flash_success', 'Template saved. Campaigns already created keep their own copy.');
    }

    private function owned($workspace, string $uid): AgencyOutreachTemplate
    {
        return $this->templates->find($workspace, $uid) ?? abort(404);
    }

    private function back(string $workspaceUid): RedirectResponse
    {
        return redirect()->route('customer.workspaces.prospecting.templates.index', $workspaceUid);
    }
}
