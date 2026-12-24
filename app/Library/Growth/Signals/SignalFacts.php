<?php

declare(strict_types=1);

namespace App\Library\Growth\Signals;

/**
 * The one fact shape every intelligence reader fills:
 *
 *   signals:    signal => (location id, 0 = Business-wide) => evidence
 *   population: signal => how many records the check could have judged
 *
 * Evidence is closed and PII-free: counts, money in minor units, thresholds,
 * comparison figures and record uids — never names, numbers or message text.
 */
final class SignalFacts
{
    private const UID_CAP = 10;

    /** @var array<string, array<int, array<string, mixed>>> */
    private array $signals = [];

    /** @var array<string, int> */
    private array $population = [];

    /** @param  array<string, mixed>  $evidence */
    public function put(string $signal, int $locationId, array $evidence): void
    {
        $this->signals[$signal][$locationId] = $evidence;
    }

    /** Count one affected record (with optional canonical money, never summed across currencies). */
    public function hit(string $signal, ?int $locationId, ?string $uid = null, ?int $valueMinor = null, ?string $currency = null): void
    {
        $key = (int) ($locationId ?? 0);
        $row = $this->signals[$signal][$key] ?? ['count' => 0, 'value_minor' => null, 'currency' => null, 'uids' => []];
        $row['count']++;

        if ($uid !== null && count($row['uids']) < self::UID_CAP && ! in_array($uid, $row['uids'], true)) {
            $row['uids'][] = $uid;
        }

        if ($valueMinor !== null && $valueMinor > 0 && $currency !== null && $currency !== '' && ! ($row['mixed'] ?? false)) {
            if ($row['currency'] !== null && $row['currency'] !== $currency) {
                // Two currencies: report no figure rather than a meaningless sum.
                $row['mixed'] = true;
                $row['value_minor'] = null;
                $row['currency'] = null;
            } else {
                $row['currency'] = $currency;
                $row['value_minor'] = (int) $row['value_minor'] + $valueMinor;
            }
        }

        $this->signals[$signal][$key] = $row;
    }

    public function population(string $signal, int $count): void
    {
        $this->population[$signal] = $count;
    }

    /** @return array{signals: array<string, array<int, array<string, mixed>>>, population: array<string, int>} */
    public function toArray(): array
    {
        $signals = $this->signals;

        foreach ($signals as &$byLocation) {
            foreach ($byLocation as &$row) {
                unset($row['mixed']);
            }
        }

        return ['signals' => $signals, 'population' => $this->population];
    }
}
