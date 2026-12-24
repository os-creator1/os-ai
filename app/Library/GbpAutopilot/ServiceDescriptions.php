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
}
