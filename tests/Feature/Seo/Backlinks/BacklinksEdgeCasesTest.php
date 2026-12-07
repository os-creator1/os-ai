<?php

namespace Tests\Feature\Seo\Backlinks;

use App\Enums\BusinessEmail\BusinessEmailFailureCategory as Category;
use App\Enums\Seo\SeoBacklinkStatus;
use App\Enums\Seo\SeoBacklinkType;
use App\Exceptions\BusinessEmail\BusinessEmailProviderException;
use App\Library\Newsletters\EmailSuppression;
use App\Library\Seo\Backlinks\SeoBacklinkManager;
use App\Models\SeoBacklinkOpportunity;
use App\Models\SeoBacklinkRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class BacklinksEdgeCasesTest extends TestCase
{
    use CreatesBacklinkFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->freezeClock();
        $this->bootBacklinkWorld();
    }

    private function approve($owner, $business, SeoBacklinkOpportunity $o, string $subject = 'Hello', string $body = 'Please link us.')
    {
        return $this->post($this->backlinkUrl('approve', $business, [$o->uid]), ['subject' => $subject, 'body' => $body]);
    }

    private function withRecipient($owner, $business, SeoBacklinkOpportunity $o, string $email = 'events@oakridge-venue.example'): void
    {
        app(SeoBacklinkManager::class)->setRecipient($owner->user, $business, $o->uid, $email, 'Dana');
    }

    public function test_a_venue_or_completed_event_alone_is_never_an_opportunity(): void
    {
        [$owner, $business] = $this->backlinkTenant();
        $this->venueHome();
        $this->venuePage('/preferred-vendors', '<html><head><title>Preferred vendors</title></head><body><h1>Preferred vendors</h1><p>Our caterers and florists.</p></body></html>');
        app(SeoBacklinkManager::class)->addSource($owner->user, $business, 'Oakridge Barn', 'https://' . self::VENUE_HOST . '/');
        $this->runScan($business);
        $this->runScan($business);

        // The vendor page exists and MG knows the owner added the venue, but it is a vendor list WITHOUT us: relationship
        // evidence + a real vendor page = a preferred-vendor request, never a fabricated mention.
        $opportunity = SeoBacklinkOpportunity::query()->firstOrFail();
        $this->assertSame(SeoBacklinkType::PreferredVendor, $opportunity->type);
        $this->assertEmpty($opportunity->evidence['quote'] ?? null);
        $seen = app(SeoBacklinkManager::class)->find($business, $owner->user, $opportunity->uid);
        $this->assertNotEmpty($seen->evidence['relationship'] ?? [], 'The relationship evidence is shown to a reader who may see it.');
    }

    public function test_a_venue_with_no_vendor_page_and_no_mention_produces_nothing(): void
    {
        [$owner, $business] = $this->backlinkTenant();
        $this->venuePage('/', '<html><head><title>Oakridge Barn</title></head><body><h1>Oakridge Barn</h1><p>Weddings and events.</p></body></html>');
        app(SeoBacklinkManager::class)->addSource($owner->user, $business, 'Oakridge Barn', 'https://' . self::VENUE_HOST . '/');
        $this->runScan($business);
        $this->runScan($business);

        $this->assertSame(0, SeoBacklinkOpportunity::query()->count());
    }

    public function test_broken_link_points_at_a_missing_destination_and_is_verified_only_when_it_opens(): void
    {
        [$owner, $business] = $this->backlinkTenant();
        $this->venueHome();
        $this->venuePage('/preferred-vendors', '<html><head><title>Preferred vendors</title></head><body><h1>Preferred vendors</h1><p><a href="https://' . self::OWN_HOST . '/old-photo-booths">Harbor Lane Studios</a> are great.</p></body></html>');
        $this->ownSitePage('/old-photo-booths', 404);
        app(SeoBacklinkManager::class)->addSource($owner->user, $business, 'Oakridge Barn', 'https://' . self::VENUE_HOST . '/');
        $this->runScan($business);
        $this->runScan($business);

        $o = SeoBacklinkOpportunity::query()->firstOrFail();
        $this->assertSame(SeoBacklinkType::BrokenLink, $o->type);
        $this->assertSame(SeoBacklinkType::VARIANT_DESTINATION_MISSING, $o->variant);
        $this->assertSame('https://' . self::OWN_HOST . '/old-photo-booths', $o->evidence['broken_target']);
        $this->assertSame('https://' . self::OWN_HOST . '/', $o->destination_url);
    }

    public function test_a_verified_link_removed_later_is_reported_as_lost_not_broken(): void
    {
        [$owner, $business] = $this->backlinkTenant();
        $this->emailAccount($business);
        $this->authenticateAs($owner);
        $o = $this->discoverMention($owner, $business);
        $this->withRecipient($owner, $business, $o);
        $this->approve($owner, $business, $o);

        $this->mentionPage(true);
        $this->ownSitePage('/');
        $this->travel(2)->days();
        $this->runScan($business);
        $this->assertSame(SeoBacklinkStatus::Verified, $o->fresh()->status);

        $this->mentionPage(false);
        $this->travel(2)->days();
        $this->runScan($business);

        $o->refresh();
        $this->assertNotNull($o->lost_at);
        $lost = SeoBacklinkOpportunity::query()->where('type', SeoBacklinkType::LostLink->value)->first();
        $this->assertNotNull($lost, 'A lost link becomes its own opportunity.');
    }

    public function test_a_transient_fetch_failure_means_check_pending_and_keeps_the_last_verified_result(): void
    {
        [$owner, $business] = $this->backlinkTenant();
        $this->emailAccount($business);
        $this->authenticateAs($owner);
        $o = $this->discoverMention($owner, $business);
        $this->withRecipient($owner, $business, $o);
        $this->approve($owner, $business, $o);
        $this->mentionPage(true);
        $this->ownSitePage('/');
        $this->travel(2)->days();
        $this->runScan($business);
        $verifiedAt = $o->fresh()->verified_at;
        $this->assertNotNull($verifiedAt);

        $this->venuePageDown('/preferred-vendors');
        $this->travel(2)->days();
        $this->runScan($business);

        $o->refresh();
        $this->assertSame(SeoBacklinkStatus::Verified, $o->status);
        $this->assertTrue($verifiedAt->equalTo($o->verified_at));
        $this->assertNull($o->lost_at);
        $this->assertTrue((bool) $o->check_pending);

        $this->get($this->backlinkUrl('index', $business))->assertOk()->assertSee('Check pending');

        $this->mentionPage(true);
        $this->travel(1)->days();
        $this->runScan($business);
        $this->assertFalse((bool) $o->fresh()->check_pending);
    }

    public function test_missing_contact_blocks_the_send_and_nothing_is_recorded(): void
    {
        [$owner, $business] = $this->backlinkTenant();
        $this->emailAccount($business);
        $this->authenticateAs($owner);
        $o = $this->discoverMention($owner, $business);

        $this->approve($owner, $business, $o)->assertRedirect();
        $this->assertSame('error', session('status'));
        $this->assertSame(0, $this->fakeGoogle->callCount('send'));
        $this->assertSame(0, SeoBacklinkRequest::query()->count());
        $this->assertSame(SeoBacklinkStatus::Open, $o->fresh()->status);
    }

    public function test_a_suppressed_recipient_is_never_emailed(): void
    {
        [$owner, $business] = $this->backlinkTenant();
        $this->emailAccount($business);
        $this->authenticateAs($owner);
        $o = $this->discoverMention($owner, $business);
        $this->withRecipient($owner, $business, $o);
        EmailSuppression::suppress((int) $business->id, 'events@oakridge-venue.example');

        $this->approve($owner, $business, $o);

        $this->assertSame('error', session('status'));
        $this->assertSame(0, $this->fakeGoogle->callCount('send'));
        $this->assertSame(SeoBacklinkStatus::Open, $o->fresh()->status);
    }

    public function test_double_approval_and_teammate_approval_send_exactly_one_email(): void
    {
        [$owner, $business] = $this->backlinkTenant();
        $this->emailAccount($business);
        $this->authenticateAs($owner);
        $o = $this->discoverMention($owner, $business);
        $this->withRecipient($owner, $business, $o);

        $this->approve($owner, $business, $o);
        $this->approve($owner, $business, $o);
        $this->authenticateAs($this->staffFor($business));
        $this->approve($owner, $business, $o, 'Another subject', 'Another body');

        $this->assertSame(1, $this->fakeGoogle->callCount('send'));
        $this->assertSame(1, SeoBacklinkRequest::query()->count());
        $this->assertSame('Hello', $this->fakeGoogle->sent[0]->subject);
        $this->assertSame($owner->user->id, (int) SeoBacklinkRequest::query()->firstOrFail()->approved_by_user_id);
    }

    public function test_a_failed_send_stays_visible_and_is_retryable(): void
    {
        [$owner, $business] = $this->backlinkTenant();
        $this->emailAccount($business);
        $this->authenticateAs($owner);
        $o = $this->discoverMention($owner, $business);
        $this->withRecipient($owner, $business, $o);
        $this->fakeGoogle->sendScript = [new BusinessEmailProviderException(Category::PermanentProviderFailure, '404')];

        $this->approve($owner, $business, $o);
        $this->assertSame(SeoBacklinkStatus::SendFailed, $o->fresh()->status);
        $this->get($this->backlinkUrl('show', $business, [$o->uid]))->assertOk()->assertSee('Try again');

        $this->approve($owner, $business, $o);
        $this->assertSame(SeoBacklinkStatus::Sent, $o->fresh()->status);
        $this->assertSame(1, SeoBacklinkRequest::query()->count());
    }

    public function test_dismiss_and_never_suggest_this_venue_again(): void
    {
        [$owner, $business] = $this->backlinkTenant();
        $this->authenticateAs($owner);
        $o = $this->discoverMention($owner, $business);

        $this->post($this->backlinkUrl('block-venue', $business, [$o->uid]))->assertRedirect();
        $this->assertSame(SeoBacklinkStatus::Blocked, $o->fresh()->status);
        $this->assertNotNull($o->venue->fresh()->suppressed_at);

        // the scheduled scan never reopens a suppressed venue.
        $this->runScan($business);
        $this->assertSame(1, SeoBacklinkOpportunity::query()->count());
        $this->assertSame(0, $this->fakeGoogle->callCount('send'));
    }

    public function test_tenant_isolation_on_reads_writes_and_background_work(): void
    {
        [$owner, $business] = $this->backlinkTenant();
        $this->emailAccount($business);
        $o = $this->discoverMention($owner, $business);

        [$other, $otherBusiness] = $this->backlinkTenant('Other Studio');
        $this->authenticateAs($other);

        // the other tenant guessing this tenant's uids is told nothing.
        $this->get($this->backlinkUrl('show', $business, [$o->uid]))->assertNotFound();
        $this->post($this->backlinkUrl('approve', $business, [$o->uid]), ['subject' => 's', 'body' => 'b'])->assertNotFound();
        // and the record is not reachable through their own Business either.
        $this->get($this->backlinkUrl('show', $otherBusiness, [$o->uid]))->assertNotFound();
        $this->assertSame(0, $this->fakeGoogle->callCount('send'));
        $this->assertSame(0, SeoBacklinkOpportunity::query()->where('business_id', $otherBusiness->id)->count());
    }

    public function test_owner_cannot_add_their_own_site_as_a_source(): void
    {
        [$owner, $business] = $this->backlinkTenant();

        $this->expectException(\App\Exceptions\Seo\SeoBacklinkException::class);
        app(SeoBacklinkManager::class)->addSource($owner->user, $business, 'Me', 'https://' . self::OWN_HOST . '/');
    }

    public function test_the_drawer_offers_approve_for_a_known_recipient_and_names_who_sent_it(): void
    {
        [$owner, $business] = $this->backlinkTenant();
        $this->emailAccount($business);
        $this->authenticateAs($owner);
        $o = $this->discoverMention($owner, $business);

        $this->get($this->backlinkUrl('show', $business, [$o->uid]))->assertSee('data-role="copy-message"', false)->assertDontSee('form="bl-draft-form" data-role="approve"', false);

        $this->withRecipient($owner, $business, $o);
        $html = $this->get($this->backlinkUrl('show', $business, [$o->uid]))->assertOk()->getContent();
        $this->assertStringContainsString('form="bl-draft-form" data-role="approve"', $html);
        $this->assertStringNotContainsString('data-role="approve" disabled', $html);
        // the palette the primary button depends on is defined where the drawer renders (it sits beside the page, not in it).
        $this->assertMatchesRegularExpression('/\.bl-page,\s*\.bl-scrim\s*\{[^}]*--bl-brand/', $html);

        $this->approve($owner, $business, $o);
        $name = trim($owner->user->displayName());
        $this->assertNotSame('', $name);
        $this->get($this->backlinkUrl('index', $business))->assertSee('Sent by')->assertSee($name);
        $this->get($this->backlinkUrl('show', $business, [$o->uid]))->assertSee($name)->assertDontSee('a teammate');
    }
}
