<?php

namespace Tests\Feature\Seo\Backlinks;

use App\Enums\Seo\SeoBacklinkStatus;
use App\Library\Seo\Backlinks\SeoBacklinkManager;
use App\Models\BusinessEmailMessage;
use App\Models\SeoBacklinkOpportunity;
use App\Models\SeoBacklinkPage;
use App\Models\SeoBacklinkRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Two things that matter once the scheduled job is live: overlapping approvals can never send twice, and a source that
 * is old or unreachable keeps its last verified result and is retried on the intended cadence.
 */
class BacklinksOverlapAndCadenceTest extends TestCase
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

    private function venueRequests(): int
    {
        return count(array_filter($this->web->requestedUrls(), fn ($u) => str_contains($u, self::VENUE_HOST) && ! str_contains($u, 'robots.txt')));
    }

    private function ready(): array
    {
        [$owner, $business] = $this->backlinkTenant();
        $this->emailAccount($business);
        $this->authenticateAs($owner);
        $o = $this->discoverMention($owner, $business);
        app(SeoBacklinkManager::class)->setRecipient($owner->user, $business, $o->uid, 'events@oakridge-venue.example', 'Dana');

        return [$owner, $business, $o];
    }

    // ───────────────────────────────────────────── overlapping approvals

    public function test_an_approval_that_overlaps_the_provider_call_of_another_sends_nothing_more(): void
    {
        [$owner, $business, $o] = $this->ready();
        $staff = $this->staffFor($business);
        $nested = [];

        // While the first approval is INSIDE the provider call (no transaction open, claim already committed), a teammate
        // approves the same opportunity with different text, then the owner double-clicks.
        $this->fakeGoogle->duringSend = function () use (&$nested, $business, $o, $staff, $owner): void {
            $this->fakeGoogle->duringSend = null;
            $nested[] = app(SeoBacklinkManager::class)->approveAndSend($staff->user, $business, $o->uid, 'Teammate subject', 'Teammate body')['outcome'];
            $nested[] = app(SeoBacklinkManager::class)->approveAndSend($owner->user, $business, $o->uid, 'Again', 'Again')['outcome'];
        };

        $first = app(SeoBacklinkManager::class)->approveAndSend($owner->user, $business, $o->uid, 'First subject', 'First body');

        $this->assertSame('sent', $first['outcome']);
        $this->assertSame(['already', 'already'], $nested);
        $this->assertSame(1, $this->fakeGoogle->callCount('send'));
        $this->assertSame('First subject', $this->fakeGoogle->sent[0]->subject);
        $this->assertSame(1, SeoBacklinkRequest::query()->count());
        $this->assertSame(1, BusinessEmailMessage::query()->where('business_id', $business->id)->count());
        $this->assertSame((int) $owner->user_id, (int) SeoBacklinkRequest::query()->firstOrFail()->approved_by_user_id);
    }

    public function test_an_interrupted_send_is_resumed_under_the_same_key_and_never_sent_twice(): void
    {
        [$owner, $business, $o] = $this->ready();

        // The worker dies inside the provider call (after the claim and the ledger row exist).
        $this->fakeGoogle->duringSend = function (): void {
            $this->fakeGoogle->duringSend = null;
            throw new \RuntimeException('worker died');
        };

        try {
            app(SeoBacklinkManager::class)->approveAndSend($owner->user, $business, $o->uid, 'Subject', 'Body');
        } catch (\Throwable) {
            // the crash is the point
        }

        $this->assertSame(SeoBacklinkStatus::Sending, $o->fresh()->status);

        // within the lease another click is refused; it never starts a second send.
        $inside = app(SeoBacklinkManager::class)->approveAndSend($owner->user, $business, $o->uid);
        $this->assertSame('already', $inside['outcome']);
        $sendsBefore = $this->fakeGoogle->callCount('send');

        // after the lease the claim may be resumed, still under the same operation key and still ONE request / ledger row.
        $this->travel(10)->minutes();
        app(SeoBacklinkManager::class)->approveAndSend($owner->user, $business, $o->uid);

        $this->assertSame(1, SeoBacklinkRequest::query()->count());
        $this->assertSame(1, BusinessEmailMessage::query()->where('business_id', $business->id)->count());
        $this->assertSame(1, $this->fakeGoogle->callCount('send'), 'The ledger answers the resumed key; the provider is never called twice.');
        $this->assertSame($sendsBefore, $this->fakeGoogle->callCount('send'));
        // The hand-off may or may not have reached the recipient, so it is recorded as unconfirmed and shown as sent: never auto-resent.
        $this->assertSame(SeoBacklinkRequest::STATE_UNCONFIRMED, SeoBacklinkRequest::query()->firstOrFail()->state);
        $this->assertSame(SeoBacklinkStatus::Sent, $o->fresh()->status);
    }

    // ───────────────────────────────────────────── retry cadence

    public function test_a_temporarily_unreachable_source_is_retried_on_the_retry_cadence_and_keeps_its_verified_result(): void
    {
        [$owner, $business, $o] = $this->ready();
        $this->post($this->backlinkUrl('approve', $business, [$o->uid]), ['subject' => 's', 'body' => 'b']);
        $this->mentionPage(true);
        $this->ownSitePage('/');
        $this->travel(1)->days();
        $this->runScanDue($business);
        $o->refresh();
        $this->assertSame(SeoBacklinkStatus::Verified, $o->status);
        $verifiedAt = $o->verified_at;
        $url = $o->verified_link_url;

        $page = SeoBacklinkPage::query()->findOrFail($o->page_id);
        $this->assertTrue($page->next_check_at->between(now()->addHours(23), now()->addHours(25)), 'A page that holds a link is checked daily.');

        // the venue site goes down.
        $this->venuePageDown('/preferred-vendors');
        $this->travel(1)->days();
        $this->runScanDue($business);
        $failedAt = now();
        $page->refresh();
        $retry = (int) config('seo.backlinks.retry_hours');
        $this->assertSame(1, (int) $page->consecutive_failures);
        $this->assertTrue($page->next_check_at->between($failedAt->copy()->addHours($retry)->subMinute(), $failedAt->copy()->addHours($retry)->addMinute()));

        // not due yet: no new request is made for this page until the retry window has passed.
        $before = $this->venueRequests();
        $this->travel($retry - 1)->hours();
        $this->runScanDue($business);
        $this->assertSame($before, $this->venueRequests(), 'Nothing is fetched before the retry window.');

        // due: fetched again, still down, still the same retry window (no silent give-up, no tightening).
        $this->travel(2)->hours();
        $this->runScanDue($business);
        $this->assertGreaterThan($before, $this->venueRequests());
        $page->refresh();
        $this->assertSame(2, (int) $page->consecutive_failures);

        $o->refresh();
        $this->assertSame(SeoBacklinkStatus::Verified, $o->status);
        $this->assertNull($o->lost_at);
        $this->assertSame($url, $o->verified_link_url);
        $this->assertTrue($verifiedAt->equalTo($o->verified_at));
        $this->assertTrue((bool) $o->check_pending);

        // recovery clears the flag and returns to the normal cadence.
        $this->mentionPage(true);
        $this->travel($retry + 1)->hours();
        $this->runScanDue($business);
        $page->refresh();
        $this->assertSame(0, (int) $page->consecutive_failures);
        $this->assertFalse((bool) $o->fresh()->check_pending);
        $this->assertSame(SeoBacklinkStatus::Verified, $o->fresh()->status);
    }

    public function test_an_old_source_that_stays_unreachable_never_turns_into_lost_or_verified(): void
    {
        [$owner, $business, $o] = $this->ready();
        $this->post($this->backlinkUrl('approve', $business, [$o->uid]), ['subject' => 's', 'body' => 'b']);
        $this->assertSame(SeoBacklinkStatus::Sent, $o->fresh()->status);

        // the page was last read OK long ago; for six weeks it is unreachable.
        SeoBacklinkPage::query()->whereKey($o->page_id)->update(['last_ok_at' => now()->subDays(40)]);
        $this->venuePageDown('/preferred-vendors');
        $this->venuePageDown('/');

        for ($i = 0; $i < 6; $i++) {
            $this->travel(7)->days();
            $this->runScanDue($business);
        }

        $o->refresh();
        $this->assertSame(SeoBacklinkStatus::Sent, $o->status, 'Silence from the source is neither verification nor loss.');
        $this->assertNull($o->verified_at);
        $this->assertNull($o->lost_at);
        $this->assertSame(1, SeoBacklinkRequest::query()->count());
        $this->assertSame(0, SeoBacklinkOpportunity::query()->where('type', 'lost_link')->count());
        $this->assertTrue((bool) $o->check_pending);
    }

    public function test_pages_without_a_waiting_request_are_rechecked_weekly_and_not_before(): void
    {
        [$owner, $business] = $this->backlinkTenant();
        $this->discoverMention($owner, $business);
        $page = SeoBacklinkPage::query()->where('url', 'like', '%preferred-vendors')->firstOrFail();
        $days = (int) config('seo.backlinks.recheck_days');

        $this->assertTrue($page->next_check_at->between(now()->addDays($days)->subMinute(), now()->addDays($days)->addMinute()));

        $before = $this->venueRequests();
        $this->travel($days - 1)->days();
        app(\App\Library\Seo\Backlinks\BacklinkScanner::class)->run($business->fresh());
        $this->assertSame($before, $this->venueRequests());
    }

    /** Runs the scheduled scan WITHOUT forcing anything due: only what the cadence says is due is fetched. */
    private function runScanDue($business): void
    {
        app(\App\Library\Seo\Backlinks\BacklinkScanner::class)->run($business->fresh());
    }
}
