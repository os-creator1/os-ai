<?php

namespace App\Http\Controllers\Customer\Business;

use App\Enums\Entitlement\PlatformFeature;
use App\Http\Controllers\Customer\Business\Concerns\ResolvesBusinessTenancy;
use App\Http\Controllers\Customer\CustomerBaseController;
use App\Library\LocalSeo\AutoReviewRequester;
use App\Library\LocalSeo\EventFollowUpCompleter;
use App\Library\LocalSeo\EventFollowUpDetector;
use App\Library\Website\Setup\ServiceAreaList;
use App\Models\Business;
use App\Models\BusinessEventFollowUp;
use App\Models\BusinessLocalSeoSetting;
use App\Models\QuestionnaireResponse;
use App\Models\Website;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Local SEO "After every event" — the owner's page.
 *
 * One list of recently finished events. For each: confirm the venue and its city, add a few photos, done (or skip). Plus one
 * switch: send review requests automatically after every event. Tenancy chain as every SEO page: Workspace by uid ->
 * Business inside it -> access -> Active -> SeoModule entitlement -> view_seo (read) / manage_seo (write). Every mismatch
 * is 404; a follow-up is resolved by uid inside the Business only.
 */
class LocalSeoEventsController extends CustomerBaseController
{
    use ResolvesBusinessTenancy;

    public function __construct(
        private readonly EventFollowUpCompleter $completer,
        private readonly AutoReviewRequester $requester,
    ) {
    }

    public function events(string $workspaceUid, string $businessUid): View
    {
        [, $business] = $this->tenancy($workspaceUid, $businessUid);

        $this->authorize('view_seo');

        $followUps = BusinessEventFollowUp::query()
            ->where('business_id', $business->id)
            ->orderByRaw("status = 'pending' desc")
            ->orderByDesc('event_date')
            ->limit(60)
            ->get();

        return view('customer.business.seo.events', [
            'contactNames' => $this->contactNames($followUps->pluck('contact_id')->filter()->unique()->values()->all()),
            'workspaceUid' => $workspaceUid,
            'businessUid' => $businessUid,
            'business' => $business,
            'followUps' => $followUps,
            'settings' => BusinessLocalSeoSetting::for($business),
            'serviceAreas' => $this->serviceAreas($business),
            'hasReviewLink' => \App\Library\Business\BusinessLinks::reviewLink($business) !== null,
            'canManage' => Auth::user()->can('manage_seo'),
            'canSeeContacts' => Auth::user()->can('view_contact'),
        ]);
    }

    public function saveSettings(Request $request, string $workspaceUid, string $businessUid): RedirectResponse
    {
        [, $business] = $this->tenancy($workspaceUid, $businessUid);

        $this->authorize('manage_seo');

        $input = $request->validate([
            'auto_review_requests' => ['nullable', 'boolean'],
            'review_delay_hours' => ['nullable', 'integer', 'min:'.BusinessLocalSeoSetting::MIN_DELAY_HOURS, 'max:'.BusinessLocalSeoSetting::MAX_DELAY_HOURS],
        ]);

        BusinessLocalSeoSetting::query()->updateOrCreate(
            ['business_id' => $business->id],
            [
                'auto_review_requests' => (bool) ($input['auto_review_requests'] ?? false),
                'review_delay_hours' => (int) ($input['review_delay_hours'] ?? BusinessLocalSeoSetting::DEFAULT_DELAY_HOURS),
                'updated_by_user_id' => Auth::id(),
            ],
        );

        return $this->back($workspaceUid, $businessUid, ($input['auto_review_requests'] ?? false)
            ? 'Review requests will go out automatically after every event.'
            : 'Automatic review requests are off.');
    }

    public function complete(Request $request, string $workspaceUid, string $businessUid, string $followUpUid): RedirectResponse
    {
        [, $business] = $this->tenancy($workspaceUid, $businessUid);

        $this->authorize('manage_seo');

        $input = $request->validate([
            'venue_name' => ['nullable', 'string', 'max:160'],
            'venue_city' => ['nullable', 'string', 'max:120'],
            'photos' => ['nullable', 'array', 'max:'.EventFollowUpCompleter::MAX_PHOTOS],
            'photos.*' => ['file', 'image', 'max:15360'],
        ]);

        $followUp = $this->followUp($business, $followUpUid);

        try {
            $result = $this->completer->complete(Auth::user(), $business, $followUp, $input['venue_name'] ?? null, $input['venue_city'] ?? null, (array) $request->file('photos', []));
        } catch (ValidationException $e) {
            throw $e;
        }

        $parts = [];
        if ($result['photos'] > 0) {
            $parts[] = $result['photos'].' photo(s) added to your website gallery';
        }
        if ($result['area'] !== null) {
            $parts[] = 'saved as a local detail for that area (rebuild your website to publish it)';
        }
        if ($result['venue_added']) {
            $parts[] = 'venue added to Backlinks';
        }

        return $this->back($workspaceUid, $businessUid, $parts === [] ? 'Event saved.' : 'Event saved: '.implode('; ', $parts).'.');
    }

    public function skip(string $workspaceUid, string $businessUid, string $followUpUid): RedirectResponse
    {
        [, $business] = $this->tenancy($workspaceUid, $businessUid);

        $this->authorize('manage_seo');

        $this->completer->skip(Auth::user(), $business, $this->followUp($business, $followUpUid));

        return $this->back($workspaceUid, $businessUid, 'Event skipped.');
    }

    public function sync(string $workspaceUid, string $businessUid, EventFollowUpDetector $detector): RedirectResponse
    {
        [, $business] = $this->tenancy($workspaceUid, $businessUid);

        $this->authorize('manage_seo');

        $key = 'local-seo-events-sync:'.$business->id;
        if (RateLimiter::tooManyAttempts($key, 6)) {
            return $this->back($workspaceUid, $businessUid, 'Checked a moment ago. Try again in a few minutes.');
        }
        RateLimiter::hit($key, 600);

        $found = $detector->sync($business);
        $this->requester->schedule($business);

        return $this->back($workspaceUid, $businessUid, $found === 0 ? 'No new finished events found.' : $found.' finished event(s) found.');
    }

    /** @return array{0: \App\Models\Workspace, 1: Business} */
    private function tenancy(string $workspaceUid, string $businessUid): array
    {
        return $this->resolveEntitledBusinessTenancy($workspaceUid, $businessUid, PlatformFeature::SeoModule->value);
    }

    private function followUp(Business $business, string $uid): BusinessEventFollowUp
    {
        return BusinessEventFollowUp::query()->where('business_id', $business->id)->where('uid', $uid)->firstOrFail();
    }

    /** @return array<int, string> the website's saved service areas (the names an event city can be filed under) */
    private function serviceAreas(Business $business): array
    {
        $website = Website::query()->where('business_id', $business->id)->orderBy('id')->first();
        $response = $website === null ? null : QuestionnaireResponse::query()->where('website_id', $website->id)->orderByDesc('id')->first();

        return array_values(array_map(fn ($area) => trim(Str::before((string) $area, ',')),
            ServiceAreaList::normalize((array) ($response?->answer('service_area_cities') ?? []))));
    }

    private function back(string $workspaceUid, string $businessUid, string $message): RedirectResponse
    {
        return redirect()->route('customer.workspaces.businesses.seo.events.index', [$workspaceUid, $businessUid])->with(['status' => 'success', 'message' => $message]);
    }

    /**
     * Names live in the Contact's FIRST_NAME / LAST_NAME custom fields; read them for the whole page in one query.
     *
     * @param  list<int>  $contactIds
     * @return array<int, string>
     */
    private function contactNames(array $contactIds): array
    {
        if ($contactIds === []) {
            return [];
        }

        $names = [];
        DB::table('contacts_custom_field as v')
            ->join('contact_group_fields as f', 'f.id', '=', 'v.field_id')
            ->whereIn('v.contact_id', $contactIds)
            ->whereIn('f.tag', ['FIRST_NAME', 'LAST_NAME'])
            ->orderBy('v.contact_id')
            ->get(['v.contact_id', 'f.tag', 'v.value'])
            ->each(function ($row) use (&$names): void {
                $names[(int) $row->contact_id][$row->tag] = trim((string) $row->value);
            });

        return array_filter(array_map(
            static fn (array $parts): string => trim(($parts['FIRST_NAME'] ?? '').' '.($parts['LAST_NAME'] ?? '')),
            $names
        ), static fn (string $name): bool => $name !== '');
    }
}
