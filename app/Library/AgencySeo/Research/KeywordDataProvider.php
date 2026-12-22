<?php

namespace App\Library\AgencySeo\Research;

/** Paid keyword and competitor data. Every method returns the provider's reported cost so the ledger records fact. */
interface KeywordDataProvider
{
    public function configured(): bool;

    /**
     * @param  list<string>  $phrases
     * @return array{cost: ?int, items: array<string, array{volume: ?int, competition: ?float, cpc: ?float, monthly: array}>} keyed by lower-case phrase
     */
    public function volumes(array $phrases, int $locationCode): array;

    /**
     * @param  list<string>  $phrases
     * @return array{cost: ?int, items: array<string, ?int>} keyword difficulty 0-100 keyed by lower-case phrase
     */
    public function difficulty(array $phrases, int $countryCode): array;

    /** @return array{cost: ?int, items: list<array{domain: string, shared: int, avg_position: ?float}>} organic competitors of a domain */
    public function competitorDomains(string $domain, int $countryCode, int $limit): array;
}
