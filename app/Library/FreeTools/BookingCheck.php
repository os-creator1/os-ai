<?php

namespace App\Library\FreeTools;

use App\Library\Marketing\Niche;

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

    /** The wording of every question, phrase, story pattern, tie-breaker and result lives in the niche dictionary (resources/niches). */

    /** @return list<array{n: int, text: string, options: list<string>}> */
    public static function questions(?Niche $niche = null): array
    {
        $out = [];
        foreach (($niche ?? Niche::get())->t('check.questions') as $i => $question) {
            $out[] = ['n' => $i + 1, 'text' => $question['text'], 'options' => $question['options']];
        }

        return $out;
    }

    /**
     * Whether $answers is four in-range option indexes (each answered). Anything else is refused by the caller.
     *
     * @param  array<int|string, mixed>  $answers
     * @return list<int>|null
     */
    public static function normaliseAnswers(array $answers, ?Niche $niche = null): ?array
    {
        $clean = [];
        foreach (self::questions($niche) as $i => $question) {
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
    public static function diagnose(array $answers, string $story = '', ?int $tie = null, ?Niche $niche = null): array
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
        foreach (($niche ?? Niche::get())->t('check.story') as $key => $pattern) {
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
            return ['key' => self::tiebreaker($top, $second, $niche)['outcomes'][$tie]] + $result;
        }

        if ($scores[$top] - $scores[$second] < 1 && $storyKey === null && $scores[$second] >= 2) {
            return ['key' => 'tie', 'pair' => [$top, $second]] + $result;
        }

        return ['key' => $top] + $result;
    }

    /** @return array{question: string, options: array{0: string, 1: string}, outcomes: array{0: string, 1: string}} */
    public static function tiebreaker(string $x, string $y, ?Niche $niche = null): array
    {
        $pair = [$x, $y];
        sort($pair);

        return ($niche ?? Niche::get())->t('check.tiebreakers.'.implode('-', $pair));
    }

    /**
     * Everything the result screen shows, derived only from the answers.
     *
     * @param  list<int>  $answers
     * @param  string  $focus  "Which kind of booking would you most like more of?"
     * @param  string  $story  "Think of the last one you missed or turned down. What happened?"
     * @return array<string, mixed>
     */
    public static function result(string $key, array $answers, string $focus, string $story, array $diagnosis, ?Niche $niche = null): array
    {
        $niche ??= Niche::get();
        $event = trim((string) preg_replace('/\.\s*$/u', '', trim($focus)));
        $event = $event === '' ? $niche->t('check.thin_default_event') : $event;
        $eventLower = mb_strtolower($event);
        $content = self::content($key, $answers, $eventLower, $niche);
        $phrases = $niche->t('check.phrases');

        // What in their answers points here: up to two things they actually said, the questions that scored for this
        // outcome first, then the rest in a fixed order. Never a phrase for an answer they did not give.
        $picks = [];
        foreach ($diagnosis['evidence'][$key] ?? [] as $q) {
            if ($phrases[$q][$answers[$q]] !== '' && count($picks) < 2) {
                $picks[] = $q;
            }
        }
        if (count($picks) < 2) {
            foreach ([1, 3, 2, 0] as $q) {
                if (count($picks) < 2 && ! in_array($q, $picks, true) && $phrases[$q][$answers[$q]] !== '') {
                    $picks[] = $q;
                }
            }
        }
        $said = array_map(fn (int $q): string => $phrases[$q][$answers[$q]], $picks);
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

    /** The designed copy for one outcome (from the niche dictionary). @return array<string, string> */
    private static function content(string $key, array $answers, string $eventLower, Niche $niche): array
    {
        $copy = $niche->t('check.content.'.$key);

        if ($key === 'ops') {
            $moneyLimited = $answers[1] === 3 || ($answers[0] === 4 && $answers[1] !== 2);
            $copy['title'] = $copy[$moneyLimited ? 'title_money' : 'title_capacity'];
            $copy['action'] = $copy[$moneyLimited ? 'action_money' : 'action_capacity'];
            unset($copy['title_money'], $copy['title_capacity'], $copy['action_money'], $copy['action_capacity']);
        }

        return array_map(fn (string $text) => str_replace('{event}', $eventLower, $text), $copy);
    }
}
