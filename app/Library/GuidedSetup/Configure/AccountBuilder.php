<?php

namespace App\Library\GuidedSetup\Configure;

use App\Enums\Entitlement\PlatformFeature;
use App\Library\Entitlement\EntitlementManager;
use App\Library\GuidedSetup\EventLog;
use App\Library\GuidedSetup\Playbooks\Playbook;
use App\Library\GuidedSetup\Playbooks\PlaybookRegistry;
use App\Library\GuidedSetup\SessionManager;
use App\Library\Workspace\WorkspaceManager;
use App\Models\Business;
use App\Models\GuidedSetupSession;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Throwable;

/**
 * Builds the account from what the owner confirmed. Each part is independent: one that fails, or that the plan does
 * not include, is reported and the rest still happens. Running it again only fills what is still missing.
 */
final class AccountBuilder
{
    /** part => [title, plan feature it needs, screen where it is edited] */
    public const PARTS = [
        'profile' => ['Business profile', null, 'customer.workspaces.businesses.settings.show'],
        'location' => ['Location, hours and service areas', null, 'customer.workspaces.businesses.settings.show'],
        'services' => ['Services', null, 'customer.workspaces.businesses.services.index'],
        'packages' => ['Packages', PlatformFeature::PackagesProducts, 'customer.workspaces.businesses.catalog.index'],
        'contact_groups' => ['Contact groups', PlatformFeature::Crm, 'customer.workspaces.businesses.contacts.index'],
        'custom_fields' => ['Custom fields', PlatformFeature::Crm, 'customer.workspaces.businesses.custom-fields.index'],
        'tags' => ['Tags', PlatformFeature::Crm, 'customer.workspaces.businesses.tags.index'],
        'pipeline' => ['Sales pipeline', PlatformFeature::Crm, 'customer.workspaces.businesses.crm.board'],
        'quote_form' => ['Quote form', PlatformFeature::Forms, 'customer.workspaces.businesses.forms.index'],
        'appointment_types' => ['Booking calendar and appointment types', PlatformFeature::Calendar, 'customer.workspaces.businesses.calendar.index'],
        'message_templates' => ['Email and text templates', PlatformFeature::Conversations, 'customer.workspaces.businesses.snippets.index'],
        'faqs' => ['FAQ answers', PlatformFeature::Conversations, 'customer.workspaces.businesses.snippets.index'],
        'follow_ups' => ['Follow-up workflows (drafts)', PlatformFeature::Automations, 'customer.workspaces.businesses.automations.workflows.index'],
        'contract' => ['Contract draft', PlatformFeature::PaymentsContracts, 'customer.workspaces.businesses.documents.index'],
        'search_phrases' => ['Search phrases', null, 'customer.workspaces.businesses.seo.keywords.index'],
        'website' => ['Website draft', PlatformFeature::WebsiteGeneration, 'customer.workspaces.businesses.website.show'],
    ];

    public function __construct(
        private readonly BusinessFoundation $foundation,
        private readonly CrmSetup $crm,
        private readonly SalesSetup $sales,
        private readonly PlaybookRegistry $playbooks,
        private readonly EntitlementManager $entitlements,
        private readonly SessionManager $sessions,
        private readonly EventLog $events,
        private readonly WorkspaceManager $workspaces,
        private readonly FieldGuard $guard,
    ) {
    }

    /**
     * @return array{ok: bool, missing: list<string>, message: string}
     *
     * @throws AuthorizationException
     */
    public function build(User $actor, GuidedSetupSession $session): array
    {
        if (! $this->sessions->canAccess($actor, $session) || ($session->agency_workspace_id !== null && $session->business_id === null)) {
            throw new AuthorizationException('That setup is not available.');
        }

        try {
            $run = fn () => $this->guard->writing(fn () => $this->run($actor, $session->refresh()));

            // Whoever builds for a client, from whichever screen, can only fill what is not theirs.
            if ($this->sessions->actingForClient($actor, $session) && $session->business !== null) {
                $run = fn () => $this->guard->onBehalfOfClient($session->business, $this->guard->snapshot($session->business),
                    fn () => $this->guard->writing(fn () => $this->run($actor, $session->refresh())));
            }

            return Cache::lock('guided-setup:build:'.$session->id, 120)->block(5, $run);
        } catch (LockTimeoutException) {
            return ['ok' => false, 'missing' => [], 'message' => 'Your account is already being built. Give it a moment.'];
        }
    }

    private function run(User $actor, GuidedSetupSession $session): array
    {
        $missing = $this->foundation->missing($session);

        if ($missing !== []) {
            return ['ok' => false, 'missing' => $missing, 'message' => 'I still need '.implode(' and ', $missing).'.'];
        }

        try {
            $business = $this->foundation->ensureBusiness($actor, $session);
        } catch (Throwable $e) {
            Log::warning('Guided setup could not create the business.', ['session' => $session->id, 'exception' => $e::class, 'message' => $e->getMessage()]);
            $this->events->record($session, 'build_failed', ['part' => 'business']);

            return ['ok' => false, 'missing' => [], 'message' => 'Your business could not be created: '.$this->readable($e)];
        }

        $playbook = $this->playbooks->find($session->playbook_key);
        $results = [];

        foreach (self::PARTS as $part => [, $feature]) {
            if ($feature !== null && ! $this->entitled($actor, $business, $feature)) {
                $results[$part] = StepResult::make(StepResult::NEEDS_PLAN, 'Not included in your current plan.');

                continue;
            }

            try {
                $results[$part] = $this->part($part, $actor, $session, $business->refresh(), $playbook);
            } catch (Throwable $e) {
                Log::warning('Guided setup part failed.', ['session' => $session->id, 'part' => $part, 'exception' => $e::class, 'message' => $e->getMessage()]);
                $results[$part] = StepResult::make(StepResult::FAILED, $this->readable($e));
                $this->events->record($session, 'build_failed', ['part' => $part]);
            }
        }

        $this->foundation->finishClassicOnboarding($actor, $session, $business->refresh());

        $session->forceFill([
            'results' => $results,
            'status' => $session->status === GuidedSetupSession::ACTIVATED ? $session->status : GuidedSetupSession::CONFIGURED,
            'step' => 'connect',
            'configured_at' => $session->configured_at ?? now(),
            'version' => $session->version + 1,
            'last_activity_at' => now(),
        ])->save();

        $count = fn (string $status) => count(array_filter($results, fn (array $r) => $r['status'] === $status));
        $this->events->record($session, 'configured', ['created' => $count(StepResult::CREATED), 'failed' => $count(StepResult::FAILED), 'needs_plan' => $count(StepResult::NEEDS_PLAN)]);

        $message = 'Your account is set up. Nothing has been sent or published.'
            .($count(StepResult::FAILED) > 0 ? ' Some parts did not finish; you can run the setup again.' : '');
        $this->sessions->say($session, $message, 'built');

        return ['ok' => true, 'missing' => [], 'message' => $message];
    }

    private function part(string $part, User $actor, GuidedSetupSession $session, Business $business, ?Playbook $playbook): array
    {
        $needsPlaybook = fn (callable $do) => $playbook === null
            ? StepResult::make(StepResult::SKIPPED, 'No starting set for this kind of business yet.')
            : $do($playbook);

        return match ($part) {
            'profile' => $this->foundation->profile($actor, $session, $business),
            'location' => $this->foundation->location($actor, $session, $business),
            'services' => $this->foundation->services($actor, $session, $business),
            'packages' => $this->crm->packages($actor, $session, $business),
            'contact_groups' => $needsPlaybook(fn ($p) => $this->crm->contactGroups($session, $business, $p)),
            'custom_fields' => $needsPlaybook(fn ($p) => $this->crm->customFields($session, $business, $p)),
            'tags' => $needsPlaybook(fn ($p) => $this->crm->tags($session, $business, $p)),
            'pipeline' => $needsPlaybook(fn ($p) => $this->crm->pipeline($actor, $session, $business, $p)),
            'quote_form' => $needsPlaybook(fn ($p) => $this->sales->quoteForm($actor, $session, $business, $p)),
            'appointment_types' => $needsPlaybook(fn ($p) => $this->sales->appointmentTypes($actor, $session, $business, $p)),
            'message_templates' => $needsPlaybook(fn ($p) => $this->sales->messageTemplates($actor, $session, $business, $p)),
            'faqs' => $this->sales->faqs($actor, $session, $business),
            'follow_ups' => $this->sales->followUps($actor, $session, $business),
            'contract' => $this->sales->contractDraft($actor, $session, $business),
            // Search phrases accept only the business's own team, so an agency building it leaves them to the client.
            'search_phrases' => $this->workspaces->userCanAccessBusiness((int) $actor->id, $business)
                ? $needsPlaybook(fn ($p) => $this->sales->searchPhrases($actor, $session, $business, $p))
                : StepResult::make(StepResult::NEEDS_INPUT, 'Added when your team presses "Add anything missing".'),
            'website' => $this->sales->websiteDraft($session, $business),
        };
    }

    private function entitled(User $actor, Business $business, PlatformFeature $feature): bool
    {
        try {
            return $business->workspace !== null
                && $this->entitlements->decide($business->workspace, $business, $feature->value, (int) $actor->id)->allowed;
        } catch (Throwable) {
            return false;
        }
    }

    /** A message a customer can act on; anything internal stays in the log. */
    private function readable(Throwable $e): string
    {
        if ($e instanceof ValidationException) {
            return mb_substr((string) collect($e->errors())->flatten()->first(), 0, 200);
        }

        $domain = $e instanceof InvalidArgumentException || str_starts_with($e::class, 'App\\Exceptions\\') || preg_match('/(Rule|Refused)Exception$/', $e::class) === 1;

        return $domain && $e->getMessage() !== '' && preg_match('/\[\d+\]|SQLSTATE/', $e->getMessage()) !== 1
            ? mb_substr($e->getMessage(), 0, 200)
            : 'Something went wrong with this part. Try again, or set it up on its own screen.';
    }
}
