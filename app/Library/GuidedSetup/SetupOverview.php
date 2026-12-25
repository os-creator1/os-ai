<?php

namespace App\Library\GuidedSetup;

use App\Enums\Business\BusinessStatus;
use App\Library\Entitlement\EntitlementManager;
use App\Library\GuidedSetup\Configure\AccountBuilder;
use App\Library\GuidedSetup\Configure\StepResult;
use App\Models\GuidedSetupSession;
use App\Models\User;
use Illuminate\Support\Collection;
use Throwable;

/**
 * The whole setup on one card: what was found, what is missing, what will be or was made, what is optional, and the
 * single next thing to do. Every line comes from stored rows.
 */
final class SetupOverview
{
    /** field => [label, plural label] in the order shown */
    private const FOUND = [
        'business.name' => ['Business name', null], 'business.email' => ['Email', null], 'business.phone' => ['Phone', null],
        'business.description' => ['Description', null], 'package' => ['package', 'packages'], 'service' => ['service', 'services'],
        'area' => ['service area', 'service areas'], 'faq' => ['FAQ', 'FAQs'], 'hours' => ['Opening hours', null],
        'brand.logo' => ['Logo', null], 'brand.color' => ['Brand colours', null], 'policy.deposit' => ['Deposit terms', null],
        'policy.cancellation' => ['Cancellation terms', null],
    ];

    private const EXPECTED = [
        'Phone number' => ['business.phone'], 'Business email' => ['business.email'], 'Services or packages' => ['service', 'package'],
        'Prices' => ['package'], 'Where you work' => ['area', 'location.city'], 'Cancellation terms' => ['policy.cancellation'],
    ];

    public function __construct(private readonly EntitlementManager $entitlements)
    {
    }

    /**
     * @param  Collection<string, Collection<int, \App\Models\GuidedSetupSuggestion>>  $cards
     * @param  array<string, mixed>|null  $question
     * @param  array<string, mixed>|null  $checklist
     * @param  Collection<string, array<string, mixed>>  $connections
     * @return array{found: list<string>, confirm: int, check: int, missing: list<string>, create: list<string>, excluded: list<string>, done: list<string>, optional: list<string>, next: array{label: string, anchor: ?string, action: ?string}}
     */
    public function for(User $actor, GuidedSetupSession $session, Collection $cards, ?array $question, ?array $checklist, Collection $connections, bool $working): array
    {
        $found = [];

        foreach (self::FOUND as $field => [$label, $plural]) {
            $n = $cards->get($field)?->count() ?? 0;

            if ($n > 0) {
                $found[] = $plural === null ? $label : $n.' '.($n === 1 ? $label : $plural);
            }
        }

        $suggested = $cards->except('site.page')->flatten(1)->where('status', SuggestionStore::SUGGESTED);
        $confirm = $suggested->where('confidence', '!=', 'low')->count();
        $check = $suggested->count() - $confirm;
        $built = $session->configured_at !== null;
        $business = $session->business;

        $missing = [];
        if (! $built) {
            foreach (self::EXPECTED as $label => $fields) {
                $inAccount = $business !== null && match ($label) {
                    'Phone number' => filled($business->phone),
                    'Business email' => filled($business->email),
                    default => false,
                };

                if (! $inAccount && collect($fields)->every(fn (string $f) => ($cards->get($f)?->count() ?? 0) === 0)) {
                    $missing[] = $label;
                }
            }
        }

        [$create, $excluded] = $built ? [[], []] : $this->plan($actor, $session);
        $done = [];
        $needs = [];

        foreach ($session->results ?? [] as $part => $result) {
            $title = AccountBuilder::PARTS[$part][0] ?? $part;

            if (in_array($result['status'], [StepResult::CREATED, StepResult::KEPT], true)) {
                $done[] = $title;
            } elseif (in_array($result['status'], [StepResult::FAILED, StepResult::NEEDS_INPUT], true)) {
                $needs[] = $title;
            }
        }

        $missing = array_values(array_merge($missing, $needs));
        $type = app(\App\Library\GuidedSetup\Playbooks\PlaybookRegistry::class)->find($session->playbook_key);

        if ($type !== null) {
            array_unshift($found, 'Business type: '.$type->label);
        }
        $optional = $connections->filter(fn (array $c) => ($c['status'] ?? '') !== 'connected' && ($c['url'] ?? null))->pluck('title')->values()->all();

        return compact('found', 'confirm', 'check', 'missing', 'create', 'excluded', 'done', 'optional')
            + ['next' => $this->next($session, $cards, $confirm, $question, $checklist, $working)];
    }

    /** @return array{0: list<string>, 1: list<string>} what building would make, and what the plan leaves out */
    private function plan(User $actor, GuidedSetupSession $session): array
    {
        $business = $session->business;
        $create = $excluded = [];

        foreach (AccountBuilder::PARTS as $part => [$title, $feature]) {
            if ($part === 'website' && $session->answer('website_draft') !== true) {
                continue;
            }

            $allowed = true;

            if ($feature !== null && $business?->workspace !== null) {
                try {
                    $allowed = $this->entitlements->decide($business->workspace, $business, $feature->value, (int) $actor->id)->allowed;
                } catch (Throwable) {
                    $allowed = false;
                }
            }

            $allowed ? $create[] = $title : $excluded[] = $title;
        }

        return [$create, $excluded];
    }

    /** @return array{label: string, anchor: ?string, action: ?string} */
    private function next(GuidedSetupSession $session, Collection $cards, int $confirm, ?array $question, ?array $checklist, bool $working): array
    {
        $step = fn (string $label, ?string $anchor = null, ?string $action = null) => compact('label', 'anchor', 'action');

        if ($working) {
            return $step('Reading what you shared. This page updates itself.');
        }

        if ($session->activated_at !== null) {
            return $step('Your setup is finished.');
        }

        if ($session->configured_at === null) {
            return match (true) {
                $session->sources()->doesntExist() && $cards->except('business.name')->isEmpty() => $step('Share your website', 'gs-share'),
                $confirm > 0 => $step("Confirm what we found ({$confirm})", null, 'confirm-all'),
                $question !== null => $step('Answer: '.$question['prompt'], 'gs-question'),
                $session->agency_workspace_id !== null && $session->business_id === null => $step('Set up the client from your client setup page.'),
                default => $step('Build my account', null, 'build'),
            };
        }

        $business = $session->business;

        // Built, but a new account is still closed: say what opens it, or the owner lands back in the classic steps.
        if ($business?->status === BusinessStatus::Draft && $session->agency_workspace_id === null) {
            $closed = $business->services()->doesntExist();
            $services = $cards->get('service', collect());

            return match (true) {
                $closed && $services->contains('status', '!=', SuggestionStore::SUGGESTED) => $step('Add these and open my account', null, 'build'),
                $closed && $services->isNotEmpty() => $step('Confirm your services', 'gs-cards'),
                ($question['key'] ?? null) === 'services' => $step('Add a service to open your account', 'gs-question'),
                default => $step('Finish opening your account') + ['url' => route('customer.onboarding.show', ['classic' => 1])],
            };
        }

        if (collect($checklist['approvals'] ?? [])->contains('done', false)) {
            return $step('Switch on what you want', 'gs-checklist');
        }

        return $step('Finish setup', null, 'finish');
    }
}
