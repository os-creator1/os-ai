<?php

namespace App\Library\Assistant\Blocks;

use Illuminate\Support\Str;

/**
 * The structured cards a reply or a read may carry (`blocks[]`, docs/ai/GROVE-AI-CONTRACT.md §5.4; the types are the
 * ones the AI workspace renders). Built on the server from records the actor may already see, never from model text,
 * and never sent to a model. Rows are capped and text clipped here so no producer can grow a message without limit.
 */
final class Blocks
{
    public const MAX_ROWS = 25;

    /** type => fields that are always present */
    public const SCHEMA = [
        'contacts' => ['items'],
        'opportunities' => ['items'],
        'appointments' => ['items'],
        'financials' => ['totals'],
        'table' => ['columns', 'rows'],
        'chart' => ['points'],
        'workflow' => ['steps'],
        'website_preview' => ['sections'],
        'email_draft' => ['body'],
        'sms_draft' => ['body'],
        'oauth' => ['url'],
    ];

    /** @param list<array{name: ?string, phone?: ?string, email?: ?string, detail?: ?string, url?: ?string, status_label?: ?string}> $items */
    public static function contacts(array $items, ?string $title = null): ?array
    {
        return self::items('contacts', $items, ['name', 'phone', 'email', 'detail', 'url', 'status_label'], $title);
    }

    /** @param list<array<string, mixed>> $items */
    public static function opportunities(array $items, ?string $title = null): ?array
    {
        return self::items('opportunities', $items, ['title', 'stage', 'value', 'detail', 'url', 'status_label'], $title);
    }

    /** @param list<array<string, mixed>> $items */
    public static function appointments(array $items, ?string $title = null): ?array
    {
        return self::items('appointments', $items, ['with', 'when', 'type', 'location', 'url'], $title);
    }

    /**
     * @param  list<array{label: string, value: string}>  $totals
     * @param  list<array<string, mixed>>  $items
     */
    public static function financials(array $totals, array $items = [], ?string $title = null): array
    {
        return array_filter([
            'type' => 'financials',
            'title' => $title,
            'totals' => array_map(fn (array $t): array => ['label' => self::text($t['label']), 'value' => self::text($t['value'])], array_slice($totals, 0, self::MAX_ROWS)),
            'items' => $items === [] ? null : array_map(fn (array $i): array => self::only($i, ['name', 'amount', 'due', 'url']), array_slice($items, 0, self::MAX_ROWS)),
        ], fn ($v) => $v !== null);
    }

    /**
     * @param  list<string>  $columns
     * @param  list<list<string|int|float|null>>  $rows
     */
    public static function table(array $columns, array $rows, ?string $title = null, ?string $note = null): ?array
    {
        if ($rows === []) {
            return null;
        }

        return array_filter([
            'type' => 'table',
            'title' => $title,
            'columns' => $columns,
            'rows' => array_map(fn (array $row): array => array_map(fn ($v) => $v === null || is_int($v) || is_float($v) ? $v : self::text($v), array_values($row)), array_slice($rows, 0, self::MAX_ROWS)),
            'note' => $note ?? (count($rows) > self::MAX_ROWS ? 'Showing ' . self::MAX_ROWS . ' of ' . count($rows) . '.' : null),
        ], fn ($v) => $v !== null);
    }

    /** @param list<array{label: string, value: int|float, display?: string}> $points */
    public static function chart(array $points, ?string $title = null): ?array
    {
        if ($points === []) {
            return null;
        }

        return array_filter([
            'type' => 'chart',
            'title' => $title,
            'points' => array_map(fn (array $p): array => array_filter(['label' => self::text($p['label']), 'value' => $p['value'], 'display' => isset($p['display']) ? self::text($p['display']) : null], fn ($v) => $v !== null), array_slice($points, 0, 12)),
        ], fn ($v) => $v !== null);
    }

    /** @param list<array{kind: string, label: string}> $steps */
    public static function workflow(array $steps, ?string $title = null, ?string $url = null): array
    {
        return array_filter([
            'type' => 'workflow',
            'title' => $title,
            'steps' => array_map(fn (array $s): array => ['kind' => self::text($s['kind']), 'label' => self::text($s['label'])], array_slice($steps, 0, self::MAX_ROWS)),
            'url' => $url,
        ], fn ($v) => $v !== null);
    }

    /** @param list<array{heading: string, text: string}> $sections */
    public static function websitePreview(array $sections, ?string $title = null, ?string $url = null): array
    {
        return array_filter([
            'type' => 'website_preview',
            'title' => $title,
            'sections' => array_map(fn (array $s): array => ['heading' => self::text($s['heading']), 'text' => self::text($s['text'])], array_slice($sections, 0, self::MAX_ROWS)),
            'url' => $url,
        ], fn ($v) => $v !== null);
    }

    /**
     * An editable draft: `tool` and `args` let the screen ask for a NEW preview with the edited text, so what is approved
     * is always what runs.
     *
     * @param  array<string, mixed>  $args
     */
    public static function draft(string $type, string $body, ?string $subject, string $tool, array $args): array
    {
        return array_filter(['type' => $type, 'subject' => $subject, 'body' => $body, 'status' => 'drafted', 'tool' => $tool, 'args' => $args], fn ($v) => $v !== null);
    }

    /** @param list<array<string, mixed>|null> $blocks */
    public static function list(?array ...$blocks): array
    {
        return array_values(array_filter($blocks));
    }

    private static function items(string $type, array $items, array $fields, ?string $title): ?array
    {
        if ($items === []) {
            return null;
        }

        return array_filter([
            'type' => $type,
            'title' => $title,
            'items' => array_map(fn (array $i): array => self::only($i, $fields), array_slice($items, 0, self::MAX_ROWS)),
        ], fn ($v) => $v !== null);
    }

    private static function only(array $item, array $fields): array
    {
        $out = [];

        foreach ($fields as $field) {
            if (isset($item[$field]) && $item[$field] !== '') {
                $out[$field] = $field === 'url' ? (string) $item[$field] : self::text($item[$field]);
            }
        }

        return $out;
    }

    private static function text(mixed $value): string
    {
        return Str::limit(trim((string) $value), 300);
    }
}
