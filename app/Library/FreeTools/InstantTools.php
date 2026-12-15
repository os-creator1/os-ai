<?php

namespace App\Library\FreeTools;

use App\Library\Marketing\Niche;

/**
 * The small "instant tools" a Booking check result can open. Each turns what the owner types into text or a figure on the
 * spot, using ONLY what they typed: nothing is looked up, estimated from other businesses or stored.
 */
final class InstantTools
{
    /** The page checklist, in the niche's wording (resources/niches). @return list<string> */
    public static function checklist(?Niche $niche = null): array
    {
        return ($niche ?? Niche::get())->t('tools.checklist');
    }

    /** @return list<string> */
    public static function trackerColumns(?Niche $niche = null): array
    {
        return ($niche ?? Niche::get())->t('tools.tracker');
    }

    /** A follow-up for a quote that went quiet. Blanks stay as visible [placeholders] the owner fills in. */
    public static function quoteFollowUp(string $name, string $event, string $question, ?Niche $niche = null): string
    {
        $niche ??= Niche::get();

        return $niche->fill('tools.quote', [
            'name' => self::or($name, $niche->t('tools.quote_name')),
            'event' => self::or($event, $niche->t('tools.quote_event')),
            'question' => self::or($question, $niche->t('tools.quote_question')),
        ]);
    }

    /** A first reply that promises only a time to send options, never a price or a date. */
    public static function firstReply(string $business, string $focus, ?Niche $niche = null): string
    {
        $niche ??= Niche::get();
        $event = trim((string) preg_replace('/\.\s*$/u', '', trim($focus)));

        return $niche->fill('tools.first_reply', [
            'event' => $event !== '' ? mb_strtolower($event) : $niche->t('tools.first_event'),
            'business' => self::or($business, '[your business]'),
        ]);
    }

    /** What the owner keeps per booking, from their own four numbers; blank or invalid input gets a prompt, not a guess. */
    public static function profit(?string $price, ?string $hours, ?string $rate, ?string $costs, ?Niche $niche = null): string
    {
        $niche ??= Niche::get();
        $price = self::number($price);
        $hours = self::number($hours);
        $rate = self::number($rate);
        $costs = self::number($costs);

        if ($price === null || $hours === null || $rate === null || $costs === null || $price <= 0 || $hours < 0 || ($hours == 0 && ! $niche['check.profit_zero_hours']) || $rate < 0 || $costs < 0) {
            return $niche->t('tools.profit_blank');
        }

        $kept = $price - $hours * $rate - $costs;

        return $niche->fill('tools.profit_result', ['kept' => number_format(round($kept), 0, '.', ''), 'pct' => round($kept / $price * 100)]);
    }

    /** @param  list<int>  $ticked  indexes of the checklist the owner ticked */
    public static function pageCheck(array $ticked, string $focus, ?Niche $niche = null): string
    {
        $niche ??= Niche::get();
        $checklist = self::checklist($niche);
        $done = count(array_unique(array_filter($ticked, fn ($i) => is_int($i) && isset($checklist[$i]))));
        if ($done === count($checklist)) {
            $event = trim((string) preg_replace('/\.\s*$/u', '', trim($focus)));

            return $niche->fill('tools.page_ok', ['event' => $event !== '' ? mb_strtolower($event) : $niche->t('check.thin_default_event')]);
        }

        return 'Missing '.(count($checklist) - $done).' of '.count($checklist).'. Fix the unchecked items, starting with the top one.';
    }

    private static function or(string $value, string $placeholder): string
    {
        $value = trim($value);

        return $value !== '' ? $value : $placeholder;
    }

    private static function number(?string $raw): ?float
    {
        $raw = trim(str_replace([',', '$'], '', (string) $raw));

        return $raw !== '' && is_numeric($raw) ? (float) $raw : null;
    }
}
