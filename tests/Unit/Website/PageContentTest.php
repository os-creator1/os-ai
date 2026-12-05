<?php

namespace Tests\Unit\Website;

use App\Library\Website\Setup\Exceptions\InvalidAnswerException;
use App\Library\Website\Setup\PageContent;
use App\Library\Website\Setup\WizardPresentationAnswers;
use PHPUnit\Framework\TestCase;

/**
 * The owner-written content of a destination page and the legal documents: parsed from plain text into structured blocks, never HTML;
 * links are only ever https, http, mailto or tel; nothing is invented and nothing is silently cut.
 */
final class PageContentTest extends TestCase
{
    public function test_a_row_travels_with_its_name_so_a_reorder_or_rename_never_attaches_content_to_another_page(): void
    {
        $uid = '11111111-1111-1111-1111-111111111111';
        $rows = [json_encode(['headline' => 'x', 'hero_headline' => 'Petal page', 'photos' => [$uid]]), json_encode(['hero_headline' => 'Laurel page'])];

        $byName = PageContent::fromSubmission('area', ['Petal, MS', 'Laurel, MS'], $rows, [$uid]);
        $this->assertSame(['area:petal-ms', 'area:laurel-ms'], array_keys($byName), 'A service area is keyed by the whole place, region included.');
        $this->assertSame('Petal page', $byName['area:petal-ms']['hero_headline']);
        $this->assertSame([$uid], $byName['area:petal-ms']['photos']);

        $reordered = PageContent::fromSubmission('area', ['Laurel, MS', 'Petal, MS'], array_reverse($rows), [$uid]);
        $this->assertSame($byName['area:petal-ms'], $reordered['area:petal-ms'], 'Moving a row moves its content with it.');

        $this->assertSame([], PageContent::fromSubmission('area', ['Petal, MS'], [''], [$uid]), 'A row with no content stores nothing.');
        $this->assertSame('Petal page', PageContent::for($byName, 'area', 'Petal, MS')['hero_headline']);
        $this->assertSame([], PageContent::for($byName, 'area', 'Biloxi, MS'));
    }

    public function test_only_the_websites_own_photos_are_kept_and_too_many_or_too_long_is_refused_not_cut(): void
    {
        $own = '22222222-2222-2222-2222-222222222222';
        $clean = PageContent::normalize(['hero_photo' => $own, 'cta_photo' => 'someone-elses-photo', 'photos' => [$own, 'someone-elses-photo', $own]], [$own]);
        $this->assertSame(['hero_photo' => $own, 'photos' => [$own]], $clean, 'A foreign photo can never be attached; a photo is listed once.');

        $this->expectException(InvalidAnswerException::class);
        PageContent::normalize(['hero_headline' => str_repeat('x', 121)], []);
    }

    public function test_the_strip_holds_at_most_four_photos(): void
    {
        $uids = array_map(fn (int $n) => sprintf('%08d-0000-0000-0000-000000000000', $n), range(1, 5));

        $this->expectException(InvalidAnswerException::class);
        PageContent::normalize(['photos' => $uids], $uids);
    }

    public function test_text_becomes_headings_paragraphs_lists_and_links_with_the_owners_wording_untouched(): void
    {
        $blocks = PageContent::blocks("# Privacy Policy\n\nWe respect your privacy.\nSecond line, same paragraph.\n\n## 1. What we collect\n\nWe may collect:\n- Full name\n- [Email address](mailto:hello@example.com): to reply\n\nOur website is [example](https://example.com/).");

        $this->assertSame(['heading', 'paragraph', 'heading', 'paragraph', 'list', 'paragraph'], array_column($blocks, 'type'));
        $this->assertSame(2, $blocks[0]['level']);
        $this->assertSame(3, $blocks[2]['level']);
        $this->assertSame('We respect your privacy. Second line, same paragraph.', $blocks[1]['text']);
        $this->assertSame('Full name', $blocks[4]['items'][0]['text']);
        $this->assertSame(['name' => 'Email address', 'url' => 'mailto:hello@example.com', 'description' => 'to reply'], $blocks[4]['items'][1]);
    }

    public function test_content_sections_start_at_each_heading_and_the_questions_and_rows_parse_in_order(): void
    {
        $sections = PageContent::sections("## Why Petal\n\nOne.\n\nTwo.\n\n## Venues\n\n- [Civic Center](https://example.com/c): A venue.\n- [Barn](https://example.com/b)");
        $this->assertSame(['Why Petal', 'Venues'], array_column($sections, 'heading'));
        $this->assertSame(['paragraph', 'paragraph'], array_column($sections[0]['blocks'], 'type'));
        $this->assertSame('Civic Center', $sections[1]['blocks'][0]['items'][0]['name']);

        $faqs = PageContent::faqs("Q: Do you travel?\nA: Yes, within\nthe region.\n\nQ: Deposit?\nA: 25%.");
        $this->assertSame([['question' => 'Do you travel?', 'answer' => 'Yes, within the region.'], ['question' => 'Deposit?', 'answer' => '25%.']], $faqs);

        $this->assertSame([['heading' => 'Chic Backdrops', 'body' => 'Modern walls. Included.'], ['heading' => 'Quality Photos', 'body' => '']], PageContent::rows("Chic Backdrops\nModern walls.\nIncluded.\n\nQuality Photos"));
    }

    public function test_links_are_only_ever_https_http_mailto_or_tel_and_everything_else_is_escaped(): void
    {
        $this->assertNull(PageContent::safeUrl('javascript:alert(1)'));
        $this->assertNull(PageContent::safeUrl('data:text/html,hi'));
        $this->assertNull(PageContent::safeUrl('/relative'));
        $this->assertSame('tel:+15550100', PageContent::safeUrl('tel:+15550100'));

        $html = PageContent::inline('Read <b>this</b> [policy](https://example.com/p) or [bad](javascript:alert(1)) now');
        $this->assertStringContainsString('&lt;b&gt;this&lt;/b&gt;', $html, 'Owner text is never HTML.');
        $this->assertStringContainsString('<a href="https://example.com/p" rel="noopener noreferrer" target="_blank">policy</a>', $html);
        $this->assertStringNotContainsString('javascript:', $html, 'An unsafe address is dropped, its label kept as plain text.');
        $this->assertStringContainsString('bad', $html);
    }

    public function test_a_legal_document_needs_the_owners_text_and_defaults_only_its_title(): void
    {
        $legal = WizardPresentationAnswers::legalFrom([
            'legal_privacy_title' => '', 'legal_privacy_body' => "We keep it simple.\r\n\r\nThat is all.",
            'legal_terms_title' => 'Our Terms', 'legal_terms_body' => '',
            'legal_service_title' => 'Service terms', 'legal_service_body' => 'Be kind.',
        ]);

        $this->assertSame(['privacy', 'service'], array_keys($legal), 'A title alone is not a page.');
        $this->assertSame('Privacy Policy', $legal['privacy']['title']);
        $this->assertSame("We keep it simple.\n\nThat is all.", $legal['privacy']['body']);
        $this->assertSame('Service terms', $legal['service']['title']);
    }

    public function test_each_parsed_question_and_answer_is_checked_at_submission_not_at_build(): void
    {
        $this->assertArrayHasKey('faqs', PageContent::normalize(['faqs' => "Q: Short?\nA: " . str_repeat('a', 1000)], []));

        $this->expectException(InvalidAnswerException::class);
        PageContent::normalize(['faqs' => "Q: Short?\nA: " . str_repeat('a', 1001)], []);
    }

    public function test_the_plain_text_of_blocks_is_stable_so_an_edited_body_can_be_told_apart(): void
    {
        $blocks = PageContent::blocks("Intro.\n\n- [Hall](https://example.com/h): A hall.");
        $this->assertSame("Intro.\n\nHall: A hall.", PageContent::plain($blocks));
    }

    public function test_each_feature_row_can_carry_its_own_photo_and_a_phone_photo_from_the_websites_own_photos_only(): void
    {
        $own = '33333333-3333-3333-3333-333333333333';
        $clean = PageContent::normalize(['row_photo_1' => $own, 'row_mobile_4' => $own, 'row_photo_2' => 'someone-elses', 'row_mobile_9' => $own], [$own]);

        $this->assertSame(['row_photo_1' => $own, 'row_mobile_4' => $own], $clean, 'Own photos are kept for rows 1-8; a foreign photo or a ninth row is not stored.');
        $this->assertArrayHasKey('row_mobile_8', PageContent::fields());
        $this->assertArrayNotHasKey('row_photo_9', PageContent::fields());
    }

    public function test_accepted_owner_text_always_fits_the_section_limits_and_only_https_links_survive(): void
    {
        $long = str_repeat('word ', 1300);                                  // one 6,500 character paragraph (the wizard accepts 12,000)
        $blocks = PageContent::blocks($long . "\n\n- " . str_repeat('x', 1200));
        foreach ($blocks as $block) {
            $this->assertLessThanOrEqual(6000, mb_strlen((string) ($block['text'] ?? '')));
        }
        $this->assertSame('word', explode(' ', $blocks[0]['text'])[0]);
        $this->assertSame(['paragraph', 'paragraph', 'paragraph'], array_column($blocks, 'type'), 'long paragraph split in two; an over-long list item becomes a paragraph, nothing is cut');
        $this->assertSame(1200, mb_strlen($blocks[2]['text']));

        $many = PageContent::blocks(implode("\n", array_map(fn ($n) => "- item {$n}", range(1, 170))));
        $this->assertSame([80, 80, 10], array_map(fn ($b) => count($b['items']), $many));

        $this->assertNull(PageContent::safeUrl('http://example.com'), 'the section policy is https, tel: or mailto: only');
        $this->assertSame('https://example.com', PageContent::safeUrl('https://example.com'));
    }

    public function test_accepted_page_text_never_exceeds_what_the_sections_can_hold(): void
    {
        // The limits the page sections enforce (hero subheading 240, booth description 1,200): refused at submission, never cut at build.
        $this->assertSame(240, PageContent::fields()['hero_text']['max']);
        $this->assertSame(1200, PageContent::fields()['booth_body']['max']);
        $this->assertArrayHasKey('hero_text', PageContent::normalize(['hero_text' => str_repeat('a', 240)], []));
        $this->expectException(InvalidAnswerException::class);
        PageContent::normalize(['hero_text' => str_repeat('a', 241)], []);
    }

    public function test_two_places_with_the_same_city_name_keep_their_own_content_and_every_saved_photo_stays_selectable(): void
    {
        $a = '44444444-4444-4444-4444-444444444444';
        $b = '55555555-5555-5555-5555-555555555555';
        $rows = [json_encode(['hero_headline' => 'Oregon page', 'row_photo_1' => $a]), json_encode(['hero_headline' => 'Maine page', 'row_mobile_2' => $b, 'photos' => [$a]])];

        $saved = PageContent::fromSubmission('area', ['Portland, OR', 'Portland, ME'], $rows, [$a, $b]);

        $this->assertSame(['area:portland-or', 'area:portland-me'], array_keys($saved));
        $this->assertSame('Oregon page', PageContent::for($saved, 'area', 'Portland, OR')['hero_headline']);
        $this->assertSame('Maine page', PageContent::for($saved, 'area', 'Portland, ME')['hero_headline']);

        // The photo picker keeps every photo a saved page refers to, including feature-row and phone photos, however far down the gallery they sit.
        $this->assertSame([$a, $b], PageContent::photoUids($saved));
    }

    public function test_content_saved_under_a_city_alone_still_loads_when_the_city_is_unambiguous(): void
    {
        $legacy = ['area:petal' => ['hero_headline' => 'Saved before regions were kept'], 'area:portland' => ['hero_headline' => 'Ambiguous legacy']];

        // One place with that city: the legacy entry still belongs to it.
        $this->assertSame('Saved before regions were kept', PageContent::for($legacy, 'area', 'Petal, MS', ['Petal, MS', 'Laurel, MS'])['hero_headline']);
        // Two places share a city name: neither inherits the city-only entry, so Portland, OR and Portland, ME stay distinct.
        $places = ['Portland, OR', 'Portland, ME'];
        $this->assertSame([], PageContent::for($legacy, 'area', 'Portland, OR', $places));
        $this->assertSame([], PageContent::for($legacy, 'area', 'Portland, ME', $places));
        // A full-place entry always wins over a legacy one, and without the place list nothing is guessed.
        $both = $legacy + ['area:petal-ms' => ['hero_headline' => 'Current']];
        $this->assertSame('Current', PageContent::for($both, 'area', 'Petal, MS', ['Petal, MS'])['hero_headline']);
        $this->assertSame([], PageContent::for($legacy, 'area', 'Petal, MS'));
    }

    public function test_the_spacing_choices_only_accept_their_listed_options_and_booth_photos_only_owned_ones(): void
    {
        $uid = '22222222-2222-2222-2222-222222222222';
        $kept = PageContent::normalize(['badge_space' => 'half', 'features_scope' => 'only', 'faq_link' => 'hide', 'booth_photos' => [$uid, 'not-owned']], [$uid]);
        $this->assertSame('half', $kept['badge_space']);
        $this->assertSame('only', $kept['features_scope']);
        $this->assertSame('hide', $kept['faq_link']);
        $this->assertSame([$uid], $kept['booth_photos'], 'A booth photo must be one of the owner\'s own website photos.');

        $dropped = PageContent::normalize(['badge_space' => 'huge', 'features_scope' => 'all', 'faq_link' => 'x'], [$uid]);
        $this->assertArrayNotHasKey('badge_space', $dropped);
        $this->assertArrayNotHasKey('features_scope', $dropped);
        $this->assertArrayNotHasKey('faq_link', $dropped);
    }

    public function test_the_features_introduction_size_only_accepts_its_listed_options(): void
    {
        foreach (['small', 'medium', 'large'] as $size) {
            $this->assertSame($size, PageContent::normalize(['features_size' => $size], [])['features_size']);
        }
        $this->assertArrayNotHasKey('features_size', PageContent::normalize(['features_size' => 'huge'], []));
    }

    public function test_every_photo_list_field_advertises_and_enforces_its_own_maximum(): void
    {
        $uids = array_map(fn ($n) => sprintf('%08d-0000-0000-0000-000000000000', $n), range(1, 5));
        foreach (PageContent::fields() as $key => $field) {
            if ($field['type'] !== 'photos') {
                continue;
            }
            $saved = PageContent::normalize([$key => array_slice($uids, 0, $field['max'])], $uids);
            $this->assertCount($field['max'], $saved[$key], "{$key} keeps its own maximum.");
        }
        $this->assertSame(3, PageContent::fields()['booth_photos']['max'], 'The booth photo picker must show 3, not the strip maximum of 4.');
    }
}
