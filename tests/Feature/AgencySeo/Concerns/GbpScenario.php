<?php

namespace Tests\Feature\AgencySeo\Concerns;

use App\Enums\GoogleBusinessProfile\GoogleConnectionState;
use App\Enums\Website\WebsiteAssetPurpose;
use App\Enums\Website\WebsiteStatus;
use App\Library\AgencySeo\Gbp\GbpProfileClient;
use App\Library\GbpAutopilot\Authorizations;
use App\Library\GbpAutopilot\GbpSettings;
use App\Library\GbpPublishing\Contracts\GbpPublishingClient;
use App\Library\GbpPublishing\FakeGbpPublishingClient;
use App\Library\GbpPublishing\GbpPublisher;
use App\Library\GbpPublishing\GbpReview;
use App\Library\GoogleBusinessProfile\Contracts\GoogleBusinessProfileReadClient;
use App\Library\GoogleBusinessProfile\FakeGoogleBusinessProfileReadClient;
use App\Models\BusinessGoogleConnection;
use App\Models\BusinessGoogleLocation;
use App\Models\GbpPublishItem;
use App\Models\Website;
use App\Models\WebsiteAsset;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;

/** The agency's client with a connected, verified Google profile; every Google call is answered by a fake. */
trait GbpScenario
{
    use AgencySeoScenario;

    private FakeGbpProfile $profile;

    private FakeGbpPublishingClient $publishing;

    private const LOCATION = 'accounts/1/locations/1';

    protected function setUpGbp(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-09 15:00:00', 'UTC'));
        Storage::fake('public');
        URL::forceRootUrl('https://app.example.test');
        URL::forceScheme('https');
        $this->setUpScenario();
        // Publishing needs the client workspace's plan to include the Google Business Profile module.
        $this->assignTier($this->ctx['clientWorkspace'], \App\Enums\Entitlement\WorkspacePlanTier::Growth);
        config([
            'google_business_profile.publishing.enabled' => true, 'agency_seo.gbp_writes.enabled' => true,
            'gbp_autopilot.autopilot.enabled' => true, 'gbp_autopilot.notices.enabled' => true, 'gbp_autopilot.ai_actions.enabled' => false,
            'services.google_business_profile.client_id' => 'id', 'services.google_business_profile.client_secret' => 'secret',
        ]);
        config(['gbp_autopilot.autopilot.workspaces' => [$this->ctx['agencyWorkspace']->uid, $this->ctx['clientWorkspace']->uid]]);
        $this->connectProfile();
        GbpSettings::save((int) $this->ctx['agencyWorkspace']->id, (int) $this->ctx['clientBusiness']->id, null, ['notice_email' => 'owner@client.test'], (int) $this->ctx['agencyOwner']->user_id);
    }

    protected function tearDownGbp(): void
    {
        Carbon::setTestNow();
        $this->tearDownScenario();
    }

    private function connectProfile(): void
    {
        require_once __DIR__.'/FakeProviders.php';
        $business = $this->ctx['clientBusiness'];
        $connection = BusinessGoogleConnection::create(['business_id' => $business->id, 'state' => GoogleConnectionState::Active,
            'product' => 'business_profile', 'refresh_token_encrypted' => 'token', 'granted_scopes' => 'https://www.googleapis.com/auth/business.manage', 'connected_at' => now()]);
        BusinessGoogleLocation::create(['business_google_connection_id' => $connection->id, 'business_id' => $business->id,
            'business_location_id' => $business->locations()->first()->id, 'provider_account_resource_name' => 'accounts/1',
            'provider_location_resource_name' => 'locations/1', 'has_voice_of_merchant' => true]);
        $this->profile = new FakeGbpProfile;
        $this->publishing = new FakeGbpPublishingClient;
        $this->app->instance(GbpProfileClient::class, $this->profile);
        $this->app->instance(GoogleBusinessProfileReadClient::class, new FakeGoogleBusinessProfileReadClient(app(\App\Library\GoogleBusinessProfile\GoogleBusinessProfileCallBudget::class)));
        $this->app->instance(GbpPublishingClient::class, $this->publishing);
    }

    private function binding(): BusinessGoogleLocation
    {
        return BusinessGoogleLocation::query()->where('business_id', $this->ctx['clientBusiness']->id)->firstOrFail();
    }

    private function review(string $id, int $rating, string $comment, bool $replied = false, ?string $state = null): GbpReview
    {
        return new GbpReview(self::LOCATION.'/reviews/'.$id, $rating, $comment, $replied, $state);
    }

    private function setReviews(GbpReview ...$reviews): void
    {
        $this->publishing->reviews[self::LOCATION] = $reviews;
    }

    private function photo(string $alt = 'Booth at a wedding', string $bytes = 'picture-one'): WebsiteAsset
    {
        $business = $this->ctx['clientBusiness'];
        $website = Website::query()->where('business_id', $business->id)->first()
            ?? Website::create(['business_id' => $business->id, 'name' => 'Site', 'status' => WebsiteStatus::Published]);
        $path = 'website-assets/'.uniqid().'.jpg';
        Storage::disk('public')->put($path, str_pad($bytes, 20000, '.'));

        return WebsiteAsset::create(['website_id' => $website->id, 'disk' => 'public', 'path' => $path, 'mime_type' => 'image/jpeg', 'size' => 20000,
            'alt_text' => $alt, 'purpose' => WebsiteAssetPurpose::Gallery, 'first_published_at' => now()->subDay()]);
    }

    private function mode(string $mode): void
    {
        GbpSettings::save((int) $this->ctx['agencyWorkspace']->id, (int) $this->ctx['clientBusiness']->id, $mode, null, (int) $this->ctx['agencyOwner']->user_id);
    }

    private function authorizeAutopilot(string $operation, int $limit): void
    {
        app(Authorizations::class)->grant($this->ctx['agencyOwner']->user, $this->ctx['agencyWorkspace']->fresh(), $this->ctx['clientBusiness']->fresh(),
            $operation, $limit, 'Signed service agreement, 1 December.');
    }

    private function publish(): int
    {
        return app(GbpPublisher::class)->publishDue();
    }

    private function item(array $attributes = []): GbpPublishItem
    {
        return GbpPublishItem::create($attributes + ['business_id' => $this->ctx['clientBusiness']->id, 'business_google_location_id' => $this->binding()->id,
            'kind' => GbpPublishItem::KIND_POST, 'status' => GbpPublishItem::STATUS_DRAFT, 'source' => GbpPublishItem::SOURCE_MANUAL, 'body' => 'A post.']);
    }
}
