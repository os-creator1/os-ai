<?php

namespace Tests\Feature\Seo\Backlinks;

use App\Enums\Seo\SeoBacklinkStatus;
use App\Library\Dashboard\DashboardSnapshot;
use App\Library\Seo\Backlinks\BacklinkScanner;
use App\Library\Seo\Backlinks\BacklinkSourceCollector;
use App\Library\Seo\Backlinks\SeoBacklinkManager;
use App\Models\BusinessLocation;
use App\Models\SeoBacklinkOpportunity;
use App\Models\SeoBacklinkRequest;
use App\Models\SeoBacklinkVenue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * One Business, Locations A and B. The owner reaches both; staff are restricted to A. A venue shared by A and B and a
 * B-only venue exist. Nothing of B (its records, contacts, completed events, request history) may reach the A-only
 * teammate through lists, counts, the Next Step, drawer links, shared-venue evidence or a direct request.
 */
class BacklinksLocationAccessTest extends TestCase
{
    use CreatesBacklinkFixtures;
    use RefreshDatabase;

    private $owner;
    private $business;
    private BusinessLocation $a;
    private BusinessLocation $b;
    private $staff;
    private SeoBacklinkOpportunity $shared;
    private SeoBacklinkOpportunity $bOnly;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->freezeClock();
        $this->bootBacklinkWorld();

        [$this->owner, $this->business] = $this->backlinkTenant();
        $this->emailAccount($this->business);
        $this->a = BusinessLocation::query()->where('business_id', $this->business->id)->orderBy('id')->firstOrFail();
        $this->b = $this->secondLocation($this->business);
        $this->staff = $this->staffRestrictedTo($this->business, [$this->a]);

        $contactA = $this->locatedContact($this->business, $this->a, 'client-a@example.test');
        $contactB = $this->locatedContact($this->business, $this->b, 'client-b@example.test');
        $uid = (int) $this->owner->user_id;

        // Oakridge Barn: used by A (one event) and B (two events) = shared. Birchwood Hall: B only.
        $this->completedEventAt($this->a, $contactA, 'Oakridge Barn', $uid, '2026-06-13 15:00:00');
        $this->completedEventAt($this->b, $contactB, 'Oakridge Barn', $uid, '2026-08-22 15:00:00');
        $this->completedEventAt($this->b, $contactB, 'Oakridge Barn', $uid, '2026-10-17 15:00:00');
        $this->completedEventAt($this->b, $contactB, 'Birchwood Hall', $uid, '2026-09-01 15:00:00');

        // B's contact is the venue's partner contact (company = Oakridge Barn): it must never attach to a shared venue.
        $partner = $this->locatedContact($this->business, $this->b, 'b-partner@oakridge-venue.example', 'Bea');
        $groupId = (int) $partner->group_id;
        $fieldId = DB::table('contact_group_fields')->insertGetId(['uid' => (string) \Illuminate\Support\Str::uuid(), 'contact_group_id' => $groupId, 'label' => 'Company', 'type' => 'text', 'tag' => 'COMPANY', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('contacts_custom_field')->insert(['contact_id' => $partner->id, 'field_id' => $fieldId, 'value' => 'Oakridge Barn', 'created_at' => now(), 'updated_at' => now()]);

        app(BacklinkSourceCollector::class)->sync($this->business);

        $oak = SeoBacklinkVenue::query()->where('name', 'Oakridge Barn')->firstOrFail();
        $birch = SeoBacklinkVenue::query()->where('name', 'Birchwood Hall')->firstOrFail();
        $host = 'https://' . self::VENUE_HOST;
        $oak->forceFill(['website_url' => $host . '/', 'website_host' => self::VENUE_HOST, 'url_origin' => 'partner_contact', 'next_check_at' => now()])->save();
        $birch->forceFill(['website_url' => $host . '/birch/', 'website_host' => self::VENUE_HOST, 'url_origin' => 'partner_contact', 'next_check_at' => now()])->save();

        $this->venueHome();
        $this->mentionPage(false);
        $mention = '<html><head><title>Preferred vendors | Birchwood</title></head><body><h1>Preferred vendors</h1><p>Harbor Lane Studios was our photo booth for the Hendricks wedding.</p></body></html>';
        $this->venuePage('/birch/', '<html><head><title>Birchwood Hall</title></head><body><h1>Birchwood Hall</h1><a href="/birch/preferred-vendors">Preferred vendors</a></body></html>');
        $this->venuePage('/birch/preferred-vendors', $mention);

        $this->runScan($this->business);
        $this->runScan($this->business);

        $this->shared = SeoBacklinkOpportunity::query()->where('venue_id', $oak->id)->firstOrFail();
        $this->bOnly = SeoBacklinkOpportunity::query()->where('venue_id', $birch->id)->firstOrFail();
    }

    public function test_the_scope_is_fixed_at_the_source(): void
    {
        $oak = SeoBacklinkVenue::query()->where('name', 'Oakridge Barn')->firstOrFail();
        $birch = SeoBacklinkVenue::query()->where('name', 'Birchwood Hall')->firstOrFail();

        $this->assertNull($oak->location_id, 'A venue used by two Locations has no single Location.');
        $this->assertSame((int) $this->b->id, (int) $birch->location_id);
        $this->assertNull($this->shared->location_id);
        $this->assertSame((int) $this->b->id, (int) $this->bOnly->location_id);
        $this->assertNull($oak->contact_id, "B's contact never attaches to a shared venue.");
        $this->assertNull($this->shared->recipient_email);
        $this->assertStringNotContainsString('Bea', (string) $this->shared->draft_body);
        $this->assertStringNotContainsString('Aug 22', (string) $this->shared->draft_body . json_encode($this->shared->evidence));
        $this->assertSame([], (array) ($this->shared->evidence['relationship'] ?? []), 'No Location-bound history is stored on a shared record.');
    }

    public function test_the_restricted_teammate_sees_nothing_of_b_in_lists_counts_next_step_or_the_shared_drawer(): void
    {
        $owner = $this->owner->user;
        // the owner approves B's item so there is request history that belongs to B.
        app(SeoBacklinkManager::class)->setRecipient($owner, $this->business, $this->bOnly->uid, 'events@birchwood.example', 'Bo');
        $this->authenticateAs($this->owner);
        $this->post($this->backlinkUrl('approve', $this->business, [$this->bOnly->uid]), ['subject' => 'Link us', 'body' => 'Please link Harbor Lane Studios'])->assertRedirect();
        $this->assertSame(SeoBacklinkStatus::Sent, $this->bOnly->fresh()->status);
        $sends = $this->fakeGoogle->callCount('send');

        $this->authenticateAs($this->staff);
        $page = $this->get($this->backlinkUrl('index', $this->business))->assertOk();
        $html = $page->getContent();

        $page->assertSee('Oakridge Barn');
        foreach (['Birchwood', 'birchwood.example', 'b-partner', 'client-b@', 'Bea', 'Link us', 'Hendricks', 'Aug 22', 'Oct 17', 'Sep 1, 2026'] as $secret) {
            $this->assertStringNotContainsString($secret, $html, "B's {$secret} leaked into the list.");
        }
        $this->assertMatchesRegularExpression('/data-role="count-opportunities">\s*1\s*</', $html);
        $this->assertMatchesRegularExpression('/data-role="count-requests">\s*0\s*</', $html);
        $this->assertStringNotContainsString($this->bOnly->uid, $html, "No link to B's record is rendered.");

        // the shared venue's drawer: A's history only, none of B's events, contacts or drafts.
        $drawer = $this->get($this->backlinkUrl('show', $this->business, [$this->shared->uid]))->assertOk()->getContent();
        $this->assertStringContainsString('Jun 13, 2026', $drawer);
        foreach (['Aug 22', 'Oct 17', 'b-partner', 'client-b@', 'Birchwood', 'Bea'] as $secret) {
            $this->assertStringNotContainsString($secret, $drawer, "B's {$secret} leaked into the shared drawer.");
        }

        // Next Step: the same shared record, never B's.
        Cache::flush();
        $move = $this->dashboardFor($this->staff->user)->band(DashboardSnapshot::BAND_NEXT_BEST_MOVE)['move'];
        $this->assertSame('backlink', $move['kind']);
        $this->assertSame($this->backlinkUrl('show', $this->business, [$this->shared->uid]), $move['actionUrl']);
        $this->assertStringNotContainsString('Birchwood', json_encode($move));
        $this->assertStringNotContainsString('Aug 22', json_encode($move));

        // with the shared item handled, the teammate has NO backlink Next Step even though B still has one for the owner.
        app(SeoBacklinkManager::class)->dismiss($owner, $this->business, $this->shared->uid);
        Cache::flush();
        $this->assertNotSame('backlink', $this->dashboardFor($this->staff->user)->band(DashboardSnapshot::BAND_NEXT_BEST_MOVE)['move']['kind'] ?? null);
        $this->assertSame($sends, $this->fakeGoogle->callCount('send'));
    }

    public function test_the_owner_still_sees_and_can_act_on_everything(): void
    {
        $this->authenticateAs($this->owner);
        $html = $this->get($this->backlinkUrl('index', $this->business))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/data-role="count-opportunities">\s*2\s*</', $html);
        $this->assertStringContainsString('Birchwood Hall', $html);

        $drawer = $this->get($this->backlinkUrl('show', $this->business, [$this->shared->uid]))->assertOk()->getContent();
        $this->assertStringContainsString('Jun 13, 2026', $drawer);
        $this->assertStringContainsString('Aug 22, 2026', $drawer);

        app(SeoBacklinkManager::class)->setRecipient($this->owner->user, $this->business, $this->bOnly->uid, 'events@birchwood.example', 'Bo');
        $this->post($this->backlinkUrl('approve', $this->business, [$this->bOnly->uid]), ['subject' => 'Link us', 'body' => 'Please link us'])->assertRedirect();
        $this->assertSame(1, $this->fakeGoogle->callCount('send'));
        $this->assertSame(SeoBacklinkStatus::Sent, $this->bOnly->fresh()->status);

        $this->post($this->backlinkUrl('block-venue', $this->business, [$this->shared->uid]))->assertRedirect();
        $this->assertNotNull($this->shared->venue->fresh()->suppressed_at, 'An owner who reaches every Location may hide a shared venue.');
    }

    public function test_direct_requests_against_an_out_of_scope_opportunity_are_denied(): void
    {
        $this->authenticateAs($this->staff);
        $uid = $this->bOnly->uid;
        $before = [$this->bOnly->fresh()->status, $this->bOnly->venue->fresh()->suppressed_at, $this->bOnly->fresh()->draft_body];

        $this->get($this->backlinkUrl('show', $this->business, [$uid]))->assertNotFound();
        $this->post($this->backlinkUrl('draft', $this->business, [$uid]), ['subject' => 'x', 'body' => 'y'])->assertNotFound();
        $this->post($this->backlinkUrl('recipient', $this->business, [$uid]), ['email' => 'someone@example.test'])->assertNotFound();
        $this->post($this->backlinkUrl('approve', $this->business, [$uid]), ['subject' => 'x', 'body' => 'y'])->assertNotFound();
        $this->post($this->backlinkUrl('dismiss', $this->business, [$uid]))->assertNotFound();
        $this->post($this->backlinkUrl('block-venue', $this->business, [$uid]))->assertNotFound();
        $this->post($this->backlinkUrl('restore', $this->business, [$uid]))->assertNotFound();

        $this->assertSame(0, $this->fakeGoogle->callCount('send'));
        $this->assertSame(0, SeoBacklinkRequest::query()->count());
        $fresh = $this->bOnly->fresh();
        $this->assertSame($before, [$fresh->status, $fresh->venue->suppressed_at, $fresh->draft_body]);
    }

    public function test_a_restricted_teammate_cannot_hide_a_venue_shared_with_another_location_but_can_dismiss_their_item(): void
    {
        $this->authenticateAs($this->staff);

        $this->post($this->backlinkUrl('block-venue', $this->business, [$this->shared->uid]))->assertRedirect();
        $this->assertSame('error', session('status'));
        $this->assertStringNotContainsStringIgnoringCase('shared', (string) session('message'));
        $this->assertStringNotContainsStringIgnoringCase('location', (string) session('message'));
        $this->assertNull($this->shared->venue->fresh()->suppressed_at);
        $this->assertSame(SeoBacklinkStatus::Open, $this->bOnly->fresh()->status);

        $this->post($this->backlinkUrl('dismiss', $this->business, [$this->shared->uid]))->assertRedirect();
        $this->assertSame(SeoBacklinkStatus::Dismissed, $this->shared->fresh()->status);
        $this->assertSame(SeoBacklinkStatus::Open, $this->bOnly->fresh()->status, "Dismissing A's view never touches B's item.");
    }

    public function test_a_contact_bound_to_another_location_is_not_a_recipient_the_teammate_can_send_to(): void
    {
        $this->authenticateAs($this->staff);
        // the teammate types B's contact address: it resolves to B's stored contact, which they may not send through.
        $bContact = $this->locatedContact($this->business, $this->b, 'only-b@example.test');
        $this->expectException(\App\Exceptions\Seo\SeoBacklinkException::class);
        app(SeoBacklinkManager::class)->setRecipient($this->staff->user, $this->business, $this->shared->uid, 'only-b@example.test', null);
    }

    public function test_a_stale_recipient_on_another_location_cannot_be_approved(): void
    {
        $this->authenticateAs($this->staff);
        $bContact = $this->locatedContact($this->business, $this->b, 'stale-b@example.test');
        $this->shared->forceFill(['recipient_email' => 'stale-b@example.test', 'recipient_contact_id' => $bContact->id, 'recipient_source' => 'contact'])->save();

        $this->post($this->backlinkUrl('approve', $this->business, [$this->shared->uid]), ['subject' => 'x', 'body' => 'y'])->assertNotFound();
        $this->assertSame(0, $this->fakeGoogle->callCount('send'));
        $this->assertSame(SeoBacklinkStatus::Open, $this->shared->fresh()->status);
    }

    public function test_a_venue_used_only_by_other_locations_is_not_business_wide(): void
    {
        $c = $this->secondLocation($this->business, 'Location C');
        $contactB = $this->locatedContact($this->business, $this->b, 'client-b2@example.test');
        $contactC = $this->locatedContact($this->business, $c, 'client-c@example.test');
        $uid = (int) $this->owner->user_id;
        $this->completedEventAt($this->b, $contactB, 'Secret Barn', $uid, '2026-07-04 15:00:00');
        $this->completedEventAt($c, $contactC, 'Secret Barn', $uid, '2026-07-05 15:00:00');
        app(BacklinkSourceCollector::class)->sync($this->business);
        $secret = SeoBacklinkVenue::query()->where('name', 'Secret Barn')->firstOrFail();
        $this->assertNull($secret->location_id);

        $opportunity = SeoBacklinkOpportunity::query()->create([
            'business_id' => $this->business->id, 'location_id' => null, 'venue_id' => $secret->id, 'page_id' => $this->shared->page_id,
            'type' => 'unlinked_mention', 'status' => 'open', 'fingerprint' => hash('sha256', 'secret'), 'priority' => 99,
            'evidence' => ['page_url' => 'https://secret.example/p'], 'destination_url' => 'https://' . self::OWN_HOST . '/',
            'draft_subject' => 's', 'draft_body' => 'b',
        ]);

        $manager = app(SeoBacklinkManager::class);
        $this->assertNull($manager->find($this->business, $this->staff->user, $opportunity->uid));
        $this->assertNotNull($manager->find($this->business, $this->owner->user, $opportunity->uid));
        $this->assertNotContains('Secret Barn', $manager->overview($this->business, $this->staff->user)['venues']->pluck('name')->all());
        $this->assertNotContains($opportunity->uid, $manager->overview($this->business, $this->staff->user)['opportunities']->pluck('uid')->all());
        $this->assertNotSame($opportunity->uid, $manager->strongest($this->business, $this->staff->user)?->uid);

        $this->authenticateAs($this->staff);
        $this->get($this->backlinkUrl('show', $this->business, [$opportunity->uid]))->assertNotFound();
        $this->post($this->backlinkUrl('dismiss', $this->business, [$opportunity->uid]))->assertNotFound();

        // a restricted teammate reaching C (one of its Locations) does see it.
        $staffC = $this->staffRestrictedTo($this->business, [$c]);
        $this->assertNotNull($manager->find($this->business, $staffC->user, $opportunity->uid));
    }

    public function test_a_draft_written_while_a_venue_was_single_location_never_carries_its_history_after_it_is_shared(): void
    {
        $contactA = $this->locatedContact($this->business, $this->a, 'client-a2@example.test');
        $this->completedEventAt($this->a, $contactA, 'Maple Hall', (int) $this->owner->user_id, '2026-05-02 15:00:00');
        app(BacklinkSourceCollector::class)->sync($this->business);
        $maple = SeoBacklinkVenue::query()->where('name', 'Maple Hall')->firstOrFail();
        $this->assertSame((int) $this->a->id, (int) $maple->location_id);
        $maple->forceFill(['website_url' => 'https://' . self::VENUE_HOST . '/maple/', 'website_host' => self::VENUE_HOST, 'url_origin' => 'partner_contact', 'next_check_at' => now()])->save();
        $this->venuePage('/maple/', '<html><head><title>Maple Hall</title></head><body><h1>Maple Hall</h1><a href="/maple/preferred-vendors">Preferred vendors</a></body></html>');
        $this->venuePage('/maple/preferred-vendors', '<html><head><title>Preferred vendors</title></head><body><h1>Preferred vendors</h1><p>Harbor Lane Studios was great.</p></body></html>');
        $this->runScan($this->business);
        $this->runScan($this->business);
        $opportunity = SeoBacklinkOpportunity::query()->where('venue_id', $maple->id)->firstOrFail();

        $this->assertStringNotContainsString('May 2', (string) $opportunity->draft_body, "A's history is never baked into stored text.");

        // B later hosts an event there: the venue becomes shared and B's staff may open the record.
        $contactB = $this->locatedContact($this->business, $this->b, 'client-b3@example.test');
        $this->completedEventAt($this->b, $contactB, 'Maple Hall', (int) $this->owner->user_id, '2026-09-09 15:00:00');
        app(BacklinkSourceCollector::class)->sync($this->business);
        $this->assertNull($opportunity->fresh()->location_id);

        $staffB = $this->staffRestrictedTo($this->business, [$this->b]);
        $seen = app(SeoBacklinkManager::class)->find($this->business, $staffB->user, $opportunity->uid);
        $this->assertNotNull($seen);
        $this->assertStringNotContainsString('May 2', (string) $seen->draft_body . json_encode($seen->evidence), "A's booking never reaches B's reader.");
    }

    public function test_adding_a_contact_never_reveals_or_attaches_another_locations_contact(): void
    {
        $this->locatedContact($this->business, $this->b, 'only-b-oracle@example.test');
        $this->authenticateAs($this->staff);

        $this->expectException(\App\Exceptions\Seo\SeoBacklinkException::class);
        try {
            app(SeoBacklinkManager::class)->setRecipient($this->staff->user, $this->business, $this->shared->uid, 'only-b-oracle@example.test', null);
        } finally {
            $this->assertNull($this->shared->fresh()->recipient_email);
            $this->assertNull($this->shared->venue->fresh()->contact_email);
        }
    }

    public function test_a_recipient_bound_to_one_location_does_not_follow_the_record_when_the_venue_becomes_shared(): void
    {
        $contactA = $this->locatedContact($this->business, $this->a, 'ann@maple-venue.example', 'Ann');
        $this->completedEventAt($this->a, $contactA, 'Elm Hall', (int) $this->owner->user_id, '2026-04-02 15:00:00');
        $groupId = (int) $contactA->group_id;
        $fieldId = DB::table('contact_group_fields')->insertGetId(['uid' => (string) \Illuminate\Support\Str::uuid(), 'contact_group_id' => $groupId, 'label' => 'Company2', 'type' => 'text', 'tag' => 'COMPANY', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('contacts_custom_field')->insert(['contact_id' => $contactA->id, 'field_id' => $fieldId, 'value' => 'Elm Hall', 'created_at' => now(), 'updated_at' => now()]);
        app(BacklinkSourceCollector::class)->sync($this->business);
        $elm = SeoBacklinkVenue::query()->where('name', 'Elm Hall')->firstOrFail();
        $this->assertSame((int) $contactA->id, (int) $elm->contact_id);
        $elm->forceFill(['website_url' => 'https://' . self::VENUE_HOST . '/elm/', 'website_host' => self::VENUE_HOST, 'url_origin' => 'partner_contact', 'next_check_at' => now()])->save();
        $this->venuePage('/elm/', '<html><head><title>Elm Hall</title></head><body><h1>Elm Hall</h1><a href="/elm/preferred-vendors">Preferred vendors</a></body></html>');
        $this->venuePage('/elm/preferred-vendors', '<html><head><title>Preferred vendors</title></head><body><h1>Preferred vendors</h1><p>Harbor Lane Studios was great.</p></body></html>');
        $this->runScan($this->business);
        $this->runScan($this->business);
        $opportunity = SeoBacklinkOpportunity::query()->where('venue_id', $elm->id)->firstOrFail();
        $this->assertSame('ann@maple-venue.example', $opportunity->recipient_email);
        $this->assertStringContainsString('Hi Ann,', (string) $opportunity->draft_body);

        $contactB = $this->locatedContact($this->business, $this->b, 'client-b4@example.test');
        $this->completedEventAt($this->b, $contactB, 'Elm Hall', (int) $this->owner->user_id, '2026-09-19 15:00:00');
        app(BacklinkSourceCollector::class)->sync($this->business);

        $fresh = $opportunity->fresh();
        $this->assertNull($fresh->location_id);
        $this->assertNull($fresh->recipient_email);
        $this->assertStringNotContainsString('Ann', (string) $fresh->draft_body);

        $staffB = $this->staffRestrictedTo($this->business, [$this->b]);
        $seen = app(SeoBacklinkManager::class)->find($this->business, $staffB->user, $opportunity->uid);
        $this->assertNotNull($seen);
        $this->assertNull($seen->recipient_email);

        // defence in depth: even a stored bound recipient is redacted for a reader who cannot reach its Location.
        $fresh->forceFill(['recipient_email' => 'ann@maple-venue.example', 'recipient_contact_id' => $contactA->id, 'recipient_label' => 'Ann · ann@maple-venue.example · saved contact'])->save();
        $this->assertNull(app(SeoBacklinkManager::class)->find($this->business, $staffB->user, $opportunity->uid)->recipient_email);
        $this->assertSame('ann@maple-venue.example', app(SeoBacklinkManager::class)->find($this->business, $this->owner->user, $opportunity->uid)->recipient_email);
    }
}
