<?php

namespace App\Library\GuidedSetup\Discovery;

/** One line of readable text and whether it was a heading (h1-h6 level, 0 for body text). */
final readonly class Block
{
    public function __construct(public string $text, public int $level = 0)
    {
    }

    /** @return list<self> plain text: one block per non-empty line; a short line with no full stop reads as a heading */
    public static function fromText(string $text): array
    {
        $blocks = [];

        foreach (preg_split('/\R/u', $text) ?: [] as $line) {
            $line = trim((string) preg_replace('/\s+/u', ' ', $line));

            if ($line === '') {
                continue;
            }

            $level = 0;

            if (preg_match('/^(#{1,4})\s+(.*)$/', $line, $m) === 1) {
                [$level, $line] = [strlen($m[1]), $m[2]];
            } elseif (mb_strlen($line) <= 60 && preg_match('/[.!,;:]$/', $line) !== 1 && preg_match('/^[\p{Lu}0-9]/u', $line) === 1) {
                $level = 3;
            }

            $blocks[] = new self(mb_substr($line, 0, 600), $level);

            if (count($blocks) >= 1500) {
                break;
            }
        }

        return $blocks;
    }
}
