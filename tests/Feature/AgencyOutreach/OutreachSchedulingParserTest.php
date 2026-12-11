<?php

namespace Tests\Feature\AgencyOutreach;

use App\Library\AgencyOutreach\OutreachAreaCodeZones;
use App\Library\AgencyOutreach\OutreachSchedulingParser;
use App\Library\AgencyOutreach\OutreachTimeRequest;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Scheduling replies read deterministically: exact time, range, vague window, bare acceptance. No database, no model. */
class OutreachSchedulingParserTest extends TestCase
{
    private const TZ = 'America/Chicago';

    private function parse(string $body, string $at = '2026-12-11 18:00:00 UTC'): OutreachTimeRequest
    {
        return OutreachSchedulingParser::parse($body, Carbon::parse($at), self::TZ);
    }

    public function test_the_acceptance_with_an_exact_time_is_one_exact_request_for_tomorrow(): void
    {
        $text = 'Sure. I will not be available for a call until tomorrow morning, around 9:30am. Will that work for you?';
        $request = $this->parse($text);

        $this->assertSame(OutreachTimeRequest::EXACT, $request->kind);
        $this->assertSame('2026-12-12', $request->date);
        $this->assertSame(9 * 60 + 30, $request->from);
        $this->assertSame('tomorrow', $request->relative);
        $this->assertTrue(OutreachSchedulingParser::accepts($text));
        $this->assertFalse(OutreachSchedulingParser::isBareAcceptance($text), 'It names a time and asks a question: not a bare yes.');
        $this->assertTrue(OutreachSchedulingParser::hasSchedulingCue($text));
    }

    public function test_a_range_a_window_a_bare_day_and_nothing_are_told_apart(): void
    {
        $range = $this->parse('Monday after 5');
        $this->assertSame([OutreachTimeRequest::RANGE, '2026-12-14', 17 * 60, 1440], [$range->kind, $range->date, $range->from, $range->to]);

        $window = $this->parse('tomorrow morning works');
        $this->assertSame(OutreachTimeRequest::WINDOW, $window->kind);
        $this->assertSame('2026-12-12', $window->date);
        $this->assertSame([300, 720], [$window->from, $window->to]);

        $between = $this->parse('Thursday between 2 and 4');
        $this->assertSame([OutreachTimeRequest::RANGE, '2026-12-17', 14 * 60, 16 * 60], [$between->kind, $between->date, $between->from, $between->to]);

        $before = $this->parse('friday before 10am');
        $this->assertSame([OutreachTimeRequest::RANGE, '2026-12-18', 0, 600], [$before->kind, $before->date, $before->from, $before->to]);

        $day = $this->parse('how about Tuesday?');
        $this->assertSame([OutreachTimeRequest::DAY, '2026-12-15'], [$day->kind, $day->date]);

        $this->assertSame(OutreachTimeRequest::NONE, $this->parse('Sure')->kind);
        $this->assertTrue(OutreachSchedulingParser::isBareAcceptance('Sure'));
        $this->assertTrue(OutreachSchedulingParser::isBareAcceptance('yes, sounds good!'));
        $this->assertFalse(OutreachSchedulingParser::isBareAcceptance('Sure, how much does it cost?'));
        $this->assertFalse(OutreachSchedulingParser::isBareAcceptance('not interested'));
    }

    public function test_a_time_without_am_or_pm_is_read_as_business_hours_and_a_stated_zone_wins(): void
    {
        $this->assertSame(15 * 60, $this->parse('tuesday at 3')->from);
        $this->assertSame(10 * 60, $this->parse('tuesday at 10')->from);
        $this->assertSame(10 * 60 + 15, $this->parse('Tuesday 10:15')->from);
        $this->assertSame(12 * 60, $this->parse('tuesday noon')->from);

        $eastern = $this->parse('tomorrow at 9:30 Eastern');
        $this->assertSame('America/New_York', $eastern->timezone);
        $this->assertSame('America/Los_Angeles', OutreachSchedulingParser::timezoneMention('5pm PST'));
    }

    public function test_relative_dates_resolve_from_the_inbound_timestamp_in_the_prospects_zone_across_dst(): void
    {
        // Saturday 2027-03-13 21:00 CST; DST starts overnight (Sunday 02:00). "Tomorrow" is still the next calendar date.
        $request = $this->parse('tomorrow at 9:30am', '2027-03-14 03:00:00 UTC');
        $this->assertSame('2027-03-14', $request->date);

        // A worker running days later must not change what "tomorrow" meant: the parse is a pure function of the inbound time.
        $this->assertSame('2026-12-12', $this->parse('tomorrow 9am', '2026-12-11 18:00:00 UTC')->date);
        // 05:30 UTC on Dec 12 is 23:30 CST on Dec 11: still "Friday night" there, so tomorrow is the 12th.
        $this->assertSame('2026-12-12', $this->parse('tomorrow 9am', '2026-12-12 05:30:00 UTC')->date);
    }

    public function test_confirm_decline_and_email_are_recognised(): void
    {
        $this->assertTrue(OutreachSchedulingParser::affirms('Yes that works'));
        $this->assertTrue(OutreachSchedulingParser::affirms('sounds good, book it'));
        $this->assertFalse(OutreachSchedulingParser::affirms('that does not work for me'));
        $this->assertFalse(OutreachSchedulingParser::affirms('Let me check if that works'));
        $this->assertFalse(OutreachSchedulingParser::affirms("I'll let you know, maybe that works"));
        $this->assertTrue(OutreachSchedulingParser::affirms('Yes, that works'));
        $this->assertTrue(OutreachSchedulingParser::declines('no, that time does not work'));
        $this->assertSame('dana@maple.test', OutreachSchedulingParser::email('Sure! Dana@Maple.test'));
        $this->assertNull(OutreachSchedulingParser::email('no email here'));
    }

    public function test_a_refusal_followed_by_a_correction_reads_the_corrected_time_not_the_refused_one(): void
    {
        $fix = $this->parse("9:30 won't work, but 10 would");
        $this->assertSame([OutreachTimeRequest::EXACT, 600], [$fix->kind, $fix->from]);
        $this->assertTrue(OutreachSchedulingParser::declines("No, 9:30 AM won't work"));
        $this->assertFalse(OutreachSchedulingParser::declines('No problem, 9:30 works'));
        $this->assertFalse(OutreachSchedulingParser::declines('I will not be available until tomorrow morning, around 9:30am.'));

        $dated = $this->parse("tomorrow 9:30 won't work, but 11 would");
        $this->assertSame(['2026-12-12', 660], [$dated->date, $dated->from]);
    }

    public function test_an_area_code_is_only_a_hint(): void
    {
        $this->assertSame('America/Chicago', OutreachAreaCodeZones::forPhone('12145551000'));
        $this->assertSame('America/New_York', OutreachAreaCodeZones::forPhone('+1 (212) 555-1000'));
        $this->assertSame('America/Los_Angeles', OutreachAreaCodeZones::forPhone('14155551000'));
        $this->assertNull(OutreachAreaCodeZones::forPhone('18005551000'));
        $this->assertNull(OutreachAreaCodeZones::forPhone('12'));
    }
}
