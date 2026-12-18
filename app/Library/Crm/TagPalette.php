<?php

namespace App\Library\Crm;

use App\Library\Crm\Exceptions\CrmRuleException;

/**
 * The colours a tag can wear. One place decides which colour is valid and how a
 * tag with no stored colour is shown, so the Settings page, the inline picker
 * and the automation builder always draw the same pill.
 */
final class TagPalette
{
    /** @var list<string> */
    public const SWATCHES = [
        '#B4514A', '#D9822B', '#C9A227', '#4E9F6D', '#2F9C95', '#3F7CC4',
        '#6B5BC9', '#A453B5', '#CF5C8A', '#6F6D67',
    ];

    /** A colour is `#RRGGBB`, any case; anything else is refused. */
    public static function normalize(?string $color): ?string
    {
        if ($color === null || trim($color) === '') {
            return null;
        }

        $color = strtoupper(trim($color));

        if (preg_match('/^#[0-9A-F]{6}$/', $color) !== 1) {
            throw new CrmRuleException('Choose a colour like #B4514A.');
        }

        return $color;
    }

    /** The colour to draw: the stored one, else a stable palette colour for this tag. */
    public static function resolve(?string $stored, int|string|null $seed): string
    {
        if ($stored !== null && preg_match('/^#[0-9A-Fa-f]{6}$/', $stored) === 1) {
            return strtoupper($stored);
        }

        return self::SWATCHES[((int) $seed) % count(self::SWATCHES)];
    }

    /** Readable text colour (dark or white) on a given background. */
    public static function textOn(string $hex): string
    {
        $r = hexdec(substr($hex, 1, 2));
        $g = hexdec(substr($hex, 3, 2));
        $b = hexdec(substr($hex, 5, 2));

        return (0.299 * $r + 0.587 * $g + 0.114 * $b) > 160 ? '#1F1A19' : '#FFFFFF';
    }
}
