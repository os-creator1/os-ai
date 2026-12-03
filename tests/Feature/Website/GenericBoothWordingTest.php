<?php

namespace Tests\Feature\Website;

use App\Library\Website\GuidedGeneration\PhotoBoothBlueprint;
use Tests\TestCase;

/** The Page content panel is shared by every Photo Booth design: a booth page's own wording must reach the standard designs' booth section too. */
class GenericBoothWordingTest extends TestCase
{
    public function test_a_booth_pages_heading_and_description_replace_its_about_section_in_the_standard_designs(): void
    {
        $blueprint = app(PhotoBoothBlueprint::class);
        $apply = new \ReflectionMethod($blueprint, 'applyGenericContent');
        $apply->setAccessible(true);

        $sections = [
            ['type' => 'hero', 'data' => ['heading' => 'Magic Mirror', 'cta' => null]],
            ['type' => 'image_text', 'data' => ['heading' => 'About the Magic Mirror', 'body' => 'Original description.', 'image' => null, 'image_position' => 'right', 'service_uid' => 'svc-1']],
            ['type' => 'contact_details', 'data' => []],
        ];

        $out = $apply->invoke($blueprint, $sections, ['booth_heading' => 'The Mirror Booth', 'booth_body' => 'Owner words about the mirror.'], []);

        $about = collect($out)->first(fn ($s) => $s['type'] === 'image_text');
        $this->assertSame('The Mirror Booth', $about['data']['heading']);
        $this->assertSame('Owner words about the mirror.', $about['data']['body']);
        $this->assertSame('svc-1', $about['data']['service_uid'], 'it stays the same booth\'s section (its photos and link)');

        $untouched = $apply->invoke($blueprint, $sections, ['hero_headline' => 'Only the hero'], []);
        $this->assertSame('Original description.', collect($untouched)->first(fn ($s) => $s['type'] === 'image_text')['data']['body'], 'without booth wording the section is as generated');
    }

    public function test_a_legacy_city_only_answer_is_never_applied_to_two_places_sharing_a_city_name_at_generation(): void
    {
        $blueprint = app(PhotoBoothBlueprint::class);
        $contentFor = new \ReflectionMethod($blueprint, 'contentFor');
        $contentFor->setAccessible(true);
        $legacy = ['area:portland' => ['hero_headline' => 'Saved before regions were kept']];
        $places = ['Portland, OR', 'Portland, ME'];

        foreach ($places as $place) {
            $this->assertSame([], $contentFor->invoke($blueprint, ['page_content' => $legacy, 'area_places' => $places], 'location', ['entity' => ['area' => $place]]), "{$place} does not inherit the ambiguous legacy answer");
        }

        $this->assertSame('Saved before regions were kept', $contentFor->invoke($blueprint, ['page_content' => $legacy, 'area_places' => ['Portland, OR', 'Salem, OR']], 'location', ['entity' => ['area' => 'Portland, OR']])['hero_headline'], 'an unambiguous city still gets it');
    }

    public function test_a_long_owner_document_continues_in_further_text_sections_without_losing_a_block(): void
    {
        $blueprint = app(PhotoBoothBlueprint::class);
        $bands = new \ReflectionMethod($blueprint, 'textBands');
        $bands->setAccessible(true);

        // 201 headings, each followed by a short paragraph: 402 blocks, which no single text section may hold.
        $markup = implode("\n\n", array_map(fn ($n) => "## Section {$n}\n\nText {$n}.", range(1, 201)));
        $blocks = \App\Library\Website\Setup\PageContent::blocks($markup);
        $this->assertCount(402, $blocks);

        $out = $bands->invoke($blueprint, $blocks, 'Terms', 'legal', 'icon-uid');

        $this->assertSame([400, 2], array_map(fn ($b) => count($b['data']['blocks']), $out));
        $this->assertSame($blocks, array_merge(...array_map(fn ($b) => $b['data']['blocks'], $out)), 'every block, in order');
        $this->assertSame('Terms', $out[0]['data']['heading']);
        $this->assertArrayNotHasKey('heading', $out[1]['data'], 'the continuation repeats no heading');
        $this->assertArrayNotHasKey('icon', $out[1]['data']);
        foreach ($out as $band) {
            $this->assertSame(\App\Library\Website\Setup\PageContent::plain($band['data']['blocks']), $band['data']['body'], 'each section\'s plain text matches its blocks');
        }
    }
}
