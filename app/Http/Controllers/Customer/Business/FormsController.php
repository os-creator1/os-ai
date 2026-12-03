<?php

namespace App\Http\Controllers\Customer\Business;

use App\Enums\Forms\FormDeploymentSource;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Customer\Business\Concerns\AuthorizesFormsRequests;
use App\Library\Forms\Builder\FormBuilderState;
use App\Library\Forms\Builder\FormStarterTemplates;
use App\Library\Forms\Embed\EmbedAppearance;
use App\Library\Forms\Embed\EmbedConfirmation;
use App\Library\Forms\Exceptions\FormRuleException;
use App\Library\Forms\FormDefinitionNormalizer;
use App\Library\Forms\FormManager;
use App\Library\Forms\FormSubmissionReader;
use App\Models\Form;
use App\Models\FormDeployment;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Forms V1 — the standalone customer Forms area: list, create, edit, activate /
 * switch off, and offer a form at a Location.
 *
 * A THIN HTTP BOUNDARY. Every action runs the Forms gate chain
 * (AuthorizesFormsRequests: tenancy -> `forms` capability -> `forms`
 * entitlement) BEFORE it validates or reads anything, then hands straight to
 * `FormManager`, the only writer. No form rule lives here: field bounds, the
 * phone-field requirement for Opportunities, versioning and the lifecycle are
 * the manager's, and a refusal (`FormRuleException`) is shown as it was worded.
 *
 * Definition management follows Business tenancy + capability (a definition is
 * Business-wide). Offering a form at a Location additionally runs
 * LocationAccessGuard, so a Location-limited member can only deploy to — and only
 * ever sees — the Locations they may reach.
 */
class FormsController extends Controller
{
    use AuthorizesFormsRequests;

    public function __construct(
        private readonly FormManager $forms,
        private readonly FormSubmissionReader $reader,
    ) {
    }

    public function index(string $workspaceUid, string $businessUid): View
    {
        [$workspace, $business] = $this->formsScope($workspaceUid, $businessUid);

        $forms = Form::query()
            ->where('business_id', $business->id)
            ->orderByDesc('id')
            ->limit(200)
            ->get();

        // Direct links that would actually open: an enabled deployment at an
        // active Location this actor may reach, for a form that is Active. The
        // same conditions FormDeploymentResolver re-checks on every public hit.
        $openLocationIds = collect($this->reader->visibleLocations($business, (int) Auth::id()))
            ->filter(static fn ($location) => $location->isActive())
            ->keys()
            ->all();
        $activeFormIds = $forms->filter(static fn (Form $form) => $form->isActive())->pluck('id')->all();

        // Response counts for the list, bounded to the Locations this actor may reach —
        // never a count that includes a Location they cannot see.
        $responseCounts = collect($this->reader->countsByForm($business, $this->reader->visibleLocations($business, (int) Auth::id()), $forms->pluck('id')->all()));

        return view('customer.business.forms.index', [
            'workspace' => $workspace,
            'business' => $business,
            'forms' => $forms,
            'responseCounts' => $responseCounts,
            'liveLinks' => $activeFormIds === [] || $openLocationIds === [] ? collect() : FormDeployment::query()
                ->whereIn('form_id', $activeFormIds)
                ->where('source', FormDeploymentSource::DirectLink->value)
                ->where('is_enabled', true)
                ->whereIn('business_location_id', $openLocationIds)
                ->orderBy('id')
                ->get()
                ->groupBy('form_id'),
        ]);
    }

    public function create(string $workspaceUid, string $businessUid): View
    {
        [$workspace, $business] = $this->formsScope($workspaceUid, $businessUid);

        return view('customer.business.forms.create', [
            'workspace' => $workspace,
            'business' => $business,
            'starters' => FormStarterTemplates::choices(),
        ]);
    }

    public function store(Request $request, string $workspaceUid, string $businessUid): RedirectResponse
    {
        [, $business] = $this->formsScope($workspaceUid, $businessUid);

        $input = $request->has('fields')
            ? $this->validated($request)
            : $this->starterInput($request);

        try {
            $form = $this->forms->create($business, $input, (int) Auth::id());
        } catch (FormRuleException $exception) {
            return $this->refused($exception);
        }

        return $this->backToEdit($workspaceUid, $businessUid, $form)
            ->with('flash_success', '"'.$form->name.'" created as a draft. Design it, choose where to offer it, then activate it.');
    }

    public function edit(string $workspaceUid, string $businessUid, string $formUid): View
    {
        [$workspace, $business] = $this->formsScope($workspaceUid, $businessUid);
        $form = $this->formOrAbort($business, $formUid);

        return view('customer.business.forms.edit', $this->builderData($workspace, $business, $form));
    }

    public function update(Request $request, string $workspaceUid, string $businessUid, string $formUid): RedirectResponse
    {
        [, $business] = $this->formsScope($workspaceUid, $businessUid);
        $form = $this->formOrAbort($business, $formUid);

        try {
            $updated = $this->forms->update($business, $form, $this->validated($request), (int) Auth::id());
        } catch (FormRuleException $exception) {
            return $this->refused($exception);
        }

        return $this->backToEdit($workspaceUid, $businessUid, $updated)->with('flash_success', 'Saved.');
    }

    public function activate(string $workspaceUid, string $businessUid, string $formUid): RedirectResponse
    {
        [, $business] = $this->formsScope($workspaceUid, $businessUid);
        $form = $this->formOrAbort($business, $formUid);

        try {
            $this->forms->activate($business, $form);
        } catch (FormRuleException $exception) {
            return $this->refused($exception);
        }

        return $this->backToEdit($workspaceUid, $businessUid, $form)->with('flash_success', 'This form is now active.');
    }

    public function deactivate(string $workspaceUid, string $businessUid, string $formUid): RedirectResponse
    {
        [, $business] = $this->formsScope($workspaceUid, $businessUid);
        $form = $this->formOrAbort($business, $formUid);

        try {
            $this->forms->deactivate($business, $form);
        } catch (FormRuleException $exception) {
            return $this->refused($exception);
        }

        return $this->backToEdit($workspaceUid, $businessUid, $form)->with('flash_success', 'This form is switched off. Its link no longer accepts responses.');
    }

    public function setLocation(Request $request, string $workspaceUid, string $businessUid, string $formUid, string $locationUid): RedirectResponse
    {
        [, $business, $location] = $this->formsLocationScope($workspaceUid, $businessUid, $locationUid);
        $form = $this->formOrAbort($business, $formUid);

        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
            'source' => ['nullable', 'string', 'in:'.implode(',', array_column(FormDeploymentSource::cases(), 'value'))],
        ]);
        $source = FormDeploymentSource::tryFrom((string) ($data['source'] ?? '')) ?? FormDeploymentSource::DirectLink;

        try {
            $this->forms->setDeployment($business, $form, $location, (bool) $data['enabled'], $source);
        } catch (FormRuleException $exception) {
            return $this->refused($exception);
        }

        return $this->backToEdit($workspaceUid, $businessUid, $form)->with(
            'flash_success',
            $source === FormDeploymentSource::Website
                ? 'Website reference '.($data['enabled'] ? 'enabled' : 'switched off').' for '.($location->name ?: 'that location').'.'
                : ($data['enabled'] ? 'Now offered at ' : 'No longer offered at ').($location->name ?: 'that location').'.'
        );
    }

    /** Add or remove one external website that may display this form's public link (client's own site). */
    public function setEmbedOrigin(Request $request, string $workspaceUid, string $businessUid, string $formUid, string $locationUid): RedirectResponse
    {
        [, $business, $location] = $this->formsLocationScope($workspaceUid, $businessUid, $locationUid);
        $form = $this->formOrAbort($business, $formUid);

        $data = $request->validate([
            'action' => ['required', 'in:add,remove'],
            'website_url' => ['required', 'string', 'max:2048'],
        ]);

        try {
            [, $origin] = $this->forms->changeExternalOrigin($business, $form, $location, $data['website_url'], $data['action'] === 'add');
        } catch (FormRuleException $exception) {
            return $this->refused($exception);
        }

        return $this->backToEdit($workspaceUid, $businessUid, $form)->with(
            'flash_success',
            $data['action'] === 'add'
                ? $origin.' can now display this form. Copy the embed code and paste it into your website.'
                : $origin.' can no longer display this form.'
        );
    }

    /** Save how this form looks inside the owner's external iframe (seamless appearance). */
    public function setEmbedAppearance(Request $request, string $workspaceUid, string $businessUid, string $formUid, string $locationUid): RedirectResponse
    {
        [, $business, $location] = $this->formsLocationScope($workspaceUid, $businessUid, $locationUid);
        $form = $this->formOrAbort($business, $formUid);

        $data = $request->validate([
            'mode' => ['required', 'in:'.implode(',', EmbedAppearance::MODES)],
            'background' => ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'text' => ['required', 'in:'.implode(',', EmbedAppearance::TONES)],
            'controls' => ['required', 'in:'.implode(',', EmbedAppearance::TONES)],
            'hide_header' => ['nullable', 'boolean'],
        ]);

        try {
            $this->forms->changeEmbedAppearance($business, $form, $location, $data);
        } catch (FormRuleException $exception) {
            return $this->refused($exception);
        }

        return $this->backToEdit($workspaceUid, $businessUid, $form)->with('flash_success', 'Embedded appearance saved. Your embedded form uses it right away.');
    }

    /** Save what the embedded confirmation shows besides the thank-you message. */
    public function setEmbedConfirmation(Request $request, string $workspaceUid, string $businessUid, string $formUid, string $locationUid): RedirectResponse
    {
        [, $business, $location] = $this->formsLocationScope($workspaceUid, $businessUid, $locationUid);
        $form = $this->formOrAbort($business, $formUid);

        $data = $request->validate([
            'summary' => ['nullable', 'array', 'max:'.EmbedConfirmation::MAX_SUMMARY],
            'summary.*' => ['nullable', 'string', 'max:64'],
            'steps' => ['nullable', 'array', 'max:'.EmbedConfirmation::MAX_STEPS],
            'steps.*.title' => ['nullable', 'string', 'max:80'],
            'steps.*.text' => ['nullable', 'string', 'max:240'],
            'actions' => ['nullable', 'array'],
            'actions.*.label' => ['nullable', 'string', 'max:40'],
            'actions.*.url' => ['nullable', 'string', 'max:2048'],
        ]);

        try {
            $this->forms->changeEmbedConfirmation($business, $form, $location, $data);
        } catch (FormRuleException $exception) {
            return $this->refused($exception);
        }

        return $this->backToEdit($workspaceUid, $businessUid, $form)->with('flash_success', 'Embedded confirmation saved.');
    }

    /**
     * Shape validation only — the RULES (field bounds, types, the Opportunity
     * requirement) are FormManager's, so the limits here are deliberately loose
     * enough never to pre-empt or contradict them.
     *
     * @return array<string, mixed>
     */
    private function validated(Request $request): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:1000'],
            'intro' => ['nullable', 'string', 'max:20000'],
            'submit_label' => ['nullable', 'string', 'max:1000'],
            'success_message' => ['nullable', 'string', 'max:5000'],
            'pages' => ['nullable', 'array', 'max:'.(FormDefinitionNormalizer::MAX_PAGES * 2)],
            'pages.*' => ['array'],
            'pages.*.key' => ['nullable', 'string', 'max:64'],
            'pages.*.title' => ['nullable', 'string', 'max:1000'],
            'pages.*.position' => ['nullable', 'integer'],
            'fields' => ['required', 'array', 'max:'.(FormDefinitionNormalizer::MAX_FIELDS + 25)],
            'fields.*' => ['array'],
            'fields.*.key' => ['nullable', 'string', 'max:64'],
            'fields.*.label' => ['nullable', 'string', 'max:1000'],
            'fields.*.page' => ['nullable', 'string', 'max:64'],
            'fields.*.type' => ['nullable', 'string', 'max:32'],
            'fields.*.required' => ['nullable', 'boolean'],
            'fields.*.options' => ['nullable', 'string', 'max:5000'],
            'fields.*.contact_name' => ['nullable', 'boolean'],
            'fields.*.custom_field_uid' => ['nullable', 'string', 'max:64'],
            'create_opportunity' => ['nullable', 'boolean'],
            'opportunity_pipeline_id' => ['nullable', 'integer'],
        ]);
    }

    /**
     * A new form from a starting point: the name plus the starter's elements, in
     * the same shape the visual editor saves.
     *
     * @return array<string, mixed>
     */
    private function starterInput(Request $request): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:1000'],
            'starter' => ['nullable', 'string', 'max:32'],
        ]);

        $starter = (string) ($data['starter'] ?? FormStarterTemplates::BLANK);
        $starter = FormStarterTemplates::exists($starter) ? $starter : FormStarterTemplates::BLANK;

        return ['name' => $data['name']] + FormStarterTemplates::content($starter);
    }

    /**
     * Everything the visual builder page needs: the editor document and toolbox
     * (FormBuilderState — an adapter over the stored version, no new storage) and
     * the Integrate/Settings data (Locations the actor may reach, and this
     * form's direct-link deployments).
     *
     * @return array<string, mixed>
     */
    private function builderData($workspace, $business, Form $form): array
    {
        $version = $form->currentVersion();
        $visible = $this->reader->visibleLocations($business, (int) Auth::id());

        return [
            'workspace' => $workspace,
            'business' => $business,
            'form' => $form,
            'tab' => 'edit',
            'builder' => app(FormBuilderState::class)->forForm($business, $form, $version),
            'locations' => $visible,
            'websiteDeployments' => FormDeployment::query()
                ->where('form_id', $form->id)
                ->where('source', FormDeploymentSource::Website->value)
                ->whereIn('business_location_id', array_keys($visible))
                ->get()
                ->keyBy('business_location_id'),
            'deployments' => FormDeployment::query()
                ->where('form_id', $form->id)
                ->where('source', FormDeploymentSource::DirectLink->value)
                ->whereIn('business_location_id', array_keys($visible))
                ->get()
                ->keyBy('business_location_id'),
            'limits' => [
                'fields' => FormDefinitionNormalizer::MAX_FIELDS,
                'pages' => FormDefinitionNormalizer::MAX_PAGES,
            ],
        ];
    }
    private function refused(FormRuleException $exception): RedirectResponse
    {
        return back()->withInput()->withErrors(['forms' => $exception->getMessage()]);
    }

    private function backToEdit(string $workspaceUid, string $businessUid, Form $form): RedirectResponse
    {
        return redirect()->route('customer.workspaces.businesses.forms.edit', [$workspaceUid, $businessUid, $form->uid]);
    }
}
