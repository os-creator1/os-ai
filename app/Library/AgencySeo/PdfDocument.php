<?php

namespace App\Library\AgencySeo;

/**
 * A minimal text PDF (A4, the built-in Helvetica fonts, word wrap, page breaks) so reports can be produced on the
 * server without a new dependency. Text is written in Windows-1252; characters outside it are transliterated.
 */
final class PdfDocument
{
    private const WIDTH = 595;

    private const HEIGHT = 842;

    private const MARGIN = 50;

    /** Helvetica advance widths (1/1000 em) for ASCII 32-126; other characters use an average. */
    private const WIDTHS = [278, 278, 355, 556, 556, 889, 667, 191, 333, 333, 389, 584, 278, 333, 278, 278, 556, 556, 556, 556, 556, 556, 556, 556, 556, 556, 278, 278, 584, 584, 584, 556,
        1015, 667, 667, 722, 722, 667, 611, 778, 722, 278, 500, 667, 556, 833, 722, 778, 667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611, 278, 278, 278, 469, 556,
        333, 556, 556, 500, 556, 556, 278, 556, 556, 222, 222, 500, 222, 833, 556, 556, 556, 556, 333, 500, 278, 556, 500, 722, 500, 500, 500, 334, 260, 334, 584];

    /** @var list<string> */
    private array $pages = [''];

    private float $y = self::HEIGHT - self::MARGIN;

    /** @var array{0: float, 1: float, 2: float} */
    private array $accent;

    public function __construct(?string $accentHex = null)
    {
        $hex = preg_match('/^#[0-9a-f]{6}$/i', (string) $accentHex) === 1 ? $accentHex : '#2563eb';
        $this->accent = [hexdec(substr($hex, 1, 2)) / 255, hexdec(substr($hex, 3, 2)) / 255, hexdec(substr($hex, 5, 2)) / 255];
    }

    public function heading(string $text, int $size = 14): void
    {
        $this->space($size * 0.8);
        $this->write($text, $size, true, true);
        $this->space(3);
    }

    public function text(string $text, int $size = 10, bool $bold = false): void
    {
        $this->write($text, $size, $bold, false);
    }

    public function bullet(string $text): void
    {
        $this->write('•  '.$text, 10, false, false, 8);
    }

    public function rule(): void
    {
        $this->space(6);
        [$r, $g, $b] = $this->accent;
        $this->pages[count($this->pages) - 1] .= sprintf("%.3f %.3f %.3f RG 2 w %d %.1f m %d %.1f l S\n", $r, $g, $b, self::MARGIN, $this->y, self::WIDTH - self::MARGIN, $this->y);
        $this->space(6);
    }

    /**
     * @param  list<string>  $cells
     * @param  list<int>  $widths  in points
     */
    public function row(array $cells, array $widths, bool $bold = false): void
    {
        $this->ensure(14);
        $this->y -= 14;
        $x = self::MARGIN;
        foreach ($cells as $i => $cell) {
            $value = $this->encode($cell);
            while ($value !== '' && $this->measure($value, 10) > $widths[$i] - 6) {
                $value = substr($value, 0, -1);
            }
            $this->draw($value, $x, 10, $bold, false);
            $x += $widths[$i];
        }
    }

    public function space(float $points): void
    {
        $this->y -= $points;
    }

    public function output(): string
    {
        $objects = [1 => '<< /Type /Catalog /Pages 2 0 R >>'];
        $kids = [];
        $n = 5;
        foreach ($this->pages as $content) {
            $kids[] = $n.' 0 R';
            $objects[$n] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 '.self::WIDTH.' '.self::HEIGHT.'] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents '.($n + 1).' 0 R >>';
            $objects[$n + 1] = '<< /Length '.strlen($content)." >>\nstream\n".$content.'endstream';
            $n += 2;
        }
        $objects[2] = '<< /Type /Pages /Kids ['.implode(' ', $kids).'] /Count '.count($kids).' >>';
        $objects[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
        $objects[4] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';
        ksort($objects);

        $pdf = "%PDF-1.4\n";
        $offsets = [];
        foreach ($objects as $id => $body) {
            $offsets[$id] = strlen($pdf);
            $pdf .= $id." 0 obj\n".$body."\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= "xref\n0 ".(count($objects) + 1)."\n0000000000 65535 f \n";
        foreach ($offsets as $offset) {
            $pdf .= sprintf("%010d 00000 n \n", $offset);
        }

        return $pdf.'trailer << /Size '.(count($objects) + 1)." /Root 1 0 R >>\nstartxref\n".$xref."\n%%EOF\n";
    }

    private function write(string $text, int $size, bool $bold, bool $coloured, int $indent = 0): void
    {
        $max = self::WIDTH - 2 * self::MARGIN - $indent;
        foreach (preg_split('/\R/', $text) as $paragraph) {
            $line = '';
            foreach (explode(' ', $this->encode($paragraph)) as $word) {
                $try = $line === '' ? $word : $line.' '.$word;
                if ($line !== '' && $this->measure($try, $size) > $max) {
                    $this->line($line, $size, $bold, $coloured, $indent);
                    $line = $word;
                } else {
                    $line = $try;
                }
            }
            $this->line($line, $size, $bold, $coloured, $indent);
        }
    }

    private function line(string $encoded, int $size, bool $bold, bool $coloured, int $indent): void
    {
        $this->ensure($size * 1.45);
        $this->y -= $size * 1.45;
        $this->draw($encoded, self::MARGIN + $indent, $size, $bold, $coloured);
    }

    private function draw(string $encoded, float $x, int $size, bool $bold, bool $coloured): void
    {
        [$r, $g, $b] = $coloured ? $this->accent : [0.12, 0.16, 0.22];
        $safe = str_replace(['\\', '(', ')', "\r"], ['\\\\', '\\(', '\\)', ''], $encoded);
        $this->pages[count($this->pages) - 1] .= sprintf("BT /%s %d Tf %.3f %.3f %.3f rg %.1f %.1f Td (%s) Tj ET\n", $bold ? 'F2' : 'F1', $size, $r, $g, $b, $x, $this->y, $safe);
    }

    private function ensure(float $height): void
    {
        if ($this->y - $height < self::MARGIN) {
            $this->pages[] = '';
            $this->y = self::HEIGHT - self::MARGIN;
        }
    }

    private function measure(string $encoded, int $size): float
    {
        $units = 0;
        foreach (str_split($encoded) as $c) {
            $units += self::WIDTHS[ord($c) - 32] ?? 556;
        }

        return $units * $size / 1000;
    }

    private function encode(string $text): string
    {
        $out = @iconv('UTF-8', 'CP1252//TRANSLIT//IGNORE', str_replace(['★', '→', '×'], [' stars', '->', 'x'], $text));

        return $out === false ? preg_replace('/[^\x20-\x7e]/', '?', $text) : $out;
    }
}
