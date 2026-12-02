<?php

namespace Tests\Unit\FreeTools;

use App\Library\FreeTools\BookingCheck;
use App\Library\FreeTools\InstantTools;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The Booking check's six outcomes, its tie-breaker and the honest "not enough evidence" result. Pure logic, no database. */
class BookingCheckTest extends TestCase
{
    /** @return array<string, array{0: list<int>, 1: string, 2: string}> */
    public static function outcomes(): array
    {
        return [
            // The design's own sample answers for each result screen.
            'quotes going quiet' => [[2, 0, 2, 2], 'Sent pricing for a holiday party, they never replied.', 'quotes'],
            'low inquiry volume' => [[0, 0, 0, 0], 'Honestly we just had a quiet month, not many people asked.', 'volume'],
            'poor-fit inquiries' => [[1, 0, 1, 1], 'They wanted a 5-hour booth for $300 two hours outside our area.', 'fit'],
            'slow first reply' => [[3, 1, 3, 3], 'They asked for pricing on Friday, I was working a wedding, and I replied on Monday.', 'speed'],
            'capacity or margin' => [[4, 2, 4, 4], 'Both booths were already out that Saturday and we had no attendant.', 'ops'],
            'not enough evidence' => [[5, 4, 0, 0], '', 'thin'],
        ];
    }

    #[DataProvider('outcomes')]
    public function test_each_designed_outcome_is_reachable(array $answers, string $story, string $expected): void
    {
        $diagnosis = BookingCheck::diagnose($answers, $story);

        $this->assertSame($expected, $diagnosis['key']);
        $this->assertContains($expected, BookingCheck::OUTCOMES);
    }

    public function test_plenty_of_inquiries_but_quotes_going_quiet_gets_the_quote_follow_up_result_even_without_a_story(): void
    {
        // Q1 "I send quotes and too few turn into deposits", Q3 "Quotes that turn into paid deposits", Q4 "Sending quotes and chasing replies"
        $diagnosis = BookingCheck::diagnose([2, 0, 2, 2]);
        $result = BookingCheck::result($diagnosis['key'], [2, 0, 2, 2], 'Weekday corporate events in Austin', '', $diagnosis);

        $this->assertSame('quotes', $result['key']);
        $this->assertSame('Your quotes are going quiet after you send pricing.', $result['title']);
        $this->assertSame('quote', $result['tool']);
        $this->assertStringContainsString('follow-up', $result['action']);
    }

    public function test_not_sure_twice_with_nothing_to_go_on_is_not_diagnosed(): void
    {
        $answers = [5, 4, 2, 2];   // both openers are "not sure"; what is left (quotes 2.2) is too weak to name
        $diagnosis = BookingCheck::diagnose($answers);

        $this->assertSame('thin', $diagnosis['key']);
        $result = BookingCheck::result('thin', $answers, '', '', $diagnosis);
        $this->assertStringContainsString('isn’t enough to go on', $result['title']);
        $this->assertStringContainsString('you’re not sure where you’re losing the most', $result['why']);
        $this->assertStringNotContainsString('quote', mb_strtolower($result['why']));
    }

    public function test_a_weak_total_is_not_diagnosed_even_when_answered(): void
    {
        // Every question answered, but the best outcome only reaches 2.2 (< 2.6).
        $this->assertSame('thin', BookingCheck::diagnose([5, 4, 0, 0])['key']);
    }

    public function test_a_close_call_asks_one_tie_breaker_and_the_answer_decides(): void
    {
        // quotes 3.7 against speed 1.5: a clear leader is not asked a question.
        $this->assertSame('quotes', BookingCheck::diagnose([2, 1, 2, 2])['key']);

        $tied = [0, 0, 2, 2]; // volume 1.5+1.5=3.0, quotes 1.0+1.2=2.2 -> gap 0.8 (<1) and second >= 2
        $diagnosis = BookingCheck::diagnose($tied);
        $this->assertSame('tie', $diagnosis['key']);
        $this->assertSame(['volume', 'quotes'], $diagnosis['pair']);

        $tiebreaker = BookingCheck::tiebreaker(...$diagnosis['pair']);
        $this->assertCount(2, $tiebreaker['options']);
        $this->assertSame('volume', BookingCheck::diagnose($tied, '', 0)['key']);
        $this->assertSame('quotes', BookingCheck::diagnose($tied, '', 1)['key']);
    }

    public function test_every_pair_of_outcomes_has_a_tie_breaker(): void
    {
        foreach (BookingCheck::KEYS as $a) {
            foreach (BookingCheck::KEYS as $b) {
                if ($a === $b) {
                    continue;
                }
                $t = BookingCheck::tiebreaker($a, $b);
                $this->assertEqualsCanonicalizing([$a, $b], $t['outcomes'], "$a/$b");
            }
        }
    }

    public function test_the_result_names_what_in_the_answers_points_to_it(): void
    {
        $answers = [2, 0, 2, 2];
        $diagnosis = BookingCheck::diagnose($answers, 'Sent pricing, they never replied.');
        $result = BookingCheck::result('quotes', $answers, 'Weekday corporate events in Austin', 'Sent pricing, they never replied.', $diagnosis);

        $this->assertStringContainsString('too few of your quotes turn into deposits', $result['why']);
        $this->assertStringContainsString('The booking you described missing points the same way.', $result['why']);
        $this->assertCount(2, $result['points']);
    }

    public function test_an_unanswered_or_out_of_range_question_is_refused_not_scored(): void
    {
        $this->assertNull(BookingCheck::normaliseAnswers(['0', '0', '0']));
        $this->assertNull(BookingCheck::normaliseAnswers(['0', '5', '0', '0'])); // Q2 has options 0-4
        $this->assertNull(BookingCheck::normaliseAnswers(['x', '0', '0', '0']));
        $this->assertSame([5, 4, 4, 4], BookingCheck::normaliseAnswers(['5', '4', '4', '4']));
    }

    public function test_the_capacity_result_follows_margin_or_booth_limits(): void
    {
        $money = BookingCheck::result('ops', [4, 3, 4, 4], '', '', BookingCheck::diagnose([4, 3, 4, 4]));
        $capacity = BookingCheck::result('ops', [4, 2, 4, 4], '', '', BookingCheck::diagnose([4, 2, 4, 4]));

        $this->assertStringContainsString('money left after each event', $money['title']);
        $this->assertStringContainsString('booths and staff', $capacity['title']);
    }

    public function test_ads_review_is_offered_only_when_ads_are_mentioned_with_low_volume(): void
    {
        $answers = [0, 0, 0, 0];
        $d = BookingCheck::diagnose($answers);
        $this->assertTrue(BookingCheck::result('volume', $answers, 'Corporate events', 'We run Google Ads but few leads.', $d)['showAdsReview']);
        $this->assertFalse(BookingCheck::result('volume', $answers, 'Corporate events', 'Quiet month.', $d)['showAdsReview']);
    }

    public function test_instant_tools_use_only_what_was_typed(): void
    {
        $this->assertSame('You keep about $400 per event (40% of the price) before your own time.', InstantTools::profit('1000', '4', '75', '300'));
        $this->assertSame('Fill in all four numbers to see what you keep per event.', InstantTools::profit('1000', '', '75', '300'));
        $this->assertStringContainsString('[name]', InstantTools::quoteFollowUp('', '', ''));
        $this->assertStringContainsString('Hi Dana,', InstantTools::quoteFollowUp('Dana', 'holiday party on Dec 17', 'whether the logo can go on the prints'));
        $this->assertSame('Missing 3 of 5. Fix the unchecked items, starting with the top one.', InstantTools::pageCheck([0, 1], ''));
    }
}
