<?php

namespace Tests\Feature\Seo\Backlinks;

use App\Enums\Seo\SeoBacklinkStatus;
use App\Enums\Seo\SeoBacklinkType;
use App\Library\Dashboard\DashboardSnapshot;
use App\Models\SeoBacklinkOpportunity;
use App\Models\SeoBacklinkRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * One complete path through the real entry points: fixture venue webpages and a fake email provider.
 */
class BacklinksEndToEndTest extends TestCase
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

    public function test_complete_path_from_mention_to_verified_link(): void
    {
        [$owner, $business] = $this->backlinkTenant();
        $this->emailAccount($business);
        $this->authenticateAs($owner);

        // 1. discover: a specific source page with a quote, the page URL, a checked date and a destination.
        $opportunity = $this->discoverMention($owner, $business);
        $this->assertSame(SeoBacklinkType::UnlinkedMention, $opportunity->type);
        $this->assertSame(SeoBacklinkStatus::Open, $opportunity->status);
        $this->assertStringContainsString('Harbor Lane Studios', (string) ($opportunity->evidence['quote'] ?? ''));
        $this->assertSame('https://' . self::VENUE_HOST . '/preferred-vendors', $opportunity->page->url);
        $this->assertNotNull($opportunity->page->last_checked_at);
        $this->assertSame('https://' . self::OWN_HOST . '/', $opportunity->destination_url);

        // 2. the same record is the Next Step on Business Home.
        Cache::flush();
        $move = $this->dashboardFor($owner->user)->band(DashboardSnapshot::BAND_NEXT_BEST_MOVE)['move'];
        $this->assertSame('backlink', $move['kind']);
        $this->assertSame($this->backlinkUrl('show', $business, [$opportunity->uid]), $move['actionUrl']);

        // both entry points render the same drawer for the same record.
        $this->get($this->backlinkUrl('index', $business))->assertOk()->assertSee('Oakridge Barn');
        $this->get($move['actionUrl'])->assertOk()->assertSee('Harbor Lane Studios')->assertSee('/preferred-vendors', false);

        // 3. unknown recipient → the owner adds a contact, edits the message and approves.
        $this->post($this->backlinkUrl('recipient', $business, [$opportunity->uid]), ['email' => 'Events@Oakridge-Venue.example', 'first_name' => 'Dana'])->assertRedirect();
        $r = $this->post($this->backlinkUrl('approve', $business, [$opportunity->uid]), ['subject' => 'Link to Harbor Lane Studios?', 'body' => 'Hi Dana, could you link our name to https://' . self::OWN_HOST . '/ ?']); $this->assertSame('success', session('status'), (string) session('message'));

        $this->assertSame(1, $this->fakeGoogle->callCount('send'));
        $this->assertSame('Link to Harbor Lane Studios?', $this->fakeGoogle->sent[0]->subject);
        $this->assertSame(1, SeoBacklinkRequest::query()->count());
        $opportunity->refresh();
        $this->assertSame(SeoBacklinkStatus::Sent, $opportunity->status);

        // 4. a teammate sees it under Requests sent, with who sent it and when.
        $staff = $this->staffFor($business);
        $this->authenticateAs($staff);
        $this->get($this->backlinkUrl('index', $business))->assertOk()->assertSee('Oakridge Barn');
        $this->assertNotNull($opportunity->request->sent_at);

        // 5. the venue adds the link; the scheduled verification moves it to Verified.
        $this->mentionPage(true);
        $this->ownSitePage('/');
        $this->travel(2)->days();
        $this->runScan($business);

        $opportunity->refresh();
        $this->assertSame(SeoBacklinkStatus::Verified, $opportunity->status);
        $this->assertNotNull($opportunity->verified_at);
        $this->assertSame(1, $this->fakeGoogle->callCount('send'));
    }
}
