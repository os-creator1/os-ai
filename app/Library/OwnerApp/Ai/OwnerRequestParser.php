<?php

namespace App\Library\OwnerApp\Ai;

/**
 * Reads the owner's common requests without any model. The result is only an INTENT: which account a name means, and
 * whether the change is allowed, are decided afterwards by the same server code a tapped button uses.
 */
class OwnerRequestParser
{
    /** spoken word => ['service', key] or ['module', id] */
    private const TARGETS = [
        'calling' => ['service', 'calling'], 'calls' => ['service', 'calling'], 'phone calls' => ['service', 'calling'],
        'sms' => ['service', 'sms'], 'texting' => ['service', 'sms'], 'text messages' => ['service', 'sms'], 'texts' => ['service', 'sms'],
        'email' => ['service', 'email'], 'emails' => ['service', 'email'], 'ai' => ['service', 'ai'],
        'seo' => ['module', 'seo'], 'ads' => ['module', 'ads'], 'advertising' => ['module', 'ads'],
        'website' => ['module', 'websites'], 'websites' => ['module', 'websites'],
        'automations' => ['module', 'automations'], 'automation' => ['module', 'automations'],
        'conversations' => ['module', 'conversations'], 'inbox' => ['module', 'conversations'],
        'crm' => ['module', 'crm'], 'calendar' => ['module', 'calendar'], 'booking' => ['module', 'calendar'], 'forms' => ['module', 'forms'],
        'ai assistant' => ['module', 'ai_assistant'], 'google business profile' => ['module', 'google_business_profile'],
        'outreach' => ['module', 'outreach'], 'payments' => ['module', 'packages_payments'],
    ];

    /** @return array<string, mixed> always has `intent`; `unknown` when nothing matches */
    public function parse(string $request): array
    {
        $text = trim((string) preg_replace('/\s+/', ' ', str_replace(['’', '‘'], "'", $request)), " .!?\t\n");

        if (preg_match('/^(?:give|grant) (.+?) (\d{1,3}) days? (?:of )?(core|growth|agency)(?: plan| access)?$/i', $text, $m)) {
            return ['intent' => 'plan_access', 'account' => $this->account($m[1]), 'days' => (int) $m[2], 'tier' => strtolower($m[3])];
        }

        if (preg_match('/^(?:give|grant) (\d{1,3}) days? of (core|growth|agency)(?: plan| access)? (?:to|for) (.+)$/i', $text, $m)) {
            return ['intent' => 'plan_access', 'account' => $this->account($m[3]), 'days' => (int) $m[1], 'tier' => strtolower($m[2])];
        }

        if (preg_match('/^(enable|disable|turn on|turn off|switch on|switch off) (.+?) (?:for|on) (.+)$/i', $text, $m)
            && isset(self::TARGETS[$target = strtolower(trim($m[2]))])) {
            [$kind, $key] = self::TARGETS[$target];

            return ['intent' => $kind, 'target' => $key, 'account' => $this->account($m[3]),
                'state' => in_array(strtolower($m[1]), ['enable', 'turn on', 'switch on'], true) ? 'on' : 'off'];
        }

        if (preg_match('/\bannouncement\b/i', $text)) {
            preg_match('/\b(core|growth|agency)\b/i', $text, $tier);

            return ['intent' => 'announcement', 'tier' => isset($tier[1]) ? strtolower($tier[1]) : null,
                'trial' => (bool) preg_match('/\btrial/i', $text)];
        }

        if (preg_match('/\btrials?\b/i', $text) && preg_match('/\b(expir\w*|end(s|ing)?)\b/i', $text)) {
            $days = match (true) {
                (bool) preg_match('/\btoday\b/i', $text) => 0,
                (bool) preg_match('/\btomorrow\b/i', $text) => 1,
                (bool) preg_match('/(\d{1,3}) days?/i', $text, $m) => (int) $m[1],
                (bool) preg_match('/\bmonth\b/i', $text) => 30,
                default => 7,
            };

            return ['intent' => 'trials_expiring', 'days' => $days];
        }

        if (preg_match('/\b(?:not|haven\'?t|hasn\'?t)\b.*\b(?:log(?:ged)?|sign(?:ed)?)[ -]?in\b|\binactive\b/i', $text)) {
            return ['intent' => 'inactive', 'days' => preg_match('/(\d{1,3}) days?/i', $text, $m) ? (int) $m[1] : 14];
        }

        if (preg_match('/\brevenue\b/i', $text)) {
            $range = preg_match('/\b(today|week|year)\b/i', $text, $m) ? strtolower($m[1]) : 'month';

            return ['intent' => 'revenue', 'range' => $range];
        }

        if (preg_match('/\bfail\w*\b/i', $text) && preg_match('/\bautomation/i', $text)) {
            return ['intent' => 'failed_automations'];
        }

        return ['intent' => 'unknown'];
    }

    /** "this account" means the one on screen, which only the app knows. */
    private function account(string $name): ?string
    {
        $name = trim($name, " .\"'");

        return preg_match('/^(this|the|that)( (business|account|client|customer))?$|^them$/i', $name) ? null : $name;
    }
}
