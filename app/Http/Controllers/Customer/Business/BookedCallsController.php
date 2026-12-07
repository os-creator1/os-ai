<?php

namespace App\Http\Controllers\Customer\Business;

use App\Enums\Entitlement\PlatformFeature;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Customer\Business\Concerns\ResolvesBusinessTenancy;
use App\Library\Calendar\BookedCalls;
use App\Library\Calendar\BookedCallsPanel;
use App\Library\Calendar\CalendarLocationResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * The "Booked calls" panel's one read endpoint: the calls of ONE Location, across all dates, for a tab, a search, a
 * call-type and team-member filter, and a keyset cursor. It answers tabs, filters, "Show more" and the refresh after a
 * change; the first paint is rendered by CalendarController::show from the same BookedCallsPanel.
 *
 * Same three gates as every Calendar action, in this order: tenancy, the Calendar entitlement decision, then
 * LocationAccessGuard for the exact Location (404 for anything the actor cannot reach, indistinguishable from "not there").
 * It never reads the grid's week: nothing about the visible range is an input here.
 */
class BookedCallsController extends Controller
{
    use ResolvesBusinessTenancy;

    public function __construct(
        private readonly CalendarLocationResolver $locations,
        private readonly BookedCalls $calls,
        private readonly BookedCallsPanel $panel,
    ) {
    }

    public function index(Request $request, string $workspaceUid, string $businessUid, string $locationUid): JsonResponse
    {
        [$workspace, $business] = $this->resolveEntitledBusinessTenancy($workspaceUid, $businessUid, PlatformFeature::Calendar->value);

        $location = $this->locations->resolveForActor($business, $locationUid, (int) Auth::id()) ?? abort(404);

        $text = static fn (string $key, int $max = 100): string => is_string($value = $request->query($key)) ? mb_substr(trim($value), 0, $max) : '';

        $filters = [
            'tab' => $this->calls->tab($request->query('tab')),
            'q' => $text('q'),
            'type' => $text('type', 64),
            'staff' => $text('staff', 20),
        ];

        $limit = ctype_digit((string) $request->query('limit', '')) ? (int) $request->query('limit') : BookedCalls::PAGE_SIZE;
        $cursor = is_string($request->query('cursor')) ? $request->query('cursor') : null;
        $lastGroup = $text('last_group', 40) ?: null;
        $timezone = (string) ($business->timezone ?: config('app.timezone', 'UTC'));

        $page = $this->panel->page($workspace, $business, $location, $timezone, $filters, $cursor, $limit, $lastGroup);
        $append = $cursor !== null;

        return response()->json([
            'tab' => $page['tab'],
            'counts' => $this->calls->counts($location),
            'total' => $page['total'],
            'shown' => $page['shown'],
            'remaining' => $page['remaining'],
            'next_cursor' => $page['next_cursor'],
            'last_group' => $page['last_group'],
            'rows_html' => view('customer.business.calendar._booked-calls-rows', ['page' => $page, 'append' => $append, 'scope' => [$workspace->uid, $business->uid, $location->uid]])->render(),
            'footer_html' => view('customer.business.calendar._booked-calls-footer', ['page' => $page])->render(),
        ])->header('Cache-Control', 'no-store');
    }
}
