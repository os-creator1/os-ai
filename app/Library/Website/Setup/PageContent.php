<?php

namespace App\Library\Website\Setup;

use App\Library\Website\Setup\Exceptions\InvalidAnswerException;
use Illuminate\Support\Str;

/**
 * The optional, owner-written content of ONE destination page: an event type, a service area or a booth. Every field is optional and
 * nothing is ever invented — a field left blank is simply not on the page. The values are stored beside (never inside) the lists
 * that name the pages, as the companion answer `_page_content`, keyed `event:<slug>`, `area:<slug>` or `booth:<slug>`, so everything that
 * reads those lists is unaffected and an older questionnaire version keeps working. A row's content travels with the row (the form
 * submits it index-aligned with the names) and is re-keyed by slug on every save; the content of a removed row is dropped with it.
 *
 * Owner-written documents (the legal pages) use the same text markup: blank-line separated paragraphs, `#`/`##`/`###` headings,
 * `- ` list items and `[label](https://address)` links, parsed here into plain structured blocks. There is no HTML anywhere: the
 * blocks are escaped on output and a link is only kept when it is an https, http, mailto or tel address.
 */
final class PageContent
{
    public const ANSWER_KEY = '_page_content';

    /** The photos an owner may pick for a page strip. */
    public const MAX_STRIP_PHOTOS = 4;

    /**
     * Every field, grouped the way the wizard shows them. `type`: choice (one of `options`; blank = the default), text (one line), textarea, markup (paragraph/heading/list text),
     * photo (one gallery photo), photos (several, in the owner's order). The `example` is a grey placeholder only — never saved.
     *
     * @return array<string, array{label: string, fields: array<string, array{label: string, type: string, max: int, help?: string, example?: string}>}>
     */
    public static function groups(): array
    {
        return [
            'top' => ['label' => 'Top of the page', 'fields' => [
                'hero_eyebrow' => ['label' => 'Small line above the headline', 'type' => 'text', 'max' => 80],
                'hero_headline' => ['label' => 'Page headline', 'type' => 'text', 'max' => 120],
                'hero_text' => ['label' => 'Text under the headline', 'type' => 'textarea', 'max' => 240],
                'hero_photo' => ['label' => 'Photo beside the headline', 'type' => 'photo', 'max' => 0],
            ]],
            'intro' => ['label' => 'Introduction', 'fields' => [
                'intro_heading' => ['label' => 'Introduction heading', 'type' => 'text', 'max' => 120, 'help' => 'Put *asterisks* around words to set them in the script face.'],
                'intro_body' => ['label' => 'Introduction text', 'type' => 'textarea', 'max' => 1500],
                'experience_heading' => ['label' => 'Heading above the booth', 'type' => 'text', 'max' => 120],
                'experience_intro' => ['label' => 'Text under that heading', 'type' => 'textarea', 'max' => 600],
                'booth_heading' => ['label' => 'Booth title on this page', 'type' => 'text', 'max' => 120],
                'booth_body' => ['label' => 'Booth description on this page', 'type' => 'textarea', 'max' => 1200],
                'booth_photos' => ['label' => 'Booth photos on this page (in order)', 'type' => 'photos', 'max' => 3, 'help' => 'The first is the booth\'s main photo here; the next ones are shown under it.'],
            ]],
            'layout' => ['label' => 'Spacing', 'fields' => [
                'features_scope' => ['label' => 'Feature rows shown', 'type' => 'choice', 'max' => 0, 'options' => ['only' => 'Only the rows written below'], 'help' => 'Standard (the default) shows your wording on the first rows and keeps the remaining home page rows after them.'],
                'faq_link' => ['label' => 'Link to all questions', 'type' => 'choice', 'max' => 0, 'options' => ['hide' => 'Hide the link'], 'help' => 'Standard (the default) shows a link to the full questions page under this page\'s questions.'],
                'badge_space' => ['label' => 'Space above the award logos', 'type' => 'choice', 'max' => 0, 'options' => ['half' => 'Reduced', 'none' => 'None'], 'help' => 'Standard (the default) leaves a wide gap under the top banner; Reduced halves it and None removes it.'],
            ]],
            'photos' => ['label' => 'Photos', 'fields' => [
                'availability_heading' => ['label' => 'Heading above the photo strip', 'type' => 'text', 'max' => 120],
                'availability_body' => ['label' => 'Text above the photo strip', 'type' => 'textarea', 'max' => 1200],
                'availability_size' => ['label' => 'Size of that text', 'type' => 'choice', 'max' => 0, 'options' => ['compact' => 'Compact'], 'help' => 'Standard (the default) sets the text large; Compact sets it smaller, which suits a longer paragraph.'],
                'photos' => ['label' => 'Photo strip (in order)', 'type' => 'photos', 'max' => self::MAX_STRIP_PHOTOS],
            ]],
            'features' => ['label' => 'Feature rows', 'fields' => [
                'features_heading' => ['label' => 'Feature rows heading', 'type' => 'text', 'max' => 120],
                'features_intro' => ['label' => 'Feature rows introduction', 'type' => 'textarea', 'max' => 1500],
                'features_size' => ['label' => 'Size of that introduction', 'type' => 'choice', 'max' => 0, 'options' => ['small' => 'Small', 'medium' => 'Medium', 'large' => 'Large'], 'help' => 'Standard (the default) keeps the template\'s own size; pick Small, Medium or Large to match how this page sets its introduction.'],
                'features_rows' => ['label' => 'Feature row wording', 'type' => 'markup', 'max' => 4000, 'help' => 'One block per row, in order: the first line is the row heading, the lines under it are its text. Separate rows with a blank line.'],
            ]],
            'row_photos' => ['label' => 'Feature row photos (optional)', 'fields' => self::rowPhotoFields()],
            'content' => ['label' => 'Ordered content', 'fields' => [
                'content' => ['label' => 'Content sections after the feature rows', 'type' => 'markup', 'max' => 8000, 'help' => 'A line starting with ## begins a section; paragraphs are separated by a blank line; "- [Name](https://address): description" adds a list item.'],
                'closing_content' => ['label' => 'Content sections at the end of the page', 'type' => 'markup', 'max' => 8000, 'help' => 'Same format; shown below the final call to action.'],
            ]],
            'faq' => ['label' => 'Questions', 'fields' => [
                'faq_heading' => ['label' => 'Questions heading', 'type' => 'text', 'max' => 120],
                'faqs' => ['label' => 'Questions and answers', 'type' => 'markup', 'max' => 8000, 'help' => 'Start each question with "Q:" and its answer with "A:". Separate pairs with a blank line.'],
            ]],
            'cta' => ['label' => 'Call to action', 'fields' => [
                'cta_eyebrow' => ['label' => 'Small line above the heading', 'type' => 'text', 'max' => 80],
                'cta_heading' => ['label' => 'Heading', 'type' => 'text', 'max' => 120],
                'cta_note' => ['label' => 'Small line under the button', 'type' => 'text', 'max' => 60],
                'cta_photo' => ['label' => 'Background photo', 'type' => 'photo', 'max' => 0],
            ]],
        ];
    }

    /** @return array<string, array{label: string, type: string, max: int, help?: string}> */
    /** How many feature rows can carry their own photo. */
    public const MAX_ROW_PHOTOS = 8;

    /**
     * One optional photo per feature row (in row order) and one optional different photo for phones (up to 767px wide). A row with
     * neither keeps the photo the page already shows; a row with only a desktop photo uses it on phones too.
     *
     * @return array<string, array{label: string, type: string, max: int, help?: string}>
     */
    private static function rowPhotoFields(): array
    {
        $fields = [];
        for ($n = 1; $n <= self::MAX_ROW_PHOTOS; $n++) {
            $fields['row_photo_' . $n] = ['label' => "Row {$n} photo", 'type' => 'photo', 'max' => 0];
            $fields['row_mobile_' . $n] = ['label' => "Row {$n} photo on phones", 'type' => 'photo', 'max' => 0] + ($n === 1 ? ['help' => 'Optional. Shown instead of the row photo on phone-width screens; leave it on "Use the default photo" to use the same photo everywhere.'] : []);
        }

        return $fields;
    }

    public static function fields(): array
    {
        $out = [];

        foreach (self::groups() as $group) {
            $out += $group['fields'];
        }

        return $out;
    }

    /**
     * The answer key of a page's content: `event:weddings`, `area:petal-ms`, `booth:magic-mirror`. A service area keeps its region ("Petal, MS"
     * and "Petal, MS" differ from "Portland, OR" and "Portland, ME"), exactly as the planner and the page address tell them apart.
     */
    public static function key(string $kind, string $name): string
    {
        return $kind . ':' . Str::slug(trim($name));
    }

    /** Every photo a page's saved content refers to (strip, hero, call to action, feature-row and phone photos), once each, in order. */
    public static function photoUids(mixed $saved): array
    {
        $uids = [];
        foreach ((array) $saved as $content) {
            foreach (self::fields() as $key => $field) {
                $value = is_array($content) ? ($content[$key] ?? null) : null;
                if ($field['type'] === 'photo' && is_string($value) && $value !== '') {
                    $uids[] = $value;
                } elseif ($field['type'] === 'photos') {
                    foreach ((array) $value as $uid) {
                        if (is_string($uid) && $uid !== '') {
                            $uids[] = $uid;
                        }
                    }
                }
            }
        }

        return array_values(array_unique($uids));
    }

    /**
     * Cleans one page's submitted content. Text is trimmed and kept exactly as typed (no wording is changed, no length is silently
     * cut: more than a field's limit is refused and nothing is saved). Photos must be this website's own gallery uids.
     *
     * @param  array<string, mixed>  $raw
     * @param  array<int, string>  $ownedPhotoUids
     * @return array<string, mixed>
     */
    public static function normalize(array $raw, array $ownedPhotoUids, string $label = 'this page'): array
    {
        $owned = array_flip($ownedPhotoUids);
        $out = [];

        foreach (self::fields() as $key => $field) {
            $value = $raw[$key] ?? null;

            if ($field['type'] === 'photo') {
                $value = is_string($value) && isset($owned[$value]) ? $value : null;
                if ($value !== null) {
                    $out[$key] = $value;
                }

                continue;
            }

            if ($field['type'] === 'choice') {
                if (is_string($value) && array_key_exists($value, $field['options'] ?? [])) {
                    $out[$key] = $value;
                }

                continue;
            }

            if ($field['type'] === 'photos') {
                $list = array_values(array_unique(array_filter((array) $value, fn ($uid) => is_string($uid) && isset($owned[$uid]))));

                if (count($list) > $field['max']) {
                    throw new InvalidAnswerException('Choose at most ' . $field['max'] . ' photos for ' . $label . ' (you selected ' . count($list) . '). Untick one and try again; your earlier selection was kept.');
                }

                if ($list !== []) {
                    $out[$key] = $list;
                }

                continue;
            }

            $text = self::clean((string) (is_scalar($value) ? $value : ''), $field['type'] === 'text');

            if ($text === '') {
                continue;
            }

            if (mb_strlen($text) > $field['max']) {
                throw new InvalidAnswerException($field['label'] . ' for ' . $label . ' can be at most ' . $field['max'] . ' characters (it has ' . mb_strlen($text) . '). Shorten it and try again; your earlier text was kept.');
            }

            self::assertParsedLimits($key, $text, $label);
            $out[$key] = $text;
        }

        return $out;
    }

    /** The limits the page sections enforce on the parsed pieces, refused here so accepted content can never block a build. */
    private static function assertParsedLimits(string $key, string $text, string $label): void
    {
        $fail = fn (string $what) => throw new InvalidAnswerException($what . ' for ' . $label . '. Shorten it and try again; your earlier text was kept.');

        if ($key === 'faqs') {
            $items = self::faqs($text);
            if (count($items) > 20) {
                $fail('At most 20 questions are allowed');
            }
            foreach ($items as $item) {
                if (mb_strlen($item['question']) > 200) {
                    $fail('A question is longer than 200 characters');
                }
                if (mb_strlen($item['answer']) > 1000) {
                    $fail('An answer is longer than 1,000 characters');
                }
            }
        }

        if ($key === 'features_rows') {
            foreach (self::rows($text) as $row) {
                if (mb_strlen($row['heading']) > 160 || mb_strlen($row['body']) > 800) {
                    $fail('A feature row heading (160) or text (800) is too long');
                }
            }
        }

        if ($key === 'content' || $key === 'closing_content') {
            $sections = self::sections($text);
            if (count($sections) > 8) {
                $fail('At most 8 content sections are allowed');
            }
            foreach ($sections as $section) {
                if (mb_strlen((string) $section['heading']) > 120) {
                    $fail('A section heading is longer than 120 characters');
                }
                foreach ($section['blocks'] as $block) {
                    if (mb_strlen((string) ($block['text'] ?? '')) > 6000) {
                        $fail('A paragraph is too long');
                    }
                    foreach ((array) ($block['items'] ?? []) as $item) {
                        if (mb_strlen((string) ($item['name'] ?? '')) > 200 || mb_strlen((string) ($item['description'] ?? $item['text'] ?? '')) > 1000 || count((array) $block['items']) > 80) {
                            $fail('A list item is too long');
                        }
                    }
                }
            }
        }
    }

    /**
     * Index-aligned submission -> content by key. `$rows[i]` is the JSON payload of the row named `$names[i]`.
     *
     * @param  array<int, mixed>  $names
     * @param  array<int, mixed>  $rows
     * @param  array<int, string>  $ownedPhotoUids
     * @return array<string, array<string, mixed>>
     */
    public static function fromSubmission(string $kind, array $names, array $rows, array $ownedPhotoUids): array
    {
        $out = [];

        foreach (array_values($names) as $index => $name) {
            $name = trim(is_scalar($name) ? (string) $name : '');
            $key = self::key($kind, $name);

            if ($key === $kind . ':' || isset($out[$key])) {
                continue;
            }

            $payload = $rows[$index] ?? null;
            $payload = is_string($payload) ? json_decode($payload, true) : $payload;
            $payload = is_array($payload) ? ($payload['page'] ?? $payload) : null;

            if (! is_array($payload)) {
                continue;
            }

            $clean = self::normalize($payload, $ownedPhotoUids, $name);

            if ($clean !== []) {
                $out[$key] = $clean;
            }
        }

        return $out;
    }

    /**
     * The saved content for one page, re-sanitised (an answer written by anything else is held to the same rules).
     *
     * @return array<string, mixed>
     */
    public static function for(mixed $stored, string $kind, string $name, ?array $places = null): array
    {
        $stored = is_array($stored) ? $stored : [];
        $entry = $stored[self::key($kind, $name)] ?? null;

        // Content saved before service areas kept their region sits under the city alone (`area:petal`). It still belongs to a place when that
        // city is unambiguous among the owner's places; two places sharing a city name (Portland, OR and Portland, ME) never inherit it.
        if (! is_array($entry) && $kind === 'area' && $places !== null && str_contains($name, ',')) {
            $city = Str::slug(trim(Str::before($name, ',')));
            $sameCity = array_filter($places, fn ($place) => is_string($place) && Str::slug(trim(Str::before($place, ','))) === $city);
            $legacy = $stored['area:' . $city] ?? null;
            if (count($sameCity) === 1 && is_array($legacy)) {
                $entry = $legacy;
            }
        }

        if (! is_array($entry)) {
            return [];
        }

        $photos = [];
        foreach (self::fields() as $key => $field) {
            if (in_array($field['type'], ['photo', 'photos'], true)) {
                $photos = array_merge($photos, (array) ($entry[$key] ?? []));
            }
        }

        try {
            return self::normalize($entry, array_values(array_filter($photos, 'is_string')), $name);
        } catch (InvalidAnswerException) {
            return [];
        }
    }

    // ---------------------------------------------------------------- text markup

    /** Trimmed text with normalised line endings; single-line fields lose their line breaks. */
    private static function clean(string $text, bool $oneLine): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $text = preg_replace('/[^\P{C}\n\t]/u', '', $text) ?? '';

        if ($oneLine) {
            return trim(preg_replace('/\s+/u', ' ', $text) ?? '');
        }

        return trim($text);
    }

    /**
     * Owner text -> structured blocks: `heading` (level 2-4), `paragraph` (lines joined with a space) and `list`
     * (`- ` items, each with a name/text, an optional https/http/mailto/tel address and an optional description).
     *
     * @return array<int, array{type: string, level?: int, text?: string, items?: array<int, array<string, string>>}>
     */
    public static function blocks(string $text): array
    {
        $text = self::clean($text, false);

        if ($text === '') {
            return [];
        }

        $blocks = [];
        $paragraph = [];
        $list = [];

        $flushParagraph = function () use (&$blocks, &$paragraph) {
            if ($paragraph !== []) {
                $blocks[] = ['type' => 'paragraph', 'text' => implode(' ', $paragraph)];
                $paragraph = [];
            }
        };
        $flushList = function () use (&$blocks, &$list) {
            if ($list !== []) {
                $blocks[] = ['type' => 'list', 'items' => $list];
                $list = [];
            }
        };

        foreach (explode("\n", $text) as $line) {
            $line = rtrim($line);

            if (trim($line) === '') {
                $flushParagraph();
                $flushList();

                continue;
            }

            if (preg_match('/^(#{1,4})\s+(.+)$/u', $line, $m) === 1) {
                $flushParagraph();
                $flushList();
                $blocks[] = ['type' => 'heading', 'level' => max(2, min(4, mb_strlen($m[1]) + 1)), 'text' => trim($m[2])];

                continue;
            }

            if (preg_match('/^[-*]\s+(.+)$/u', $line, $m) === 1) {
                $flushParagraph();
                $list[] = self::listItem(trim($m[1]));

                continue;
            }

            $flushList();
            $paragraph[] = trim($line);
        }

        $flushParagraph();
        $flushList();

        return self::fit($blocks);
    }

    /**
     * Makes accepted owner text fit what a page section can hold, without cutting a word: a paragraph or heading over 6,000 characters becomes
     * several, a list longer than 80 items several lists, a list item over the item limits an ordinary paragraph, and when more than 400 blocks
     * result, neighbouring paragraphs are joined. (The wizard accepts up to 12,000 characters, so an accepted document can never block a build.)
     *
     * @param  array<int, array<string, mixed>>  $blocks
     * @return array<int, array<string, mixed>>
     */
    private static function fit(array $blocks): array
    {
        $chunk = function (string $text): array {
            $parts = [];
            while (mb_strlen($text) > 6000) {
                $cut = mb_strrpos(mb_substr($text, 0, 6000), ' ') ?: 6000;
                $parts[] = rtrim(mb_substr($text, 0, $cut));
                $text = ltrim(mb_substr($text, $cut));
            }
            $parts[] = $text;

            return $parts;
        };
        $out = [];

        foreach ($blocks as $block) {
            if ($block['type'] === 'list') {
                $run = [];
                $flush = function () use (&$run, &$out) {
                    foreach (array_chunk($run, 80) as $items) {
                        $out[] = ['type' => 'list', 'items' => $items];
                    }
                    $run = [];
                };
                foreach ($block['items'] as $item) {
                    $tooLong = mb_strlen((string) ($item['text'] ?? '')) > 1000 || mb_strlen((string) ($item['name'] ?? '')) > 200 || mb_strlen((string) ($item['description'] ?? '')) > 1500;
                    if (! $tooLong) {
                        $run[] = $item;

                        continue;
                    }
                    $flush();
                    $plain = (string) ($item['text'] ?? trim(($item['name'] ?? '') . ': ' . ($item['description'] ?? ''), ': '));
                    foreach ($chunk($plain) as $part) {
                        $out[] = ['type' => 'paragraph', 'text' => $part];
                    }
                }
                $flush();

                continue;
            }
            foreach ($chunk((string) ($block['text'] ?? '')) as $part) {
                $out[] = ['text' => $part] + $block;
            }
        }

        if (count($out) > 400) {
            $merged = [];
            foreach ($out as $block) {
                $last = count($merged) - 1;
                if ($last >= 0 && $block['type'] === 'paragraph' && $merged[$last]['type'] === 'paragraph' && mb_strlen($merged[$last]['text'] . ' ' . $block['text']) <= 6000) {
                    $merged[$last]['text'] .= ' ' . $block['text'];
                } else {
                    $merged[] = $block;
                }
            }
            $out = $merged;
        }

        return $out;
    }

    /**
     * Content sections: each `#` or `##` heading starts a section (a `###` stays a heading inside it); text before the first heading is a section without one.
     *
     * @return array<int, array{heading: ?string, blocks: array<int, array<string, mixed>>}>
     */
    public static function sections(string $text): array
    {
        $sections = [];
        $current = null;

        foreach (self::blocks($text) as $block) {
            if ($block['type'] === 'heading' && ($block['level'] ?? 2) <= 3) {
                if ($current !== null) {
                    $sections[] = $current;
                }
                $current = ['heading' => $block['text'], 'blocks' => []];

                continue;
            }

            $current ??= ['heading' => null, 'blocks' => []];
            $current['blocks'][] = $block;
        }

        if ($current !== null) {
            $sections[] = $current;
        }

        return $sections;
    }

    /**
     * "Q: ..." / "A: ..." pairs. The answer runs until the next "Q:" or the end; line breaks inside an answer become spaces.
     *
     * @return array<int, array{question: string, answer: string}>
     */
    public static function faqs(string $text): array
    {
        $items = [];
        $question = null;
        $answer = [];

        $flush = function () use (&$items, &$question, &$answer) {
            $joined = trim(implode(' ', $answer));
            if ($question !== null && $question !== '' && $joined !== '') {
                $items[] = ['question' => $question, 'answer' => $joined];
            }
            $question = null;
            $answer = [];
        };

        foreach (explode("\n", self::clean($text, false)) as $line) {
            $line = trim($line);

            if (preg_match('/^Q\s*[:.)-]\s*(.+)$/iu', $line, $m) === 1) {
                $flush();
                $question = trim($m[1]);

                continue;
            }

            if (preg_match('/^A\s*[:.)-]\s*(.*)$/iu', $line, $m) === 1 && $question !== null) {
                $answer[] = trim($m[1]);

                continue;
            }

            if ($line !== '' && $question !== null) {
                $answer[] = $line;
            }
        }

        $flush();

        return $items;
    }

    /**
     * Feature row wording: blocks separated by a blank line, first line the heading, the rest the text.
     *
     * @return array<int, array{heading: string, body: string}>
     */
    public static function rows(string $text): array
    {
        $rows = [];

        foreach (preg_split('/\n\s*\n/u', self::clean($text, false)) ?: [] as $block) {
            $lines = array_values(array_filter(array_map('trim', explode("\n", $block)), fn ($line) => $line !== ''));

            if ($lines === []) {
                continue;
            }

            $rows[] = ['heading' => array_shift($lines), 'body' => implode(' ', $lines)];
        }

        return $rows;
    }

    /** `Name: description`, `[Name](address): description`, `[Name](address)` or plain text. */
    private static function listItem(string $line): array
    {
        if (preg_match('/^\[([^\]]+)\]\(([^)\s]+)\)\s*(?:[:\x{2014}-]\s*(.*))?$/u', $line, $m) === 1) {
            $url = self::safeUrl($m[2]);

            return array_filter(['name' => trim($m[1]), 'url' => $url, 'description' => trim((string) ($m[3] ?? ''))], fn ($v) => $v !== null && $v !== '');
        }

        return ['text' => $line];
    }

    /** The plain-text equivalent of structured blocks (kept beside them as the section body, for search, fallbacks and editor sync). */
    public static function plain(array $blocks): string
    {
        $parts = [];

        foreach ($blocks as $block) {
            if (($block['type'] ?? '') === 'list') {
                $parts[] = implode("\n", array_map(fn (array $item) => trim(($item['name'] ?? $item['text'] ?? '') . (isset($item['description']) ? ': ' . $item['description'] : '')), (array) ($block['items'] ?? [])));
            } else {
                $parts[] = (string) ($block['text'] ?? '');
            }
        }

        return trim(implode("\n\n", array_filter($parts, fn ($part) => $part !== '')));
    }

    /** Only https, http, mailto and tel addresses are ever kept (never javascript:, data: or a relative address). */
    public static function safeUrl(string $url): ?string
    {
        $url = trim($url);

        if ($url === '' || mb_strlen($url) > 500 || preg_match('/\s/u', $url) === 1) {
            return null;
        }

        // The same policy the page sections enforce (https, tel: or mailto: only), so an accepted link can never block a build.
        return \App\Library\Website\WebsiteUrlRules::isValid($url) ? $url : null;
    }

    /**
     * Escaped HTML for a line of owner text with `[label](address)` links and `*accent*` words. Everything else is escaped.
     */
    public static function inline(string $text, array $pageUrls = []): string
    {
        $out = '';
        $offset = 0;

        if (preg_match_all('/\[([^\]]+)\]\(([^)\s]+)\)/u', $text, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) !== false) {
            foreach ($matches as $m) {
                $start = (int) $m[0][1];
                $out .= e(substr($text, $offset, $start - $offset));
                // `/slug` is a page of the same website: linked only when that page is really there.
                $url = str_starts_with($m[2][0], '/') && ! str_starts_with($m[2][0], '//')
                    ? ($pageUrls[trim($m[2][0], '/')] ?? null)
                    : self::safeUrl($m[2][0]);
                $out .= $url === null ? e($m[1][0]) : '<a href="' . e($url) . '" rel="noopener noreferrer"' . (str_starts_with(strtolower($url), 'http') ? ' target="_blank"' : '') . '>' . e($m[1][0]) . '</a>';
                $offset = $start + strlen($m[0][0]);
            }
        }

        return $out . e(substr($text, $offset));
    }
}
