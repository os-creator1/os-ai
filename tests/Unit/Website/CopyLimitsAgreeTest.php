<?php

namespace Tests\Unit\Website;

use App\Library\Website\Setup\Exceptions\InvalidAnswerException;
use App\Library\Website\Setup\PageContent;
use App\Library\Website\Setup\QuestionnaireAnswerValidator;
use Database\Seeders\PhotoboothWebsiteSetupQuestionnaireV3Seeder;
use PHPUnit\Framework\TestCase;

/**
 * For every copy field the Luxury Photo Booth work added or changed, the limit the wizard shows, the limit the server enforces on submission and
 * the capacity of the rendered field must be the same number: text at the limit is accepted, one character more is refused with the normal
 * validation error, and nothing accepted can be cut at generation. The capacities are the section limits (WebsiteSectionValidator) and the
 * blueprint's own caps, written once here.
 */
final class CopyLimitsAgreeTest extends TestCase
{
    /** @return array<string, array{0: string, 1: int}> page-content field => rendered capacity */
    public static function pageContentFields(): array
    {
        return [
            'hero_eyebrow' => ['hero_eyebrow', 80], 'hero_headline' => ['hero_headline', 120], 'hero_text' => ['hero_text', 240],
            'intro_heading' => ['intro_heading', 120], 'intro_body' => ['intro_body', 1500],
            'experience_heading' => ['experience_heading', 120], 'experience_intro' => ['experience_intro', 600],
            'booth_heading' => ['booth_heading', 120], 'booth_body' => ['booth_body', 1200],
            'availability_heading' => ['availability_heading', 120], 'availability_body' => ['availability_body', 1200],
            'features_heading' => ['features_heading', 120], 'features_intro' => ['features_intro', 1500],
            'faq_heading' => ['faq_heading', 120],
            'cta_eyebrow' => ['cta_eyebrow', 80], 'cta_heading' => ['cta_heading', 120], 'cta_note' => ['cta_note', 60],
        ];
    }

    /** @dataProvider pageContentFields */
    #[\PHPUnit\Framework\Attributes\DataProvider('pageContentFields')]
    public function test_a_page_content_field_shows_enforces_and_renders_the_same_limit(string $key, int $capacity): void
    {
        $field = PageContent::fields()[$key];
        $this->assertSame($capacity, $field['max'], "{$key}: the wizard's maxlength and the server limit are the rendered capacity");

        $this->assertSame(str_repeat('a', $capacity), PageContent::normalize([$key => str_repeat('a', $capacity)], [])[$key], 'text at the limit is kept verbatim');

        $this->expectException(InvalidAnswerException::class);
        PageContent::normalize([$key => str_repeat('a', $capacity + 1)], []);
    }

    /** @return array<string, array{0: string, 1: int}> questionnaire step => rendered capacity */
    public static function questionnaireSteps(): array
    {
        return [
            'services_eyebrow' => ['services_eyebrow', 80], 'services_intro' => ['services_intro', 400], 'booth_label' => ['booth_label', 40],
            'availability_heading' => ['availability_heading', 120], 'availability_body' => ['availability_body', 300],
            'reviews_intro' => ['reviews_intro', 300], 'area_link_suffix' => ['area_link_suffix', 60], 'areas_button' => ['areas_button', 40],
            'events_link_marker' => ['events_link_marker', 8], 'closing_eyebrow' => ['closing_eyebrow', 80], 'closing_note' => ['closing_note', 60],
            'gallery_page_text' => ['gallery_page_text', 240], 'backdrops_page_text' => ['backdrops_page_text', 240],
        ];
    }

    /** @dataProvider questionnaireSteps */
    #[\PHPUnit\Framework\Attributes\DataProvider('questionnaireSteps')]
    public function test_a_questionnaire_copy_question_shows_enforces_and_renders_the_same_limit(string $key, int $capacity): void
    {
        $step = collect(PhotoboothWebsiteSetupQuestionnaireV3Seeder::steps())->firstWhere('key', $key);
        $this->assertNotNull($step, "{$key} is a question");
        $this->assertSame($capacity, $step['max_length'] ?? null, "{$key}: the submission limit is the rendered capacity");
        if (preg_match('/Up to ([\d,]+) characters/', (string) ($step['help_text'] ?? ''), $m) === 1) {
            $this->assertSame($capacity, (int) str_replace(',', '', $m[1]), "{$key}: the help text shows the same number");
        }

        $validator = new QuestionnaireAnswerValidator();
        $validator->validate($step, str_repeat('a', $capacity));
        $this->addToAssertionCount(1);

        $this->expectException(InvalidAnswerException::class);
        $validator->validate($step, str_repeat('a', $capacity + 1));
    }

    /** @return array<string, array{0: string, 1: int}> every text or textarea question whose help text states a limit */
    public static function everyAdvertisedLimit(): array
    {
        $cases = [];
        foreach (PhotoboothWebsiteSetupQuestionnaireV3Seeder::steps() as $step) {
            if (in_array($step['input_type'], ['text', 'textarea'], true) && preg_match('/Up to ([\d,]+) characters/', (string) ($step['help_text'] ?? ''), $m) === 1) {
                $cases[$step['key']] = [$step['key'], (int) str_replace(',', '', $m[1])];
            }
        }

        return $cases;
    }

    /**
     * Whatever a question says about its own length is what the server enforces: no question can advertise a limit it does not apply, so accepted
     * wording can never be cut at generation. (The rendered capacity of each is checked above and in the blueprint's own caps.)
     *
     * @dataProvider everyAdvertisedLimit
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('everyAdvertisedLimit')]
    public function test_every_advertised_question_limit_is_enforced(string $key, int $advertised): void
    {
        $step = collect(PhotoboothWebsiteSetupQuestionnaireV3Seeder::steps())->firstWhere('key', $key);
        $this->assertSame($advertised, $step['max_length'] ?? null, "{$key} advertises {$advertised} characters");

        $validator = new QuestionnaireAnswerValidator();
        $validator->validate($step, str_repeat('a', $advertised));
        $this->addToAssertionCount(1);

        $this->expectException(InvalidAnswerException::class);
        $validator->validate($step, str_repeat('a', $advertised + 1));
    }
}
