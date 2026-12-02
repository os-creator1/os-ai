<?php

namespace App\Library\FreeTools;

/**
 * The photo booth "Booking check": four multiple-choice questions plus two free-text answers, turned into ONE of six
 * outcomes. Pure and deterministic: no database, no network, no model call. The landing page and the main-site
 * Free Tools hub both post to the same controller, which is the only caller.
 *
 * Outcomes: quotes (going quiet after pricing), volume (too few inquiries), fit (poor-fit inquiries), speed (slow first
 * reply), ops (capacity or margin) and thin (not enough evidence to say). A close call between two outcomes asks ONE
 * tie-breaker question rather than guessing. Nothing here invents a diagnosis: the "why" shown to the owner is built
 * only from phrases that map to the answers they actually picked.
 */
final class BookingCheck
{
    public const KEYS = ['volume', 'fit', 'quotes', 'speed', 'ops'];

    public const OUTCOMES = ['quotes', 'volume', 'fit', 'speed', 'ops', 'thin'];

    /** A top score below this is not enough to name a problem. */
    private const MIN_SCORE = 2.6;

    /** A free-text account of a missed booking is strong evidence: it outweighs any single multiple-choice answer. */
    private const STORY_WEIGHT = 2.5;

    /** Per question, per answer index: [outcome, weight, outcome, weight ...]. An empty row is "not sure". */
    private const MATRIX = [
        [['volume', 1.5], ['fit', 1.5], ['quotes', 1.5], ['speed', 1.2, 'ops', .5], ['ops', 1.5], []],
        [['volume', 1.5], ['speed', 1.5], ['ops', 1.5], ['ops', 1.5], []],
        [['volume', 1], ['fit', 1], ['quotes', 1], ['speed', 1], ['ops', 1]],
        [['volume', 1.2], ['fit', 1.2], ['quotes', 1.2], ['speed', 1.2], ['ops', 1.2]],
    ];

    /** Wording of what the owner picked, used to build the "Why this came up" line. Empty = no phrase (not sure). */
    private const PHRASES = [
        ['dates you want to fill are passing without enough inquiries', 'many inquiries are a poor fit on event, budget, or location', 'too few of your quotes turn into deposits', 'you’re slow to reply or turning down events you’d like', 'you book events but too little money is left afterward', ''],
        ['if ten good inquiries arrived you could handle them, and getting them is the hard part', 'with ten good inquiries you’d struggle to reply, quote, or follow up in time', 'with ten good inquiries, staffing or booth availability would limit you', 'you could take more work, but the margins would be too thin', ''],
        ['you most want more inquiries for the events you want', 'you most want inquiries that match your packages and area', 'you most want more quotes turning into paid deposits', 'you most want to respond faster', 'you most want to take on more events or keep more per event'],
        ['most of your extra work last month went into getting found', 'most of your extra work went into answering poor-fit inquiries', 'most of your extra time went into sending quotes and chasing replies', 'most of your extra work went into catching up on messages after events', 'most of your extra work went into staff, equipment, or the numbers'],
    ];

    /** What a free-text account of a missed booking can point to, checked in this order; the first match wins. */
    private const STORY_PATTERNS = [
        'speed' => '~(replied|got back|answered).{0,20}(monday|tuesday|next day|days? later|late)|too late|slow to|took (me )?\d+ (days|hours)|missed (the|their|a) (call|text|message)|didn.?t see|was working (a|an|another)~',
        'quotes' => '~ghost|never (heard|replied|responded|got back)|went quiet|no (reply|response)|stopped (replying|responding)|after (the |my )?(quote|pricing)|went with (someone|another|a cheaper)~',
        'fit' => '~budget|too far|outside (our|my)|out of (our|my) (area|range)|wanted .{0,30}for \$|didn.?t (offer|have) (that|what)|wrong (kind|type)~',
        'ops' => '~no (attendant|staff|booth)|booths? (were |was )?(already )?(out|booked)|already booked|double.?booked|couldn.?t (staff|cover)|not worth|margin|barely (made|broke)~',
        'volume' => '~quiet (month|season|week)|not many (people|inquir)|no(body| one) (asked|called)|few inquir~',
    ];

    /** Pair (alphabetical "a-b") => [question, [option for first key, option for second key], [outcome for each option]]. */
    private const TIEBREAKERS = [
        'quotes-volume' => ['Think about your last ten inquiries for events you want. Which is closer?', ['Not many came in at all.', 'Plenty came in, but most went quiet after the quote.'], ['volume', 'quotes']],
        'fit-volume' => ['Think about your last ten inquiries. Which is closer?', ['Not many came in at all.', 'Plenty came in, but many were the wrong event, budget, or location.'], ['volume', 'fit']],
        'fit-quotes' => ['When a good inquiry doesn’t book, what usually happens?', ['The pricing or package didn’t match what they wanted.', 'They go quiet after I send pricing.'], ['fit', 'quotes']],
        'ops-speed' => ['When you miss an event you’d have liked, why is it usually?', ['I saw the message too late.', 'No booth or attendant was free.'], ['speed', 'ops']],
        'quotes-speed' => ['When inquiries don’t book, where do they usually drop off?', ['Before I manage to reply.', 'After I send the quote.'], ['speed', 'quotes']],
        'speed-volume' => ['Which is closer to your last month?', ['Few inquiries came in.', 'Inquiries came in, but I couldn’t reply fast enough.'], ['volume', 'speed']],
        'ops-volume' => ['Which is closer to your last month?', ['Few inquiries came in.', 'Inquiries came in, but we couldn’t staff or price them well.'], ['volume', 'ops']],
        'fit-speed' => ['Which is closer to your last month?', ['Many inquiries were the wrong fit.', 'Good inquiries waited too long for a reply.'], ['fit', 'speed']],
        'fit-ops' => ['Which is closer to your last month?', ['Many inquiries were the wrong fit.', 'Good inquiries came in, but staff, booths, or margins got in the way.'], ['fit', 'ops']],
        'ops-quotes' => ['Which is closer to your last month?', ['Quotes went quiet.', 'We couldn’t staff or price the work well.'], ['quotes', 'ops']],
    ];

    /** @return list<array{n: int, text: string, options: list<string>}> */
    public static function questions(): array
    {
        $questions = [
            ['Where are you losing the most bookings, time, or money right now?', ['Dates I want to fill pass without enough inquiries.', 'People ask, but the event, budget, or location is often a poor fit.', 'I send quotes and too few turn into deposits.', 'I’m slow to reply or have to turn down events I’d like to take.', 'We book events, but too little money is left afterward.', 'I’m not sure.']],
            ['If ten good inquiries arrived tomorrow for dates you want to fill, what would happen first?', ['We could handle them. Getting those inquiries is the hard part.', 'We’d struggle to reply, quote, or follow up in time.', 'We could reply, but staffing or booth availability would limit us.', 'We could take the work, but the margins would be too thin.', 'I’m not sure.']],
            ['Which number would you most like to improve?', ['Inquiries for the kinds of events we want.', 'Inquiries that match our packages and service area.', 'Quotes that turn into paid deposits.', 'How quickly we respond.', 'Events we can take on, or profit we keep per event.']],
            ['Where did most of your extra work go last month?', ['Trying to get found and bring in inquiries.', 'Answering inquiries that weren’t a good fit.', 'Sending quotes and chasing replies.', 'Catching up on messages after events.', 'Finding staff, moving equipment, or making the numbers work.']],
        ];

        $out = [];
        foreach ($questions as $i => [$text, $options]) {
            $out[] = ['n' => $i + 1, 'text' => $text, 'options' => $options];
        }

        return $out;
    }

    /**
     * Whether $answers is four in-range option indexes (each answered). Anything else is refused by the caller.
     *
     * @param  array<int|string, mixed>  $answers
     * @return list<int>|null
     */
    public static function normaliseAnswers(array $answers): ?array
    {
        $clean = [];
        foreach (self::questions() as $i => $question) {
            $value = $answers[$i] ?? null;
            if (! is_string($value) && ! is_int($value)) {
                return null;
            }
            if (! preg_match('/\A\d\z/', (string) $value) || (int) $value >= count($question['options'])) {
                return null;
            }
            $clean[] = (int) $value;
        }

        return $clean;
    }

    /**
     * Score the answers. Returns the outcome, or a tie to settle with one more question.
     *
     * @param  list<int>  $answers  four option indexes (see normaliseAnswers)
     * @param  ?int  $tie  index (0 or 1) of the tie-breaker option the owner chose, if one was asked
     * @return array{key: string, scores: array<string, float>, evidence: array<string, list<int>>, story: ?string, pair?: array{0: string, 1: string}}
     */
    public static function diagnose(array $answers, string $story = '', ?int $tie = null): array
    {
        $scores = array_fill_keys(self::KEYS, 0.0);
        $evidence = array_fill_keys(self::KEYS, []);

        foreach (self::MATRIX as $q => $rows) {
            $row = $rows[$answers[$q]] ?? [];
            for ($j = 0; $j < count($row); $j += 2) {
                $scores[$row[$j]] += $row[$j + 1];
                $evidence[$row[$j]][] = $q;
            }
        }

        $storyKey = null;
        $text = mb_strtolower($story);
        foreach (self::STORY_PATTERNS as $key => $pattern) {
            if (preg_match($pattern, $text) === 1) {
                $scores[$key] += self::STORY_WEIGHT;
                $storyKey = $key;
                break;
            }
        }

        // Highest first; equal scores keep the fixed order of KEYS (PHP's sort is stable).
        $ranked = self::KEYS;
        usort($ranked, fn (string $a, string $b): int => $scores[$b] <=> $scores[$a]);
        [$top, $second] = $ranked;

        $result = ['scores' => $scores, 'evidence' => $evidence, 'story' => $storyKey];

        // "I'm not sure" to BOTH opening questions with no story to go on is not a basis for a diagnosis.
        $unsure = ($answers[0] === 5 ? 1 : 0) + ($answers[1] === 4 ? 1 : 0);
        if ($scores[$top] < self::MIN_SCORE || ($unsure === 2 && $storyKey === null)) {
            return ['key' => 'thin'] + $result;
        }

        if ($tie !== null && ($tie === 0 || $tie === 1)) {
            return ['key' => self::tiebreaker($top, $second)['outcomes'][$tie]] + $result;
        }

        if ($scores[$top] - $scores[$second] < 1 && $storyKey === null && $scores[$second] >= 2) {
            return ['key' => 'tie', 'pair' => [$top, $second]] + $result;
        }

        return ['key' => $top] + $result;
    }

    /** @return array{question: string, options: array{0: string, 1: string}, outcomes: array{0: string, 1: string}} */
    public static function tiebreaker(string $x, string $y): array
    {
        $pair = [$x, $y];
        sort($pair);
        [$question, $options, $outcomes] = self::TIEBREAKERS[implode('-', $pair)];

        return ['question' => $question, 'options' => $options, 'outcomes' => $outcomes];
    }

    /**
     * Everything the result screen shows, derived only from the answers.
     *
     * @param  list<int>  $answers
     * @param  string  $focus  "Which kind of booking would you most like more of?"
     * @param  string  $story  "Think of the last one you missed or turned down. What happened?"
     * @return array<string, mixed>
     */
    public static function result(string $key, array $answers, string $focus, string $story, array $diagnosis): array
    {
        $event = trim((string) preg_replace('/\.\s*$/u', '', trim($focus)));
        $event = $event === '' ? 'the events you want' : $event;
        $eventLower = mb_strtolower($event);
        $content = self::content($key, $answers, $eventLower);

        // What in their answers points here: up to two things they actually said, the questions that scored for this
        // outcome first, then the rest in a fixed order. Never a phrase for an answer they did not give.
        $picks = [];
        foreach ($diagnosis['evidence'][$key] ?? [] as $q) {
            if (self::PHRASES[$q][$answers[$q]] !== '' && count($picks) < 2) {
                $picks[] = $q;
            }
        }
        if (count($picks) < 2) {
            foreach ([1, 3, 2, 0] as $q) {
                if (count($picks) < 2 && ! in_array($q, $picks, true) && self::PHRASES[$q][$answers[$q]] !== '') {
                    $picks[] = $q;
                }
            }
        }
        $said = array_map(fn (int $q): string => self::PHRASES[$q][$answers[$q]], $picks);
        $points = [];
        foreach ($said as $phrase) {
            $points[] = ucfirst($phrase);
        }

        if ($key === 'thin') {
            $why = 'You said '.($answers[0] === 5 ? 'you’re not sure where you’re losing the most' : ($said[0] ?? ''))
                .($answers[1] === 4 ? ', and you weren’t sure what ten new inquiries would do.' : '.')
                .' '.$content['close'];
        } else {
            $why = 'You said '.($said[0] ?? '').'. You also said '.($said[1] ?? '').'.'
                .(($diagnosis['story'] ?? null) === $key ? ' The booking you described missing points the same way.' : '')
                .' '.$content['close'];
        }

        $adsMentioned = preg_match('/\bads?\b|adwords|google ads|ppc/i', $focus.' '.$story) === 1;

        return $content + [
            'key' => $key,
            'why' => $why,
            'points' => $points,
            'showAdsReview' => $adsMentioned && $key === 'volume',
        ];
    }

    /** The designed copy for one outcome. @return array<string, string> */
    private static function content(string $key, array $answers, string $eventLower): array
    {
        $moneyLimited = $answers[1] === 3 || ($answers[0] === 4 && $answers[1] !== 2);

        $all = [
            'quotes' => [
                'title' => 'Your quotes are going quiet after you send pricing.',
                'close' => 'I’d start with what the customer receives after asking for a price.',
                'action' => 'Take your most recent unanswered quote. Send a short follow-up that mentions the event, answers one likely question, and gives the customer one easy next step.',
                'tool' => 'quote', 'toolLabel' => 'Write my quote follow-up', 'toolText' => 'Fill in three details and get a follow-up you can edit and send today.', 'toolKind' => 'Instant tool',
                'offer' => 'Review one quote with Matt — free, no obligation', 'offerText' => 'Bring one quote that went quiet. In 15 minutes, you’ll draft the follow-up together. It’s yours to use either way.',
            ],
            'volume' => [
                'title' => 'Not enough of the right inquiries are reaching you.',
                'close' => 'Before anything else, I’d check whether a planner searching for '.$eventLower.' can find a page that clearly offers it.',
                'action' => 'Search the way a customer would, for example “'.$eventLower.' photo booth”. Note whether a page of yours shows up and whether it names that event. If none does, add a section with the event type in the heading, two or three venues you’ve worked, and your date-check form.',
                'tool' => 'local', 'toolLabel' => 'Request a local search review', 'toolText' => 'Matt personally reviews one city, one event type, and one booking page, and emails you one specific change to try.', 'toolKind' => 'Prepared by Matt',
                'offer' => 'Review this with Matt — free, no obligation', 'offerText' => 'Bring your website. In 15 minutes, you’ll pick the one page change for '.$eventLower.' together.',
            ],
            'fit' => [
                'title' => 'Too many inquiries don’t match what you sell.',
                'close' => 'I’d start with what people see before they fill in your form.',
                'action' => 'On your booking page, add three lines above the form: the events you focus on, the area you serve, and a “packages start at” price. Add event type and guest count to the form so mismatched requests sort themselves out.',
                'tool' => 'page', 'toolLabel' => 'Check my booking page', 'toolText' => 'A two-minute checklist that shows what your page and form are missing.', 'toolKind' => 'Instant tool',
                'offer' => 'Review your booking page with Matt — free, no obligation', 'offerText' => 'Bring your page link. In 15 minutes, you’ll rewrite its first section for '.$eventLower.' together.',
            ],
            'speed' => [
                'title' => 'Good inquiries are cooling off before you reply.',
                'close' => 'I’d start with the first message a customer gets, so they hear from you even while you’re working an event.',
                'action' => 'Write one first reply you can send in under a minute: thank them by name, confirm the date they asked about, and say when you’ll send options. Save it on your phone, or have it sent automatically.',
                'tool' => 'first', 'toolLabel' => 'Get my first-response template', 'toolText' => 'Your business name and main event type in, a ready first reply out.', 'toolKind' => 'Instant tool',
                'offer' => 'Set up your first reply with Matt — free, no obligation', 'offerText' => 'In 15 minutes, you’ll write your first reply together and decide when it should send. It’s yours to use either way.',
            ],
            'ops' => [
                'title' => $moneyLimited ? 'The money left after each event is the limit, not inquiries.' : 'Your booths and staff are the limit, not inquiries.',
                'close' => 'More inquiries may not be the priority right now. I’d start by making sure the events you take are worth taking.',
                'action' => $moneyLimited
                    ? 'Take your last three events. Add up attendant hours, travel, prints, and setup time, and compare each total with what you charged. Raise the minimum on the package with the thinnest margin.'
                    : 'List your next eight open dates and mark which booths and attendants are free. Pick one date type to protect for higher-value events, and set a higher minimum for your busiest dates.',
                'tool' => 'profit', 'toolLabel' => 'Check my profit per event', 'toolText' => 'Price, hours, and costs in. What you actually keep per event out.', 'toolKind' => 'Instant tool',
                'offer' => 'Talk capacity with Matt — free, no obligation', 'offerText' => 'Bring your package list. In 15 minutes, you’ll decide which events to protect and which to price up.',
            ],
            'thin' => [
                'title' => 'There isn’t enough to go on yet. That’s useful to know.',
                'close' => 'Rather than guess, I’d collect a little evidence first.',
                'action' => 'For your next ten inquiries, write down five things: the event type, how long until you replied, whether you sent a quote, whether you followed up, and whether they paid a deposit. Patterns usually show up by inquiry six or seven.',
                'tool' => 'track', 'toolLabel' => 'Get the ten-inquiry tracker', 'toolText' => 'A simple table with those five columns, ready to fill in.', 'toolKind' => 'Instant tool',
                'offer' => 'Go through it with Matt — free, no obligation', 'offerText' => 'Bring whatever numbers you have, even rough ones. In 15 minutes, you’ll pick what to watch first.',
            ],
        ];

        return $all[$key];
    }
}
