<?php

namespace App\Library\FreeTools;

/**
 * The small "instant tools" a Booking check result can open. Each turns what the owner types into text or a figure on the
 * spot, using ONLY what they typed: nothing is looked up, estimated from other businesses or stored.
 */
final class InstantTools
{
    public const CHECKLIST = [
        'The page names the events you focus on',
        'It says which area you serve',
        'It shows a “packages start at” price',
        'The form asks for event type and guest count',
        'The form is near the top on a phone',
    ];

    public const TRACKER_COLUMNS = ['#', 'Event type', 'Hours to reply', 'Quote sent?', 'Followed up?', 'Deposit?'];

    /** A follow-up for a quote that went quiet. Blanks stay as visible [placeholders] the owner fills in. */
    public static function quoteFollowUp(string $name, string $event, string $question): string
    {
        return 'Hi '.self::or($name, '[name]').', just checking the options for your '.self::or($event, '[event and date]')
            .' came through. You might be wondering '.self::or($question, '[one likely question, e.g. whether the logo can go on the prints]')
            .'. [Your answer in one line.] If one of the options works, just reply with it and I’ll send the deposit link.';
    }

    /** A first reply that promises only a time to send options, never a price or a date. */
    public static function firstReply(string $business, string $focus): string
    {
        $event = trim((string) preg_replace('/\.\s*$/u', '', trim($focus)));

        return 'Hi [name], thanks for reaching out about your '.($event !== '' ? mb_strtolower($event) : 'event')
            .'! I’ve got your request for [date]. I’m checking availability now and will send your options by [time]. — '
            .self::or($business, '[your business]');
    }

    /** What the owner keeps per event, from their own four numbers; blank or invalid input gets a prompt, not a guess. */
    public static function profit(?string $price, ?string $hours, ?string $rate, ?string $costs): string
    {
        $price = self::number($price);
        $hours = self::number($hours);
        $rate = self::number($rate);
        $costs = self::number($costs);

        if ($price === null || $hours === null || $rate === null || $costs === null || $price <= 0 || $hours <= 0 || $rate < 0 || $costs < 0) {
            return 'Fill in all four numbers to see what you keep per event.';
        }

        $kept = $price - $hours * $rate - $costs;

        return 'You keep about $'.number_format(round($kept), 0, '.', '').' per event ('.round($kept / $price * 100)
            .'% of the price) before your own time.';
    }

    /** @param  list<int>  $ticked  indexes of CHECKLIST the owner ticked */
    public static function pageCheck(array $ticked, string $focus): string
    {
        $done = count(array_unique(array_filter($ticked, fn ($i) => is_int($i) && isset(self::CHECKLIST[$i]))));
        if ($done === count(self::CHECKLIST)) {
            $event = trim((string) preg_replace('/\.\s*$/u', '', trim($focus)));

            return 'Your page covers the basics. The next step is making the first screen speak to '.($event !== '' ? mb_strtolower($event) : 'the events you want').'.';
        }

        return 'Missing '.(count(self::CHECKLIST) - $done).' of '.count(self::CHECKLIST).'. Fix the unchecked items, starting with the top one.';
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
