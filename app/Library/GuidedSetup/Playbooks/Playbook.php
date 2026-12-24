<?php

namespace App\Library\GuidedSetup\Playbooks;

use App\Enums\Business\BusinessIndustry;

/**
 * A reusable starting configuration for one kind of business. It holds structure only: names of stages, fields,
 * questions and message wording with merge tokens. It never holds a price, a policy or any other fact about a
 * particular business; those come from the owner.
 */
final readonly class Playbook
{
    /**
     * @param  list<string>  $keywords  words that suggest this industry when they appear in what the owner gave us
     * @param  list<array{0: string, 1?: string}>  $stages  [name, semantic key]; the first is always new_inquiry
     * @param  list<array{label: string, type: string, options?: list<string>}>  $fields  contact custom fields
     * @param  list<string>  $tags
     * @param  list<string>  $groups  contact groups
     * @param  list<array{name: string, minutes: int, description: string}>  $appointments
     * @param  list<array<string, mixed>>  $inquiry  quote form elements after name/email/phone
     * @param  list<array{key: string, name: string, shortcut: string, sms?: string, subject?: string, email?: string}>  $messages
     * @param  list<string>  $keywordSeeds  search phrases; "{city}" is filled only with cities the owner confirmed
     * @param  list<array{key: string, question: string, hint: string}>  $questions  asked only for this industry
     */
    public function __construct(
        public string $key,
        public string $label,
        public BusinessIndustry $industry,
        public array $keywords,
        public string $pipeline,
        public array $stages,
        public array $fields,
        public array $tags,
        public array $groups,
        public array $appointments,
        public array $inquiry,
        public array $messages,
        public array $keywordSeeds,
        public array $questions = [],
    ) {
    }
}
