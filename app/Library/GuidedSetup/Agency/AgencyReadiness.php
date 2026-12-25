<?php

namespace App\Library\GuidedSetup\Agency;

use App\Library\GuidedSetup\Configure\StepResult;
use App\Library\GuidedSetup\Playbooks\PlaybookRegistry;
use App\Library\GuidedSetup\SuggestionStore;
use App\Models\GuidedSetupSession;

/**
 * Where one client's preparation stands: what has been read, what the account will get, what failed, what is still
 * missing and what only the client can do. Every line comes from stored rows.
 */
final class AgencyReadiness
{
    public function __construct(
        private readonly SuggestionStore $suggestions,
        private readonly PlaybookRegistry $playbooks,
    ) {
    }

    /** @return array{state: string, ready: list<string>, missing: list<string>, failures: list<string>, client: list<string>, blocker: ?string} */
    public function for(GuidedSetupSession $session): array
    {
        $sources = $session->sources()->get();
        $found = $this->suggestions->live($session)->groupBy('field_key');
        $playbook = $this->playbooks->find($session->playbook_key);
        $locale = $session->answer('locale');
        $count = fn (string $field) => $found->get($field)?->count() ?? 0;
        $many = fn (int $n, string $word) => $n.' '.$word.($n === 1 ? '' : 's');

        $ready = array_values(array_filter([
            'Business information',
            $count('brand.logo') + $count('brand.color') > 0 ? 'Branding ('.implode(' and ', array_filter([$count('brand.logo') ? 'logo' : null, $count('brand.color') ? 'colours' : null])).')' : null,
            $count('package') > 0 ? $many($count('package'), 'package') : null,
            $count('faq') > 0 ? 'Knowledge base ('.$many($count('faq'), 'answer').')' : null,
            $playbook ? $playbook->pipeline.' pipeline' : null,
            $playbook ? $many(count($playbook->fields), 'contact field').' and a connected inquiry form' : null,
            $playbook ? $many(count($playbook->appointments), 'appointment type').' (switched off)' : null,
            $playbook ? 'Follow-up workflow drafts, email and text templates' : null,
            $playbook ? 'Search phrases for their cities' : null,
            'Website draft and contract draft',
        ]));

        $missing = array_values(array_filter([
            $playbook === null ? 'Business type' : null,
            is_array($locale) ? null : 'Country, timezone and currency',
            $count('package') === 0 ? 'Packages and prices' : null,
            $count('service') + $count('package') === 0 ? 'Services' : null,
            $count('business.phone') === 0 ? 'Phone number' : null,
            $count('business.email') === 0 ? 'Business email' : null,
            $count('area') + $count('location.city') === 0 ? 'Where they work' : null,
            $count('policy.cancellation') === 0 ? 'Cancellation terms (the client confirms these)' : null,
        ]));

        $failures = $sources->where('status', 'failed')->map(fn ($s) => "Couldn't read {$s->label}")->values()->all();

        foreach ($session->results ?? [] as $part => $result) {
            if ($result['status'] === StepResult::FAILED) {
                $failures[] = ucfirst(str_replace('_', ' ', $part)).' did not finish';
            }
        }

        $client = $this->clientSteps($session);
        $blocker = $session->configured_at === null ? app(AgencyClientSetup::class)->blocker($session) : null;

        $state = match (true) {
            $sources->contains(fn ($s) => in_array($s->status, ['pending', 'working'], true)) => 'Reading',
            $session->activated_at !== null => 'Finished',
            $session->configured_at !== null => 'Account built',
            $failures !== [] => 'Needs a look',
            $session->shared_with_workspace_id === null => 'Draft ready',
            $blocker === null => 'Ready to apply',
            default => 'Waiting for the client',
        };

        return compact('state', 'ready', 'missing', 'failures', 'client', 'blocker');
    }

    /**
     * What only the client can do. Before the account is built these are the steps that stand in the way; after it,
     * the consent steps left over, read from what was actually built.
     *
     * @return list<string>
     */
    private function clientSteps(GuidedSetupSession $session): array
    {
        if ($session->configured_at === null) {
            return array_values(array_filter([
                $session->shared_with_workspace_id === null ? 'Accept your invitation, so their account is linked to you' : null,
                'Confirm their business details if their account is new (this activates it)',
                'Confirm payment and cancellation terms',
                'Sign in to Google, their email and calendar, and Stripe themselves',
            ]));
        }

        $results = $session->results ?? [];
        $built = fn (string $part) => in_array($results[$part]['status'] ?? null, [StepResult::CREATED, StepResult::KEPT], true);
        $needsPlan = array_keys(array_filter($results, fn (array $r) => $r['status'] === StepResult::NEEDS_PLAN));

        return array_values(array_filter([
            $built('quote_form') || $built('appointment_types') ? 'Switch on the inquiry form and booking' : null,
            $built('follow_ups') ? 'Review and publish the follow-up workflows (they send messages)' : null,
            $built('website') ? 'Review and publish the website' : null,
            $built('contract') ? 'Complete and approve the contract' : null,
            ($results['search_phrases']['status'] ?? null) === StepResult::NEEDS_INPUT ? 'Add the suggested search phrases (one press on their setup screen)' : null,
            'Confirm payment and cancellation terms',
            'Sign in to Google, their email and calendar, and Stripe themselves',
            $needsPlan !== [] ? 'Choose a plan that includes: '.str_replace('_', ' ', implode(', ', $needsPlan)) : null,
        ]));
    }
}
