<?php

namespace App\Http\Controllers\Customer\Business;

use App\Enums\Automation\Workflow\WorkflowStatus;
use App\Http\Controllers\Customer\Business\Concerns\ResolvesAutomationWorkflows;
use App\Http\Controllers\Customer\CustomerBaseController;
use App\Http\Requests\Automations\Workflow\AutosaveDraftRequest;
use App\Http\Requests\Automations\Workflow\SimulateWorkflowRequest;
use App\Library\Automation\Workflow\WorkflowCompiler;
use App\Library\Automation\Workflow\WorkflowDraftService;
use App\Library\Automation\Workflow\WorkflowLocationAuthority;
use App\Library\Automation\Workflow\WorkflowPublisher;
use App\Library\Automation\Workflow\WorkflowSimulator;
use App\Library\Contacts\ContactDirectory;
use App\Models\AutomationWorkflow;
use App\Models\AutomationWorkflowVersion;
use App\Models\Contacts;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Automations V2-E — editing, publishing and testing a workflow (§14.4, §20.2).
 *
 * Nothing here decides anything about the document. Saving, and the 409 that
 * protects a second tab, is WorkflowDraftService::autosave(); the errors a draft
 * is reported with are WorkflowCompiler::validate()'s, the same check publish
 * enforces; publishing is WorkflowPublisher's; a test run is WorkflowSimulator's.
 * The controller's whole job is the order those are called in and the status
 * each answer deserves.
 *
 * WHY OPENING THE DRAFT MAY CREATE ONE. `GET /draft` goes through
 * WorkflowDraftService::ensureDraft(), which returns the existing draft or clones
 * the published document into a new one. That is a write behind a GET, and it is
 * a deliberate trade. The alternative — a read-only GET that hands a published
 * workflow's editor no revision to save against — pushes draft creation into the
 * first autosave, where two tabs racing to be first can overwrite each other.
 * ensureDraft() is idempotent under a row lock and a draft has no effect on any
 * running journey, so the GET is repeatable and harmless, and every save after it
 * carries a real revision the 409 can protect.
 */
class AutomationWorkflowDraftController extends CustomerBaseController
{
    use ResolvesAutomationWorkflows;

    /** How many matches the Test workflow picker shows at once. */
    private const TEST_CONTACT_LIMIT = 8;

    public function __construct(
        private readonly WorkflowDraftService $drafts,
        private readonly WorkflowCompiler $compiler,
        private readonly WorkflowPublisher $publisher,
        private readonly WorkflowSimulator $simulator,
        private readonly ContactDirectory $directory,
        private readonly WorkflowLocationAuthority $locationAuthority,
    ) {
    }

    public function show(string $workspaceUid, string $businessUid, string $workflowUid): JsonResponse
    {
        return $this->respond(function () use ($workspaceUid, $businessUid, $workflowUid): JsonResponse {
            [, $business] = $this->resolveEntitledBusiness($workspaceUid, $businessUid);
            $workflow = $this->resolveWorkflow($business, $workflowUid);

            $this->assertEditable($workflow);

            $draft = $this->drafts->ensureDraft($workflow);

            return response()->json($this->draftPayload($draft));
        });
    }

    /**
     * Autosave. §14.4: an invalid document is STILL saved and returned with its
     * errors — work is never lost — but it cannot publish. A stale revision is a
     * 409, never a silent overwrite of another tab's edits.
     */
    public function autosave(string $workspaceUid, string $businessUid, string $workflowUid): JsonResponse
    {
        return $this->respond(function () use ($workspaceUid, $businessUid, $workflowUid): JsonResponse {
            [, $business] = $this->resolveEntitledBusiness($workspaceUid, $businessUid);
            $workflow = $this->resolveWorkflow($business, $workflowUid);

            $this->assertEditable($workflow);

            $request = $this->validated(AutosaveDraftRequest::class);

            // A Location the actor cannot reach is never saved, even if forged into
            // the JSON. (An unscoped draft is allowed; publish applies the full rule.)
            $this->locationAuthority->assertMayDraft((int) Auth::id(), $business, (array) $request->validated('definition'));

            // A staff alert that selects nobody is refused, not stored: the last valid saved configuration stays as it was.
            if (\App\Library\Automation\Workflow\NodeTypeRegistry::staffAlertWithoutRecipients((array) $request->validated('definition'))) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'definition' => [\App\Library\Automation\Workflow\NodeTypeRegistry::STAFF_ALERT_NO_RECIPIENTS],
                ]);
            }

            $saved = $this->drafts->autosave(
                $this->drafts->ensureDraft($workflow),
                (array) $request->validated('definition'),
                (int) $request->validated('definition_revision'),
            );

            // Flat, exactly as §20.2 fixes it and as V2-D's autosave reads it:
            // `body.revision` and `body.errors` at the top level.
            return response()->json([
                'revision' => (int) $saved->definition_revision,
                'errors' => $this->compiler->validate($saved),
            ]);
        });
    }

    /** 200 with the new version, or 422 with errors keyed by node key. */
    public function publish(string $workspaceUid, string $businessUid, string $workflowUid): JsonResponse
    {
        return $this->respond(function () use ($workspaceUid, $businessUid, $workflowUid): JsonResponse {
            [, $business] = $this->resolveEntitledBusiness($workspaceUid, $businessUid);
            $workflow = $this->resolveWorkflow($business, $workflowUid);

            $version = $this->publisher->publish($workflow, (int) Auth::id());

            return response()->json([
                'workflow_uid' => $workflow->uid,
                'status' => $workflow->fresh()->status->value,
                'version_uid' => $version->uid,
                'version_number' => (int) $version->version_number,
            ]);
        });
    }

    public function discard(string $workspaceUid, string $businessUid, string $workflowUid): JsonResponse
    {
        return $this->respond(function () use ($workspaceUid, $businessUid, $workflowUid): JsonResponse {
            [, $business] = $this->resolveEntitledBusiness($workspaceUid, $businessUid);
            $workflow = $this->resolveWorkflow($business, $workflowUid);

            $this->drafts->discardDraft($workflow);

            return response()->json([
                'workflow_uid' => $workflow->uid,
                'has_draft' => $workflow->fresh()->draftVersion() !== null,
            ]);
        });
    }

    /**
     * "Test workflow" for one contact: the path this workflow WOULD take, with no
     * enrollment, no message and no write (WorkflowSimulator's own contract).
     *
     * It tests the version the customer is looking at — the draft when one exists,
     * otherwise the live version — because the point of the button is to try an
     * edit before publishing it.
     */
    public function simulate(string $workspaceUid, string $businessUid, string $workflowUid): JsonResponse
    {
        return $this->respond(function () use ($workspaceUid, $businessUid, $workflowUid): JsonResponse {
            [, $business] = $this->resolveEntitledBusiness($workspaceUid, $businessUid);
            $workflow = $this->resolveWorkflow($business, $workflowUid);

            $request = $this->validated(SimulateWorkflowRequest::class);

            // Resolved strictly inside this Business: another Business's contact
            // uid matches nothing and 404s like an unknown one. The simulator
            // re-checks the pairing too; this is the boundary that decides what
            // the caller is allowed to ask about at all.
            $contact = Contacts::query()
                ->where('business_id', (int) $business->id)
                ->where('uid', (string) $request->validated('contact_uid'))
                ->first();

            // An actor who does not reach every Location may test only against a
            // contact in one they DO reach — a contact elsewhere (or nowhere) reads
            // exactly like an unknown one. Forging the uid changes nothing.
            if ($contact !== null && ! $this->locationAuthority->hasFullReach((int) Auth::id(), $business)) {
                $reach = $this->locationAuthority->reachableIds((int) Auth::id(), $business);

                if ($contact->location_id === null || ! in_array((int) $contact->location_id, $reach, true)) {
                    $contact = null;
                }
            }

            if ($contact === null) {
                return $this->notFound();
            }

            $version = $workflow->draftVersion() ?? $this->publishedVersion($workflow);

            if ($version === null) {
                return response()->json(['message' => 'This workflow has nothing to test yet.'], 422);
            }

            $result = $this->simulator->simulate($version, $contact);

            // The simulator's own result, flat, plus `path`: V2-D's Test button
            // reads `body.path`. It is the same list as `steps`, named the way
            // the builder already consumes it, rather than a second shape.
            return response()->json($result + ['path' => $result['steps']]);
        });
    }

    /**
     * The contact picker behind "Test workflow": this Business's contacts,
     * searched by name, email or phone, so a person chooses WHO to test with and
     * never types an identifier.
     *
     * It is ContactDirectory's own Business-scoped search — the same one the
     * Contacts page runs — so it cannot surface a contact the Contacts page would
     * not. Seeing contacts is its own permission, checked after tenancy so a
     * caller outside this Business still learns nothing but 404. The uid it hands
     * back is only ever sent to simulate(), which resolves it inside this Business
     * again.
     */
    public function testContacts(string $workspaceUid, string $businessUid, string $workflowUid): JsonResponse
    {
        return $this->respond(function () use ($workspaceUid, $businessUid, $workflowUid): JsonResponse {
            [, $business] = $this->resolveEntitledBusiness($workspaceUid, $businessUid);
            $this->resolveWorkflow($business, $workflowUid);

            $this->authorize('view_contact');

            $search = mb_substr(trim((string) request()->query('q', '')), 0, 100);

            // Same search as the Contacts page, narrowed IN THE QUERY to what this
            // actor may test with: every contact for one who reaches every
            // Location, otherwise only contacts in a Location they reach. A bound
            // workflow's picker additionally offers only that Location's contacts
            // (the simulator would refuse the rest).
            $userId = (int) Auth::id();
            $matching = $this->directory->matchingContactIds($business, $search);

            if (! $this->locationAuthority->hasFullReach($userId, $business)) {
                $matching->whereIn('contacts.location_id', $this->locationAuthority->reachableIds($userId, $business) ?: [0]);
            }

            $workflow = $this->resolveWorkflow($business, $workflowUid);
            $version = $workflow->draftVersion() ?? $this->publishedVersion($workflow);
            [, $scope] = $version === null
                ? [null, \App\Library\Automation\Workflow\WorkflowLocationScope::business()]
                : $this->locationAuthority->scopeOf((array) $version->definition);

            if ($scope->isBound()) {
                // An empty list (a bound scope that names nothing) offers nobody.
                $matching->whereIn('contacts.location_id', $scope->ids() ?: [0]);
            }

            $ids = $matching->orderByDesc('contacts.id')->limit(self::TEST_CONTACT_LIMIT)->pluck('contacts.id')->map(fn ($id): int => (int) $id)->all();
            $summaries = $this->directory->summaries($business, $ids);

            $contacts = collect($ids)
                ->map(static fn (int $id): ?array => isset($summaries[$id])
                    ? ['uid' => $summaries[$id]['uid'], 'name' => $summaries[$id]['name'], 'phone' => $summaries[$id]['phone']]
                    : null)
                ->filter()
                ->values();

            return response()->json(['contacts' => $contacts]);
        });
    }

    /** An archived workflow is finished; editing it would only create a dead draft. */
    private function assertEditable(AutomationWorkflow $workflow): void
    {
        if ($workflow->status === WorkflowStatus::Archived) {
            throw new ConflictHttpException('An archived workflow cannot be edited.');
        }
    }

    private function publishedVersion(AutomationWorkflow $workflow): ?AutomationWorkflowVersion
    {
        if ($workflow->published_version_id === null) {
            return null;
        }

        return AutomationWorkflowVersion::query()
            ->where('workflow_id', (int) $workflow->id)
            ->whereKey((int) $workflow->published_version_id)
            ->first();
    }

    /** @return array<string, mixed> */
    private function draftPayload(AutomationWorkflowVersion $draft): array
    {
        return [
            'uid' => $draft->uid,
            'definition' => $draft->definition,
            'revision' => (int) $draft->definition_revision,
            'errors' => $this->compiler->validate($draft),
        ];
    }
}
