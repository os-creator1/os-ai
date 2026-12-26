<?php

namespace App\Library\GuidedSetup\Playbooks;

use App\Enums\Business\BusinessIndustry;
use App\Library\GuidedSetup\SuggestionStore;
use App\Models\GuidedSetupSession;

/**
 * Picks the starting set without asking, only where the answer is clear: what the owner chose at signup, or what
 * their own material says more than once. Otherwise it stays unset and the owner is asked.
 */
final class IndustryInference
{
    public function __construct(private readonly PlaybookRegistry $playbooks, private readonly SuggestionStore $suggestions)
    {
    }

    public function apply(GuidedSetupSession $session): void
    {
        if ($session->playbook_key !== null || $session->isSkipped('industry') || array_key_exists('industry', $session->answers ?? [])) {
            return;
        }

        $text = $this->suggestions->live($session)->map(fn ($s) => implode(' ', array_filter((array) $s->value, 'is_string')))->implode(' ');
        $said = $this->playbooks->detect($text)?->key;

        $key = match ($session->business?->industry) {
            BusinessIndustry::PhotoBoothService => 'photo_booth',
            BusinessIndustry::Photographer => $said === 'wedding_photography' ? $said : 'general_photography',
            BusinessIndustry::EventServices => in_array($said, ['dj', 'event_rental', 'event_planning'], true) ? $said : null,
            BusinessIndustry::HomeServices, BusinessIndustry::ProfessionalServices => null,
            default => $this->playbooks->detect($text, 3)?->key,
        };

        if ($this->playbooks->find($key) !== null) {
            $session->forceFill(['playbook_key' => $key])->save();
        }
    }
}
