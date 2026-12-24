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

    /** @return array{state: string, ready: list<string>, missing: list<string>, failures: list<string>, client: list<string>} */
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

        $client = [];

        if ($session->business_id === null) {
            $client[] = $session->shared_with_workspace_id === null
                ? 'Have their own MotionGrove account linked to your agency (you send the invitation)'
                : 'Open Guided setup and take over this draft';
            $client[] = 'Confirm prices and terms, then press Build';
        }

        if ($session->configured_at === null || $session->activated_at === null) {
            $client[] = 'Sign in to Google, their email and calendar, and Stripe themselves';
        }

        $state = match (true) {
            $sources->contains(fn ($s) => in_array($s->status, ['pending', 'working'], true)) => 'Reading',
            $session->activated_at !== null => 'Finished',
            $session->configured_at !== null => 'Account built',
            $session->business_id !== null => 'With the client',
            $session->shared_with_workspace_id !== null => 'Waiting for the client',
            $failures !== [] => 'Needs a look',
            default => 'Draft ready',
        };

        return compact('state', 'ready', 'missing', 'failures', 'client');
    }
}
