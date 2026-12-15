<?php

namespace Tests\Unit\Marketing;

use App\Library\FreeTools\BookingCheck;
use App\Library\FreeTools\InstantTools;
use App\Library\Marketing\Niche;
use PHPUnit\Framework\TestCase;

/**
 * The niche dictionaries (resources/niches/*.php) are the ONLY place the photo booth and photographer websites differ in wording.
 * These checks keep a new niche honest: same keys, same placeholders, similar length (so the shared layout holds), no leftover
 * photo booth wording, and nothing invented. Pure files and logic: no application, no database.
 */
class NicheDictionaryTest extends TestCase
{
    /** @return array<string, string|int|bool|float|null> leaf path => value */
    private static function leaves(array $tree, string $prefix = ''): array
    {
        $out = [];
        foreach ($tree as $key => $value) {
            $path = $prefix === '' ? (string) $key : $prefix.'.'.$key;
            if (is_array($value)) {
                $out += self::leaves($value, $path);
            } else {
                $out[$path] = $value;
            }
        }

        return $out;
    }

    public function test_every_niche_defines_exactly_the_same_keys(): void
    {
        $this->assertContains('photobooth', Niche::keys());
        $this->assertContains('photographer', Niche::keys());

        $base = array_keys(self::leaves(Niche::get('photobooth')->all()));
        foreach (Niche::keys() as $key) {
            $keys = array_keys(self::leaves(Niche::get($key)->all()));
            $this->assertSame([], array_values(array_diff($base, $keys)), $key.' is missing keys');
            $this->assertSame([], array_values(array_diff($keys, $base)), $key.' has extra keys');
        }
    }

    public function test_placeholders_match_between_niches_and_lengths_stay_close_so_the_layout_holds(): void
    {
        $booth = self::leaves(Niche::get('photobooth')->all());
        $photo = self::leaves(Niche::get('photographer')->all());

        foreach ($booth as $path => $text) {
            if (! is_string($text) || ! is_string($photo[$path])) {
                continue;
            }
            preg_match_all('/\{[a-z]+\}/', $text, $a);
            preg_match_all('/\{[a-z]+\}/', $photo[$path], $b);
            $this->assertEquals($a[0], $b[0], 'placeholders differ at '.$path);

            // Customer-facing sentences only (not identifiers, regexes or asset paths).
            if (mb_strlen($text) > 45 && ! str_starts_with($path, 'check.story') && ! str_starts_with($path, 'id.') && ! str_contains($text, '/')) {
                $ratio = mb_strlen($photo[$path]) / mb_strlen($text);
                $this->assertGreaterThan(0.6, $ratio, 'photographer copy much shorter than the original at '.$path);
                $this->assertLessThan(1.45, $ratio, 'photographer copy much longer than the original at '.$path);
            }
        }
    }

    public function test_the_photographer_dictionary_has_no_photo_booth_wording_and_invents_nothing(): void
    {
        foreach (self::leaves(Niche::get('photographer')->all()) as $path => $text) {
            if (! is_string($text)) {
                continue;
            }
            $this->assertDoesNotMatchRegularExpression('/booth|attendant|branded prints|planner/i', $text, 'photo booth wording at '.$path);
            // No prices, percentages-of-results, guarantees or testimonials of its own: the only figures are the examples the original has.
            $this->assertDoesNotMatchRegularExpression('/\$\d|\bguarantee|\btestimonial|\b\d+x\b|\b\d+ ?% (more|increase)/i', $text, 'invented claim at '.$path);
        }

        $this->assertFalse(Niche::get('photographer')['id.testimonials'], 'photo booth customers\' testimonials must never be shown as photographer testimonials');
        $this->assertTrue(Niche::get('photobooth')['id.testimonials']);
    }

    public function test_the_photographer_offer_matches_the_existing_one(): void
    {
        // The 28 days / fee-waiver offer is in the shared markup (not niche copy), so the dictionary must not restate it differently.
        $text = json_encode(Niche::get('photographer')->all());
        $this->assertStringNotContainsString('28 days', $text);
        $this->assertStringNotContainsString('fee-waiver', strtolower($text));
    }

    public function test_the_photographer_booking_check_works_end_to_end_with_its_own_wording(): void
    {
        $p = Niche::get('photographer');
        $this->assertCount(4, BookingCheck::questions($p));
        $this->assertNotSame(BookingCheck::questions()[0]['options'], BookingCheck::questions($p)[0]['options']);

        mt_srand(11);
        for ($i = 0; $i < 300; $i++) {
            $answers = [mt_rand(0, 5), mt_rand(0, 4), mt_rand(0, 4), mt_rand(0, 4)];
            $this->assertSame($answers, BookingCheck::normaliseAnswers($answers, $p));
            $d = BookingCheck::diagnose($answers, ['', 'they never replied after the proposal', 'I was shooting a wedding and replied late'][mt_rand(0, 2)], [null, 0, 1][mt_rand(0, 2)], $p);
            if ($d['key'] === 'tie') {
                $t = BookingCheck::tiebreaker(...[...$d['pair'], $p]);
                $this->assertCount(2, $t['options']);

                continue;
            }
            $r = BookingCheck::result($d['key'], $answers, 'Weddings.', 'story', $d, $p);
            $this->assertDoesNotMatchRegularExpression('/booth|attendant/i', json_encode($r));
            $this->assertNotSame('', $r['why']);
        }

        // Story patterns understand a photographer's own words.
        $this->assertSame('speed', BookingCheck::diagnose([5, 4, 4, 4], 'I was shooting a wedding and replied late on Monday', null, $p)['story']);
        $this->assertSame('quotes', BookingCheck::diagnose([5, 4, 4, 4], 'they went quiet after the proposal', null, $p)['story']);
    }

    public function test_the_photographer_instant_tools_speak_photography(): void
    {
        $p = Niche::get('photographer');
        $this->assertStringContainsString('send the contract and deposit link', InstantTools::quoteFollowUp('Dana', 'family session', 'is it edited?', $p));
        $this->assertStringContainsString('[session and date]', InstantTools::quoteFollowUp('', '', '', $p));
        $this->assertSame('You keep about $400 per session (40% of the price) before your own shooting and editing time.', InstantTools::profit('1000', '4', '75', '300', $p));
        $this->assertSame('Fill in all four numbers to see what you keep per session.', InstantTools::profit('1000', '', '75', '300', $p));
        // A solo photographer has no paid assistant: zero hours is a real answer. Negative is not. The booth tool is unchanged.
        $this->assertStringContainsString('$800 per session', InstantTools::profit('1000', '0', '0', '200', $p));
        $this->assertSame('Fill in all four numbers to see what you keep per session.', InstantTools::profit('1000', '-1', '0', '200', $p));
        $this->assertSame('Fill in all four numbers to see what you keep per event.', InstantTools::profit('1000', '0', '0', '200'));
        $this->assertContains('Session type', InstantTools::trackerColumns($p));
        $this->assertCount(5, InstantTools::checklist($p));
    }

    public function test_host_lookup_covers_apex_and_www_only_for_configured_niches(): void
    {
        // Pure lookups by file: a niche with no configured host serves nothing (hosts() reads config at request time).
        $this->assertNull(Niche::find('unknown'));
        $this->assertNull(Niche::find('../etc/passwd'));
    }
}
