<?php

namespace App\Library\GuidedSetup\Conversation;

use App\Enums\Business\BusinessStatus;
use App\Library\Business\OnboardingManager;
use App\Library\Business\OnboardingServiceSuggestions;
use App\Library\GuidedSetup\Discovery\Fact;
use App\Library\GuidedSetup\Playbooks\PlaybookRegistry;
use App\Library\GuidedSetup\SuggestionStore;
use App\Models\GuidedSetupSession;
use Illuminate\Support\Collection;

/**
 * What still has to be asked. A question appears only when the answer is neither already in the account nor
 * something we found reliably, and every question can be skipped.
 *
 * kind: text | choice | yesno | locale | list
 */
final class QuestionPlanner
{
    public function __construct(
        private readonly SuggestionStore $suggestions,
        private readonly PlaybookRegistry $playbooks,
    ) {
    }

    /** @return list<array{key: string, prompt: string, kind: string, options: array<string, string>, hint: string}> */
    public function open(GuidedSetupSession $session): array
    {
        $business = $session->business;
        $found = $this->suggestions->live($session)->groupBy('field_key');
        $questions = [];

        $ask = function (string $key, string $prompt, string $kind = 'text', array $options = [], string $hint = '') use ($session, &$questions): void {
            if (! $session->isSkipped($key) && ! array_key_exists($key, $session->answers ?? [])) {
                $questions[] = compact('key', 'prompt', 'kind', 'options', 'hint');
            }
        };

        $reliable = fn (string $field): bool => $found->get($field, collect())->contains(
            fn ($s) => $s->status !== SuggestionStore::SUGGESTED || $s->confidence !== Fact::LOW,
        );

        if ($business === null && ! $reliable('business.name')) {
            $ask('business_name', "What's your business called?");
        }

        if ($session->playbook_key === null) {
            $options = array_map(fn ($p) => $p->label, $this->playbooks->all());
            $options['other'] = 'Something else';
            $ask('industry', 'What kind of business is it?', 'choice', $options);
        }

        // A new account cannot open without one service, so packages alone are not enough for it.
        $opening = $business?->status === BusinessStatus::Draft;
        $location = $business?->primaryLocation;

        // Signup leaves a blank location behind; a new account cannot open until it says where the work happens.
        if ($location === null || ($opening && ! app(OnboardingManager::class)->locationIsComplete($location))) {
            $ask('locale', 'Where are you based?', 'locale', [], 'So times, prices and your calendar are right.');
        }

        $packages = $found->get('package', collect());

        if ($packages->isNotEmpty()) {
            if ($packages->contains('status', SuggestionStore::SUGGESTED)) {
                $n = $packages->count();
                $ask('packages_current', $n === 1 ? 'I found one package. Is this price still current?' : "I found {$n} packages. Are these prices still current?", 'yesno', [], 'If not, edit the cards or tell me the new price.');
            }
        } elseif (! $this->hasCatalog($session)) {
            $ask('packages', 'Do you have packages or set prices? Tell me, for example "Gold package $500".', 'list');
        }

        if ($found->get('service', collect())->isEmpty() && ($business === null || $business->services()->doesntExist()) && ($packages->isEmpty() || $opening)) {
            $common = OnboardingServiceSuggestions::for($business?->industry);
            $ask('services', 'What services do you offer?', $common === [] ? 'list' : 'choice', array_combine($common, $common),
                $common === [] ? 'Separate them with commas.' : 'Pick your main one, or type your own, separated by commas.');
        }

        if ($found->get('area', collect())->isEmpty() && empty($business?->primaryLocation?->service_area_cities)) {
            $ask('cities', 'Which cities do you serve?', 'list', [], 'Separate them with commas.');
        }

        $email = $this->first($found, 'business.email') ?? $business?->email;
        // An address we already know is one tap; a different one can still be typed.
        $ask('inquiry_email', 'Where should booking inquiries be delivered?', $email ? 'choice' : 'text', $email ? ['yes' => "Use {$email}"] : [],
            $email ? 'Or type a different address below.' : 'An email address you check often.');

        if (! $reliable('policy.deposit')) {
            $ask('deposit', 'Do you require a deposit?', 'text', [], 'For example "yes, 30%", "$100" or "no".');
        }

        if (! $reliable('policy.cancellation')) {
            $ask('cancellation', 'What happens if a customer cancels?', 'text', [], 'Your own words are fine. Skip if you have no policy yet.');
        }

        if ($session->website_url === null && blank($business?->website_url)) {
            $ask('website_draft', 'Would you like me to draft a simple website for you?', 'yesno', [], 'Nothing is published until you publish it.');
        }

        return $questions;
    }

    public function next(GuidedSetupSession $session): ?array
    {
        return $this->open($session)[0] ?? null;
    }

    /** How far through the questions this person is, 0 to 100. */
    public function progress(GuidedSetupSession $session): int
    {
        $done = count($session->answers ?? []) + count($session->skipped ?? []);
        $open = count($this->open($session));

        return $done + $open === 0 ? 100 : (int) floor($done * 100 / ($done + $open));
    }

    private function hasCatalog(GuidedSetupSession $session): bool
    {
        return $session->business_id !== null
            && \App\Models\CatalogItem::query()->where('business_id', $session->business_id)->exists();
    }

    private function first(Collection $found, string $field): ?string
    {
        return $found->get($field, collect())->first()?->value['text'] ?? null;
    }
}
