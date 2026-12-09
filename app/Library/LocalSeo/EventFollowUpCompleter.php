<?php

namespace App\Library\LocalSeo;

use App\Enums\Website\WebsiteAssetPurpose;
use App\Library\Seo\Backlinks\BacklinkUrl;
use App\Library\Website\Setup\ServiceAreaDetails;
use App\Library\Website\Setup\ServiceAreaList;
use App\Library\Website\WebsiteAssetUploadService;
use App\Models\Business;
use App\Models\BusinessEventFollowUp;
use App\Models\QuestionnaireResponse;
use App\Models\SeoBacklinkVenue;
use App\Models\User;
use App\Models\Website;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Local SEO "After every event" — the owner's one action after an event: confirm the venue and its city, add a few photos.
 * That single action feeds every local signal MotionGrove can honestly feed:
 *
 *   1. PHOTOS      each photo becomes a gallery asset of the Business's website, with a descriptive image description
 *                  ("Event at <venue>, <city>") the owner can edit later;
 *   2. AREA FACTS  when the city is one of the website's saved service areas, the venue and the photos are added to that
 *                  area's confirmed local details (`_service_area_details`) — exactly what LocalAreaUsefulness needs to give
 *                  the area a real page on the next rebuild. The website itself is NOT changed: pages change only when the
 *                  owner rebuilds and publishes (the generator's upgrade-safety rule);
 *   3. VENUE       the venue joins the Backlinks venue list with this event as relationship evidence, so a link request
 *                  can be drafted to a place the business has really worked.
 *
 * Only what the owner typed or uploaded is stored. Nothing is published, sent or rebuilt here.
 */
final class EventFollowUpCompleter
{
    public const MAX_PHOTOS = 6;

    public function __construct(private readonly WebsiteAssetUploadService $uploads)
    {
    }

    /**
     * @param  array<int, UploadedFile>  $photos
     * @return array{photos: int, area: ?string, venue_added: bool}
     *
     * @throws ValidationException
     */
    public function complete(User $actor, Business $business, BusinessEventFollowUp $followUp, ?string $venue, ?string $city, array $photos): array
    {
        if ((int) $followUp->business_id !== (int) $business->id) {
            abort(404);
        }

        $venue = $this->clean($venue, 160);
        $city = $this->clean($city, 120);
        $photos = array_values(array_filter($photos, fn ($f) => $f instanceof UploadedFile));

        if (count($photos) > self::MAX_PHOTOS) {
            throw ValidationException::withMessages(['photos' => 'Add up to '.self::MAX_PHOTOS.' photos per event.']);
        }

        $website = Website::query()->where('business_id', $business->id)->orderBy('id')->first();

        if ($photos !== [] && $website === null) {
            throw ValidationException::withMessages(['photos' => 'Create your website first, then add event photos to it.']);
        }

        $alt = $this->altText($venue, $city);
        $uids = [];

        foreach ($photos as $photo) {
            $uids[] = (string) $this->uploads->store($website, $photo, $alt, WebsiteAssetPurpose::Gallery)->uid;
        }

        $areaSlug = $website === null ? null : $this->addAreaFacts($website, $city, $venue, $uids);
        $venueAdded = $venue !== null && $this->addVenue($actor, $business, $followUp, $venue);

        $followUp->update([
            'venue_name' => $venue ?? $followUp->venue_name,
            'venue_city' => $city ?? $followUp->venue_city,
            'photo_asset_uids' => array_values(array_unique(array_merge((array) $followUp->photo_asset_uids, $uids))),
            'area_slug' => $areaSlug ?? $followUp->area_slug,
            'status' => BusinessEventFollowUp::STATUS_DONE,
            'completed_at' => now(),
            'completed_by_user_id' => $actor->id,
        ]);

        return ['photos' => count($uids), 'area' => $areaSlug, 'venue_added' => $venueAdded];
    }

    public function skip(User $actor, Business $business, BusinessEventFollowUp $followUp): void
    {
        if ((int) $followUp->business_id !== (int) $business->id) {
            abort(404);
        }

        $followUp->update(['status' => BusinessEventFollowUp::STATUS_SKIPPED, 'completed_at' => now(), 'completed_by_user_id' => $actor->id]);
    }

    public static function altText(?string $venue, ?string $city): ?string
    {
        $where = implode(', ', array_filter([$venue, $city]));

        return $where === '' ? null : 'Event at '.$where;
    }

    /** Adds the venue and photos to the matching service area's confirmed details. @return ?string the area's slug */
    private function addAreaFacts(Website $website, ?string $city, ?string $venue, array $photoUids): ?string
    {
        if ($city === null || ($venue === null && $photoUids === [])) {
            return null;
        }

        return DB::transaction(function () use ($website, $city, $venue, $photoUids) {
            $response = QuestionnaireResponse::query()
                ->where('website_id', $website->id)
                ->orderByDesc('id')
                ->lockForUpdate()
                ->first();

            if ($response === null) {
                return null;
            }

            $answers = (array) ($response->answers ?? []);
            $areas = ServiceAreaList::normalize((array) ($answers['service_area_cities'] ?? []));
            $wanted = mb_strtolower(trim(Str::before($city, ',')));
            $match = null;

            foreach ($areas as $area) {
                if (mb_strtolower(trim(Str::before($area, ','))) === $wanted) {
                    $match = $area;
                    break;
                }
            }

            if ($match === null) {
                return null;
            }

            $slug = Str::slug($match);
            $details = (array) ($answers[ServiceAreaDetails::ANSWER_KEY] ?? []);
            $entry = is_array($details[$slug] ?? null) ? $details[$slug] : ['name' => $match];
            $entry['name'] = $match;

            if ($venue !== null) {
                $venues = array_values(array_filter((array) ($entry['venues'] ?? []), 'is_string'));
                $known = array_map('mb_strtolower', $venues);
                if (! in_array(mb_strtolower($venue), $known, true)) {
                    $venues[] = $venue;
                }
                $entry['venues'] = array_slice($venues, -8);
            }

            if ($photoUids !== []) {
                $entry['photos'] = array_slice(array_values(array_unique(array_merge(array_filter((array) ($entry['photos'] ?? []), 'is_string'), $photoUids))), -6);
            }

            $details[$slug] = $entry;
            $answers[ServiceAreaDetails::ANSWER_KEY] = $details;

            $response->forceFill([
                'answers' => $answers,
                'answers_revision' => (int) $response->answers_revision + 1,
            ])->save();

            return $slug;
        });
    }

    private function addVenue(User $actor, Business $business, BusinessEventFollowUp $followUp, string $venue): bool
    {
        $key = BacklinkUrl::nameKey($venue);

        if ($key === '') {
            return false;
        }

        $evidence = [
            'kind' => 'event',
            'label' => 'Event on '.$followUp->event_date->toFormattedDateString(),
            'at' => $followUp->event_date->toDateString(),
            'ref' => 'event_followup:'.$followUp->uid,
            'loc' => $followUp->business_location_id,
        ];

        return DB::transaction(function () use ($actor, $business, $followUp, $venue, $key, $evidence) {
            $row = SeoBacklinkVenue::query()->where('business_id', $business->id)->where('name_key', $key)->lockForUpdate()->first();

            if ($row === null) {
                if (SeoBacklinkVenue::query()->where('business_id', $business->id)->count() >= app(\App\Library\Seo\Backlinks\BacklinkConfig::class)->maxVenuesPerBusiness()) {
                    return false;
                }

                SeoBacklinkVenue::query()->create([
                    'business_id' => $business->id,
                    'location_id' => $followUp->business_location_id,
                    'name' => $venue,
                    'name_key' => $key,
                    'relationship_evidence' => [$evidence],
                    'next_check_at' => now(),
                    'created_by_user_id' => $actor->id,
                ]);

                return true;
            }

            $existing = (array) $row->relationship_evidence;
            foreach ($existing as $entry) {
                if (is_array($entry) && ($entry['ref'] ?? null) === $evidence['ref']) {
                    return false;
                }
            }

            $existing[] = $evidence;
            $row->update(['relationship_evidence' => array_slice($existing, -20)]);

            return false;
        });
    }

    private function clean(?string $value, int $max): ?string
    {
        $value = trim(preg_replace('/\s+/u', ' ', strip_tags((string) $value)) ?? '');

        return $value === '' ? null : mb_substr($value, 0, $max);
    }
}
