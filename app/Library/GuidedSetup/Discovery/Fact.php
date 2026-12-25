<?php

namespace App\Library\GuidedSetup\Discovery;

/**
 * One thing found in a source, with how sure we are and the text it was read from. Nothing is a fact about the
 * business until the owner confirms it: it is stored as a suggestion.
 */
final readonly class Fact
{
    public const HIGH = 'high';

    public const MEDIUM = 'medium';

    public const LOW = 'low';

    /** @param array<string, mixed> $value */
    public function __construct(
        public string $field,
        public string $item,
        public array $value,
        public string $confidence,
        public string $evidence,
    ) {
    }

    public static function single(string $field, string $text, string $confidence, ?string $evidence = null): self
    {
        return new self($field, '', ['text' => $text], $confidence, $evidence ?? $text);
    }

    public static function slug(string $text): string
    {
        $slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', mb_strtolower($text)), '-');

        // Non-Latin names would all collapse to "": fall back to a digest so they stay distinct.
        return $slug === '' ? substr(hash('sha256', mb_strtolower($text)), 0, 16) : substr($slug, 0, 80);
    }

    public static function rank(string $confidence): int
    {
        return [self::HIGH => 3, self::MEDIUM => 2, self::LOW => 1][$confidence] ?? 0;
    }
}
