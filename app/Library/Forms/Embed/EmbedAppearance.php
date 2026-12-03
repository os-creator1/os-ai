<?php

namespace App\Library\Forms\Embed;

/**
 * How a public form looks INSIDE an owner's external iframe. A small closed value, never free CSS: a mode, one exact
 * #rrggbb colour (solid only), a text tone and a control tone chosen independently, and whether the repeated title and
 * description are hidden. Re-normalised on every read so a hand-edited row can never inject anything into a stylesheet.
 *
 *   current      the form exactly as it looks on its own link (card on the page background)
 *   transparent  no page fill, card, shadow or border: the host page shows through
 *   solid        the owner's exact colour, edge to edge, no card
 *
 * "Light" text/controls are for dark hosts and vice versa (the tone describes the ink, not the background).
 */
final class EmbedAppearance
{
    public const MODES = ['current', 'transparent', 'solid'];

    public const TONES = ['light', 'dark'];

    private function __construct(
        public readonly string $mode,
        public readonly string $background,
        public readonly string $text,
        public readonly string $controls,
        public readonly bool $hideHeader,
    ) {
    }

    /** @param  mixed  $stored  the persisted array (or anything else, which becomes the default) */
    public static function from(mixed $stored): self
    {
        $stored = is_array($stored) ? $stored : [];
        $mode = in_array($stored['mode'] ?? null, self::MODES, true) ? $stored['mode'] : 'current';
        $background = is_string($stored['background'] ?? null) && preg_match('/^#[0-9a-fA-F]{6}$/', $stored['background'])
            ? strtolower($stored['background'])
            : '#ffffff';
        // Dark ink is the safe default: it is what the form already uses on its own page.
        $text = in_array($stored['text'] ?? null, self::TONES, true) ? $stored['text'] : 'dark';
        $controls = in_array($stored['controls'] ?? null, self::TONES, true) ? $stored['controls'] : 'light';

        return new self($mode, $background, $text, $controls, (bool) ($stored['hide_header'] ?? false));
    }

    /** @return array{mode: string, background: string, text: string, controls: string, hide_header: bool} */
    public function toArray(): array
    {
        return ['mode' => $this->mode, 'background' => $this->background, 'text' => $this->text, 'controls' => $this->controls, 'hide_header' => $this->hideHeader];
    }

    public function isSeamless(): bool
    {
        return $this->mode !== 'current';
    }

    /** The CSS colour painted on the page: `transparent`, the owner's colour, or null for the form's own background. */
    public function pageFill(): ?string
    {
        return match ($this->mode) {
            'transparent' => 'transparent',
            'solid' => $this->background,
            default => null,
        };
    }

    /** `#000` or `#fff`, whichever reads better on the given #rrggbb. */
    public static function readableOn(string $hex): string
    {
        return self::luminance($hex) > 0.4 ? '#141210' : '#ffffff';
    }

    /** WCAG contrast ratio between two #rrggbb colours. */
    public static function contrast(string $a, string $b): float
    {
        [$hi, $lo] = [max(self::luminance($a), self::luminance($b)), min(self::luminance($a), self::luminance($b))];

        return ($hi + 0.05) / ($lo + 0.05);
    }

    private static function luminance(string $hex): float
    {
        $hex = ltrim($hex, '#');
        $channels = array_map(function (string $pair): float {
            $c = hexdec($pair) / 255;

            return $c <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
        }, str_split(substr($hex.'000000', 0, 6), 2));

        return 0.2126 * $channels[0] + 0.7152 * $channels[1] + 0.0722 * $channels[2];
    }
}
