<?php

namespace App\Library\GuidedSetup\Discovery;

use ZipArchive;

/**
 * Plain text out of an uploaded brochure or price list. Bounded on the way in AND on the way out (a small
 * compressed file must not expand without limit). Anything unreadable returns null, never a partial guess.
 */
final class DocumentTextReader
{
    private const MAX_INFLATED = 8_000_000;

    public function read(string $path, string $extension): ?string
    {
        $text = match (strtolower($extension)) {
            'txt', 'md', 'csv' => $this->plain($path),
            'docx' => $this->docx($path),
            'pdf' => $this->pdf($path),
            default => null,
        };

        if ($text === null) {
            return null;
        }

        $text = trim((string) preg_replace('/[^\P{C}\n\r\t]/u', '', mb_scrub($text, 'UTF-8')));

        return $text === '' ? null : mb_substr($text, 0, (int) config('guided_setup.uploads.max_text_chars', 60000));
    }

    private function plain(string $path): ?string
    {
        $raw = file_get_contents($path, false, null, 0, self::MAX_INFLATED);

        if ($raw === false || str_contains($raw, "\0")) {
            return null;
        }

        return mb_check_encoding($raw, 'UTF-8') ? $raw : (string) mb_convert_encoding($raw, 'UTF-8', 'Windows-1252');
    }

    private function docx(string $path): ?string
    {
        $zip = new ZipArchive();

        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            return null;
        }

        $stat = $zip->statName('word/document.xml');

        if ($stat === false || $stat['size'] > self::MAX_INFLATED) {
            $zip->close();

            return null;
        }

        // The declared size can lie, so the read itself is capped too.
        $xml = (string) $zip->getFromName('word/document.xml', self::MAX_INFLATED + 1);
        $zip->close();

        if (strlen($xml) > self::MAX_INFLATED) {
            return null;
        }

        // No XML parser is involved, so there are no entities to expand.
        $xml = str_replace(['</w:p>', '<w:br/>', '<w:tab/>', '</w:tc>'], ["\n", "\n", ' ', ' '], $xml);

        return html_entity_decode(strip_tags($xml), ENT_QUOTES | ENT_XML1, 'UTF-8');
    }

    /** Text operators of an ordinary (uncompressed or Flate) PDF. Scanned or unusually encoded files return null. */
    private function pdf(string $path): ?string
    {
        $raw = file_get_contents($path, false, null, 0, self::MAX_INFLATED);

        if ($raw === false || ! str_starts_with($raw, '%PDF') || preg_match_all('/stream\r?\n(.*?)endstream/s', $raw, $streams) < 1) {
            return null;
        }

        $out = '';
        $budget = self::MAX_INFLATED;

        foreach (array_slice($streams[1], 0, 300) as $stream) {
            $data = @gzuncompress($stream, $budget);
            $data = $data === false ? (str_contains($stream, 'BT') ? $stream : '') : $data;
            $budget -= strlen($data);

            if ($budget <= 0) {
                break;
            }

            if ($data === '' || preg_match_all('/BT(.*?)ET/s', $data, $texts) < 1) {
                continue;
            }

            foreach ($texts[1] as $segment) {
                preg_match_all('/\((?<literal>(?:\\\\.|[^\\\\()])*)\)\s*(?<op>Tj|\'|")|\[(?<array>(?:\((?:\\\\.|[^\\\\()])*\)|[^\]()])*)\]\s*TJ|(?<move>-?[\d.]+\s+-?[\d.]+\s+T[dD]|T\*|-?[\d.]+(?:\s+-?[\d.]+){5}\s+Tm)/s', $segment, $ops, PREG_SET_ORDER);

                foreach ($ops as $op) {
                    if (($op['move'] ?? '') !== '') {
                        $out .= preg_match('/^-?[\d.]+\s+0(\.0+)?\s+T[dD]$/', $op['move']) === 1 ? ' ' : "\n";
                    } elseif (($op['array'] ?? '') !== '') {
                        preg_match_all('/\(((?:\\\\.|[^\\\\()])*)\)/s', $op['array'], $parts);
                        $out .= implode('', array_map($this->unescape(...), $parts[1]));
                    } else {
                        $out .= $this->unescape($op['literal'] ?? '');
                    }
                }

                $out .= "\n";
            }
        }

        // Fonts with custom encodings give gibberish; refuse it rather than "read" it.
        $letters = preg_match_all('/[A-Za-z]/', $out);

        return $letters >= 20 && $letters / max(1, strlen((string) preg_replace('/\s/', '', $out))) > 0.45
            ? (string) mb_convert_encoding($out, 'UTF-8', 'Windows-1252')
            : null;
    }

    private function unescape(string $value): string
    {
        return (string) preg_replace_callback('/\\\\([0-7]{1,3}|.)/s', function (array $m): string {
            if (preg_match('/^[0-7]+$/', $m[1]) === 1) {
                return chr(octdec($m[1]) & 255);
            }

            return match ($m[1]) {
                'n', 'r' => "\n",
                't' => ' ',
                default => $m[1],
            };
        }, $value);
    }
}
