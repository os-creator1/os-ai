<?php

namespace App\Library\AgencySeo;

use App\Models\Business;
use Illuminate\Support\Facades\DB;

/**
 * What one linked client still needs before Agency SEO can do all of its work. Read from stored records only, so
 * `agency-seo:doctor` (per client) and `motiongrove:doctor` (counts) say the same thing.
 */
final class ClientSetupNeeds
{
    public function __construct(private readonly ClientFacts $facts) {}

    /** @return array{facts: array<string, mixed>, needs: list<string>} */
    public function for(Business $business): array
    {
        $f = $this->facts->gather($business);
        $located = collect($f['locations'])->contains(fn ($l) => $l['lat'] !== null && $l['lng'] !== null);
        $properties = DB::table('seo_google_properties')->where('business_id', $business->id)->pluck('product')->all();

        return ['facts' => $f, 'needs' => array_keys(array_filter([
            'website' => $f['website']['type'] === 'none',
            'services' => $f['services'] === [],
            'city' => ($f['locations'][0]['city'] ?? null) === null,
            'map position' => ! $located,
            'Google Business Profile sign-in' => ! $f['google']['connected'],
            'Google verification' => $f['google']['connected'] && ! $f['google']['verified'],
            'Search Console' => ! in_array('search_console', $properties, true),
            'Analytics' => ! in_array('analytics', $properties, true),
        ]))];
    }
}
