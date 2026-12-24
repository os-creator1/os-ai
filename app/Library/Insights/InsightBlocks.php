<?php

declare(strict_types=1);

namespace App\Library\Insights;

use App\Library\Growth\GrowthMoney;

/**
 * Evidence tables and charts in the AI workspace's block shape
 * (docs/ai-workspace/COMPONENTS.md `table` and `chart`), so that surface can
 * draw them with its own components. Plain strings and numbers only.
 */
final class InsightBlocks
{
    /** @return list<array<string, mixed>> */
    public static function revenue(array $data): array
    {
        if ($data['categories'] === []) {
            return [];
        }

        $rows = [];

        foreach ($data['categories'] as $category) {
            foreach ($category['records'] as $r) {
                $rows[] = [$category['label'], $r['label'], $r['value_minor'] === null ? 'Not recorded' : (string) GrowthMoney::format($r['value_minor'], $r['currency']), ucfirst($r['basis'])];
            }
        }

        return [
            ['type' => 'chart', 'title' => 'Customers needing attention', 'points' => array_map(fn (array $c) => ['label' => $c['label'], 'value' => $c['count']], $data['categories'])],
            ['type' => 'table', 'title' => 'Evidence', 'columns' => ['Reason', 'Record', 'Amount', 'Kind'], 'rows' => array_slice($rows, 0, 50), 'note' => implode(' ', $data['assumptions'])],
        ];
    }

    /** @return list<array<string, mixed>> */
    public static function events(array $data): array
    {
        $blocks = [];

        if ($data['seasonal'] !== null) {
            $names = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
            $blocks[] = ['type' => 'chart', 'title' => 'Booked events by month', 'note' => $data['seasonal']['sample'] . ' events over two years',
                'points' => array_map(fn (int $m, int $n) => ['label' => $names[$m - 1], 'value' => $n], array_keys($data['seasonal']['by_event_month']), $data['seasonal']['by_event_month'])];
        }

        if ($data['lead_sources'] !== []) {
            $blocks[] = ['type' => 'table', 'title' => 'Lead sources', 'columns' => ['Source', 'Won', 'Lost'],
                'rows' => array_map(fn (array $s) => [ucfirst($s['source']), (string) $s['won'], (string) $s['lost']], $data['lead_sources'])];
        }

        return $blocks;
    }
}
