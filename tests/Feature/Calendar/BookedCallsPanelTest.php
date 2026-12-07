<?php

namespace Tests\Feature\Calendar;

use App\Enums\Calendar\AppointmentStatus;
use App\Events\Calendar\AppointmentCancelled;
use App\Events\Calendar\AppointmentCompleted;
use App\Events\Calendar\AppointmentNoShow;
use App\Events\Calendar\AppointmentRescheduled;
use App\Events\Calendar\AppointmentScheduled;
use App\Models\Appointment;
use App\Models\BookingType;
use App\Models\BusinessLocation;
use App\Models\ContactGroupFields;
use App\Models\ContactsCustomField;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tests\Feature\Calendar\Concerns\CreatesCalendarHttpFixtures;
use Tests\TestCase;

/**
 * The Calendar's "Booked calls" panel: every call of ONE Location across all dates, independent of the grid's week.
 *
 * Clock frozen at Wed 2026-12-09 15:00 UTC (10:00 in the Business's America/New_York). The seeded cast, all at Location A
 * unless stated:
 *   THIS WEEK   Priya Thisweek   Fri 2026-12-11 10:00, scheduled        (staff: the bookable team member, Intro call)
 *   DISTANT     Marcus Distant   Tue 2027-06-15 11:00, scheduled        (Demo)
 *   PAST        Paula Past       2026-11-20 10:00, completed
 *   NEEDS       Nora Needs       today 08:00, scheduled but ended       (past, needs an outcome)
 *   CANCELLED   Carl Cancelled   Tue 2027-01-12 10:00, cancelled (a FUTURE date)
 *   HIDDEN      Henry Hidden     Location B, upcoming — a Location the signed-in member cannot reach
 *   FOREIGN     Faye Foreign     another Business entirely
 *
 * Entitlement is supplied by entitledCalendar(); tenancy and LocationAccessGuard are the real production code. Events are
 * faked, so no booking notification is ever produced.
 */
class BookedCallsPanelTest extends TestCase
{
    use RefreshDatabase;
    use CreatesCalendarHttpFixtures;

    private User $bookable;
    private BookingType $intro;
    private BookingType $demo;
    private BookingType $siblingType;

    /** @var array<string, Appointment> */
    private array $calls = [];

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-09 15:00:00', 'UTC'));
        Event::fake([AppointmentScheduled::class, AppointmentRescheduled::class, AppointmentCancelled::class, AppointmentCompleted::class, AppointmentNoShow::class]);

        $this->bootCalendarHttpFixtures();
        $this->entitledCalendar();

        $this->bookable = $this->bookableStaff();
        $this->bookable->forceFill(['first_name' => 'Tess', 'last_name' => 'Teammate'])->save();
        $this->admin->forceFill(['first_name' => 'Ada', 'last_name' => 'Admin'])->save();

        $this->intro = $this->bookingType($this->locationA, ['name' => 'Intro call', 'duration_minutes' => 30]);
        $this->demo = $this->bookingType($this->locationA, ['name' => 'Demo', 'duration_minutes' => 60]);
        $this->siblingType = $this->bookingType($this->locationB, ['name' => 'Sibling consult']);

        $this->calls['week'] = $this->makeCall($this->locationA, $this->intro, $this->bookable, 'Priya Thisweek', '2026-12-11 10:00');
        $this->calls['distant'] = $this->makeCall($this->locationA, $this->demo, $this->admin, 'Marcus Distant', '2027-06-15 11:00');
        $this->calls['past'] = $this->makeCall($this->locationA, $this->demo, $this->admin, 'Paula Past', '2026-11-20 10:00', AppointmentStatus::Completed);
        $this->calls['needs'] = $this->makeCall($this->locationA, $this->intro, $this->bookable, 'Nora Needs', '2026-12-09 08:00');
        $this->calls['cancelled'] = $this->makeCall($this->locationA, $this->intro, $this->bookable, 'Carl Cancelled', '2027-01-12 10:00', AppointmentStatus::Cancelled);
        $this->calls['hidden'] = $this->makeCall($this->locationB, $this->siblingType, $this->bookable, 'Henry Hidden', '2027-01-05 10:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    // -----------------------------------------------------------------
    // Fixtures
    // -----------------------------------------------------------------

    private function makeCall(BusinessLocation $location, BookingType $type, User $staff, string $person, string $localStart, AppointmentStatus $status = AppointmentStatus::Scheduled, ?int $businessId = null): Appointment
    {
        [$first, $last] = explode(' ', $person, 2);
        $start = Carbon::parse($localStart, 'America/New_York')->utc();
        $contactId = $this->namedContact($first, $last, $location, $businessId);

        return Appointment::create([
            'business_location_id' => $location->id,
            'booking_type_id' => $type->id,
            'staff_user_id' => $staff->id,
            'contact_id' => $contactId,
            'status' => $status,
            'start_at' => $start,
            'end_at' => $start->copy()->addMinutes((int) $type->duration_minutes),
            'reschedule_count' => 0,
        ]);
    }

    private function namedContact(string $first, string $last, BusinessLocation $location, ?int $businessId = null): int
    {
        $business = $businessId ?? $this->business->id;
        $customerId = DB::table('businesses')->where('id', $business)->value('customer_id');
        $group = DB::table('contact_groups')->insertGetId([
            'customer_id' => $customerId, 'business_id' => $business, 'name' => 'Group ' . Str::random(6), 'status' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $contactId = DB::table('contacts')->insertGetId([
            'uid' => (string) Str::uuid(), 'customer_id' => $customerId, 'business_id' => $business, 'location_id' => $location->id,
            'group_id' => $group, 'phone' => '1415555' . random_int(1000, 9999), 'status' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);

        foreach (['FIRST_NAME' => $first, 'LAST_NAME' => $last, 'EMAIL' => strtolower($first) . '@example.test', 'COMPANY' => $last . ' Co'] as $tag => $value) {
            $field = ContactGroupFields::query()->firstOrCreate(
                ['contact_group_id' => $group, 'tag' => $tag],
                ['label' => ucfirst(strtolower($tag)), 'type' => 'text', 'visible' => true, 'required' => false],
            );
            ContactsCustomField::create(['contact_id' => $contactId, 'field_id' => $field->id, 'value' => $value]);
        }

        return $contactId;
    }

    private function listUrl(array $query = [], ?BusinessLocation $location = null): string
    {
        $url = $this->calendarUrl('booked-calls', $this->scopeFor($location ?? $this->locationA));

        return $query === [] ? $url : $url . '?' . http_build_query($query);
    }

    private function scheduleUrl(array $query = []): string
    {
        return $this->calendarUrl('schedule', $this->scopeFor($this->locationA)) . ($query === [] ? '' : '?' . http_build_query($query));
    }

    /** @return array<string, mixed> */
    private function fetch(array $query = [], ?BusinessLocation $location = null): array
    {
        return $this->getJson($this->listUrl($query, $location))->assertOk()->json();
    }

    /** @return list<string> the names on the rows of one response, in order */
    private function names(array $payload): array
    {
        preg_match_all('#<button type="button" class="bc-name"[^>]*>([^<]+)</button>#', $payload['rows_html'], $m);

        return array_map('html_entity_decode', $m[1]);
    }

    /** @return list<array<string, mixed>> the drawer payload of every row */
    private function rows(array $payload): array
    {
        preg_match_all('#data-call="([^"]*)"#', $payload['rows_html'], $m);

        return array_map(fn (string $json): array => json_decode(html_entity_decode($json), true), $m[1]);
    }

    private function panelHtml(string $html): string
    {
        preg_match('#<section class="bc".*?</section>#s', $html, $m);

        return $m[0] ?? '';
    }

    private function asOwner(): void
    {
        $this->authenticate($this->owner->user);
    }

    // -----------------------------------------------------------------
    // Distance, search, order
    // -----------------------------------------------------------------

    public function test_upcoming_is_the_default_soonest_first_and_reaches_a_call_months_away(): void
    {
        $this->asOwner();

        $payload = $this->fetch();

        $this->assertSame('upcoming', $payload['tab']);
        $this->assertSame(['Priya Thisweek', 'Marcus Distant'], $this->names($payload), 'soonest first; the June call needs no grid navigation');
        $this->assertSame(2, $payload['total']);
    }

    public function test_the_first_paint_is_the_same_default_list_without_any_script(): void
    {
        $this->asOwner();

        $html = $this->get($this->scheduleUrl())->assertOk()->getContent();
        $panel = $this->panelHtml($html);

        $this->assertStringContainsString('Marcus Distant', $panel);
        $this->assertStringContainsString('Priya Thisweek', $panel);
        $this->assertStringNotContainsString('Carl Cancelled', $panel);
        $this->assertStringNotContainsString('Paula Past', $panel);
        preg_match('#data-bc-jump>(.*?)</a>#s', $html, $jump);
        $this->assertStringContainsString('2 upcoming calls', trim(preg_replace('/\s+/', ' ', strip_tags($jump[1] ?? ''))));
    }

    public function test_search_finds_the_distant_call_across_the_whole_dataset(): void
    {
        $this->asOwner();

        $this->assertSame(['Marcus Distant'], $this->names($this->fetch(['q' => 'Distant'])));
        $this->assertSame(['Marcus Distant'], $this->names($this->fetch(['q' => 'marcus distant'])), 'a full name matches across first and last name');
        $this->assertSame(['Marcus Distant'], $this->names($this->fetch(['q' => 'Distant Co'])), 'company is searchable');
        $this->assertSame(['Marcus Distant'], $this->names($this->fetch(['q' => 'Demo'])), 'call type name is searchable');

        $none = $this->fetch(['q' => 'Nobody Atall']);
        $this->assertSame([], $this->names($none));
        $this->assertStringContainsString('No calls match', $none['rows_html']);
        $this->assertStringContainsString('data-bc-clear', $none['rows_html']);
    }

    public function test_search_counts_and_sorting_apply_before_paging(): void
    {
        $this->asOwner();
        // 11 more "Rowan" calls (two pages' worth), all same start time to force the tie-break.
        for ($i = 1; $i <= 11; $i++) {
            $this->makeCall($this->locationA, $this->intro, $this->bookable, 'Rowan R' . $i, '2027-02-02 09:00');
        }

        $first = $this->fetch(['q' => 'Rowan']);

        $this->assertSame(11, $first['total'], 'the total is the whole matching set, not the page');
        $this->assertCount(8, $this->names($first));
        $this->assertSame(3, $first['remaining']);
        $this->assertStringContainsString('Show more (3 left)', $first['footer_html']);
        $this->assertStringContainsString('<span>11</span>', $first['rows_html'], 'the date-group count covers the full matching set');
    }

    // -----------------------------------------------------------------
    // Tabs and counts
    // -----------------------------------------------------------------

    public function test_tabs_and_counts_are_correct_and_a_cancelled_future_call_is_only_under_cancelled(): void
    {
        $this->asOwner();

        $upcoming = $this->fetch(['tab' => 'upcoming']);
        $past = $this->fetch(['tab' => 'past']);
        $cancelled = $this->fetch(['tab' => 'cancelled']);
        $all = $this->fetch(['tab' => 'all']);

        $this->assertSame(['upcoming' => 2, 'past' => 2, 'cancelled' => 1, 'all' => 5, 'needs_outcome' => 1], $upcoming['counts']);

        $this->assertSame(['Priya Thisweek', 'Marcus Distant'], $this->names($upcoming));
        $this->assertSame(['Nora Needs', 'Paula Past'], $this->names($past), 'most recent first; a scheduled call that already ended is past');
        $this->assertSame(['Carl Cancelled'], $this->names($cancelled), 'cancelled belongs here even though its date is in the future');
        $this->assertNotContains('Carl Cancelled', $this->names($upcoming));
        $this->assertSame(['Marcus Distant', 'Carl Cancelled', 'Priya Thisweek', 'Nora Needs', 'Paula Past'], $this->names($all));

        // The pill says what the engine will do with the row.
        $byName = [];
        foreach ($this->rows($all) as $row) {
            $byName[$row['contact']['name']] = $row['pill']['label'];
        }
        $this->assertSame(['Marcus Distant' => 'Confirmed', 'Carl Cancelled' => 'Cancelled', 'Priya Thisweek' => 'Confirmed', 'Nora Needs' => 'Add outcome', 'Paula Past' => 'Completed'], $byName);
    }

    public function test_an_unknown_tab_falls_back_to_upcoming(): void
    {
        $this->asOwner();

        $this->assertSame('upcoming', $this->fetch(['tab' => 'bogus'])['tab']);
    }

    // -----------------------------------------------------------------
    // The grid never moves the list
    // -----------------------------------------------------------------

    public function test_changing_the_grid_range_never_changes_the_list_counts_or_filters(): void
    {
        $this->asOwner();

        $ranges = [
            [],
            ['view' => 'week', 'date' => '2026-12-07'],
            ['view' => 'week', 'date' => '2027-06-14'],
            ['view' => 'week', 'date' => '2025-01-06', 'days' => 14],
            ['view' => 'day', 'date' => '2027-06-15'],
            ['view' => 'week', 'date' => '2026-12-07', 'focus' => $this->calls['distant']->uid],
        ];

        $panels = [];
        $links = [];

        foreach ($ranges as $range) {
            $html = $this->get($this->scheduleUrl($range))->assertOk()->getContent();
            $panels[] = $this->panelHtml($html);
            preg_match('#data-bc-upcoming-count>(\d+)<#', $html, $m);
            $links[] = $m[1];
        }

        $this->assertNotSame('', $panels[0]);
        $this->assertCount(1, array_unique($panels), 'the panel markup is identical for every grid range');
        $this->assertSame(['2'], array_unique($links), 'so is the upcoming-count link');

        // The grid itself did move: the distant call is only in the June week's events.
        $june = $this->get($this->scheduleUrl(['view' => 'week', 'date' => '2027-06-14']))->getContent();
        $december = $this->get($this->scheduleUrl(['view' => 'week', 'date' => '2026-12-07']))->getContent();
        $this->assertContains($this->calls['distant']->uid, $this->gridEventUids($june));
        $this->assertNotContains($this->calls['distant']->uid, $this->gridEventUids($december));
        $this->assertContains($this->calls['week']->uid, $this->gridEventUids($december));
    }

    public function test_the_list_endpoint_has_no_notion_of_the_grid_range(): void
    {
        $this->asOwner();

        $plain = $this->fetch();

        $this->assertSame($plain, $this->fetch(['view' => 'week', 'date' => '2025-01-06', 'days' => 14]), 'range parameters are ignored');
    }

    public function test_show_in_calendar_links_to_the_calls_own_week_and_highlights_it_in_the_grid(): void
    {
        $this->asOwner();

        $row = collect($this->rows($this->fetch()))->firstWhere('uid', $this->calls['distant']->uid);

        $this->assertStringContainsString('view=week', $row['urls']['calendar']);
        $this->assertStringContainsString('date=2027-06-15', $row['urls']['calendar']);
        $this->assertStringContainsString('focus=' . $this->calls['distant']->uid, $row['urls']['calendar']);

        $html = $this->get($row['urls']['calendar'])->assertOk()->getContent();
        $events = json_decode(preg_match('#data-role="calendar-events">(.*?)</script>#s', $html, $m) ? $m[1] : '[]', true);
        $focused = array_values(array_filter($events, fn (array $e): bool => $e['extendedProps']['focus'] ?? false));

        $this->assertCount(1, $focused);
        $this->assertSame($this->calls['distant']->uid, $focused[0]['id']);
        $this->assertContains('calendar-event-focus', $focused[0]['classNames']);
    }

    // -----------------------------------------------------------------
    // Show more
    // -----------------------------------------------------------------

    public function test_show_more_pages_through_the_whole_set_without_duplicates_or_gaps_even_when_the_list_changes_underneath(): void
    {
        $this->asOwner();
        $expected = [$this->calls['week']->uid, $this->calls['distant']->uid];

        for ($i = 1; $i <= 23; $i++) {
            // Ties on the start time: the keyset needs the id tie-break to stay stable.
            $expected[] = $this->makeCall($this->locationA, $this->intro, $this->bookable, 'Bulk B' . $i, $i <= 12 ? '2027-03-02 09:00' : '2027-03-' . (3 + $i % 5) . ' 09:00')->uid;
        }

        $seen = [];
        $query = ['limit' => 8];
        $remaining = null;
        $pages = 0;
        $lastGroup = null;

        do {
            $payload = $this->fetch($query);
            $pages++;

            foreach ($this->rows($payload) as $row) {
                $seen[] = $row['uid'];
            }

            $this->assertSame(25, $payload['total'], 'the total never depends on the page');

            if ($remaining !== null) {
                $this->assertLessThan($remaining, $payload['remaining']);
            }
            $remaining = $payload['remaining'];

            // Another call is booked and one is cancelled between two "Show more" clicks: nothing repeats or is skipped.
            if ($pages === 1) {
                $this->calls['week']->update(['status' => AppointmentStatus::Cancelled]);
                $late = $this->makeCall($this->locationA, $this->intro, $this->bookable, 'Late Booked', '2027-03-01 08:00');
            }

            $query = ['limit' => 8, 'cursor' => $payload['next_cursor'], 'last_group' => $payload['last_group']];
        } while ($payload['next_cursor'] !== null && $pages < 10);

        $this->assertSame($seen, array_values(array_unique($seen)), 'no row is ever shown twice');
        $this->assertCount(25, $seen, 'every call that existed when paging began is reached (25 rows, 3 pages of 8 + 1)');
        $this->assertSame(0, $remaining);
        $this->assertEqualsCanonicalizing($expected, $seen);
        $this->assertNotContains($late->uid, $seen, 'a row inserted behind the cursor is not smuggled into a later page');
    }

    public function test_a_show_more_page_does_not_repeat_the_date_header_it_continues(): void
    {
        $this->asOwner();
        for ($i = 1; $i <= 9; $i++) {
            $this->makeCall($this->locationA, $this->intro, $this->bookable, 'Same Day S' . $i, '2027-02-02 09:00');
        }

        $first = $this->fetch(['tab' => 'all', 'q' => 'Same Day', 'limit' => 4]);
        $second = $this->fetch(['tab' => 'all', 'q' => 'Same Day', 'limit' => 4, 'cursor' => $first['next_cursor'], 'last_group' => $first['last_group']]);

        $this->assertStringContainsString('class="bc-group"', $first['rows_html']);
        $this->assertStringNotContainsString('class="bc-group"', $second['rows_html'], 'same month: the group simply continues');
    }

    public function test_a_month_never_gets_two_headers_when_past_and_far_future_calls_share_it(): void
    {
        $this->asOwner();
        // "Now" is Dec 9: Dec 2 is past, Dec 28 is 19 days out — same month, but separated by the near-window groups.
        $this->makeCall($this->locationA, $this->intro, $this->bookable, 'Early Dec', '2026-12-02 10:00', AppointmentStatus::Completed);
        $this->makeCall($this->locationA, $this->intro, $this->bookable, 'Late Dec', '2026-12-28 10:00');

        $payload = $this->fetch(['tab' => 'all', 'limit' => 200]);
        preg_match_all('#data-group="([^"]+)"><span>([^<]+)</span><span>(\d+)</span>#', $payload['rows_html'], $m, PREG_SET_ORDER);

        $keys = array_column($m, 1);
        $this->assertSame($keys, array_values(array_unique($keys)), 'every header key appears once');
        $this->assertContains('m:2026-12', $keys);
        $this->assertContains('p:2026-12', $keys);
        $counts = array_column($m, 3, 1);
        $this->assertSame('1', $counts['m:2026-12']);
        $this->assertSame('1', $counts['p:2026-12']);
    }

    // -----------------------------------------------------------------
    // Filters
    // -----------------------------------------------------------------

    public function test_call_type_and_team_member_filters_narrow_the_full_set(): void
    {
        $this->asOwner();

        $this->assertSame(['Marcus Distant'], $this->names($this->fetch(['type' => $this->demo->uid])));
        $this->assertSame(['Priya Thisweek'], $this->names($this->fetch(['type' => $this->intro->uid])));
        $this->assertSame(['Priya Thisweek'], $this->names($this->fetch(['staff' => (string) $this->bookable->id])));
        $this->assertSame(['Marcus Distant'], $this->names($this->fetch(['staff' => (string) $this->admin->id])));
        $this->assertSame([], $this->names($this->fetch(['type' => $this->demo->uid, 'staff' => (string) $this->bookable->id])));
        $this->assertSame(['Nora Needs'], $this->names($this->fetch(['tab' => 'past', 'type' => $this->intro->uid])));

        // The filter options themselves only offer what exists at this Location.
        $html = $this->get($this->scheduleUrl())->getContent();
        $this->assertStringContainsString('Intro call', $this->panelHtml($html));
        $this->assertStringNotContainsString('Sibling consult', $this->panelHtml($html));
    }

    // -----------------------------------------------------------------
    // Access
    // -----------------------------------------------------------------

    public function test_a_call_at_a_location_the_member_cannot_reach_appears_nowhere(): void
    {
        $member = $this->memberGrantedOnly($this->locationA);
        $this->authenticate($member);

        $hidden = $this->calls['hidden'];

        // The member's own Location lists only its own calls and counts only them.
        $upcoming = $this->fetch();
        $this->assertSame(['Priya Thisweek', 'Marcus Distant'], $this->names($upcoming));
        $this->assertSame(5, $upcoming['counts']['all']);

        foreach (['upcoming', 'past', 'cancelled', 'all'] as $tab) {
            $payload = $this->fetch(['tab' => $tab]);
            $this->assertStringNotContainsString('Henry', $payload['rows_html']);
            $this->assertStringNotContainsString($hidden->uid, $payload['rows_html']);
        }

        // Neither search, the type filter nor a guessed type uid of the other Location can reach it.
        $this->assertSame([], $this->names($this->fetch(['tab' => 'all', 'q' => 'Henry'])));
        $this->assertSame([], $this->names($this->fetch(['tab' => 'all', 'q' => 'Sibling'])));
        $this->assertSame([], $this->names($this->fetch(['tab' => 'all', 'type' => $this->siblingType->uid])));

        // The page that embeds the panel does not mention it either.
        $page = $this->get($this->scheduleUrl())->assertOk()->getContent();
        $this->assertStringNotContainsString('Henry', $page);
        $this->assertStringNotContainsString($hidden->uid, $page);
        $this->assertStringNotContainsString('Sibling consult', $page);

        // And the Location itself is a plain 404, indistinguishable from one that does not exist.
        $this->getJson($this->listUrl([], $this->locationB))->assertNotFound();
        $this->get($this->calendarUrl('schedule', $this->scopeFor($this->locationB)))->assertNotFound();
    }

    public function test_each_location_has_its_own_list_and_the_panel_names_its_location(): void
    {
        $this->asOwner();

        // The owner reaches both Locations; each page lists only its own calls, labelled with its own name.
        $pageA = $this->get($this->scheduleUrl())->assertOk()->getContent();
        $this->assertStringContainsString($this->locationA->name, $this->panelHtml($pageA));
        $this->assertStringContainsString('data-role="booked-calls-location"', $pageA);

        $b = $this->getJson($this->listUrl(['tab' => 'all'], $this->locationB))->assertOk()->json();
        $this->assertSame(['Henry Hidden'], array_map(fn ($r) => $r['contact']['name'], $this->rows($b)));
        $this->assertSame(1, $b['counts']['all']);
        $this->assertSame(5, $this->fetch(['tab' => 'all'])['counts']['all']);
        $this->assertStringNotContainsString('Henry', $this->panelHtml($pageA));

        $pageB = $this->get($this->calendarUrl('schedule', $this->scopeFor($this->locationB)))->assertOk()->getContent();
        $this->assertStringContainsString($this->locationB->name, $this->panelHtml($pageB));
        $this->assertStringNotContainsString('Marcus', $this->panelHtml($pageB));
    }

    public function test_another_business_cannot_be_listed_through_this_one(): void
    {
        [$foreignBusiness, $foreignLocation] = $this->foreignBusinessWithLocation();
        $foreignType = $this->bookingType($foreignLocation, ['name' => 'Foreign type']);
        $this->makeCall($foreignLocation, $foreignType, $this->bookable, 'Faye Foreign', '2027-01-05 10:00', AppointmentStatus::Scheduled, (int) $foreignBusiness->id);

        $this->asOwner();

        foreach (['upcoming', 'all'] as $tab) {
            $this->assertStringNotContainsString('Faye', $this->fetch(['tab' => $tab, 'q' => ''])['rows_html']);
        }
        $this->assertSame([], $this->names($this->fetch(['tab' => 'all', 'q' => 'Faye'])));
        $this->assertSame(5, $this->fetch()['counts']['all']);

        // This Business's route with the foreign Location's uid does not resolve.
        $this->getJson($this->calendarUrl('booked-calls', [$this->workspace->uid, $this->business->uid, $foreignLocation->uid]))->assertNotFound();
    }

    public function test_the_endpoint_needs_a_signed_in_user(): void
    {
        $this->getJson($this->listUrl())->assertUnauthorized();
    }

    // -----------------------------------------------------------------
    // Row actions follow the booking rules
    // -----------------------------------------------------------------

    public function test_only_the_actions_the_engine_would_accept_are_offered(): void
    {
        $this->asOwner();

        $byName = [];
        foreach ($this->rows($this->fetch(['tab' => 'all'])) as $row) {
            $byName[$row['contact']['name']] = $row['can'];
        }

        $this->assertSame(['reschedule' => true, 'cancel' => true, 'outcome' => false], $byName['Priya Thisweek']);
        $this->assertSame(['reschedule' => false, 'cancel' => false, 'outcome' => true], $byName['Nora Needs']);
        $this->assertSame(['reschedule' => false, 'cancel' => false, 'outcome' => false], $byName['Paula Past'], 'completed is terminal');
        $this->assertSame(['reschedule' => false, 'cancel' => false, 'outcome' => false], $byName['Carl Cancelled'], 'cancelled is terminal');
    }

    public function test_rescheduling_is_not_offered_when_no_free_times_can_be_listed(): void
    {
        $this->asOwner();
        $this->intro->update(['is_active' => false]);

        $row = collect($this->rows($this->fetch()))->firstWhere('uid', $this->calls['week']->uid);

        $this->assertFalse($row['can']['reschedule'], 'an inactive call type has no offered times');
        $this->assertTrue($row['can']['cancel']);
    }

    public function test_the_drawer_payload_carries_real_type_person_timezone_and_status(): void
    {
        $this->asOwner();

        $row = collect($this->rows($this->fetch()))->firstWhere('uid', $this->calls['distant']->uid);

        $this->assertSame('Marcus Distant', $row['contact']['name']);
        $this->assertSame('marcus@example.test', $row['contact']['email']);
        $this->assertSame('Distant Co', $row['contact']['company']);
        $this->assertSame('Demo', $row['type']['name']);
        $this->assertSame('Ada Admin', $row['staff']['name']);
        $this->assertSame('11:00 AM', $row['time'], "shown in the Business's own zone (America/New_York), not UTC");
        $this->assertSame('2027-06-15', $row['date']);
        $this->assertSame(60, $row['minutes']);
        $this->assertSame('Confirmed', $row['pill']['label']);
    }

    // -----------------------------------------------------------------
    // Changes go through the existing engine routes and refresh both surfaces
    // -----------------------------------------------------------------

    private function act(string $action, Appointment $appointment, array $data = [])
    {
        return $this->postJson($this->calendarUrl('appointments.' . $action, array_merge($this->scopeFor($this->locationA), [$appointment->uid])), $data);
    }

    public function test_cancelling_from_the_drawer_moves_the_call_to_cancelled_and_updates_the_counts(): void
    {
        $this->asOwner();

        $this->act('cancel', $this->calls['distant'], ['reason' => 'Customer asked'])
            ->assertOk()->assertJson(['status' => 'success', 'message' => 'Appointment cancelled.']);

        $this->assertSame(AppointmentStatus::Cancelled, $this->calls['distant']->fresh()->status);

        $this->assertSame(['Priya Thisweek'], $this->names($this->fetch(['tab' => 'upcoming'])));
        $this->assertContains('Marcus Distant', $this->names($this->fetch(['tab' => 'cancelled'])));
        $this->assertSame(['upcoming' => 1, 'past' => 2, 'cancelled' => 2, 'all' => 5, 'needs_outcome' => 1], $this->fetch()['counts']);
    }

    public function test_recording_an_outcome_from_the_drawer_clears_the_needs_outcome_pill(): void
    {
        $this->asOwner();

        $this->act('no-show', $this->calls['needs'])->assertOk()->assertJson(['status' => 'success']);

        $this->assertSame(AppointmentStatus::NoShow, $this->calls['needs']->fresh()->status);
        $counts = $this->fetch()['counts'];
        $this->assertSame(0, $counts['needs_outcome']);
        $this->assertSame(2, $counts['past'], 'it stays in Past, now with an outcome');
        $this->assertContains('No-show', collect($this->rows($this->fetch(['tab' => 'past'])))->pluck('pill.label')->all());
    }

    public function test_rescheduling_from_the_drawer_moves_the_call_and_the_grid_follows(): void
    {
        $this->asOwner();
        $moved = $this->calls['week'];

        $this->act('reschedule', $moved, ['date' => '2026-12-14', 'time' => '10:00', 'staff' => $this->bookable->id])
            ->assertOk()->assertJson(['status' => 'success', 'message' => 'Appointment rescheduled.']);

        $row = collect($this->rows($this->fetch()))->firstWhere('uid', $moved->uid);
        $this->assertSame('2026-12-14', $row['date']);
        $this->assertSame(1, $row['reschedules']);

        $this->assertContains($moved->uid, $this->gridEventUids($this->get($this->scheduleUrl(['view' => 'week', 'date' => '2026-12-14']))->getContent()));
        $this->assertNotContains($moved->uid, $this->gridEventUids($this->get($this->scheduleUrl(['view' => 'week', 'date' => '2026-12-07']))->getContent()));
    }

    public function test_an_engine_refusal_is_returned_as_is_and_nothing_changes(): void
    {
        $this->asOwner();
        $before = $this->calls['week']->fresh();

        // Sunday: the member has Monday hours only.
        $response = $this->act('reschedule', $before, ['date' => '2026-12-13', 'time' => '10:00', 'staff' => $this->bookable->id]);

        $response->assertStatus(422)->assertJson(['status' => 'error']);
        $this->assertStringContainsString('not available', $response->json('message'));
        $this->assertEquals($before->start_at, $this->calls['week']->fresh()->start_at);

        // A call that has already moved on is refused, not silently re-applied.
        $this->act('cancel', $this->calls['past'])->assertStatus(422)->assertJson(['status' => 'error']);
    }

    public function test_the_actions_still_answer_a_normal_form_post_with_a_redirect(): void
    {
        $this->asOwner();

        $this->calls['distant']->refresh();

        $this->from('/x')
            ->post($this->calendarUrl('appointments.cancel', array_merge($this->scopeFor($this->locationA), [$this->calls['distant']->uid])))
            ->assertRedirect();

        $this->assertSame(AppointmentStatus::Cancelled, $this->calls['distant']->fresh()->status);
    }

    public function test_a_member_cannot_act_on_a_call_of_a_location_they_cannot_reach(): void
    {
        $this->authenticate($this->memberGrantedOnly($this->locationA));

        $this->postJson($this->calendarUrl('appointments.cancel', array_merge($this->scopeFor($this->locationB), [$this->calls['hidden']->uid])))->assertNotFound();
        $this->assertSame(AppointmentStatus::Scheduled, $this->calls['hidden']->fresh()->status);

        // Nor through the reachable Location with the hidden call's uid.
        $this->postJson($this->calendarUrl('appointments.cancel', array_merge($this->scopeFor($this->locationA), [$this->calls['hidden']->uid])))->assertNotFound();
    }

    // -----------------------------------------------------------------
    // Empty states
    // -----------------------------------------------------------------

    public function test_empty_states_differ_for_no_calls_and_no_matches(): void
    {
        $this->asOwner();
        Appointment::query()->where('business_location_id', $this->locationA->id)->delete();

        $upcoming = $this->fetch();
        $this->assertStringContainsString('No upcoming calls', $upcoming['rows_html']);
        $this->assertStringContainsString('Book a call', $upcoming['rows_html']);
        $this->assertSame('', trim($upcoming['footer_html']));

        $this->assertStringContainsString('Nothing here yet', $this->fetch(['tab' => 'cancelled'])['rows_html']);
        $this->assertStringContainsString('No calls match', $this->fetch(['q' => 'anything'])['rows_html']);
    }
}
