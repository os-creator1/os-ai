<?php

namespace App\Library\GuidedSetup\Conversation;

use Illuminate\Support\Collection;

/**
 * Pre-selects the location form from what was read, so it is usually one press. Only a selection: nothing is saved
 * until the owner saves it, and the timezone comes from their own browser.
 */
final class LocaleGuess
{
    private const COUNTRIES = [
        'US' => ['USD', ['us', 'usa', 'united states', 'united states of america']],
        'CA' => ['CAD', ['ca', 'canada']],
        'GB' => ['GBP', ['gb', 'uk', 'united kingdom', 'england', 'scotland', 'wales']],
        'AU' => ['AUD', ['au', 'australia']],
        'NZ' => ['NZD', ['nz', 'new zealand']],
        'IE' => ['EUR', ['ie', 'ireland']],
    ];

    /** @return array{country: ?string, currency: ?string} */
    public function for(Collection $cards): array
    {
        $said = mb_strtolower(trim((string) ($cards->get('location.country')?->first()?->value['text'] ?? '')));

        foreach (self::COUNTRIES as $code => [$currency, $names]) {
            if (in_array($said, $names, true)) {
                return ['country' => $code, 'currency' => $currency];
            }
        }

        $symbols = $cards->get('package', collect())->map(fn ($s) => $s->value['symbol'] ?? null)->filter()->unique()->values();

        // "$" is used by several countries, so it says nothing; a pound sign does.
        return $symbols->all() === ['£'] ? ['country' => 'GB', 'currency' => 'GBP'] : ['country' => null, 'currency' => null];
    }
}
