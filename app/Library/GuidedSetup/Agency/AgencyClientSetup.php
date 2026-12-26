<?php

namespace App\Library\GuidedSetup\Agency;

use App\Enums\Business\BusinessStatus;
use App\Library\GuidedSetup\Branding\BrandingSetup;
use App\Library\GuidedSetup\Configure\AccountBuilder;
use App\Library\GuidedSetup\EventLog;
use App\Library\GuidedSetup\SessionManager;
use App\Library\GuidedSetup\SuggestionStore;
use App\Library\ViewAs\ViewAsManager;
use App\Library\Workspace\AgencyClientRelationshipManager;
use App\Models\Business;
use App\Models\GuidedSetupSession;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * An agency completes a linked client's configuration itself.
 *
 * It grants no authority of its own. The build runs inside the same audited Agency "view as client" session the
 * agency could open by hand: relationship, plan and actor are re-checked on every read, everything is limited to the
 * client's one Business, and the session is closed again when the build ends. Consent steps (activating the account,
 * signing in to providers, switching on anything public or anything that sends, plans and payment) stay the client's.
 * Nothing the client already has is replaced.
 */
final class AgencyClientSetup
{
    /** Left for the client to confirm, however confident the reading was. */
    private const CLIENT_ONLY_FIELDS = ['policy.cancellation', 'policy.deposit'];

    public function __construct(
        private readonly AgencyOnboarding $agencies,
        private readonly AgencyClientRelationshipManager $relationships,
        private readonly ViewAsManager $viewAs,
        private readonly AccountBuilder $builder,
        private readonly BrandingSetup $branding,
        private readonly SuggestionStore $suggestions,
        private readonly SessionManager $sessions,
        private readonly EventLog $events,
        private readonly \App\Library\GuidedSetup\Configure\FieldGuard $guard,
    ) {
    }

    /** What stands between this draft and applying it, or null when the agency can apply it now. */
    public function blocker(GuidedSetupSession $draft): ?string
    {
        if ($draft->status === GuidedSetupSession::ABANDONED) {
            return 'This draft was discarded.';
        }

        if ($draft->shared_with_workspace_id === null) {
            return "Link the client's account first. They join by accepting your invitation.";
        }

        $relationship = $this->relationships->findActiveForClientWorkspace((int) $draft->shared_with_workspace_id);

        if ($relationship === null || (int) $relationship->agency_workspace_id !== (int) $draft->agency_workspace_id) {
            return 'That account is no longer one of your active clients.';
        }

        if (! Workspace::query()->whereKey($draft->shared_with_workspace_id)->value('is_active')) {
            return "The client's account is not active.";
        }

        $business = $this->clientBusiness($draft);

        if ($business === null) {
            return "The client doesn't have a business on their account yet.";
        }

        if ($business->status !== BusinessStatus::Active) {
            return 'The client needs to confirm their business details, which activates their account.';
        }

        if ($draft->business_id !== null && (int) $draft->business_id !== (int) $business->id) {
            return 'This draft belongs to a different business.';
        }

        if ($draft->events()->where('name', 'claimed_by_client')->exists()) {
            return 'The client has taken this setup over and finishes it themselves.';
        }

        if ($draft->sources()->whereIn('status', ['pending', 'working'])->where('updated_at', '>', now()->subMinutes(15))->exists()) {
            return 'Still reading their website or files. Try again in a moment.';
        }

        return null;
    }

    /**
     * @param  array{approve?: bool, branding?: bool, website?: bool, preview?: ?string}  $options  preview is what the agency was shown
     * @return array{ok: bool, message: string}
     *
     * @throws AuthorizationException
     */
    public function apply(User $actor, Workspace $agency, GuidedSetupSession $draft, array $options = []): array
    {
        $this->agencies->authorize($actor, $agency);

        if ((int) $draft->agency_workspace_id !== (int) $agency->id) {
            throw new AuthorizationException('That draft is not available.');
        }

        try {
            return Cache::lock('guided-setup:agency-apply:'.$draft->id, 180)->block(1, fn () => $this->run($actor, $agency, $draft->refresh(), $options));
        } catch (LockTimeoutException) {
            return ['ok' => false, 'message' => 'This client is already being set up.'];
        }
    }

    private function run(User $actor, Workspace $agency, GuidedSetupSession $draft, array $options): array
    {
        if (($blocker = $this->blocker($draft)) !== null) {
            return ['ok' => false, 'message' => $blocker];
        }

        $business = $this->clientBusiness($draft);
        $client = Workspace::query()->findOrFail($draft->shared_with_workspace_id);
        $seen = $this->guard->readPreview($business, $options['preview'] ?? null);

        if ($seen === null) {
            return ['ok' => false, 'message' => 'Reload this page and try again, so you are working from what the client has now.'];
        }

        try {
            $this->viewAs->startAgencyView($actor, (string) $agency->uid, (string) $client->uid, 'Guided setup for a client');
        } catch (HttpExceptionInterface) {
            return ['ok' => false, 'message' => "This client's account can't be opened right now."];
        }

        $before = [$draft->business_id, $draft->user_id];
        $done = false;

        try {
            // Terms entered or confirmed from the agency's side are only proposals: the client confirms them.
            $draft->suggestions()->whereIn('field_key', self::CLIENT_ONLY_FIELDS)
                ->whereIn('status', [SuggestionStore::CONFIRMED, SuggestionStore::EDITED])
                ->update(['status' => SuggestionStore::SUGGESTED]);

            // A retry finishes what was approved the first time; it never approves newer material.
            if (! empty($options['approve']) && $draft->configured_at === null) {
                $this->suggestions->confirmConfident($draft, null, self::CLIENT_ONLY_FIELDS);
            }

            $draft->suggestions()->update(['replace_existing' => false]);

            if (! empty($options['website'])) {
                $this->sessions->answer($draft, 'website_draft', true);
            }

            // From here the setup is the client's: they see what was built and do the consent steps.
            $draft->forceFill(['business_id' => $business->id, 'user_id' => $client->owner_user_id])->save();
            $draft->setRelation('business', $business);
            $changed = $this->guard->changedSince($business, $seen);
            [$result, $note] = $this->guard->onBehalfOfClient($business, $seen, function () use ($actor, $draft, $options): array {
                $result = $this->builder->build($actor, $draft);

                return [$result, $result['ok'] && ! empty($options['branding']) ? $this->applyBranding($actor, $draft->refresh()) : ''];
            });

            if (! $result['ok']) {
                return ['ok' => false, 'message' => $result['message']];
            }

            if ($changed !== []) {
                $note .= ' Details that changed after you opened the page were left as they are.';
            }
            $done = true;
            $this->events->record($draft, 'applied_by_agency', ['approved_details' => ! empty($options['approve'])], (int) $actor->id);

            return ['ok' => true, 'message' => 'Set up.'.$note];
        } catch (Throwable $e) {
            Log::warning('Agency guided setup failed.', ['session' => $draft->id, 'exception' => $e::class, 'message' => $e->getMessage()]);
            $this->events->record($draft, 'build_failed', ['part' => 'agency_apply'], (int) $actor->id);

            return ['ok' => false, 'message' => 'Something went wrong. Nothing was duplicated; you can try again.'];
        } finally {
            // Nothing was built: the draft stays with the agency, so it can be corrected.
            if (! $done && $draft->refresh()->configured_at === null) {
                $draft->forceFill(['business_id' => $before[0], 'user_id' => $before[1]])->save();
            }

            $this->viewAs->exit($actor);
        }
    }

    /** Only what the client has no value for is filled in. A problem here never fails the build. */
    private function applyBranding(User $actor, GuidedSetupSession $draft): string
    {
        try {
            $current = $this->branding->current($draft->business);
            $options = $this->branding->options($draft);
            $choices = [];

            if ($current['logo'] === null && $this->guard->allows($draft->business, 'brand.logo_asset_uid', null)) {
                $file = $options['files']->last();

                if ($file === null && $options['logos'] !== []) {
                    $file = $this->branding->fetchLogo($draft, $options['logos'][0]['url']);
                    $options = $this->branding->options($draft);
                }

                $choices['logo'] = $file?->uid;
            }

            if ($current['color'] === null && $this->guard->allows($draft->business, 'brand.brand_color', null)) {
                $choices['color'] = $options['colors'][0] ?? null;
            }

            if (array_filter($choices) === []) {
                return '';
            }

            return ' Added '.implode(' and ', $this->branding->apply($actor, $draft, $choices)).'.';
        } catch (InvalidArgumentException $e) {
            return ' Branding was not added: '.$e->getMessage();
        }
    }

    private function clientBusiness(GuidedSetupSession $draft): ?Business
    {
        $businesses = Business::query()->where('workspace_id', $draft->shared_with_workspace_id)->limit(2)->get();

        return $businesses->count() === 1 ? $businesses->first() : null;
    }
}
