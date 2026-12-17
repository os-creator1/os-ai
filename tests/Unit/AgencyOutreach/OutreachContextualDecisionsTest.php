<?php

namespace Tests\Unit\AgencyOutreach;

use App\Library\AgencyOutreach\OutreachCalendar;
use App\Library\AgencyOutreach\OutreachClassification;
use App\Library\AgencyOutreach\OutreachQuestionMatcher;
use App\Library\AgencyOutreach\OutreachQuestionNormalizer;
use App\Library\AgencyOutreach\OutreachRejectionClassifier;
use App\Library\AgencyOutreach\OutreachReplyIntentAi;
use App\Library\AgencyOutreach\OutreachSchedulingParser;
use App\Library\AgencyOutreach\OutreachStopClassifier;
use App\Library\AgencyOutreach\OutreachTimeRequest;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The pure (no database, no model, no provider) halves of the three fixes: equivalent approved-answer questions, contextual
 * rejection, and the natural scheduling phrases.
 */
class OutreachContextualDecisionsTest extends TestCase
{
    /** @return array<string, array{0: string}> */
    public static function helpOfferVariants(): array
    {
        return array_map(static fn (string $q): array => [$q], [
            'plain' => 'How can I help you?',
            'we' => 'How may we help?',
            'assist' => 'How can we assist you?',
            'do for you' => 'What can I do for you?',
            'assistance' => 'How can I be of assistance?',
            'need help with' => 'What do you need help with?',
            'greeting' => 'Hi Matt! How can I help you?',
            'confirmation' => 'Good morning, yes this is CaptureBoothNC. How may we help?',
            'confirmation 2' => 'Yes, this is us. How can we help you today?',
            'caps and punctuation' => 'HOW CAN WE HELP??',
            'signature' => 'how can i help you - Matt, CaptureBoothNC',
            'no question mark' => 'Hello how can we help',
        ]);
    }

    #[DataProvider('helpOfferVariants')]
    public function test_every_help_offer_variant_is_one_question_with_one_key(string $question): void
    {
        $this->assertTrue(OutreachQuestionNormalizer::isHelpOffer($question), $question);
        $this->assertSame(OutreachQuestionNormalizer::HELP_OFFER, OutreachQuestionNormalizer::key($question));
        $this->assertNotSame([], OutreachQuestionMatcher::requests($question), 'It is read as a request, not dropped as small talk.');
    }

    /** @return array<string, array{0: string}> */
    public static function differentQuestions(): array
    {
        return array_map(static fn (string $q): array => [$q], [
            'qualified' => 'How can I help you with pricing?',
            'reversed subject' => 'How can you help me?',
            'reversed subject 2' => 'How can you help us book more events?',
            'qualified event' => 'How can we help you with your event next week?',
            'price' => 'What do you charge?',
            'what you do' => 'What do you do?',
        ]);
    }

    #[DataProvider('differentQuestions')]
    public function test_a_genuinely_different_question_is_not_folded_into_the_help_offer(string $question): void
    {
        $this->assertFalse(OutreachQuestionNormalizer::isHelpOffer($question), $question);
        $this->assertNotSame(OutreachQuestionNormalizer::HELP_OFFER, OutreachQuestionNormalizer::key($question));
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function rejections(): array
    {
        $r = OutreachRejectionClassifier::REJECT;

        return [
            'screenshot' => ["We appreciate the offer but we are booked to the brim. Happy Holidays\nCaptureBoothNC & Coolbeans SIPS", $r],
            'fully booked' => ["We're fully booked.", $r],
            'brim' => ["We're booked to the brim.", $r],
            'more business' => ['We have more business than we can handle.', $r],
            'appreciate good' => ["We appreciate the offer but we're good", $r],
            'no more events' => ["We aren't taking on any more events.", $r],
            'someone handling' => ['We already have someone handling this.', $r],
            'happy current' => ["We're happy with our current situation.", $r],
            'no more bookings' => ["We don't need more bookings.", $r],
            'capacity' => ["We're at capacity.", $r],
            'sorted' => ["Thanks, but we're all sorted.", $r],
            'deferred interest' => ["We're fully booked this month but interested in next month.", OutreachRejectionClassifier::UNCERTAIN],
            'weak busy' => ["We're busy right now.", OutreachRejectionClassifier::UNCERTAIN],
            'someone but price' => ['We already have someone but what do you charge?', OutreachRejectionClassifier::NONE],
            'busy but tomorrow' => ["We're busy today, can we talk tomorrow?", OutreachRejectionClassifier::NONE],
            'booked a call' => ['I booked a call for next week.', OutreachRejectionClassifier::NONE],
            'help offer' => ['How can I help you?', OutreachRejectionClassifier::NONE],
            'accept' => ["Yeah let's do it.", OutreachRejectionClassifier::NONE],
            'taking on new clients' => ['We are taking on new clients.', OutreachRejectionClassifier::NONE],
            'accepting new bookings' => ['We are accepting new bookings.', OutreachRejectionClassifier::NONE],
            'not accepting new bookings' => ["We aren't accepting new bookings.", $r],
            'declarative do not need' => ['Do not need any more bookings.', $r],
            'declarative have a team' => ['Have a team already handling this.', $r],
            'not ready to chat is not an affirmation' => ["We're not ready to chat.", OutreachRejectionClassifier::NONE],
            'asks fully booked' => ['Are you fully booked?', OutreachRejectionClassifier::NONE],
            'asks capacity' => ['Are you at capacity?', OutreachRejectionClassifier::NONE],
            'asks capacity for event' => ['Do you have capacity for a big event?', OutreachRejectionClassifier::NONE],
            'good to go' => ["We're good to go!", OutreachRejectionClassifier::NONE],
            'ready to chat' => ["We're all set to chat.", OutreachRejectionClassifier::NONE],
            'good with that' => ["Thanks, we're good with that.", OutreachRejectionClassifier::NONE],
            'statement after question' => ['Are you taking bookings? We are fully booked.', $r],
            'negated booked' => ["We're not fully booked, what dates do you have?", OutreachRejectionClassifier::NONE],
            'negated capacity' => ["We aren't at capacity yet.", OutreachRejectionClassifier::UNCERTAIN],
            'negated happy' => ["We're not happy with our current provider.", OutreachRejectionClassifier::NONE],
        ];
    }

    #[DataProvider('rejections')]
    public function test_contextual_rejection_and_its_exceptions(string $body, string $verdict): void
    {
        $this->assertSame($verdict, OutreachRejectionClassifier::verdict($body), $body);
    }

    public function test_a_polite_rejection_is_a_soft_stop_never_an_opt_out_and_the_exceptions_are_not_stopped(): void
    {
        $this->assertSame(OutreachStopClassifier::REJECTED_SOFT, OutreachStopClassifier::classify("We appreciate the offer but we are booked to the brim. Happy Holidays\nCaptureBoothNC & Coolbeans SIPS"));
        $this->assertSame(OutreachStopClassifier::REJECTED_SOFT, OutreachStopClassifier::classify("We're at capacity."));

        foreach (['We already have someone but what do you charge?', "We're busy today, can we talk tomorrow?", "We're fully booked this month but interested in next month."] as $body) {
            $this->assertSame(OutreachStopClassifier::NONE, OutreachStopClassifier::classify($body), $body);
        }

        // A carrier opt-out still wins over everything.
        $this->assertSame(OutreachStopClassifier::OPT_OUT, OutreachStopClassifier::classify("Please stop texting me, we're fully booked."));
        $this->assertTrue(OutreachClassification::of("We're busy right now.")->uncertainRejection);
        $this->assertFalse(OutreachClassification::of("We're fully booked.")->uncertainRejection, 'A settled rejection is a stop, not an uncertainty.');
    }

    public function test_readiness_questions_and_new_booking_statements_are_not_soft_stops(): void
    {
        foreach (["We're good to go!", 'We are taking on new clients.', 'We are accepting new bookings.', 'Are you fully booked?', 'Are you at capacity?'] as $body) {
            $this->assertSame(OutreachStopClassifier::NONE, OutreachStopClassifier::classify($body), $body);
        }

        $this->assertFalse(OutreachRejectionClassifier::affirms("We're not ready to chat."));
        $this->assertTrue(OutreachRejectionClassifier::affirms("We're ready to chat."));

        foreach (["We aren't accepting new bookings.", "We're good, thanks.", "We're fully booked."] as $body) {
            $this->assertSame(OutreachStopClassifier::REJECTED_SOFT, OutreachStopClassifier::classify($body), $body);
        }
    }

    public function test_requests_for_information_or_texts_are_not_requests_for_a_call(): void
    {
        foreach (['Can you give me your pricing?', 'Could you give me more information?', 'Can you text me the details?', 'Can you send me info?'] as $body) {
            $this->assertFalse(OutreachSchedulingParser::requestsCall($body), $body);
        }

        foreach (['Can you give me a call?', 'Give me a ring tomorrow', 'Can you call me tomorrow?', 'Could you phone me at 3?'] as $body) {
            $this->assertTrue(OutreachSchedulingParser::requestsCall($body), $body);
        }
    }

    public function test_ordinary_when_questions_are_not_scheduling_asks_but_meeting_requests_are(): void
    {
        foreach (['When do you send the leads?', 'When can we cancel?', 'When do I pay?', 'When does the contract renew?', 'When can you start sending leads?', 'When do you call the customers back?'] as $body) {
            $this->assertFalse(OutreachSchedulingParser::asksForTimes($body), $body);
        }

        foreach (['When can we talk?', 'What times are available?', 'When can we schedule a call?', 'When are you free?', 'When would you be available?', 'When is a good time?', 'When can you call me?'] as $body) {
            $this->assertTrue(OutreachSchedulingParser::asksForTimes($body), $body);
        }
    }

    public function test_explicit_interest_overrides_a_capacity_objection_but_not_a_genuine_rejection_or_stop(): void
    {
        foreach (["We're fully booked this month, but we'd love to learn more.", "We're slammed right now but I'd like to hear more.", 'Booked to the brim, though we are interested in learning more.'] as $body) {
            $this->assertSame(OutreachRejectionClassifier::NONE, OutreachRejectionClassifier::verdict($body), $body);
            $this->assertSame(OutreachStopClassifier::NONE, OutreachStopClassifier::classify($body), $body);
        }

        foreach (["We're fully booked, we like how our current vendor works.", "We're fully booked and we want what we already have."] as $body) {
            $this->assertSame(OutreachStopClassifier::REJECTED_SOFT, OutreachStopClassifier::classify($body), $body);
        }

        foreach (["We're fully booked this month.", "We're fully booked, we wouldn't like to hear more."] as $body) {
            $this->assertSame(OutreachStopClassifier::REJECTED_SOFT, OutreachStopClassifier::classify($body), $body);
        }

        $this->assertNotSame(OutreachStopClassifier::NONE, OutreachStopClassifier::classify("We're fully booked and not interested in learning more."));

        $this->assertSame(OutreachStopClassifier::OPT_OUT, OutreachStopClassifier::classify('STOP'));
    }

    public function test_a_refusal_of_information_is_not_engagement_but_a_request_after_a_no_is(): void
    {
        foreach (['No thanks, your pricing is too high.', 'No thanks, I do not want more information.', "No thanks, please don't send me info."] as $body) {
            $this->assertFalse(OutreachRejectionClassifier::isEngaged($body), $body);
            $this->assertSame(OutreachStopClassifier::REJECTED_SOFT, OutreachStopClassifier::classify($body), $body);
        }

        $this->assertFalse(OutreachRejectionClassifier::isEngaged("No thanks, we're not interested in pricing."));
        $this->assertNotSame(OutreachStopClassifier::NONE, OutreachStopClassifier::classify("No thanks, we're not interested in pricing."));

        foreach (['No thanks, but what do you charge?', "Can't talk now, what do you charge?", 'No thanks, send me more information.', 'Not right now, what is your pricing?'] as $body) {
            $this->assertTrue(OutreachRejectionClassifier::isEngaged($body), $body);
            $this->assertSame(OutreachStopClassifier::NONE, OutreachStopClassifier::classify($body), $body);
        }
    }

    public function test_a_refused_time_is_never_the_proposed_time_within_a_message_or_across_a_group(): void
    {
        $at = Carbon::parse('2026-12-11 18:00:00', 'UTC');   // Friday 12:00 Chicago; an hour later is 13:00

        foreach (["I can't talk in an hour, but tomorrow at 10am works.", "I can't talk in an hour.\nTomorrow at 10am works.", "Not in an hour. How about tomorrow at 10am?"] as $body) {
            $request = OutreachSchedulingParser::parse($body, $at, 'America/Chicago');

            $this->assertSame(OutreachTimeRequest::EXACT, $request->kind, $body);
            $this->assertSame(600, $request->from, $body);
            $this->assertSame('2026-12-12', $request->date, $body);
        }

        $this->assertNotSame(780, OutreachSchedulingParser::parse("I can't talk in an hour.", $at, 'America/Chicago')->from);

        $request = OutreachSchedulingParser::parse('Can you call me in an hour?', $at, 'America/Chicago');
        $this->assertSame([OutreachTimeRequest::EXACT, 780, '2026-12-11'], [$request->kind, $request->from, $request->date]);

        $request = OutreachSchedulingParser::parse('In an hour is fine, tomorrow at 10am is not.', $at, 'America/Chicago');
        $this->assertSame(780, $request->from);
    }

    public function test_the_ai_reply_intent_parser_accepts_only_the_closed_list(): void
    {
        $this->assertSame('reject', OutreachReplyIntentAi::parse('{"intent":"reject"}'));
        $this->assertSame('interested', OutreachReplyIntentAi::parse("```json\n{\"intent\":\"interested\"}\n```"));
        $this->assertNull(OutreachReplyIntentAi::parse('{"intent":"book_it"}'));
        $this->assertNull(OutreachReplyIntentAi::parse('Sure, they said no.'));
    }

    /** @return array<string, array{0: string, 1: string, 2: ?int, 3: ?string}> body, kind, from minute, date */
    public static function schedulingPhrases(): array
    {
        // Sent Friday 2026-12-11 12:00 America/Chicago.
        return [
            'chat tomorrow' => ['Yes can we chat tomorrow?', OutreachTimeRequest::DAY, null, '2026-12-12'],
            'call me tomorrow' => ['Can you call me tomorrow?', OutreachTimeRequest::DAY, null, '2026-12-12'],
            'tomorrow afternoon' => ['Tomorrow afternoon works.', OutreachTimeRequest::WINDOW, 720, '2026-12-12'],
            'available friday' => ["I'm available Friday.", OutreachTimeRequest::DAY, null, '2026-12-18'],
            'what about 3' => ['What about 3?', OutreachTimeRequest::EXACT, 900, null],
            'after 4' => ['After 4 would be better.', OutreachTimeRequest::RANGE, 960, null],
            'next week' => ['Can we do next week instead?', OutreachTimeRequest::DAY, null, '2026-12-14'],
            'in an hour' => ['Give me a call in an hour.', OutreachTimeRequest::EXACT, 780, '2026-12-11'],
            'in 30 minutes' => ['Call me in 30 minutes', OutreachTimeRequest::EXACT, 750, '2026-12-11'],
        ];
    }

    #[DataProvider('schedulingPhrases')]
    public function test_natural_scheduling_phrases_are_read_relative_to_the_inbound_timestamp(string $body, string $kind, ?int $from, ?string $date): void
    {
        $at = Carbon::parse('2026-12-11 18:00:00', 'UTC');   // Friday 12:00 in America/Chicago
        $request = OutreachSchedulingParser::parse($body, $at, 'America/Chicago');

        $this->assertSame($kind, $request->kind, $body);
        $this->assertSame($from, $request->from, $body);
        $this->assertSame($date, $request->date, $body);
    }

    public function test_tomorrow_is_the_prospects_local_tomorrow_from_the_original_timestamp(): void
    {
        // 23:30 Pacific on Friday is already Saturday in UTC and Eastern: "tomorrow" is Saturday for the Pacific prospect.
        $at = Carbon::parse('2026-12-12 07:30:00', 'UTC');

        $this->assertSame('2026-12-12', OutreachSchedulingParser::parse('Can we chat tomorrow?', $at, 'America/Los_Angeles')->date);
        $this->assertSame('2026-12-13', OutreachSchedulingParser::parse('Can we chat tomorrow?', $at, 'America/New_York')->date);
    }

    public function test_availability_questions_and_call_requests_are_scheduling_asks(): void
    {
        foreach (['Yes, what times do you have?', 'When are you free?', 'Do you have any openings next week?'] as $body) {
            $this->assertTrue(OutreachSchedulingParser::asksForTimes($body), $body);
        }

        foreach (['Can you call me tomorrow?', 'Give me a call in an hour.', 'Can we chat?'] as $body) {
            $this->assertTrue(OutreachSchedulingParser::requestsCall($body), $body);
        }

        $this->assertFalse(OutreachSchedulingParser::asksForTimes('What do you charge?'));
        foreach (['Never call me', "Please don't call me, text only", 'No need to call me'] as $body) {
            $this->assertFalse(OutreachSchedulingParser::requestsCall($body), $body);
        }
        $this->assertTrue(OutreachSchedulingParser::isBareAcceptance('Sure.'));
        $this->assertTrue(OutreachSchedulingParser::isBareAcceptance("Yeah let's do it."));
    }

    public function test_booking_link_shapes_resolve_to_a_booking_type_uuid_whatever_the_host_or_query(): void
    {
        $uuid = '0b0e7a52-3c1d-4f6e-9a34-5d2b8c7e1f90';

        foreach ([
            "https://app.example.test/book/{$uuid}",
            "https://book.vanity.example/book/{$uuid}/",
            "https://x.example/book/{$uuid}?utm_source=sms&ref=26#top",
            "https://x.example/book/{$uuid}/confirm",
        ] as $url) {
            $this->assertSame($uuid, OutreachCalendar::uuidFromUrl($url), $url);
        }

        foreach (['', 'https://cal.com/someone/intro', 'https://bit.ly/3abc', 'https://x.example/book/not-a-uuid'] as $url) {
            $this->assertNull(OutreachCalendar::uuidFromUrl($url), $url);
        }
    }
}
