<?php

namespace Tests\Unit\Seo;

use App\Library\Seo\Audit\SeoAuditPageFacts;
use App\Library\Seo\Audit\SeoAuditSiteFacts;
use App\Library\Seo\SeoAuditEvaluator;
use App\Library\Seo\SeoAuditRuleRegistry;
use App\Library\Seo\SeoPlacePageSimilarity;
use Tests\TestCase;

class SeoPlacePageSimilarityTest extends TestCase
{
    private function template(string $city): string
    {
        return "Looking for a photo booth rental in {$city}? Our team brings an open air booth, a mirror booth and a glam booth "
            ."to weddings, birthdays and corporate parties across {$city}. Every package includes unlimited prints, an on-site "
            ."attendant, a custom print design and a digital gallery your guests can share the same night. Families in {$city} "
            .'book us for sweet sixteens, graduations and holiday parties. Request a quote today and we will hold your date.';
    }

    private function place(string $key, string $city, string $body): SeoAuditPageFacts
    {
        return new SeoAuditPageFacts($key, $city, null, $city.' | Brand', 'A description that is long enough to pass.', false, placeName: $city, bodyText: $body);
    }

    public function test_name_swapped_area_pages_are_flagged_with_how_many_and_how_similar(): void
    {
        $matches = SeoPlacePageSimilarity::nearDuplicates([
            $this->place('a', 'Mississauga', $this->template('Mississauga')),
            $this->place('b', 'North York', $this->template('North York')),
            $this->place('c', 'Brampton', $this->template('Brampton')),
        ]);

        $this->assertSame(['similar_to' => 2, 'similarity_percent' => 100], $matches['a']);
        $this->assertSame(2, $matches['b']['similar_to']);
        $this->assertSame(2, $matches['c']['similar_to']);
    }

    public function test_area_pages_with_real_local_content_are_not_flagged(): void
    {
        $a = $this->template('Oakville').' We worked at the Oakville Conference Centre and Glen Abbey, where load-in is through the side door and parking is free after six. '
            .'Setup takes forty minutes, the ballroom has outlets on every wall, and we bring our own extension cords for the terrace. Our most requested backdrop here is the greenery wall.';
        $b = 'Burlington weddings at the Waterfront Hotel and Paletta Mansion keep us busy every June. Paletta needs the booth on the lawn tent, so we bring a generator '
            .'and weighted backdrop stands for the wind off the lake. Couples there usually pick the vintage booth and a six hour package with a guest book of the strips.'
            .' Travel is included and we arrive two hours before the first dance so nothing interrupts the speeches.';

        $this->assertSame([], SeoPlacePageSimilarity::nearDuplicates([$this->place('a', 'Oakville', $a), $this->place('b', 'Burlington', $b)]));
    }

    public function test_short_pages_and_non_area_pages_are_never_judged(): void
    {
        $short = 'Photo booth rental in X. Request a quote.';
        $this->assertSame([], SeoPlacePageSimilarity::nearDuplicates([$this->place('a', 'X', $short), $this->place('b', 'Y', str_replace('X', 'Y', $short))]));

        $plain = new SeoAuditPageFacts('p', 'About', null, 'About | Brand', null, false, bodyText: $this->template('Toronto'));
        $this->assertSame([], SeoPlacePageSimilarity::nearDuplicates([$plain, $this->place('b', 'Toronto', $this->template('Toronto'))]));
    }

    public function test_the_evaluator_emits_a_registry_finding_per_flagged_page(): void
    {
        $drafts = $this->app->make(SeoAuditEvaluator::class)->evaluateFacts(new SeoAuditSiteFacts([
            $this->place('a', 'Mississauga', $this->template('Mississauga')),
            $this->place('b', 'Brampton', $this->template('Brampton')),
        ]));

        $flagged = array_values(array_filter($drafts, fn ($d) => $d->ruleKey === SeoAuditRuleRegistry::PLACE_PAGE_NEAR_DUPLICATE));
        $this->assertCount(2, $flagged);
        $this->assertStringContainsString('1 other area page(s) (100% the same', SeoAuditRuleRegistry::describe(SeoAuditRuleRegistry::PLACE_PAGE_NEAR_DUPLICATE, $flagged[0]->facts));
    }
}
