<?php

namespace App\Library\GbpAutopilot;

/** A plain, truthful starting text per recorded service. Nothing is claimed beyond the service and the area. */
final class ServiceDescriptions
{
    /** @return list<array{name: string, description: string}> */
    public static function draft(array $facts): array
    {
        $city = $facts['locations'][0]['city'] ?? null;
        if ($city === null) {
            return [];
        }
        $areas = array_slice(array_values(array_diff($facts['locations'][0]['areas'] ?? [], [$city])), 0, 3);
        $where = $city.($areas === [] ? '' : ' and nearby, including '.implode(', ', $areas));

        return array_map(fn (string $service): array => ['name' => $service, 'description' => mb_substr(
            $service.' from '.$facts['business']['name'].' in '.$where.'. Send an enquiry with your date and location to check availability.', 0, 300)],
            array_slice(array_values($facts['services']), 0, 20));
    }

    /**
     * A business description from recorded facts only: no links, prices, offers or claims (Google's content rules).
     * Null without a service and a town.
     */
    public static function profile(array $facts): ?string
    {
        $services = array_slice(array_values(array_filter((array) ($facts['services'] ?? []))), 0, 6);
        $city = trim((string) ($facts['locations'][0]['city'] ?? ''));
        $name = trim((string) ($facts['business']['name'] ?? ''));
        if ($services === [] || $city === '' || $name === '') {
            return null;
        }
        $list = count($services) > 1 ? implode(', ', array_slice($services, 0, -1)).' and '.end($services) : $services[0];
        $areas = array_slice(array_values(array_filter((array) ($facts['locations'][0]['areas'] ?? []), 'is_string')), 0, 5);
        $own = trim((string) preg_replace('#https?://\S+|www\.\S+|\+?\d[\d\s().\-]{6,}\d#i', '', (string) ($facts['business']['description'] ?? '')));
        $text = $name.' provides '.mb_strtolower($list).' in '.$city.($areas !== [] ? ' and '.implode(', ', $areas) : '').'.'
            .($own !== '' ? ' '.rtrim($own, '. ').'.' : '').' Get in touch to talk about your date and what you need.';

        return mb_strlen($text) <= 750 ? $text : rtrim(mb_substr($text, 0, 747)).'...';
    }
}
