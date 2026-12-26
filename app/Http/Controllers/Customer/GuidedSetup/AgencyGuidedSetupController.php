<?php

namespace App\Http\Controllers\Customer\GuidedSetup;

use App\Http\Controllers\Controller;
use App\Library\Business\BusinessLocaleOptions;
use App\Library\GuidedSetup\Agency\AgencyClientSetup;
use App\Library\GuidedSetup\Agency\AgencyOnboarding;
use App\Library\GuidedSetup\Analytics\SetupProgress;
use App\Library\GuidedSetup\Conversation\QuestionPlanner;
use App\Library\GuidedSetup\Playbooks\PlaybookRegistry;
use App\Library\Workspace\AgencyClientRelationshipManager;
use App\Models\GuidedSetupAgencyTemplate;
use App\Models\GuidedSetupSession;
use App\Models\Workspace;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;

/** Agency preparation of client accounts: templates, drafts, import and hand-over. */
class AgencyGuidedSetupController extends Controller
{
    public function __construct(private readonly AgencyOnboarding $agency)
    {
    }

    public function index(string $workspaceUid, SetupProgress $progress, PlaybookRegistry $playbooks, AgencyClientRelationshipManager $relationships, BusinessLocaleOptions $locale)
    {
        $workspace = $this->workspace($workspaceUid);
        $drafts = GuidedSetupSession::query()->where('agency_workspace_id', $workspace->id)
            ->where('status', '!=', GuidedSetupSession::ABANDONED)->with('business')->latest('id')->limit(200)->get();

        // What each linked client has right now; applying leaves alone anything that changes after this.
        $guard = app(\App\Library\GuidedSetup\Configure\FieldGuard::class);
        $clientBusinesses = \App\Models\Business::query()->whereIn('workspace_id', $drafts->pluck('shared_with_workspace_id')->filter()->unique())->get()->groupBy('workspace_id');
        $previews = $drafts->mapWithKeys(fn ($d) => [$d->id => ($own = $clientBusinesses->get($d->shared_with_workspace_id)) !== null && $own->count() === 1 ? $guard->preview($own->first()) : null]);

        return view('customer.guided-setup.agency', [
            'previews' => $previews,
            'workspace' => $workspace,
            'drafts' => $drafts,
            'templates' => GuidedSetupAgencyTemplate::query()->where('workspace_id', $workspace->id)->orderBy('name')->get(),
            'clients' => Workspace::query()->whereIn('id', $relationships->findActiveForAgencyWorkspace((int) $workspace->id)->pluck('client_workspace_id'))->orderBy('name')->get(),
            'playbooks' => $playbooks->all(),
            'summary' => $progress->summary($drafts),
            'percents' => $drafts->mapWithKeys(fn ($d) => [$d->id => $progress->percent($d)]),
            'readiness' => $drafts->mapWithKeys(fn ($d) => [$d->id => app(\App\Library\GuidedSetup\Agency\AgencyReadiness::class)->for($d)]),
            // A linked client account whose owner has the email the agency entered is offered first.
            'suggestedClients' => \App\Models\User::query()->whereIn('email', $drafts->pluck('client_email')->filter()->unique())->pluck('id', 'email')
                ->mapWithKeys(fn ($id, $email) => [mb_strtolower($email) => $id]),
            'locale' => ['countries' => $locale->countries(), 'timezones' => $locale->timezones(), 'currencies' => $locale->currencies()],
        ]);
    }

    public function template(Request $request, string $workspaceUid): RedirectResponse
    {
        $workspace = $this->workspace($workspaceUid);
        $input = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'playbook_key' => ['nullable', 'string', 'max:40'],
            'country_code' => ['nullable', 'string', 'size:2'],
            'timezone' => ['nullable', 'timezone'],
            'currency_code' => ['nullable', 'string', 'size:3'],
            'deposit' => ['nullable', 'string', 'max:500'],
            'cancellation' => ['nullable', 'string', 'max:1500'],
        ]);

        return $this->attempt($workspace, fn () => $this->agency->saveTemplate(Auth::user(), $workspace, $input), 'Template saved.');
    }

    public function draft(Request $request, string $workspaceUid): RedirectResponse
    {
        $workspace = $this->workspace($workspaceUid);
        $input = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'website' => ['nullable', 'string', 'max:2000'],
            'email' => ['nullable', 'email', 'max:190'],
            'type' => ['nullable', 'string', 'max:40'],
            'city' => ['nullable', 'string', 'max:120'],
            'template' => ['nullable', 'uuid'],
        ]);

        return $this->attempt($workspace, fn () => $this->agency->draft(Auth::user(), $workspace, $input, $this->templateFor($workspace, $input['template'] ?? null)), 'Draft prepared. Nothing was sent to the client.');
    }

    public function import(Request $request, string $workspaceUid): RedirectResponse
    {
        $workspace = $this->workspace($workspaceUid);
        $input = $request->validate([
            'file' => ['required', 'file', 'max:512', 'extensions:csv,txt,xlsx'],
            'template' => ['nullable', 'uuid'],
        ]);

        try {
            $file = $request->file('file');
            $csv = strtolower($file->getClientOriginalExtension()) === 'xlsx'
                ? $this->agency->spreadsheetToCsv($file->getRealPath())
                : (string) file_get_contents($file->getRealPath());
            $result = $this->agency->import(Auth::user(), $workspace, $csv, $this->templateFor($workspace, $input['template'] ?? null));
        } catch (InvalidArgumentException $e) {
            return $this->back($workspace)->withErrors(['file' => $e->getMessage()]);
        }

        return $this->back($workspace)
            ->with('guided_setup_status', "{$result['created']} drafts prepared, {$result['existing']} already existed. Nothing was sent to anyone.")
            ->withErrors($result['errors']);
    }

    public function share(Request $request, string $workspaceUid, string $session): RedirectResponse
    {
        $workspace = $this->workspace($workspaceUid);
        $input = $request->validate(['client' => ['required', 'string', 'max:64']]);
        $draft = GuidedSetupSession::query()->where('agency_workspace_id', $workspace->id)->where('uid', $session)->firstOrFail();
        $client = Workspace::query()->where('uid', $input['client'])->firstOrFail();

        return $this->attempt($workspace, fn () => $this->agency->share(Auth::user(), $workspace, $draft, $client), 'The client will see this setup when they open Guided setup. No email was sent.');
    }

    /** Complete one linked client's configuration for them. */
    public function apply(Request $request, string $workspaceUid, string $session, AgencyClientSetup $setup): RedirectResponse
    {
        $workspace = $this->workspace($workspaceUid);
        $draft = GuidedSetupSession::query()->where('agency_workspace_id', $workspace->id)->where('uid', $session)->firstOrFail();
        $result = $setup->apply(Auth::user(), $workspace, $draft, $this->applyOptions($request, $draft));
        $message = $draft->label.': '.$result['message'];

        return $result['ok']
            ? $this->back($workspace)->with('guided_setup_status', $message)
            : $this->back($workspace)->withErrors(['agency' => $message]);
    }

    /** Several at once, a few per press so no request runs long. Each client succeeds or fails on its own. */
    public function applySelected(Request $request, string $workspaceUid, AgencyClientSetup $setup): RedirectResponse
    {
        $workspace = $this->workspace($workspaceUid);
        $input = $request->validate(['drafts' => ['required', 'array', 'max:200'], 'drafts.*' => ['uuid']]);
        $limit = max(1, (int) config('guided_setup.agency.apply_batch', 5));
        $drafts = GuidedSetupSession::query()->where('agency_workspace_id', $workspace->id)->whereIn('uid', $input['drafts'])->orderBy('id')->get();
        $done = [];
        $problems = [];

        foreach ($drafts->take($limit) as $draft) {
            $result = $setup->apply(Auth::user(), $workspace, $draft, $this->applyOptions($request, $draft));
            $result['ok'] ? $done[] = $draft->label.': '.$result['message'] : $problems[] = $draft->label.': '.$result['message'];
        }

        $left = $drafts->count() - min($limit, $drafts->count());
        $status = count($done).' of '.min($limit, $drafts->count()).' set up.'.($left > 0 ? " {$left} more selected: tick them and press again." : '');

        return $this->back($workspace)->with('guided_setup_status', trim($status.' '.implode(' ', $done)))->withErrors($problems);
    }

    /** @return array{approve: bool, branding: bool, website: bool, preview: ?string} */
    private function applyOptions(Request $request, GuidedSetupSession $draft): array
    {
        $preview = $request->input('preview.'.$draft->uid);

        return ['approve' => $request->boolean('approve'), 'branding' => $request->boolean('branding'), 'website' => $request->boolean('website'), 'preview' => is_string($preview) ? $preview : null];
    }

    /** A workspace the actor has no agency authority over looks like it does not exist. */
    private function workspace(string $uid): Workspace
    {
        $workspace = Workspace::query()->where('uid', $uid)->firstOrFail();

        try {
            $this->agency->authorize(Auth::user(), $workspace);
        } catch (AuthorizationException) {
            abort(404);
        }

        return $workspace;
    }

    private function templateFor(Workspace $workspace, ?string $uid): ?GuidedSetupAgencyTemplate
    {
        return $uid === null ? null : GuidedSetupAgencyTemplate::query()->where('workspace_id', $workspace->id)->where('uid', $uid)->firstOrFail();
    }

    private function attempt(Workspace $workspace, \Closure $do, string $success): RedirectResponse
    {
        try {
            $do();
        } catch (InvalidArgumentException|AuthorizationException $e) {
            return $this->back($workspace)->withInput()->withErrors(['agency' => $e->getMessage()]);
        }

        return $this->back($workspace)->with('guided_setup_status', $success);
    }

    private function back(Workspace $workspace): RedirectResponse
    {
        return redirect()->route('customer.guided-setup.agency.index', ['workspaceUid' => $workspace->uid]);
    }
}
