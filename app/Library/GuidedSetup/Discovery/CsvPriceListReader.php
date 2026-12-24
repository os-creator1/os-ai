<?php

namespace App\Library\GuidedSetup\Discovery;

/**
 * A CSV is either a price list (a name and a price column) or a contact list. A price list becomes package
 * suggestions; contacts are never imported here, they go through the ordinary Contacts import with its own
 * mapping and consent screens.
 */
final class CsvPriceListReader
{
    /** @return array{kind: 'packages'|'contacts'|'unknown', facts: list<Fact>, rows: int} */
    public function read(string $text): array
    {
        $handle = fopen('php://temp', 'r+');
        fwrite($handle, preg_replace('/^\xEF\xBB\xBF/', '', $text) ?? $text);
        rewind($handle);

        $header = array_map(fn ($h) => mb_strtolower(trim((string) $h)), fgetcsv($handle, 8000, ',', '"', '') ?: []);
        $find = function (string $pattern) use ($header): ?int {
            foreach ($header as $i => $column) {
                if (preg_match($pattern, $column) === 1) {
                    return $i;
                }
            }

            return null;
        };

        $price = $find('/price|cost|rate|amount/');
        $name = $find('/^(package|service|item|product|name|title)/');
        $contact = $find('/e-?mail|phone|mobile|first.?name|last.?name/');

        $facts = [];
        $rows = 0;

        while (($row = fgetcsv($handle, 8000, ',', '"', '')) !== false && $rows < 2000) {
            if ($row === [null]) {
                continue;
            }

            $rows++;

            if ($price === null || $name === null || $contact !== null || count($facts) >= 40) {
                continue;
            }

            $label = trim((string) ($row[$name] ?? ''));
            $raw = trim((string) ($row[$price] ?? ''));

            if ($label === '' || preg_match('/^([$£€])?\s?([\d,]{1,9})(\.\d{1,2})?$/u', $raw, $m) !== 1) {
                continue;
            }

            $description = $find('/desc|includes|detail/');
            $facts[] = new Fact('package', Fact::slug($label), [
                'name' => mb_substr($label, 0, 100),
                'price_minor' => (int) round((float) str_replace(',', '', $m[2].($m[3] ?? '')) * 100),
                'symbol' => ($m[1] ?? '') !== '' ? $m[1] : null,
                'from' => false,
                'description' => $description === null ? '' : mb_substr(trim((string) ($row[$description] ?? '')), 0, 1000),
            ], Fact::HIGH, mb_substr(implode(', ', array_map('strval', $row)), 0, 300));
        }

        fclose($handle);

        return ['kind' => $contact !== null ? 'contacts' : ($facts !== [] ? 'packages' : 'unknown'), 'facts' => $facts, 'rows' => $rows];
    }
}
