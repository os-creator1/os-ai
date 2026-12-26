<?php

declare(strict_types=1);

namespace App\Library\Insights;

use App\Library\Catalog\CatalogMoney;
use App\Library\Catalog\Exceptions\CatalogRuleException;
use App\Models\Business;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Estimated contribution per package: its price less the direct costs the
 * Business itself recorded. It is NOT net profit (no rent, tax, software or
 * owner time), and a package with no recorded cost gets no figure at all.
 *
 * Internal: only the Insights page reads this, behind Payments & Contracts.
 */
final class PackageEconomics
{
    public const COSTS = [
        'labor' => 'Labor',
        'travel' => 'Travel',
        'consumables' => 'Consumables',
        'service' => 'Additional services',
        'other' => 'Other direct costs',
    ];

    private const LIMIT = 50;

    /** @return array<int, array<string, mixed>> */
    public function packages(Business $business, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $rows = DB::table('catalog_items as i')
            ->leftJoin('business_package_costs as c', 'c.catalog_item_id', '=', 'i.id')
            ->where('i.business_id', $business->id)->where('i.lifecycle_state', 'active')
            ->orderBy('i.position')->orderBy('i.id')->limit(self::LIMIT)
            ->get(['i.id', 'i.uid', 'i.name', 'i.price_minor', 'i.currency_code', 'c.currency_code as cost_currency',
                'c.labor_minor', 'c.travel_minor', 'c.consumables_minor', 'c.service_minor', 'c.other_minor']);
        $sold = $this->sold($business, $now);

        return $rows->map(function (object $row) use ($sold): array {
            // Costs recorded in another currency than today's price cannot be subtracted from it.
            $usable = $row->cost_currency !== null && $row->cost_currency === $row->currency_code;
            $costs = [];

            foreach (array_keys(self::COSTS) as $key) {
                $costs[$key] = $usable && $row->{$key . '_minor'} !== null ? (int) $row->{$key . '_minor'} : null;
            }

            $recorded = array_filter($costs, fn (?int $v): bool => $v !== null);
            $total = $recorded === [] ? null : array_sum($recorded);
            $price = $row->price_minor === null ? null : (int) $row->price_minor;
            $work = $sold[$row->id . '|' . $row->currency_code] ?? null;

            return [
                'uid' => (string) $row->uid,
                'name' => (string) $row->name,
                'currency' => (string) $row->currency_code,
                'price_minor' => $price,
                'costs' => $costs,
                'missing' => array_values(array_intersect_key(self::COSTS, array_filter($costs, fn (?int $v): bool => $v === null))),
                'cost_total_minor' => $total,
                'contribution_minor' => $total === null || $price === null ? null : $price - $total,
                'margin_percent' => $total === null || ! $price ? null : (int) round(($price - $total) * 100 / $price),
                'sold_quantity' => $work === null ? 0 : $work['quantity'],
                'sold_contribution_minor' => $total === null || $work === null ? null : $work['total'] - $total * $work['quantity'],
            ];
        })->all();
    }

    /**
     * @param  array<string, ?string>  $amounts keys of COSTS, as typed; blank means not recorded
     *
     * @throws CatalogRuleException
     */
    public function save(Business $business, string $itemUid, array $amounts, int $userId): bool
    {
        $item = DB::table('catalog_items')->where('business_id', $business->id)->where('uid', $itemUid)->first(['id', 'currency_code']);

        if ($item === null || $item->currency_code === null) {
            return false;
        }

        $values = [];

        foreach (array_keys(self::COSTS) as $key) {
            $values[$key . '_minor'] = CatalogMoney::toMinor($amounts[$key] ?? null, $item->currency_code);
        }

        if (array_filter($values, fn (?int $v): bool => $v !== null) === []) {
            DB::table('business_package_costs')->where('catalog_item_id', $item->id)->delete();

            return true;
        }

        $exists = DB::table('business_package_costs')->where('catalog_item_id', $item->id)->exists();
        DB::table('business_package_costs')->updateOrInsert(
            ['catalog_item_id' => $item->id],
            $values + ['business_id' => $business->id, 'currency_code' => $item->currency_code, 'updated_by_user_id' => $userId, 'updated_at' => now()]
                + ($exists ? [] : ['created_at' => now()]),
        );

        return true;
    }

    /** @return array<string, array{quantity: int, total: int}> "itemId|currency" => signed or paid work in the last year */
    private function sold(Business $business, CarbonImmutable $now): array
    {
        $rows = DB::table('business_documents as d')
            ->join('business_document_line_items as l', 'l.business_document_version_id', '=', 'd.current_version_id')
            ->join('package_snapshots as p', 'p.uid', '=', 'l.package_snapshot_uid')
            ->where('d.business_id', $business->id)->where('p.business_id', $business->id)
            ->whereIn('d.status', ['signed', 'paid'])
            ->where('d.created_at', '>=', $now->subYear())
            ->groupBy('p.catalog_item_id', 'l.currency_code')
            ->selectRaw('p.catalog_item_id AS item, l.currency_code AS currency, SUM(l.quantity) AS quantity, SUM(l.line_total_minor) AS total')
            ->get();

        return $rows->mapWithKeys(fn (object $r): array => [$r->item . '|' . $r->currency => ['quantity' => (int) $r->quantity, 'total' => (int) $r->total]])->all();
    }
}
