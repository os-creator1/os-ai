<?php

namespace App\Library\AgencyOutreach;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * Deterministic reading of a scheduling reply (no model): is it an acceptance, what time or
 * window did the prospect name, did they confirm, decline, or hand over an email.
 *
 * Relative words ("tomorrow", "Monday") are resolved from the INBOUND message's own timestamp in
 * the prospect's timezone -- never from the wall clock of whichever worker happens to run the job
 * -- and the date arithmetic is done on calendar dates, so a DST change between the two cannot
 * move a day.
 */
final class OutreachSchedulingParser
{
    public const MORNING = [300, 720];

    public const AFTERNOON = [720, 1020];

    public const EVENING = [1020, 1380];

    private const WEEKDAYS = ['sunday' => 0, 'sun' => 0, 'monday' => 1, 'mon' => 1, 'tuesday' => 2, 'tues' => 2, 'tue' => 2, 'wednesday' => 3, 'wed' => 3, 'thursday' => 4, 'thurs' => 4, 'thur' => 4, 'thu' => 4, 'friday' => 5, 'fri' => 5, 'saturday' => 6, 'sat' => 6];

    private const MONTHS = ['jan' => 1, 'feb' => 2, 'mar' => 3, 'apr' => 4, 'may' => 5, 'jun' => 6, 'jul' => 7, 'aug' => 8, 'sep' => 9, 'sept' => 9, 'oct' => 10, 'nov' => 11, 'dec' => 12];

    private const ZONES = [
        'America/New_York' => '/\b(est|edt|eastern)\b/',
        'America/Chicago' => '/\b(cst|cdt|central)\b/',
        'America/Denver' => '/\b(mst|mdt|mountain)\b/',
        'America/Los_Angeles' => '/\b(pst|pdt|pacific)\b/',
        'America/Anchorage' => '/\b(akst|akdt|alaska)\b/',
        'Pacific/Honolulu' => '/\b(hst|hawaii)\b/',
    ];

    private const ACCEPT = '/\b(sure|yes|yeah|yep|yup|ok|okay|sounds good|sounds great|sounds fine|happy to|glad to|would love to|id love to|love to|works for me|that works|absolutely|definitely|lets do it|let s do it|i can do|i would be happy|go ahead|please do|why not)\b/';

    private const AFFIRM = '/\b(yes|yeah|yep|yup|sure|ok|okay|sounds good|sounds great|sounds fine|works|that works|works for me|perfect|great|book it|please book|please do|go ahead|confirm|confirmed|do it|lets do it|let s do it|i can do that|thats fine|that s fine|fine by me|good with me|good for me)\b/';

    private const DECLINE = '/\b(no|nope|nah|cant|cannot|can t|wont|won t|doesnt|doesn t|does not|dont|don t|not work|no longer|another|different|other time|something else|rather|instead|reschedule|too (early|late)|isnt|isn t)\b/';

    private const NEGATIVE_ACCEPT = '/\b(not interested|no thanks|no thank you|never|stop|dont call|do not call|leave me alone)\b/';

    /** The reply says yes to the call and nothing else: no question mark, no FAQ question, short. */
    public static function isBareAcceptance(string $body): bool
    {
        $text = OutreachIntentClassifier::normalise($body);

        if ($text === '' || str_contains($body, '?') || str_word_count($text) > 8) {
            return false;
        }

        if (preg_match(self::NEGATIVE_ACCEPT, $text) === 1 || OutreachIntentClassifier::classify($body) !== OutreachIntentClassifier::NONE) {
            return false;
        }

        return preg_match(self::ACCEPT, $text) === 1 && preg_match(self::DECLINE, $text) !== 1;
    }

    /** The reply opens with / contains an acceptance of the call ("Sure. I will not be available until ..."). */
    public static function accepts(string $body): bool
    {
        $text = OutreachIntentClassifier::normalise($body);

        return preg_match(self::NEGATIVE_ACCEPT, $text) !== 1 && preg_match(self::ACCEPT, $text) === 1;
    }

    /** "What times do you have?", "when are you free?", "do you have any openings?": the prospect asks for OUR availability. */
    public static function asksForTimes(string $body): bool
    {
        $text = OutreachIntentClassifier::normalise($body);

        return preg_match('/\b(?:what|which) (?:times?|days?|dates?|slots?|openings?) (?:do you|are you|does|work|works|would|have|are)\b|\bwhen (?:(?:are|would|can|could|do) you (?:be )?(?:free|available|avail|have (?:time|availability|openings?|slots?|a (?:minute|moment|chance|slot|opening))|want to (?:talk|chat|meet|speak|connect|hop on|do a call)|like to (?:talk|chat|meet|speak|connect))|(?:can|could|would) you (?:please )?(?:call|ring|phone|talk|chat|meet|speak)|can we (?:please )?(?:talk|chat|speak|meet|connect|catch up|hop on|jump on|schedule|set up|do a call|have a call|get on a call|book|go over (?:this|it|that)|do this)|(?:is|would be) (?:a )?good time|works)\b|\b(?:do you|you) (?:have|got) (?:any )?(?:times?|openings?|availability|slots)\b|\bwhat(?:s| is) your availability\b|\bwhat works for you\b|\bwhen works\b|\bany (?:times?|openings?) (?:this|next|tomorrow|today)\b/', $text) === 1;
    }

    /** The prospect itself asks for a call / a talk ("can you call me tomorrow", "can we chat", "give me a call"). */
    public static function requestsCall(string $body): bool
    {
        $text = OutreachIntentClassifier::normalise($body);

        // "never call me", "please dont call me", "no need to call": a refusal, not a request.
        if (preg_match('/\b(?:never|dont|do not|not|stop|no need to|no more|without|wont)\s+(?:\w+\s+){0,2}(?:call|ring|phone|text)\b/', $text) === 1) {
            return false;
        }

        return preg_match('/\b(?:can|could|would|will) you (?:please )?(?:call|ring|phone)(?: me| us)?\b|\bgive (?:me|us) a (?:call|ring|buzz)\b|\bcall (?:me|us)\b|\b(?:can|could) we (?:please )?(?:talk|chat|speak|hop on|jump on|do a call|schedule|set up|connect|meet|catch up)\b|\blets (?:talk|chat|schedule|set up|hop on|jump on|connect|meet)\b/', $text) === 1;
    }

    /** A scheduling cue besides the time itself, so a stray weekday in an FAQ ("price for a Saturday event?") is not a proposal. */
    public static function hasSchedulingCue(string $body): bool
    {
        $text = OutreachIntentClassifier::normalise($body);

        return self::accepts($body) || preg_match('/\b(available|availability|free|work|works|call|talk|speak|chat|meet|meeting|schedule|time|how about|what about|can we|could we|we can|i can|i could|i will|im|i m|let s|lets|until|after|before|around|at)\b/', $text) === 1;
    }

    /** Wording that is not agreement yet: checking, wondering, conditional ("Let me check if that works"). */
    private const HEDGE = '/\b(let me (check|see|look|think|ask|confirm)|ill (check|see|let you know|get back)|i will (check|see|let you know|get back)|need to (check|see|ask|confirm)|have to (check|see|ask)|checking|not sure|unsure|maybe|perhaps|i think|i guess|if|whether|depends|hopefully|might|possibly|probably|get back to you|let you know)\b/';

    /** Clear agreement only: a hedge or a conditional ("let me check if that works") is not a yes. */
    public static function affirms(string $body): bool
    {
        $text = OutreachIntentClassifier::normalise($body);

        return preg_match(self::AFFIRM, $text) === 1 && preg_match(self::DECLINE, $text) !== 1 && preg_match(self::HEDGE, $text) !== 1;
    }

    public static function declines(string $body): bool
    {
        $text = preg_replace('/\b(no problem|no worries|not a problem|no issue)\b/', ' ', OutreachIntentClassifier::normalise($body)) ?? '';

        return preg_match(self::DECLINE, $text) === 1;
    }

    /**
     * "9:30 won't work, but 10 would": the part AFTER the contrast word is what the prospect now proposes; the part
     * before it is the refusal. Null when the reply is not a refusal followed by a correction.
     */
    private static function correction(string $body): ?string
    {
        $clauses = self::clauses($body);
        $last = null;

        foreach ($clauses as $i => $clause) {
            if (self::refuses($clause)) {
                $last = $i;
            }
        }

        if ($last === null) {
            return null;
        }

        // The LATEST proposal wins: everything after the last refusal, across sentences, contrast words and consecutive messages.
        $rest = array_slice($clauses, $last + 1);

        return $rest === [] ? null : implode(' ', $rest);
    }

    /** A refusal of a time: a decline word, or "not" directly before a time ("not in an hour", "not at 3"). */
    private static function refuses(string $clause): bool
    {
        return self::declines($clause) || preg_match('/\bnot\b(?:\s+\w+){0,2}\s+(?:in (?:an?|one|two|three|four|half|\d+)|at \d|\d)/', $clause) === 1;
    }

    /** The reply as normalised clauses: split on sentence ends, new lines (consecutive messages) and contrast words. @return list<string> */
    private static function clauses(string $body): array
    {
        $out = [];

        foreach (preg_split('/(?<=[.!?;])\s+|\R+|,?\s*\b(?:but|however|instead|rather|how about|what about)\b/iu', $body) ?: [] as $part) {
            $norm = OutreachIntentClassifier::normalise($part);

            if ($norm !== '') {
                $out[] = $norm;
            }
        }

        return $out;
    }

    public static function email(string $body): ?string
    {
        if (preg_match('/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/', $body, $m) !== 1) {
            return null;
        }

        $email = strtolower($m[0]);

        return filter_var($email, FILTER_VALIDATE_EMAIL) === false ? null : $email;
    }

    /** The IANA zone the text names ("9:30 Eastern", "5pm PST"), else null. */
    public static function timezoneMention(string $body): ?string
    {
        $text = OutreachIntentClassifier::normalise($body);

        foreach (self::ZONES as $zone => $pattern) {
            if (preg_match($pattern, $text) === 1) {
                return $zone;
            }
        }

        return null;
    }

    /**
     * @param  CarbonInterface  $at  the INBOUND message's own timestamp
     * @param  string  $timezone  the prospect's zone, used to name "today"
     */
    public static function parse(string $body, CarbonInterface $at, string $timezone): OutreachTimeRequest
    {
        $text = OutreachIntentClassifier::normalise($body);
        $zone = self::timezoneMention($body);
        $local = Carbon::instance($at)->setTimezone($zone ?? $timezone);

        // The prospect's LATEST proposal: a refused clause ("I can't talk in an hour", "9:30 won't work") never supplies the time.
        $segment = self::correction($body);
        $live = $segment ?? implode(' ', array_filter(self::clauses($body), static fn (string $c): bool => ! self::refuses($c)));

        // "give me a call in an hour", "in 30 minutes": the instant is relative to when the message was SENT.
        $offset = self::offsetMinutes($live);

        if ($offset !== null) {
            $target = $local->copy()->addMinutes($offset);

            return new OutreachTimeRequest(OutreachTimeRequest::EXACT, $target->toDateString(), (int) $target->format('G') * 60 + (int) $target->format('i'), (int) $target->format('G') * 60 + (int) $target->format('i'), null, $zone);
        }

        if ($segment !== null) {
            [$date, $relative, $text] = self::date($segment, $local);

            if ($date === null) {
                [$date, $relative] = array_slice(self::date(OutreachIntentClassifier::normalise($body), $local), 0, 2);
            }
        } else {
            [$date, $relative, $text] = self::date($text, $local);
        }

        $part = null;
        if (preg_match('/\b(morning|first thing|before noon)\b/', $text) === 1) {
            $part = self::MORNING;
        } elseif (preg_match('/\b(afternoon)\b/', $text) === 1) {
            $part = self::AFTERNOON;
        } elseif (preg_match('/\b(evening|tonight|after work)\b/', $text) === 1) {
            $part = self::EVENING;
        }

        $hint = $part === null ? null : ($part === self::MORNING ? 'am' : 'pm');
        $number = '(\d{1,2})(?::(\d{2}))?\s?(am|pm|a m|p m)?';

        // "between 2 and 4", "2-4pm", "2 to 4"
        if (preg_match('/\b(?:between\s+)?' . $number . '\s?(?:and|to|-)\s?' . $number . '\b/', $text, $m) === 1
            && (str_contains($text, 'between') || ($m[3] ?? '') !== '' || ($m[6] ?? '') !== '' || isset($m[2]) && $m[2] !== '')) {
            $a = self::minute((int) $m[1], (int) ($m[2] ?? 0), ($m[3] ?? '') ?: ($m[6] ?? '') ?: $hint, true);
            $b = self::minute((int) $m[4], (int) ($m[5] ?? 0), ($m[6] ?? '') ?: ($m[3] ?? '') ?: $hint, true);

            if ($a !== null && $b !== null && $b > $a) {
                return new OutreachTimeRequest(OutreachTimeRequest::RANGE, $date, $a, $b, $relative, $zone);
            }
        }

        if (preg_match('/\b(?:after|later than|from|starting|no earlier than|not before)\s+(?:about |around )?' . $number . '(?:\s+on)?\b/', $text, $m) === 1
            && self::plausibleTime($m)) {
            $a = self::minute((int) $m[1], (int) ($m[2] ?? 0), ($m[3] ?? '') ?: $hint, true);

            if ($a !== null) {
                return new OutreachTimeRequest(OutreachTimeRequest::RANGE, $date, $a, 1440, $relative, $zone);
            }
        }

        if (preg_match('/\b(?:before|by|no later than|earlier than)\s+(?:about |around )?' . $number . '\b/', $text, $m) === 1 && self::plausibleTime($m)) {
            $b = self::minute((int) $m[1], (int) ($m[2] ?? 0), ($m[3] ?? '') ?: $hint, true);

            if ($b !== null && $b > 0) {
                return new OutreachTimeRequest(OutreachTimeRequest::RANGE, $date, 0, $b, $relative, $zone);
            }
        }

        // One exact time: "9:30am", "at 3", "930 am", "noon", "9:30" (with a day-part word it is that part of the day).
        $exact = null;

        if (preg_match('/\bnoon\b/', $text) === 1) {
            $exact = 720;
        } elseif (preg_match('/\b(\d{1,2})(?::(\d{2}))?\s?(am|pm|a m|p m)\b/', $text, $m) === 1) {
            $exact = self::minute((int) $m[1], (int) ($m[2] ?? 0), $m[3], false);
        } elseif (preg_match('/\b(\d{1,2}):(\d{2})\b/', $text, $m) === 1) {
            $exact = self::minute((int) $m[1], (int) $m[2], $hint, true);
        } elseif (preg_match('/\b(?:at|around|about|by)\s+(\d{1,2})\b/', $text, $m) === 1) {
            $exact = self::minute((int) $m[1], 0, $hint, true);
        } elseif (preg_match('/\b(?:what about|how about|does|is|can we do|could we do|lets do|let s do|make it|maybe|try)\s+(?:around |about |at )?(\d{1,2})(?::(\d{2}))?(?!\s*(?:days?|weeks?|months?|hours?|minutes?|mins?|people|guests|k\b|%))\b/', $text, $m) === 1) {
            $exact = self::minute((int) $m[1], (int) ($m[2] ?? 0), $hint, true);
        } elseif (preg_match('/\b(\d{1,2})\s+(?:would|works?|is better|is good|is fine|instead|please)\b/', $text, $m) === 1) {
            $exact = self::minute((int) $m[1], 0, $hint, true);
        }

        if ($exact !== null) {
            return new OutreachTimeRequest(OutreachTimeRequest::EXACT, $date, $exact, $exact, $relative, $zone);
        }

        if ($part !== null) {
            return new OutreachTimeRequest(OutreachTimeRequest::WINDOW, $date ?? ($relative === null && preg_match('/\btonight\b/', $text) === 1 ? $local->toDateString() : $date), $part[0], $part[1], $relative, $zone);
        }

        if ($date !== null) {
            return new OutreachTimeRequest(OutreachTimeRequest::DAY, $date, null, null, $relative, $zone);
        }

        return new OutreachTimeRequest(OutreachTimeRequest::NONE, null, null, null, null, $zone);
    }

    /** "in an hour" / "in 30 minutes" / "in a couple of hours" -> minutes from the message, else null. */
    private static function offsetMinutes(string $text): ?int
    {
        $words = ['a' => 1, 'an' => 1, 'one' => 1, 'two' => 2, 'three' => 3, 'four' => 4, 'couple of' => 2, 'a couple of' => 2];

        if (preg_match('/\bin (?:half an hour|30 minutes)\b/', $text) === 1) {
            return 30;
        }

        if (preg_match('/\bin (a couple of|an?|one|two|three|four|\d{1,3}) ?(hours?|hrs?|minutes?|mins?)\b/', $text, $m) !== 1) {
            return null;
        }

        $n = is_numeric($m[1]) ? (int) $m[1] : ($words[$m[1]] ?? 1);
        $minutes = str_starts_with($m[2], 'h') ? $n * 60 : $n;

        return $minutes > 0 && $minutes <= 24 * 60 ? $minutes : null;
    }

    /**
     * Resolve the day words to a prospect-local date. Returns [date|null, relative|null, text with the date words removed].
     *
     * @return array{0: ?string, 1: ?string, 2: string}
     */
    private static function date(string $text, Carbon $local): array
    {
        $today = $local->copy()->startOfDay();

        if (preg_match('/\bday after tomorrow\b/', $text, $m) === 1) {
            return [$today->copy()->addDays(2)->toDateString(), null, str_replace($m[0], ' ', $text)];
        }

        if (preg_match('/\btomorrow\b/', $text, $m) === 1) {
            return [$today->copy()->addDay()->toDateString(), 'tomorrow', str_replace($m[0], ' ', $text)];
        }

        if (preg_match('/\b(today|tonight|this (?:morning|afternoon|evening))\b/', $text, $m) === 1) {
            return [$today->toDateString(), 'today', preg_replace('/\btoday\b/', ' ', $text) ?? $text];
        }

        // "March 14", "mar 14th", "14th of march"
        $months = implode('|', array_keys(self::MONTHS));

        if (preg_match('/\b(' . $months . ')[a-z]*\.?\s+(\d{1,2})(?:st|nd|rd|th)?\b/', $text, $m) === 1) {
            return [self::monthDay(self::MONTHS[$m[1]], (int) $m[2], $today), null, str_replace($m[0], ' ', $text)];
        }

        if (preg_match('/\b(\d{1,2})(?:st|nd|rd|th)?\s+(?:of\s+)?(' . $months . ')[a-z]*\b/', $text, $m) === 1) {
            return [self::monthDay(self::MONTHS[$m[2]], (int) $m[1], $today), null, str_replace($m[0], ' ', $text)];
        }

        if (preg_match('~\b(\d{1,2})/(\d{1,2})\b~', $text, $m) === 1 && $m[1] >= 1 && $m[1] <= 12) {
            return [self::monthDay((int) $m[1], (int) $m[2], $today), null, str_replace($m[0], ' ', $text)];
        }

        $names = implode('|', array_keys(self::WEEKDAYS));

        if (preg_match('/\b(?:next\s+|this\s+|on\s+)?(' . $names . ')\b/', $text, $m) === 1) {
            $ahead = (self::WEEKDAYS[$m[1]] - $today->dayOfWeek + 7) % 7;

            return [$today->copy()->addDays($ahead === 0 ? 7 : $ahead)->toDateString(), null, str_replace($m[0], ' ', $text)];
        }

        if (preg_match('/\bnext week\b/', $text, $m) === 1) {
            return [$today->copy()->addDays(((8 - $today->dayOfWeek) % 7) ?: 7)->toDateString(), null, str_replace($m[0], ' ', $text)];
        }

        return [null, null, $text];
    }

    private static function monthDay(int $month, int $day, Carbon $today): ?string
    {
        if ($day < 1 || $day > 31 || ! checkdate($month, $day, (int) $today->year)) {
            return null;
        }

        $date = Carbon::create((int) $today->year, $month, $day, 0, 0, 0, $today->timezone);

        if ($date->lessThan($today)) {
            $date = $date->addYear();
        }

        return $date->toDateString();
    }

    /** @param array<int, string> $m */
    private static function plausibleTime(array $m): bool
    {
        return ($m[3] ?? '') !== '' || (int) $m[1] <= 12 || isset($m[2]) && $m[2] !== '';
    }

    /**
     * Minutes since midnight. With a meridiem it is exact; without one a business-hours reading is used
     * (1-7 is the afternoon, 8-11 the morning, 12 noon) when `$guess` is allowed.
     */
    private static function minute(int $hour, int $minute, ?string $meridiem, bool $guess): ?int
    {
        if ($minute < 0 || $minute > 59 || $hour < 0 || $hour > 24) {
            return null;
        }

        $meridiem = $meridiem === null ? null : str_replace(' ', '', $meridiem);

        if ($meridiem === 'am') {
            $hour = $hour === 12 ? 0 : $hour;
        } elseif ($meridiem === 'pm') {
            $hour = $hour < 12 ? $hour + 12 : $hour;
        } elseif ($hour >= 13 || ! $guess) {
            // already 24-hour
        } elseif ($hour >= 1 && $hour <= 7) {
            $hour += 12;
        }

        return $hour >= 24 ? ($hour === 24 && $minute === 0 ? 1440 : null) : $hour * 60 + $minute;
    }
}
