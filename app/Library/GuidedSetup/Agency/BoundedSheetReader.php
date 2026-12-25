<?php

namespace App\Library\GuidedSetup\Agency;

use InvalidArgumentException;
use XMLReader;
use ZipArchive;

/**
 * The rows of a workbook's first sheet, read as a stream. A spreadsheet library builds every cell up to the
 * furthest one used, so one stray cell at the far corner of an otherwise tiny file exhausts memory; here only the
 * cells that exist are read, inside fixed limits on unpacked size, rows, columns and text.
 */
final class BoundedSheetReader
{
    private const MAX_ENTRIES = 200;

    private const MAX_UNPACKED = 8_000_000;

    private const MAX_PART = 4_000_000;

    private const MAX_ROWS = 1000;

    private const MAX_COLUMNS = 30;

    private const MAX_STRINGS = 20_000;

    private const MAX_CELL = 500;

    private const UNREADABLE = 'That spreadsheet could not be read. Save it as CSV and try again.';

    private const TOO_LARGE = 'That spreadsheet is too large. Keep it to the client list only.';

    /** @return list<list<string>> rows that have any text, columns in place */
    public function rows(string $path): array
    {
        $zip = new ZipArchive();

        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            throw new InvalidArgumentException('That spreadsheet could not be opened.');
        }

        try {
            if ($zip->numFiles > self::MAX_ENTRIES) {
                throw new InvalidArgumentException(self::TOO_LARGE);
            }

            $size = 0;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $size += $zip->statIndex($i)['size'] ?? 0;
            }

            if ($size > self::MAX_UNPACKED) {
                throw new InvalidArgumentException(self::TOO_LARGE);
            }

            return $this->sheet($this->part($zip, $this->firstSheet($zip), true), $this->strings($zip));
        } finally {
            $zip->close();
        }
    }

    /** Declared sizes can lie, so the read itself is capped too. */
    private function part(ZipArchive $zip, string $name, bool $required): ?string
    {
        $data = $zip->getFromName($name, self::MAX_PART + 1);

        if ($data === false) {
            return $required ? throw new InvalidArgumentException(self::UNREADABLE) : null;
        }

        if (strlen($data) > self::MAX_PART) {
            throw new InvalidArgumentException(self::TOO_LARGE);
        }

        // Spreadsheets never declare document types; a file that does is not one we parse.
        if (stripos($data, '<!DOCTYPE') !== false) {
            throw new InvalidArgumentException(self::UNREADABLE);
        }

        return $data;
    }

    private function firstSheet(ZipArchive $zip): string
    {
        $workbook = $this->part($zip, 'xl/workbook.xml', false);
        $rels = $this->part($zip, 'xl/_rels/workbook.xml.rels', false);

        if ($workbook !== null && $rels !== null
            && preg_match('/<(?:\w+:)?sheet\b[^>]*\br:id="([^"]+)"/', $workbook, $sheet) === 1
            && preg_match_all('/<Relationship\b[^>]*>/', $rels, $all) > 0) {
            foreach ($all[0] as $relationship) {
                if (str_contains($relationship, 'Id="'.$sheet[1].'"') && preg_match('/Target="([^"]+)"/', $relationship, $target) === 1) {
                    return str_starts_with($target[1], '/') ? ltrim($target[1], '/') : 'xl/'.$target[1];
                }
            }
        }

        return 'xl/worksheets/sheet1.xml';
    }

    /** @return list<string> */
    private function strings(ZipArchive $zip): array
    {
        $xml = $this->part($zip, 'xl/sharedStrings.xml', false);
        $strings = [];

        if ($xml === null) {
            return $strings;
        }

        $reader = $this->reader($xml);

        while ($reader->read()) {
            if ($reader->nodeType === XMLReader::ELEMENT && $reader->localName === 'si') {
                if (count($strings) >= self::MAX_STRINGS) {
                    throw new InvalidArgumentException(self::TOO_LARGE);
                }

                $strings[] = mb_substr($this->text($reader, 'si'), 0, self::MAX_CELL);
            }
        }

        return $strings;
    }

    /** @return list<list<string>> */
    private function sheet(string $xml, array $strings): array
    {
        $reader = $this->reader($xml);
        $rows = [];
        $row = [];
        $column = 0;

        while ($reader->read()) {
            if ($reader->nodeType === XMLReader::ELEMENT && $reader->localName === 'row') {
                $row = [];
                $column = 0;
            } elseif ($reader->nodeType === XMLReader::ELEMENT && $reader->localName === 'c') {
                $reference = (string) $reader->getAttribute('r');
                $type = (string) $reader->getAttribute('t');
                $at = preg_match('/^([A-Z]{1,3})\d/', $reference, $m) === 1 ? $this->column($m[1]) : $column;
                $column = $at + 1;

                if ($at >= self::MAX_COLUMNS || $reader->isEmptyElement) {
                    continue;
                }

                $value = $this->text($reader, 'c');

                if ($type === 's') {
                    $value = $strings[(int) $value] ?? '';
                }

                if ($value !== '') {
                    $row[$at] = mb_substr($value, 0, self::MAX_CELL);
                }
            } elseif ($reader->nodeType === XMLReader::END_ELEMENT && $reader->localName === 'row' && $row !== []) {
                if (count($rows) >= self::MAX_ROWS) {
                    throw new InvalidArgumentException(self::TOO_LARGE);
                }

                $rows[] = array_map(fn (int $i) => $row[$i] ?? '', range(0, max(array_keys($row))));
                $row = [];
            }
        }

        return $rows;
    }

    /** The text of the element the reader is on: <v> or <t> children only, never formulas. */
    private function text(XMLReader $reader, string $element): string
    {
        $text = '';

        while ($reader->read() && ! ($reader->nodeType === XMLReader::END_ELEMENT && $reader->localName === $element)) {
            if ($reader->nodeType === XMLReader::ELEMENT && in_array($reader->localName, ['v', 't'], true)) {
                $text .= $reader->readString();
            }

            if (strlen($text) > self::MAX_CELL * 4) {
                break;
            }
        }

        return $text;
    }

    private function column(string $letters): int
    {
        $n = 0;

        foreach (str_split($letters) as $letter) {
            $n = $n * 26 + ord($letter) - 64;
        }

        return $n - 1;
    }

    private function reader(string $xml): XMLReader
    {
        $previous = libxml_use_internal_errors(true);
        $reader = new XMLReader();

        if (! $reader->XML($xml, null, LIBXML_NONET)) {
            libxml_use_internal_errors($previous);

            throw new InvalidArgumentException(self::UNREADABLE);
        }

        libxml_use_internal_errors($previous);

        return $reader;
    }
}
