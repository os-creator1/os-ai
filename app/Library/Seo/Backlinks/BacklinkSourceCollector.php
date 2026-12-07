<?php

namespace App\Library\Seo\Backlinks;

use App\Enums\Calendar\AppointmentStatus;
use App\Library\BusinessEmail\BusinessEmailContactResolver;
use App\Enums\Seo\SeoBacklinkStatus;
use App\Models\Business;
use App\Models\SeoBacklinkOpportunity;
use App\Models\SeoBacklinkVenue;
use Illuminate\Support\Facades\DB;

/**
 * Turns what MotionGrove ALREADY STORES into venues (relationship evidence + a known website and contact when one exists).
 * It reads, and fetches nothing.
 *
 *  completed events    `appointments` with status Completed (via their Location) and `crm_opportunities` with status Won
 *  venue name          a Contact custom field whose key or label contains "venue" (e.g. "Venue", "Event venue"), else the
 *                      appointment's own custom meeting location
 *  partner contacts    a Contact whose COMPANY equals the venue name; its WEBSITE field (Contact group field tagged WEBSITE,
 *                      or a Contact custom field "website") is the venue's known site and its EMAIL the known recipient
 *  business domains    NOT a venue source: they are the destination / "already linked" test (BacklinkSelf)
 *
 * A venue name or a completed event alone is only RELATIONSHIP EVIDENCE: it never becomes an opportunity by itself.
 * Owner-typed venues and addresses are never overwritten by an automatic sync.
 */
final class BacklinkSourceCollector
{
    private const SCAN_LIMIT = 500;

    public function __construct(
        private readonly BusinessEmailContactResolver $emails,
        private readonly BacklinkConfig $config,
    ) {
    }

    /** @return int venues created or refreshed */
    public function sync(Business $business): int
    {
        $found = $this->discoverVenues($business);
        $touched = 0;

        foreach ($found as $key => $venue) {
            $existing = SeoBacklinkVenue::query()->where('business_id', $business->id)->where('name_key', $key)->first();

            if ($existing === null) {
                if (SeoBacklinkVenue::query()->where('business_id', $business->id)->count() >= $this->config->maxVenuesPerBusiness()) {
                    break;
                }

                SeoBacklinkVenue::query()->create([
                    'business_id' => $business->id,
                    'location_id' => BacklinkEvidence::locationOf($venue['evidence']),
                    'name' => $venue['name'],
                    'name_key' => $key,
                    'website_url' => $venue['website_url'],
                    'website_host' => $venue['website_url'] === null ? null : BacklinkUrl::hostOf($venue['website_url']),
                    'url_origin' => $venue['website_url'] === null ? null : 'partner_contact',
                    'contact_id' => $venue['contact_id'],
                    'contact_email' => $venue['contact_email'],
                    'relationship_evidence' => $venue['evidence'],
                    'next_check_at' => $venue['website_url'] === null ? null : now(),
                ]);
                $touched++;

                continue;
            }

            $merged = $this->mergeEvidence((array) $existing->relationship_evidence, $venue['evidence']);
            $update = ['relationship_evidence' => $merged];

            // A venue whose evidence now spans several Locations is shared (no single Location); owner-added venues keep theirs.
            if ($existing->created_by_user_id === null) {
                $location = BacklinkEvidence::locationOf($merged) ?? ($this->hasLocatedEvidence($merged) ? null : $existing->location_id);

                if ($location !== $existing->location_id) {
                    $update['location_id'] = $location;
                    $open = SeoBacklinkOpportunity::query()->where('venue_id', $existing->id)
                        ->whereIn('status', [SeoBacklinkStatus::Open->value, SeoBacklinkStatus::SendFailed->value])->get();

                    foreach ($open as $opportunity) {
                        $fields = ['location_id' => $location];

                        // A Location-bound contact (and the first name written into the draft) must not follow a record that
                        // moved to another scope: the recipient is cleared and the greeting made generic.
                        $bound = $opportunity->recipient_contact_id !== null
                            && \App\Models\Contacts::query()->whereKey($opportunity->recipient_contact_id)->whereNotNull('location_id')->exists();

                        if ($bound) {
                            $fields += ['recipient_email' => null, 'recipient_contact_id' => null, 'recipient_source' => null, 'recipient_label' => null,
                                'draft_body' => preg_replace('/^Hi [^,\n]+,/u', 'Hi ' . $existing->name . ' team,', (string) $opportunity->draft_body, 1)];
                        }

                        $opportunity->forceFill($fields)->save();
                    }
                }
            }

            // A stored address never replaces one the owner typed, and an owner-typed contact is never replaced.
            if ($existing->website_url === null && $venue['website_url'] !== null) {
                $update += [
                    'website_url' => $venue['website_url'],
                    'website_host' => BacklinkUrl::hostOf($venue['website_url']),
                    'url_origin' => 'partner_contact',
                    'next_check_at' => now(),
                ];
            }

            if ($existing->contact_id === null && $venue['contact_id'] !== null) {
                $update += ['contact_id' => $venue['contact_id'], 'contact_email' => $venue['contact_email']];
            }

            $existing->fill($update)->save();
            $touched++;
        }

        return $touched;
    }

    /**
     * @return array<string, array{name: string, location_id: ?int, website_url: ?string, contact_id: ?int, contact_email: ?string, evidence: list<array<string, mixed>>}>
     */
    private function discoverVenues(Business $business): array
    {
        $venues = [];
        $add = function (string $name, ?int $locationId, array $evidence) use (&$venues): void {
            $name = trim(preg_replace('/\s+/u', ' ', $name) ?? $name);
            $key = BacklinkUrl::nameKey($name);

            if ($key === '' || mb_strlen($name) > 191) {
                return;
            }

            $venues[$key] ??= ['name' => $name, 'location_id' => $locationId, 'website_url' => null, 'contact_id' => null, 'contact_email' => null, 'evidence' => []];
            $venues[$key]['evidence'][] = $evidence;
        };

        $venueDefinitionIds = DB::table('custom_field_definitions')
            ->where('business_id', $business->id)
            ->where('entity', 'contact')
            ->whereNull('archived_at')
            ->where(fn ($q) => $q->where('key', 'like', '%venue%')->orWhere('label', 'like', '%venue%'))
            ->pluck('id')
            ->all();

        $venueOf = [];

        if ($venueDefinitionIds !== []) {
            foreach (DB::table('custom_field_values')->where('business_id', $business->id)->whereIn('definition_id', $venueDefinitionIds)
                ->whereNotNull('value_text')->limit(self::SCAN_LIMIT)->get(['contact_id', 'value_text']) as $row) {
                $venueOf[(int) $row->contact_id] = trim((string) $row->value_text);
            }
        }

        // Completed appointments (Location-scoped through business_locations; an appointment has no business_id of its own).
        $appointments = DB::table('appointments as a')
            ->join('business_locations as l', 'l.id', '=', 'a.business_location_id')
            ->where('l.business_id', $business->id)
            ->where('a.status', AppointmentStatus::Completed->value)
            ->orderByDesc('a.start_at')
            ->limit(self::SCAN_LIMIT)
            ->get(['a.id', 'a.contact_id', 'a.start_at', 'a.business_location_id', 'a.meeting_location_type', 'a.meeting_location_custom']);

        foreach ($appointments as $row) {
            $name = $venueOf[(int) $row->contact_id] ?? null;
            $name ??= $row->meeting_location_type === 'custom' ? trim((string) $row->meeting_location_custom) : null;

            if ($name !== null && $name !== '') {
                $add($name, (int) $row->business_location_id, [
                    'kind' => 'completed_appointment',
                    'label' => 'Completed booking on ' . date('M j, Y', strtotime((string) $row->start_at)),
                    'at' => (string) $row->start_at,
                    'ref' => 'appointment:' . $row->id,
                    'loc' => (int) $row->business_location_id,
                ]);
            }
        }

        // Won deals.
        $deals = DB::table('crm_opportunities')
            ->where('business_id', $business->id)
            ->where('status', 'won')
            ->whereNotNull('contact_id')
            ->orderByDesc('won_at')
            ->limit(self::SCAN_LIMIT)
            ->get(['id', 'contact_id', 'location_id', 'won_at', 'title']);

        foreach ($deals as $row) {
            $name = $venueOf[(int) $row->contact_id] ?? null;

            if ($name !== null && $name !== '') {
                $add($name, $row->location_id === null ? null : (int) $row->location_id, [
                    'kind' => 'won_deal',
                    'label' => 'Won deal "' . mb_substr((string) $row->title, 0, 80) . '"' . ($row->won_at ? ' on ' . date('M j, Y', strtotime((string) $row->won_at)) : ''),
                    'at' => $row->won_at === null ? null : (string) $row->won_at,
                    'ref' => 'deal:' . $row->id,
                    'loc' => $row->location_id === null ? null : (int) $row->location_id,
                ]);
            }
        }

        $this->attachPartnerContacts($business, $venues);

        return $venues;
    }

    /** @param array<string, array<string, mixed>> $venues */
    private function attachPartnerContacts(Business $business, array &$venues): void
    {
        if ($venues === []) {
            return;
        }

        $companyRows = DB::table('contacts as c')
            ->join('contacts_custom_field as v', 'v.contact_id', '=', 'c.id')
            ->join('contact_group_fields as f', 'f.id', '=', 'v.field_id')
            ->where('c.business_id', $business->id)
            ->where('f.tag', 'COMPANY')
            ->whereNotNull('v.value')
            ->orderBy('c.id')
            ->limit(self::SCAN_LIMIT)
            ->get(['c.id', 'v.value']);

        foreach ($companyRows as $row) {
            $key = BacklinkUrl::nameKey((string) $row->value);

            if (! isset($venues[$key]) || $venues[$key]['contact_id'] !== null) {
                continue;
            }

            $contact = \App\Models\Contacts::query()->where('business_id', $business->id)->find($row->id);

            if ($contact === null) {
                continue;
            }

            // A Location-bound contact (and the website it carries) is only attached to a venue of that same Location. A venue
            // shared by several Locations takes business-level contacts only, so no Location's contact reaches another's view.
            $venueLocation = BacklinkEvidence::locationOf((array) $venues[$key]['evidence']);

            if ($contact->location_id !== null) {
                if ($venueLocation !== null && (int) $contact->location_id !== $venueLocation) {
                    continue;
                }

                if ($venueLocation === null) {
                    if ($this->hasLocatedEvidence((array) $venues[$key]['evidence'])) {
                        continue;
                    }

                    $venues[$key]['evidence'][] = ['kind' => 'contact_location', 'label' => 'Saved contact at this location', 'ref' => 'contact:' . $contact->id, 'loc' => (int) $contact->location_id, 'at' => null];
                }
            }

            $venues[$key]['contact_id'] = (int) $contact->id;
            $venues[$key]['contact_email'] = $this->emails->singleAddressFor($contact);
            $venues[$key]['website_url'] ??= $this->websiteOf($business, $contact);
        }
    }

    private function websiteOf(Business $business, \App\Models\Contacts $contact): ?string
    {
        $values = DB::table('contacts_custom_field as v')
            ->join('contact_group_fields as f', 'f.id', '=', 'v.field_id')
            ->where('v.contact_id', $contact->id)
            ->where('f.tag', 'WEBSITE')
            ->pluck('v.value')
            ->all();

        $definitionIds = DB::table('custom_field_definitions')
            ->where('business_id', $business->id)->where('entity', 'contact')->whereNull('archived_at')
            ->where(fn ($q) => $q->where('key', 'like', '%website%')->orWhere('label', 'like', '%website%'))
            ->pluck('id');

        if ($definitionIds->isNotEmpty()) {
            $values = array_merge($values, DB::table('custom_field_values')
                ->where('contact_id', $contact->id)->whereIn('definition_id', $definitionIds)->pluck('value_text')->all());
        }

        foreach ($values as $value) {
            $url = BacklinkUrl::normalize((string) $value);

            if ($url !== null) {
                return $url;
            }
        }

        return null;
    }

    /** @param list<array<string, mixed>> $evidence */
    private function hasLocatedEvidence(array $evidence): bool
    {
        foreach ($evidence as $entry) {
            if (is_array($entry) && ($entry['loc'] ?? null) !== null) {
                return true;
            }
        }

        return false;
    }

    /** @param list<array<string, mixed>> $current @param list<array<string, mixed>> $fresh @return list<array<string, mixed>> */
    private function mergeEvidence(array $current, array $fresh): array
    {
        $byRef = [];

        foreach (array_merge($current, $fresh) as $item) {
            $byRef[(string) ($item['ref'] ?? md5(json_encode($item)))] = $item;
        }

        return array_slice(array_values($byRef), -20);
    }
}
