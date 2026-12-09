<?php

namespace Tests\Feature\GbpPublishing;

use App\Enums\Entitlement\WorkspacePlanTier;
use App\Enums\GoogleBusinessProfile\GoogleOperationStatus;
use App\Enums\GoogleBusinessProfile\GoogleOperationType;
use App\Enums\Website\WebsiteAssetPurpose;
use App\Enums\Website\WebsiteStatus;
use App\Exceptions\GoogleBusinessProfile\GoogleBusinessProfileProviderException;
use App\Jobs\GbpPublishing\ProcessGbpPublishing;
use App\Library\GbpPublishing\Contracts\GbpPublishingClient;
use App\Library\GbpPublishing\FakeGbpPublishingClient;
use App\Library\GbpPublishing\GbpPublishDrafter;
use App\Library\GbpPublishing\GbpPublisher;
use App\Library\GbpPublishing\GbpReview;
use App\Library\GbpPublishing\HttpGbpPublishingClient;
use App\Models\Business;
use App\Models\BusinessGoogleLocation;
use App\Models\BusinessGoogleOperation;
use App\Models\GbpPublishItem;
use App\Models\Notifications;
use App\Models\Website;
use App\Models\WebsiteAsset;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use ReflectionClass;
use ReflectionMethod;
use Tests\Feature\GoogleBusinessProfile\Concerns\CreatesGoogleBusinessProfileFixtures;
use Tests\TestCase;

/**
 * Google publishing queue (docs/product/GBP-PUBLISHING.md): drafts from what the Business already has, per-item
 * approval, paced and gated sending, owner notice, and the seam's own boundary.
 */
class GbpPublishingQueueTest extends TestCase
{
    use CreatesGoogleBusinessProfileFixtures;
    use RefreshDatabase;

    private FakeGbpPublishingClient $publishing;

    private const LOCATION = 'accounts/A1/locations/L1';

    /** Google location ids are unique across the platform; the first world is L1, later ones L2, L3… */
    private int $worlds = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-09 15:00:00', 'UTC'));
        Storage::fake('public');
        URL::forceRootUrl('https://app.example.test');
        URL::forceScheme('https');
        config(['google_business_profile.publishing.enabled' => true]);
        $this->bindFakeGoogleClient();
        $this->publishing = new FakeGbpPublishingClient();
        $this->app->instance(GbpPublishingClient::class, $this->publishing);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @return array{0: \App\Models\Customer, 1: Business, 2: \App\Models\Workspace, 3: BusinessGoogleLocation} */
    private function world(bool $voiceOfMerchant = true, WorkspacePlanTier $tier = WorkspacePlanTier::Growth): array
    {
        [$customer, $business, $workspace] = $this->entitledTenant($tier);
        $location = $this->createLocation($business, true);
        $connection = $this->activeConnection($business);
        $binding = BusinessGoogleLocation::create([
            'business_google_connection_id' => $connection->id, 'business_id' => $business->id, 'business_location_id' => $location->id,
            'provider_account_resource_name' => 'accounts/A1', 'provider_location_resource_name' => 'locations/L' . (++$this->worlds),
            'has_voice_of_merchant' => $voiceOfMerchant,
        ]);

        return [$customer, $business, $workspace, $binding];
    }

    private function publishedPhoto(Business $business, string $alt, bool $published = true): WebsiteAsset
    {
        $website = Website::query()->where('business_id', $business->id)->first()
            ?? Website::create(['business_id' => $business->id, 'name' => 'Site', 'status' => WebsiteStatus::Published]);
        $path = 'website-assets/' . uniqid() . '.jpg';
        Storage::disk('public')->put($path, str_repeat('x', 20000));

        return WebsiteAsset::create([
            'website_id' => $website->id, 'disk' => 'public', 'path' => $path, 'mime_type' => 'image/jpeg', 'size' => 20000,
            'alt_text' => $alt, 'purpose' => WebsiteAssetPurpose::Gallery, 'first_published_at' => $published ? now()->subDay() : null,
        ]);
    }

    private function item(Business $business, BusinessGoogleLocation $binding, array $overrides = []): GbpPublishItem
    {
        return GbpPublishItem::create(array_merge([
            'business_id' => $business->id, 'business_google_location_id' => $binding->id, 'kind' => GbpPublishItem::KIND_REVIEW_REPLY,
            'status' => GbpPublishItem::STATUS_DRAFT, 'source' => GbpPublishItem::SOURCE_REVIEW, 'body' => 'Thank you!',
            'review_resource_name' => self::LOCATION . '/reviews/R' . uniqid(), 'review_rating' => 5,
        ], $overrides));
    }

    private function approveAll(\App\Models\Customer $customer, Business $business): void
    {
        app(GbpPublisher::class)->approve($customer->user, $business, GbpPublishItem::query()->where('business_id', $business->id)->pluck('uid')->all());
    }

    public function test_publishing_is_off_by_default_and_then_nothing_is_drafted_or_sent(): void
    {
        config(['google_business_profile.publishing.enabled' => false]);
        [$customer, $business, $workspace, $binding] = $this->world();
        $this->publishedPhoto($business, 'Event at Grand Hall, Mississauga');
        $this->item($business, $binding, ['status' => GbpPublishItem::STATUS_APPROVED, 'approved_at' => now()]);

        (new ProcessGbpPublishing())->handle(app(GbpPublishDrafter::class), app(GbpPublisher::class), app(\App\Library\GbpPublishing\GbpPublishingEligibility::class));

        $this->assertSame([], $this->publishing->calls);
        $this->assertSame(1, GbpPublishItem::query()->count(), 'nothing was drafted');

        $this->authenticateAsCustomer($customer);
        $this->get(route('customer.workspaces.businesses.gbp-queue.index', [$workspace->uid, $business->uid]))
            ->assertOk()->assertSee('Google publishing is not switched on yet');
        $this->get(route('customer.workspaces.businesses.gbp.settings', [$workspace->uid, $business->uid]))
            ->assertOk()->assertSee('Read-only access to your Business Profile');
    }

    public function test_drafting_uses_only_already_published_website_photos_and_paces_posts(): void
    {
        [, $business, , $binding] = $this->world();
        $event = $this->publishedPhoto($business, 'Event at Grand Hall, Mississauga');
        $wedding = $this->publishedPhoto($business, 'Photo booth at a wedding');
        $unpublished = $this->publishedPhoto($business, 'Not live yet', false);
        $drafter = app(GbpPublishDrafter::class);

        $this->assertSame(3, $drafter->draftFromWebsite($business, $binding));

        $post = GbpPublishItem::query()->where('kind', GbpPublishItem::KIND_POST)->sole();
        $this->assertSame(GbpPublishItem::STATUS_DRAFT, $post->status);
        $this->assertSame((int) $wedding->id, (int) $post->website_asset_id, 'the newest published photo');
        $this->assertSame('BOOK', $post->cta_type);
        $this->assertSame('https://example.test', $post->cta_url);
        $this->assertSame(2, GbpPublishItem::query()->where('kind', GbpPublishItem::KIND_PHOTO)->count());
        $this->assertFalse(GbpPublishItem::query()->where('website_asset_id', $unpublished->id)->exists(), 'an unpublished photo is never used');

        // Within the week: no second post, no duplicate uploads.
        $this->assertSame(0, $drafter->draftFromWebsite($business, $binding));
        Carbon::setTestNow(now()->addDays(8));
        $this->assertSame(1, $drafter->draftFromWebsite($business, $binding), 'a week later: one new post, from a photo not used recently');
        $this->assertSame((int) $event->id, (int) GbpPublishItem::query()->where('kind', GbpPublishItem::KIND_POST)->latest('id')->value('website_asset_id'));
        $this->assertSame([], $this->publishing->calls, 'drafting never calls Google');
    }

    public function test_the_post_text_names_the_event_venue_and_makes_no_unknowable_claims(): void
    {
        [, $business] = $this->world();
        $text = GbpPublishDrafter::postText($business, new WebsiteAsset(['alt_text' => 'Event at Grand Hall, Mississauga']), ['Toronto', 'Mississauga']);

        $this->assertStringStartsWith('Another great event at Grand Hall, Mississauga! ', $text);
        $this->assertStringContainsString(' in Toronto and Mississauga.', $text);
        $this->assertStringNotContainsStringIgnoringCase('best', $text);
        $this->assertStringNotContainsStringIgnoringCase('#1', $text);
    }

    public function test_review_replies_are_drafted_once_for_unanswered_reviews_only(): void
    {
        [, $business, , $binding] = $this->world();
        $this->publishing->reviews[self::LOCATION] = [
            new GbpReview(self::LOCATION . '/reviews/R1', 5, 'Amazing booth, everyone loved it', false),
            new GbpReview(self::LOCATION . '/reviews/R2', 4, 'Great', true),
            new GbpReview(self::LOCATION . '/reviews/R3', 2, 'Arrived late', false),
        ];
        $publisher = app(GbpPublisher::class);
        $drafter = app(GbpPublishDrafter::class);

        $this->assertSame(2, $drafter->draftReplies($business, $binding, $publisher->recentReviews($binding)));
        $this->assertSame(0, $drafter->draftReplies($business, $binding, $publisher->recentReviews($binding)), 'one item per review, ever');

        $five = GbpPublishItem::query()->where('review_resource_name', self::LOCATION . '/reviews/R1')->sole();
        $two = GbpPublishItem::query()->where('review_resource_name', self::LOCATION . '/reviews/R3')->sole();
        $this->assertStringStartsWith('Thank you so much for the kind review!', $five->body);
        $this->assertStringContainsString('sorry', $two->body);
        $this->assertSame('Amazing booth, everyone loved it', $five->review_excerpt);
        $this->assertTrue(BusinessGoogleOperation::query()->where('operation_type', GoogleOperationType::GbpReviewsRead->value)
            ->where('status', GoogleOperationStatus::Succeeded->value)->exists());

        // The approver's copy of the review text is dropped when its window ends.
        Carbon::setTestNow(now()->addDays(31));
        $this->assertSame(2, $publisher->purgeReviewText());
        $this->assertNull($five->fresh()->review_excerpt);
    }

    public function test_only_items_a_person_approved_are_sent_and_the_owner_is_told(): void
    {
        [$customer, $business, , $binding] = $this->world();
        $photo = $this->publishedPhoto($business, 'Event at Grand Hall, Mississauga');
        $post = $this->item($business, $binding, ['kind' => GbpPublishItem::KIND_POST, 'source' => 'website_photo', 'body' => 'Our latest event!',
            'review_resource_name' => null, 'review_rating' => null, 'website_asset_id' => $photo->id, 'cta_type' => 'BOOK', 'cta_url' => 'https://example.test']);
        $reply = $this->item($business, $binding);
        $publisher = app(GbpPublisher::class);

        $this->assertSame(0, $publisher->publishDue(), 'drafts are never sent');

        $result = $publisher->approve($customer->user, $business, [$post->uid]);
        $this->assertSame(['approved' => 1, 'refused' => []], $result);
        $this->assertSame(1, $publisher->publishDue());

        $this->assertCount(1, $this->publishing->writes());
        $call = $this->publishing->writes()[0];
        $this->assertSame('createPost', $call['call']);
        $this->assertSame(self::LOCATION, $call['location']);
        $this->assertSame('https://app.example.test/' . $photo->path, $call['payload']['photoUrl']);

        $post->refresh();
        $this->assertSame(GbpPublishItem::STATUS_PUBLISHED, $post->status);
        $this->assertSame($customer->user->id, (int) $post->approved_by_user_id);
        $this->assertNotNull($post->google_resource_name);
        $this->assertNotNull($post->owner_notified_at);
        $this->assertSame(GbpPublishItem::STATUS_DRAFT, $reply->fresh()->status, 'the unapproved reply is untouched');
        $this->assertSame(1, Notifications::query()->where('user_id', $business->customer_id)->where('notification_type', 'google_business_profile')->count());
        $this->assertTrue(BusinessGoogleOperation::query()->where('operation_type', GoogleOperationType::GbpPostPublished->value)
            ->where('status', GoogleOperationStatus::Succeeded->value)->exists());
    }

    public function test_an_unverified_location_waits_and_google_is_not_called(): void
    {
        [$customer, $business, , $binding] = $this->world(voiceOfMerchant: false);
        $item = $this->item($business, $binding);
        $this->approveAll($customer, $business);

        $this->assertSame(0, app(GbpPublisher::class)->publishDue());
        $this->assertSame([], $this->publishing->calls);
        $this->assertSame(GbpPublishItem::STATUS_APPROVED, $item->fresh()->status);
        $this->assertSame('waiting_for_google', $item->fresh()->failure_reason);
    }

    public function test_sending_is_paced_per_profile(): void
    {
        [$customer, $business, , $binding] = $this->world();
        foreach (range(1, 6) as $n) {
            $this->item($business, $binding);
        }
        $this->approveAll($customer, $business);
        $publisher = app(GbpPublisher::class);

        $this->assertSame(4, $publisher->publishDue());
        $this->assertSame(2, $publisher->publishDue());
        $this->assertCount(6, $this->publishing->writes());
    }

    public function test_an_unknown_outcome_is_never_replayed_and_a_rate_limit_waits(): void
    {
        [$customer, $business, , $binding] = $this->world();
        $first = $this->item($business, $binding);
        $second = $this->item($business, $binding);
        $this->approveAll($customer, $business);
        $publisher = app(GbpPublisher::class);

        $this->publishing->failNext = GoogleBusinessProfileProviderException::timeout();
        $this->assertSame(1, $publisher->publishDue());
        $this->assertSame(GbpPublishItem::STATUS_FAILED, $first->fresh()->status);
        $this->assertSame('outcome_unknown', $first->fresh()->failure_reason);
        $this->assertSame(GbpPublishItem::STATUS_PUBLISHED, $second->fresh()->status);

        $third = $this->item($business, $binding);
        $this->approveAll($customer, $business);
        $this->publishing->failNext = GoogleBusinessProfileProviderException::rateLimited();
        $this->assertSame(0, $publisher->publishDue());
        $this->assertSame(GbpPublishItem::STATUS_APPROVED, $third->fresh()->status, 'kept for the next run');
        $this->assertSame(1, $publisher->publishDue());
        $this->assertSame(GbpPublishItem::STATUS_FAILED, $first->fresh()->status, 'never replayed');
    }

    public function test_the_job_drafts_once_a_day_and_sends_nothing_unapproved(): void
    {
        [, $business, , $binding] = $this->world();
        $this->publishedPhoto($business, 'Photo booth at a wedding');
        $this->publishing->reviews[self::LOCATION] = [new GbpReview(self::LOCATION . '/reviews/R9', 5, 'Loved it', false)];
        Cache::flush();
        $run = fn () => (new ProcessGbpPublishing())->handle(app(GbpPublishDrafter::class), app(GbpPublisher::class), app(\App\Library\GbpPublishing\GbpPublishingEligibility::class));

        $run();
        $run();

        $this->assertSame(3, GbpPublishItem::query()->count(), 'post + photo + reply, drafted once');
        $this->assertSame(0, GbpPublishItem::query()->where('status', '!=', GbpPublishItem::STATUS_DRAFT)->count());
        $this->assertSame([], $this->publishing->writes());
    }

    public function test_the_queue_page_approves_edits_and_removes_through_http_inside_the_tenant(): void
    {
        [$customer, $business, $workspace, $binding] = $this->world();
        $mine = $this->item($business, $binding, ['body' => 'Thanks a lot!']);
        $other = $this->item($business, $binding);
        [, $foreignBusiness, , $foreignBinding] = $this->world();
        $foreign = $this->item($foreignBusiness, $foreignBinding);
        $url = fn (string $name, array $extra = []) => route('customer.workspaces.businesses.gbp-queue.' . $name, array_merge([$workspace->uid, $business->uid], $extra));

        $this->authenticateAsCustomer($customer);
        $this->get($url('index'))->assertOk()->assertSee('Waiting for your approval (2)')->assertSee('Thanks a lot!');

        $this->post($url('update', [$mine->uid]), ['body' => 'Thank you, it was a pleasure!'])->assertRedirect($url('index'));
        $this->assertSame('Thank you, it was a pleasure!', $mine->fresh()->body);
        $this->post($url('update', [$foreign->uid]), ['body' => 'x'])->assertNotFound();

        $this->post($url('approve'), ['items' => [$mine->uid, $foreign->uid]])->assertRedirect($url('index'));
        $this->assertSame(GbpPublishItem::STATUS_APPROVED, $mine->fresh()->status);
        $this->assertSame(GbpPublishItem::STATUS_DRAFT, $foreign->fresh()->status, 'another Business\'s item is never touched');

        $this->post($url('reject'), ['items' => [$other->uid]])->assertRedirect($url('index'));
        $this->assertSame(GbpPublishItem::STATUS_REJECTED, $other->fresh()->status);
    }

    public function test_a_viewer_cannot_approve_and_core_cannot_reach_the_queue(): void
    {
        [, $business, $workspace, $binding] = $this->world();
        $item = $this->item($business, $binding);
        // A member who may view Google Business Profile but not manage it (the owner may always manage).
        $member = $this->createCustomer()->user;
        $this->addMember($workspace, $member, \App\Enums\Workspace\WorkspaceMembershipRole::Admin);
        $this->authenticateAsUser($member, ['view_google_business_profile']);

        $this->get(route('customer.workspaces.businesses.gbp-queue.index', [$workspace->uid, $business->uid]))->assertOk();
        $this->post(route('customer.workspaces.businesses.gbp-queue.approve', [$workspace->uid, $business->uid]), ['items' => [$item->uid]])->assertStatus(401); // the house AuthorizationException answer (Handler.php)
        $this->assertSame(GbpPublishItem::STATUS_DRAFT, $item->fresh()->status);

        [$coreCustomer, $coreBusiness, $coreWorkspace] = $this->world(tier: WorkspacePlanTier::Core);
        $this->authenticateAsCustomer($coreCustomer);
        $this->get(route('customer.workspaces.businesses.gbp-queue.index', [$coreWorkspace->uid, $coreBusiness->uid]))->assertNotFound();
    }

    public function test_the_publishing_seam_is_four_calls_on_v4_and_can_never_edit_the_profile(): void
    {
        $methods = array_map(fn (ReflectionMethod $m): string => $m->getName(), (new ReflectionClass(GbpPublishingClient::class))->getMethods());
        sort($methods);
        $this->assertSame(['createPost', 'recentReviews', 'replyToReview', 'uploadPhoto'], $methods);

        $public = array_map(fn (ReflectionMethod $m): string => $m->getName(),
            (new ReflectionClass(HttpGbpPublishingClient::class))->getMethods(ReflectionMethod::IS_PUBLIC));
        sort($public);
        $this->assertSame(['__construct', 'createPost', 'rating', 'recentReviews', 'replyToReview', 'uploadPhoto'], $public);

        foreach (glob(app_path('Library/GbpPublishing/*.php')) as $file) {
            $code = (string) file_get_contents($file);
            $this->assertDoesNotMatchRegularExpression('/storefrontAddress|updateMask|locations\.patch|->patch\(|->delete\(|questions|verifications/i', $code, basename($file));
            preg_match_all('#https://([a-z0-9.-]+)#', $code, $hosts);
            $this->assertSame([], array_values(array_diff(array_unique($hosts[1]), ['mybusiness.googleapis.com'])), basename($file) . ' reaches only the v4.9 host');
        }

        // The Slice A read client stays read-only: publishing is a different seam.
        $this->assertFalse(is_subclass_of(HttpGbpPublishingClient::class, \App\Library\GoogleBusinessProfile\Contracts\GoogleBusinessProfileReadClient::class));
    }
}
