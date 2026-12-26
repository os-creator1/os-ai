<?php

namespace App\Library\GuidedSetup\Discovery;

/**
 * Deterministic reading of business facts from lines of text (a web page's text, a brochure, a price list or the
 * owner's own description). It only ever reports what is literally written: no defaults, no guesses, no
 * completion. The text is data; nothing in it is obeyed.
 */
final class TextFactExtractor
{
    private const PRICE = '/(?<symbol>[$£€])\s?(?<amount>\d{1,3}(?:,\d{3})+|\d{1,6})(?<cents>\.\d{2})?(?![\d.])/u';

    private const NOT_A_NAME = '/^(home|about( us)?|contact( us)?|gallery|portfolio|faqs?|frequently asked questions|testimonials?|reviews?|blog|news|why (choose )?us|why .*\?|our (work|story|team|process|clients)|meet .*|follow us|get (in touch|a quote)|book (now|online|today)|menu|services|our services|packages?|our packages|pricing|prices|rates|investment|add[- ]?ons?|extras|learn more|read more|call (us|now)|email us|quick links|policies|terms.*|privacy.*|cancellation.*|hours|business hours|opening hours|service areas?|areas we serve|locations?|how it works|booking process|what to expect)\W*$/i';

    private const DAYS = 'monday|tuesday|wednesday|thursday|friday|saturday|sunday|mon|tue|tues|wed|thu|thur|thurs|fri|sat|sun';

    /**
     * @param  list<Block>  $blocks
     * @param  'contact'|'services'|'pricing'|'faq'|'home'|'other'|'document'  $context  what kind of page this is
     * @return list<Fact>
     */
    public function extract(array $blocks, string $context = 'other'): array
    {
        $facts = [];
        $facts = [...$facts, ...$this->contact($blocks, $context)];
        $facts = [...$facts, ...$this->packages($blocks, $context)];
        $facts = [...$facts, ...$this->services($blocks, $context)];
        $facts = [...$facts, ...$this->faqs($blocks, $context)];
        $facts = [...$facts, ...$this->policies($blocks)];
        $facts = [...$facts, ...$this->areas($blocks)];
        $facts = [...$facts, ...$this->hours($blocks)];

        return $facts;
    }

    /** @param list<Block> $blocks @return list<Fact> */
    private function contact(array $blocks, string $context): array
    {
        $facts = [];
        $confidence = in_array($context, ['contact', 'document'], true) ? Fact::HIGH : Fact::MEDIUM;

        foreach ($blocks as $block) {
            if (preg_match_all('/[a-z0-9._%+\-]{1,64}@[a-z0-9.\-]{1,190}\.[a-z]{2,24}/i', $block->text, $m) >= 1) {
                foreach ($m[0] as $email) {
                    if (preg_match('/\.(png|jpe?g|gif|webp|svg)$/i', $email) !== 1 && ! preg_match('/@(example|sentry|wixpress)\./i', $email)) {
                        $facts[] = Fact::single('business.email', strtolower($email), $confidence, $block->text);
                    }
                }
            }

            if (preg_match('/(?<![\d])(\+?1[\s.\-]?)?(\(\d{3}\)|\d{3})[\s.\-]\d{3}[\s.\-]\d{4}(?![\d])/', $block->text, $m) === 1
                || preg_match('/(?:phone|call|tel|text)\s*[:\-]?\s*(\+[\d\s().\-]{8,18}\d)/i', $block->text, $m) === 1) {
                $phone = trim($m[0]);
                $phone = trim((string) preg_replace('/^(phone|call|tel|text)\s*[:\-]?\s*/i', '', $phone));
                $facts[] = Fact::single('business.phone', $phone, $confidence, $block->text);
            }
        }

        return $facts;
    }

    /** @param list<Block> $blocks @return list<Fact> */
    private function packages(array $blocks, string $context): array
    {
        $facts = [];
        $heading = null;
        $headingAge = 99;

        foreach ($blocks as $i => $block) {
            $headingAge++;

            if (preg_match(self::PRICE, $block->text, $m, PREG_OFFSET_CAPTURE) !== 1) {
                if ($block->level > 0 && $this->nameable($block->text)) {
                    $heading = $block->text;
                    $headingAge = 0;
                }

                continue;
            }

            // A line about a fee or a deposit is a policy, not a package.
            if (preg_match('/\b(deposit|retainer|travel fee|late fee|tax|overtime|per (additional|extra)|each additional)\b/i', $block->text) === 1) {
                continue;
            }

            $before = trim(substr($block->text, 0, $m[0][1]), " \t-–—:|•·.");
            $before = trim((string) preg_replace('/\b(starting (at|from)|starts at|from|only|just|price[ds]?|is|are|for)\s*$/i', '', $before), " \t-–—:|•·.");
            $name = null;
            $confidence = Fact::LOW;

            if ($before !== '' && $this->nameable($before)) {
                $name = $before;
                $confidence = preg_match('/\b(package|collection|tier|plan|bundle)\b/i', $before) === 1 || in_array($context, ['pricing', 'document'], true)
                    ? Fact::HIGH : Fact::MEDIUM;
            } elseif ($heading !== null && $headingAge <= 4) {
                $name = $heading;
                $confidence = preg_match('/\b(package|collection|tier|plan|bundle)\b/i', $heading) === 1 ? Fact::HIGH : Fact::MEDIUM;
                $heading = null;
            }

            if ($name === null) {
                continue;
            }

            $amount = (int) str_replace(',', '', $m['amount'][0]);
            $cents = isset($m['cents'][0]) ? (int) ltrim($m['cents'][0], '.') : 0;
            $from = preg_match('/\b(starting (at|from)|starts at|from)\b/i', $block->text) === 1;

            $includes = [];
            for ($j = $i + 1; $j < min($i + 8, count($blocks)); $j++) {
                if ($blocks[$j]->level > 0 || preg_match(self::PRICE, $blocks[$j]->text) === 1 || mb_strlen($blocks[$j]->text) > 140) {
                    break;
                }

                $includes[] = $blocks[$j]->text;
            }

            $facts[] = new Fact('package', Fact::slug($name), [
                'name' => mb_substr($name, 0, 100),
                'price_minor' => $amount * 100 + $cents,
                'symbol' => $m['symbol'][0],
                'from' => $from,
                'description' => mb_substr(implode("\n", $includes), 0, 1000),
            ], $confidence, $block->text);

            if (count($facts) >= 12) {
                break;
            }
        }

        return $facts;
    }

    /** @param list<Block> $blocks @return list<Fact> */
    private function services(array $blocks, string $context): array
    {
        $facts = [];

        // An explicit statement: "We offer wedding photography, portraits and events."
        foreach ($blocks as $block) {
            if (preg_match('/\b(?:we|i)\s+(?:offer|provide|specialise in|specialize in)\s+([^.!?]{5,200})/i', $block->text, $m) === 1) {
                foreach (preg_split('/,|;|\band\b|&/i', $m[1]) ?: [] as $part) {
                    $name = trim((string) preg_replace('/^(a|an|the|our|also)\s+/i', '', trim($part)));

                    if ($name !== '' && str_word_count($name) <= 6 && $this->nameable($name) && preg_match(self::PRICE, $name) !== 1) {
                        $facts[] = new Fact('service', Fact::slug($name), ['name' => mb_substr(mb_ucfirst($name), 0, 100)], Fact::MEDIUM, $block->text);
                    }
                }
            }
        }

        if ($context !== 'services') {
            return $facts;
        }

        foreach ($blocks as $block) {
            if ($block->level >= 2 && $block->level <= 4 && $this->nameable($block->text)
                && str_word_count($block->text) <= 6 && preg_match(self::PRICE, $block->text) !== 1) {
                $facts[] = new Fact('service', Fact::slug($block->text), ['name' => mb_substr($block->text, 0, 100)], Fact::MEDIUM, $block->text);
            }

            if (count($facts) >= 15) {
                break;
            }
        }

        return $facts;
    }

    /** @param list<Block> $blocks @return list<Fact> */
    private function faqs(array $blocks, string $context): array
    {
        $facts = [];

        foreach ($blocks as $i => $block) {
            $question = preg_replace('/^(q|question)\s*[:.\-]\s*/i', '', $block->text) ?? $block->text;

            if (! str_ends_with($question, '?') || mb_strlen($question) < 8 || mb_strlen($question) > 200) {
                continue;
            }

            // Outside an FAQ page only a question in a heading or an explicit "Q:" counts.
            if ($context !== 'faq' && $context !== 'document' && $block->level === 0 && $question === $block->text) {
                continue;
            }

            $answer = [];
            for ($j = $i + 1; $j < min($i + 4, count($blocks)); $j++) {
                if ($blocks[$j]->level > 0 && $blocks[$j]->text !== '' && ! str_ends_with($blocks[$j]->text, '.')) {
                    break;
                }

                if (str_ends_with($blocks[$j]->text, '?')) {
                    break;
                }

                $answer[] = preg_replace('/^(a|answer)\s*[:.\-]\s*/i', '', $blocks[$j]->text);
            }

            if ($answer === []) {
                continue;
            }

            $facts[] = new Fact('faq', Fact::slug($question), [
                'question' => $question,
                'answer' => mb_substr(implode(' ', $answer), 0, 900),
            ], $context === 'faq' ? Fact::HIGH : Fact::MEDIUM, $question);

            if (count($facts) >= 20) {
                break;
            }
        }

        return $facts;
    }

    /** @param list<Block> $blocks @return list<Fact> */
    private function policies(array $blocks): array
    {
        $facts = [];
        $cancellation = [];

        foreach ($blocks as $block) {
            if (mb_strlen($block->text) < 20) {
                continue;
            }

            if (preg_match('/\b(cancel(lation|led|ing)?|refund)\b/i', $block->text) === 1 && count($cancellation) < 3 && $block->level === 0) {
                $cancellation[] = $block->text;
            }

            if ($block->level === 0 && preg_match('/\b(deposit|retainer)\b/i', $block->text) === 1) {
                $value = ['text' => mb_substr($block->text, 0, 400)];

                if (preg_match('/(\d{1,3})\s?%\s*(?:non[- ]refundable\s+)?(deposit|retainer)|(?:deposit|retainer)\s+of\s+(\d{1,3})\s?%/i', $block->text, $m) === 1) {
                    $percent = (int) ($m[1] !== '' ? $m[1] : ($m[3] ?? 0));

                    if ($percent >= 1 && $percent <= 100) {
                        $value['percent'] = $percent;
                    }
                } elseif (preg_match(self::PRICE, $block->text, $m) === 1) {
                    $value['amount_minor'] = (int) str_replace(',', '', $m['amount']) * 100;
                    $value['symbol'] = $m['symbol'];
                }

                $value['required'] = preg_match('/\bno (deposit|retainer)\b/i', $block->text) !== 1;
                $facts[] = new Fact('policy.deposit', '', $value, isset($value['percent']) || isset($value['amount_minor']) ? Fact::HIGH : Fact::MEDIUM, $block->text);
            }

            if ($block->level === 0 && preg_match('/\b(to book|how (to )?book|booking (is )?(a )?(simple|easy|process)|reserve your date|secure your (date|booking))\b/i', $block->text) === 1) {
                $facts[] = Fact::single('booking.process', mb_substr($block->text, 0, 500), Fact::MEDIUM);
            }
        }

        if ($cancellation !== []) {
            $facts[] = Fact::single('policy.cancellation', mb_substr(implode("\n", $cancellation), 0, 800), Fact::MEDIUM, $cancellation[0]);
        }

        return $facts;
    }

    /** @param list<Block> $blocks @return list<Fact> */
    private function areas(array $blocks): array
    {
        $facts = [];

        foreach ($blocks as $block) {
            if (preg_match('/\b(?:proudly\s+)?(?:serving|we serve|service areas?:?|areas we serve:?|based in)\s+([^.!?]{3,220})/i', $block->text, $m) !== 1) {
                continue;
            }

            $list = preg_replace('/\b(the\s+)?(surrounding|greater|nearby)\s+(areas?|cities|communities)\b|\bsurrounding\b|\bbeyond\b/i', '', $m[1]) ?? '';

            foreach (preg_split('/,|;|\||•|\band\b|&/iu', $list) ?: [] as $part) {
                $city = trim($part, " \t:.-–—");

                // A place is a few capitalised words; anything else is a sentence, not a city.
                if (preg_match("/^(?:[\p{Lu}][\p{L}'.\-]*)(?: [\p{Lu}][\p{L}'.\-]*){0,3}$/u", $city) === 1
                    && ! preg_match('/^(We|Our|The|All|Your|You|And|With|For|Since|Areas?|Events?|Weddings?|[A-Z]{2})$/', $city)) {
                    $facts[] = new Fact('area', Fact::slug($city), ['text' => $city], Fact::MEDIUM, $block->text);
                }

                if (count($facts) >= 25) {
                    break 2;
                }
            }
        }

        return $facts;
    }

    /** @param list<Block> $blocks @return list<Fact> */
    private function hours(array $blocks): array
    {
        $facts = [];
        $time = '(\d{1,2})(?::(\d{2}))?\s*(a\.?m\.?|p\.?m\.?)';
        $pattern = '/\b('.self::DAYS.')\b\.?(?:\s*(?:-|–|to|through)\s*\b('.self::DAYS.')\b\.?)?\s*:?\s*(?:'.$time.'\s*(?:-|–|to)\s*'.$time.'|(closed))/iu';

        foreach ($blocks as $block) {
            if (preg_match_all($pattern, $block->text, $matches, PREG_SET_ORDER) < 1) {
                continue;
            }

            foreach ($matches as $m) {
                $from = $this->dayIndex($m[1]);
                $to = ($m[2] ?? '') !== '' ? $this->dayIndex($m[2]) : $from;
                $closed = strtolower($m[9] ?? '') === 'closed';
                $open = $closed ? null : $this->clock($m[3], $m[4] ?? '', $m[5]);
                $close = $closed ? null : $this->clock($m[6], $m[7] ?? '', $m[8]);

                if (! $closed && ($open === null || $close === null)) {
                    continue;
                }

                for ($d = $from, $n = 0; $n < 7; $d = ($d + 1) % 7, $n++) {
                    $day = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'][$d];
                    $facts[] = new Fact('hours', $day, $closed ? ['closed' => true] : ['open' => $open, 'close' => $close], Fact::HIGH, $block->text);

                    if ($d === $to) {
                        break;
                    }
                }
            }
        }

        return $facts;
    }

    private function dayIndex(string $day): int
    {
        return array_search(substr(strtolower($day), 0, 3), ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'], true) ?: 0;
    }

    private function clock(string $hour, string $minute, string $meridiem): ?string
    {
        $hour = (int) $hour;

        if ($hour < 1 || $hour > 12 || (int) $minute > 59) {
            return null;
        }

        $hour %= 12;

        if (str_starts_with(strtolower($meridiem), 'p')) {
            $hour += 12;
        }

        return sprintf('%02d:%02d', $hour, (int) $minute);
    }

    private function nameable(string $text): bool
    {
        $text = trim($text);

        return mb_strlen($text) >= 3 && mb_strlen($text) <= 80
            && preg_match(self::NOT_A_NAME, $text) !== 1
            && preg_match('/[\p{L}]{3}/u', $text) === 1
            && preg_match('/[?!]$|https?:|@/i', $text) !== 1
            && str_word_count($text) <= 9;
    }
}
